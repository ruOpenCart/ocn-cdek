<?php
namespace Opencart\System\Library\Extension\OcnCdek;
/**
 * Class Cdek
 *
 * Client of the CDEK API v2: token, tariffs, cities, pickup points. Answers that do not change
 * often are kept in the cache of OpenCart, wrapped in ['data' => …]: the cache gives [] for a key
 * it does not have.
 *
 * @package Opencart\System\Library\Extension\OcnCdek
 */
class Cdek {
	/**
	 * API of the shop.
	 */
	public const URL = 'https://api.cdek.ru/v2/';

	/**
	 * Test environment: no parcels are sent, prices are close to real ones.
	 */
	public const TEST_URL = 'https://api.edu.cdek.ru/v2/';

	/**
	 * Public test account of the CDEK documentation for the test environment.
	 */
	public const TEST_ACCOUNT = 'wqGwiQx0gg8mLtiEKsUinjVSICCjtTEP';
	public const TEST_SECRET = 'RmAmgvSgSl1yirlz9QupbzOJVqhCxcP5';

	/**
	 * Seconds a request waits for CDEK.
	 */
	private const TIMEOUT = 6;

	private string $url;
	private string $account;
	private string $secret;
	private \Opencart\System\Library\Cache $cache;

	/**
	 * Last error: message of CDEK or of the connection, '' if none.
	 */
	private string $error = '';

	/**
	 * Code of the last error: auth (keys not accepted), connection (no answer), api.
	 */
	private string $code = '';

	/**
	 * Constructor
	 *
	 * @param string                         $account
	 * @param string                         $secret
	 * @param bool                           $test  test environment; empty keys there are those of the test account
	 * @param \Opencart\System\Library\Cache $cache
	 */
	public function __construct(string $account, string $secret, bool $test, \Opencart\System\Library\Cache $cache) {
		$this->url = $test ? self::TEST_URL : self::URL;
		$this->account = $test && $account === '' ? self::TEST_ACCOUNT : $account;
		$this->secret = $test && $secret === '' ? self::TEST_SECRET : $secret;
		$this->cache = $cache;
	}

	/**
	 * Last error.
	 *
	 * @return string
	 */
	public function getError(): string {
		return $this->error;
	}

	/**
	 * Code of the last error: auth, connection, api or ''.
	 *
	 * @return string
	 */
	public function getErrorCode(): string {
		return $this->code;
	}

	/**
	 * Token of the account, from the cache while it lives.
	 *
	 * @param bool $fresh ask CDEK even if the cache has one
	 *
	 * @return string '' if CDEK did not give one
	 */
	public function getToken(bool $fresh = false): string {
		if ($this->account === '' || $this->secret === '') {
			$this->setError('auth', 'No keys');

			return '';
		}

		$key = 'ocn_cdek.token.' . md5($this->url . $this->account . $this->secret);

		if (!$fresh) {
			$token = $this->cache->get($key);

			if (is_string($token) && $token !== '') {
				return $token;
			}
		}

		$answer = $this->send('POST', 'oauth/token', http_build_query([
			'grant_type'    => 'client_credentials',
			'client_id'     => $this->account,
			'client_secret' => $this->secret
		]), 'application/x-www-form-urlencoded', '');

		if ($answer === null) {
			return '';
		}

		if (empty($answer['body']['access_token'])) {
			$this->setError($answer['status'] == 401 || $answer['status'] == 400 ? 'auth' : 'api', (string)($answer['body']['error'] ?? 'HTTP ' . $answer['status']));

			return '';
		}

		$this->cache->set($key, (string)$answer['body']['access_token'], max(60, (int)($answer['body']['expires_in'] ?? 3600) - 120));

		return (string)$answer['body']['access_token'];
	}

	/**
	 * Tariffs between two cities for one parcel.
	 *
	 * @param int                 $from    code of the city of CDEK
	 * @param int                 $to      code of the city of CDEK
	 * @param array<string, int>  $package weight (g), length, width, height (cm)
	 *
	 * @return ?array<int, array{tariff_code: int, delivery_sum: float, period_min: int, period_max: int, delivery_mode: int}> by tariff code; null if CDEK did not answer
	 */
	public function getTariffs(int $from, int $to, array $package, bool $fresh = false): ?array {
		$request = [
			'type'          => 1,
			'currency'      => 1,
			'lang'          => 'rus',
			'from_location' => ['code' => $from],
			'to_location'   => ['code' => $to],
			'packages'      => [array_map('intval', $package)]
		];

		// Different contracts may have different rates for the same shipment.
		// Older cache entries may have lost the original value through a cast to float.
		$key = 'ocn_cdek.tariffs.v2.' . md5($this->url . $this->account . ':' . json_encode($request));

		$cached = $this->cache->get($key);

		if (!$fresh && isset($cached['data']) && is_array($cached['data'])) {
			$tariffs = $this->normalizeTariffs($cached['data']);

			if (count($tariffs) === count($cached['data'])) {
				return $tariffs;
			}
		}

		$answer = $this->request('POST', 'calculator/tarifflist', $request);

		if ($answer === null) {
			return null;
		}

		$rows = $answer['tariff_codes'] ?? null;
		$tariffs = is_array($rows) ? $this->normalizeTariffs($rows) : [];

		if (!is_array($rows) || (!$tariffs && ($rows || !empty($answer['errors'])))) {
			$this->setError('api', 'Invalid tariffs');
			return null;
		}

		// A partial response can still offer valid rates. Retry the missing ones next time.
		if (is_array($rows) && count($tariffs) === count($rows)) {
			$this->cache->set($key, ['data' => $tariffs], 1800);
		}

		return $tariffs;
	}

	private function normalizeTariffs(array $rows): array {
		$tariffs = [];

		foreach ($rows as $tariff) {
			$code = $tariff['tariff_code'] ?? null;
			$sum = $tariff['delivery_sum'] ?? null;

			if ((!is_int($code) && !is_string($code)) || !filter_var($code, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				|| !is_numeric($sum) || !is_finite((float)$sum) || (float)$sum <= 0) {
				continue;
			}

			$tariffs[(int)$code] = [
				'tariff_code'   => (int)$code,
				'delivery_sum'  => (float)$sum,
				'period_min'    => (int)($tariff['period_min'] ?? 0),
				'period_max'    => (int)($tariff['period_max'] ?? 0),
				'delivery_mode' => (int)($tariff['delivery_mode'] ?? 0)
			];
		}

		return $tariffs;
	}

	/**
	 * Cities of CDEK by postal code or by name.
	 *
	 * @param array<string, string> $filter postal_code, city, country_codes
	 *
	 * @return ?array<int, array<string, mixed>> null if CDEK did not answer
	 */
	public function getCities(array $filter, bool $fresh = false): ?array {
		$filter = array_filter($filter, fn($value): bool => $value !== '');

		$key = 'ocn_cdek.cities.' . md5($this->url . json_encode($filter));

		$cached = $this->cache->get($key);

		if (!$fresh && isset($cached['data']) && is_array($cached['data'])) {
			return $cached['data'];
		}

		$answer = $this->request('GET', 'location/cities', $filter + ['size' => 20]);

		if ($answer === null) {
			return null;
		}

		if (!array_is_list($answer) || array_filter($answer, fn($city) => !is_array($city) || empty($city['code']))) {
			$this->setError('api', 'Invalid cities');
			return null;
		}
		$cities = $answer;

		$this->cache->set($key, ['data' => $cities], 86400);

		return $cities;
	}

	/**
	 * Cities of CDEK whose name starts with the text: for the choice of the city of sending.
	 *
	 * @param string $name
	 * @param string $country ISO code
	 *
	 * @return ?array<int, array{code: int, name: string}>
	 */
	public function suggestCities(string $name, string $country = 'RU'): ?array {
		$answer = $this->request('GET', 'location/suggest/cities', ['name' => $name, 'country_code' => $country]);

		if ($answer === null) {
			return null;
		}

		$cities = [];

		foreach ($answer as $city) {
			if (isset($city['code'], $city['full_name'])) {
				$cities[] = ['code' => (int)$city['code'], 'name' => (string)$city['full_name']];
			}
		}

		return $cities;
	}

	/**
	 * Points of a city that give parcels out.
	 *
	 * @param int    $city_code
	 * @param string $type PVZ or POSTAMAT
	 *
	 * @return ?array<int, array<string, mixed>> null if CDEK did not answer
	 */
	public function getPoints(int $city_code, string $type, bool $fresh = false): ?array {
		$type = $type == 'POSTAMAT' ? 'POSTAMAT' : 'PVZ';

		$key = 'ocn_cdek.points.v2.' . md5($this->url) . '.' . $city_code . '.' . strtolower($type);

		$cached = $this->cache->get($key);

		if (!$fresh && isset($cached['data']) && is_array($cached['data'])) {
			return $cached['data'];
		}

		$answer = $this->request('GET', 'deliverypoints', ['city_code' => $city_code, 'type' => $type, 'is_handout' => 'true']);

		if ($answer === null) {
			return null;
		}

		if (!array_is_list($answer)) {
			$this->setError('api', 'Invalid points');
			return null;
		}

		$points = [];

		foreach ($answer as $point) {
			if (!is_array($point) || !is_string($point['code'] ?? null) || $point['code'] === '' || !is_string($point['location']['address'] ?? null)) {
				$this->setError('api', 'Invalid point');
				return null;
			}
			if (($point['status'] ?? 'ACTIVE') !== 'ACTIVE' || ($point['type'] ?? $type) !== $type
				|| empty($point['location']['address']) || (int)($point['location']['city_code'] ?? $city_code) !== $city_code
				|| ($point['is_handout'] ?? true) !== true) {
				continue;
			}

			$points[] = [
				'code'      => (string)$point['code'],
				'type'      => (string)($point['type'] ?? $type),
				'address'   => (string)($point['location']['address'] ?? ''),
				'metro'     => (string)($point['nearest_metro_station'] ?? ''),
				'work_time' => (string)($point['work_time'] ?? ''),
				'note'      => (string)($point['address_comment'] ?? ''),
				'minimum'   => (float)($point['weight_min'] ?? 0),
				'weight'    => (float)($point['weight_max'] ?? 0),
				'cod'       => ($point['allowed_cod'] ?? false) === true,
				'latitude'  => (float)($point['location']['latitude'] ?? 0),
				'longitude' => (float)($point['location']['longitude'] ?? 0)
			];
		}

		usort($points, fn(array $a, array $b): int => strnatcmp(mb_strtolower($a['address']), mb_strtolower($b['address'])));

		$this->cache->set($key, ['data' => $points], 3600);

		return $points;
	}

	public function createShipment(array $payload): ?array {
		return $this->request('POST', 'orders', $payload);
	}

	public function shipment(string $uuid, string $number): ?array {
		return $uuid === '' ? $this->request('GET', 'orders', ['im_number' => $number])
			: $this->request('GET', 'orders/' . rawurlencode($uuid), []);
	}

	public function cancelShipment(string $uuid): ?array {
		return $this->request('DELETE', 'orders/' . rawurlencode($uuid), []);
	}

	public function invoice(string $uuid): ?array {
		return $this->request('POST', 'print/orders', ['orders' => [['order_uuid' => $uuid]], 'copy_count' => 1]);
	}

	public function downloadInvoice(string $id, string $order): ?string {
		$path = 'print/orders/' . rawurlencode($id);
		$document = $this->request('GET', $path, [])['entity'] ?? [];
		// Do not send a bearer token to a URL supplied in the response.
		if (($document['uuid'] ?? '') !== $id || ($document['orders'][0]['order_uuid'] ?? '') !== $order
			|| count($document['orders']) !== 1 || empty($document['url'])) {
			return null;
		}
		$token = $this->getToken();
		if ($token === '') {
			return null;
		}
		$result = $this->send('GET', $path . '.pdf', '', '', $token);
		return ($result['status'] ?? 0) === 200 && is_string($result['body']) && str_starts_with($result['body'], '%PDF-')
			? $result['body'] : null;
	}

	/**
	 * Request with the token; a token CDEK no longer takes is asked again once.
	 *
	 * @param string               $method
	 * @param string               $path
	 * @param array<string, mixed> $data query of GET, JSON body of POST
	 *
	 * @return ?array<mixed> answer; null on error
	 */
	private function request(string $method, string $path, array $data): ?array {
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$token = $this->getToken($attempt > 0);

			if ($token === '') {
				return null;
			}

			if ($method !== 'POST') {
				$answer = $this->send($method, $path . ($data ? '?' . http_build_query($data) : ''), '', '', $token);
			} else {
				$answer = $this->send('POST', $path, (string)json_encode($data, JSON_UNESCAPED_UNICODE), 'application/json', $token);
			}

			if ($answer === null) {
				return null;
			}

			if ($answer['status'] != 401) {
				break;
			}
		}

		if ($answer['status'] < 200 || $answer['status'] >= 300 || !is_array($answer['body'])) {
			$messages = [];

			foreach ((array)($answer['body']['errors'] ?? $answer['body']['requests'][0]['errors'] ?? []) as $error) {
				$messages[] = (string)($error['message'] ?? $error['code'] ?? '');
			}

			$this->setError($answer['status'] == 401 ? 'auth' : 'api', $messages ? implode('; ', $messages) : 'HTTP ' . $answer['status']);

			return null;
		}

		// Some answers carry errors with status 200.
		if (!empty($answer['body']['errors']) && !isset($answer['body']['tariff_codes'])) {
			$this->setError('api', implode('; ', array_map(fn($error): string => (string)($error['message'] ?? ''), (array)$answer['body']['errors'])));

			return null;
		}

		$this->error = '';
		$this->code = '';

		return $answer['body'];
	}

	/**
	 * One HTTP request.
	 *
	 * @param string $method
	 * @param string $path
	 * @param string $body
	 * @param string $type  content type of the body
	 * @param string $token
	 *
	 * @return ?array{status: int, body: mixed} null if there is no answer
	 */
	private function send(string $method, string $path, string $body, string $type, string $token): ?array {
		$pdf = str_ends_with($path, '.pdf');
		$headers = [$pdf ? 'Accept: application/pdf' : 'Accept: application/json'];

		if ($type !== '') {
			$headers[] = 'Content-Type: ' . $type;
		}

		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$curl = curl_init($this->url . $path);

		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
			CURLOPT_TIMEOUT        => self::TIMEOUT,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_USERAGENT      => 'OpenCart/' . (defined('VERSION') ? VERSION : '4') . ' ocn_cdek'
		]);

		if ($method === 'DELETE') {
			curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'DELETE');
		} elseif ($method == 'POST') {
			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}

		$response = curl_exec($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);

		unset($curl);

		if ($response === false || $status == 0) {
			$this->setError('connection', $error !== '' ? $error : 'No answer');

			return null;
		}

		if ($pdf) {
			return ['status' => $status, 'body' => $response];
		}

		$decoded = json_decode((string)$response, true);
		if ($decoded === [] && str_starts_with(ltrim((string)$response), '{')) {
			$decoded = null;
		}
		return ['status' => $status, 'body' => $decoded];
	}

	/**
	 * @param string $code
	 * @param string $message
	 *
	 * @return void
	 */
	private function setError(string $code, string $message): void {
		$this->code = $code;
		$this->error = $message;
	}
}
