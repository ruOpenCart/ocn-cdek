<?php
namespace Opencart\Catalog\Model\Extension\OcnCdek\Shipping;
/**
 * Class Cdek
 *
 * CDEK delivery in the checkout: to the door, to a pickup point, to a parcel locker. Prices by
 * the CDEK calculator for the city of the shipping address and the weight and size of the cart.
 *
 * @package Opencart\Catalog\Model\Extension\OcnCdek\Shipping
 */
class Cdek extends \Opencart\System\Engine\Model {
	/**
	 * Kinds of delivery and the types of points of CDEK.
	 */
	public const POINT_TYPES = ['pvz' => 'PVZ', 'postamat' => 'POSTAMAT'];

	private array $items = [];
	private bool $fresh = false;
	private bool $failed = false;

	/**
	 * @param array<string, mixed> $address
	 * @return array<string, mixed>
	 */
	public function getQuote(array $address, bool $fresh = false): array {
		$this->fresh = $fresh;
		$this->failed = false;
		if (!$this->config->get('shipping_cdek_status')) {
			return [];
		}
		$this->load->language('extension/ocn_cdek/shipping/cdek');

		if ($this->config->get('shipping_cdek_geo_zone_id')) {
			$this->load->model('localisation/geo_zone');

			if (!$this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('shipping_cdek_geo_zone_id'), (int)$address['country_id'], (int)$address['zone_id'])) {
				return [];
			}
		}

		$quotes = $this->getQuotes($address);

		if ($this->failed) {
			return [
				'code' => 'cdek', 'name' => $this->language->get('heading_title'), 'quote' => [],
				'sort_order' => (int)$this->config->get('shipping_cdek_sort_order'),
				'error' => $this->language->get('error_connection')
			];
		}

		if (!$quotes) {
			return [];
		}

		$tax_class_id = (int)$this->config->get('shipping_cdek_tax_class_id');

		$quote_data = [];

		$products = [];
		foreach ($this->cart->getProducts() as $product) {
			$products[] = array_intersect_key($product, array_flip(['cart_id', 'product_id', 'quantity', 'option', 'price', 'total', 'weight', 'shipping']));
		}
		$context = hash('sha256', json_encode([
			$address, $products, $this->config->get('config_store_id'), $this->config->get('config_currency'),
			$this->config->get('shipping_cdek_account'), $this->session->data['currency']
		], JSON_THROW_ON_ERROR));
		$package = $this->getPackage();

		foreach ($quotes as $kind => $quote) {
			$quote_data[$kind] = [
				'code'         => 'cdek.' . $kind,
				'name'         => $quote['title'],
				'cdek'         => [
					'context' => $context,
					'test' => (bool)$this->config->get('shipping_cdek_test'),
					'from_code' => (int)$this->config->get('shipping_cdek_from_code'),
					'city_code' => $quote['city_code'],
					'tariff_code' => $quote['tariff_code'],
					'package' => $package,
					'items' => $this->items,
					'account' => hash('sha256', (string)$this->config->get('shipping_cdek_account'))
				],
				'cost'         => $quote['cost'],
				'tax_class_id' => $tax_class_id,
				'text'         => $quote['cost'] > 0 ? $this->currency->format($this->tax->calculate($quote['cost'], $tax_class_id, (bool)$this->config->get('config_tax')), (string)$this->session->data['currency']) : $this->language->get('text_free')
			];
		}

		return [
			'code'       => 'cdek',
			'name'       => $this->language->get('heading_title'),
			'quote'      => $quote_data,
			'sort_order' => (int)$this->config->get('shipping_cdek_sort_order'),
			'error'      => false
		];
	}

	/**
	 * Prices and days of the kinds of delivery of the settings for an address.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, array{title: string, cost: float, city_code: int, tariff_code: int}> by kind: door, pvz, postamat
	 */
	public function getQuotes(array $address): array {
		$this->load->language('extension/ocn_cdek/shipping/cdek');

		$cdek = $this->getClient();

		$to = $this->getCityCode($address);
		$from = (int)$this->config->get('shipping_cdek_from_code');

		if (!$to || !$from) {
			return [];
		}

		$tariffs = $cdek->getTariffs($from, $to, $this->getPackage(), $this->fresh);

		if ($tariffs === null) {
			$this->failed = true;
			$this->log->write('CDEK: tariffs to the city ' . $to . ': ' . $cdek->getErrorCode());

			return [];
		}

		$quotes = [];

		foreach (['door', 'pvz', 'postamat'] as $kind) {
			$code = (int)$this->config->get('shipping_cdek_tariff_' . $kind);

			if (!$code || !isset($tariffs[$code])) {
				continue;
			}

			$tariff = $tariffs[$code];
			$cost = $this->getCost($tariff['delivery_sum']);

			if ($cost === null) {
				continue;
			}

			$title = $this->language->get('text_' . $kind);

			if ($this->config->get('shipping_cdek_period') && $tariff['period_max'] > 0) {
				$period = $tariff['period_min'] && $tariff['period_min'] != $tariff['period_max'] ? $tariff['period_min'] . '–' . $tariff['period_max'] : (string)$tariff['period_max'];

				$title .= sprintf($this->language->get('text_period'), $period);
			}

			$quotes[$kind] = [
				'title'       => $title,
				'cost'        => $cost,
				'city_code'   => $to,
				'tariff_code' => $code
			];
		}

		return $quotes;
	}

	/**
	 * Points of a kind in the city of CDEK that take the parcel of the cart.
	 *
	 * @param string $kind      pvz or postamat
	 * @param int    $city_code
	 *
	 * @return ?array<int, array<string, mixed>> null if CDEK did not answer
	 */
	public function getPoints(string $kind, int $city_code, bool $fresh = false): ?array {
		if (!isset(self::POINT_TYPES[$kind]) || !$city_code) {
			return [];
		}

		$cdek = $this->getClient();

		$points = $cdek->getPoints($city_code, self::POINT_TYPES[$kind], $fresh);

		if ($points === null) {
			$this->log->write('CDEK: points of the city ' . $city_code . ': ' . $cdek->getErrorCode());

			return null;
		}

		$weight = $this->getPackage()['weight'] / 1000;

		return array_values(array_filter($points, fn(array $point): bool => ($point['minimum'] ?? 0) <= $weight && ($point['weight'] <= 0 || $point['weight'] >= $weight)));
	}

	/**
	 * The point the buyer chose for a kind of delivery, if it is in the city.
	 *
	 * @param string $kind
	 * @param int    $city_code
	 *
	 * @return array<string, mixed>
	 */
	public function getPoint(string $kind, int $city_code): array {
		$point = $this->session->data['ocn_cdek_point'][$kind] ?? [];

		return is_array($point) && ($point['city_code'] ?? 0) == $city_code ? $point : [];
	}

	/**
	 * Name of a quote with its point: «В пункт выдачи СДЭК, 2–3 дн.: MSK123, ул. Ленина, 1».
	 *
	 * @param string               $title
	 * @param array<string, mixed> $point
	 *
	 * @return string
	 */
	public function getPointName(string $title, array $point): string {
		return $title . ': ' . htmlspecialchars($point['code'] . ', ' . $point['address'], ENT_QUOTES, 'UTF-8');
	}

	/**
	 * Code of the city of CDEK of an address: by the postal code, else by the name of the city
	 * in the region of the address.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return int 0 if CDEK does not know it
	 */
	public function getCityCode(array $address): int {
		$country = strtoupper((string)($address['iso_code_2'] ?? ''));

		if ($country === '') {
			return 0;
		}

		$cdek = $this->getClient();

		$postcode = preg_replace('/\s+/', '', html_entity_decode((string)($address['postcode'] ?? ''), ENT_QUOTES, 'UTF-8'));

		if ($postcode !== '') {
			$cities = $cdek->getCities(['postal_code' => $postcode, 'country_codes' => $country], $this->fresh);
			if ($cities === null) {
				$this->failed = true;
				return 0;
			}

			if (!empty($cities[0]['code'])) {
				return (int)$cities[0]['code'];
			}
		}

		$name = trim(html_entity_decode((string)($address['city'] ?? ''), ENT_QUOTES, 'UTF-8'));

		if ($name === '') {
			return 0;
		}

		$cities = $cdek->getCities(['city' => $name, 'country_codes' => $country], $this->fresh);
		if ($cities === null) {
			$this->failed = true;
		}

		if (!$cities) {
			return 0;
		}

		// Cities of the same name: the one in the region of the address, else the first one,
		// which CDEK gives as the main one.
		$zone = mb_strtolower(html_entity_decode((string)($address['zone'] ?? ''), ENT_QUOTES, 'UTF-8'));

		foreach ($cities as $city) {
			if (mb_strtolower((string)($city['city'] ?? '')) != mb_strtolower($name)) {
				continue;
			}

			$region = mb_strtolower((string)($city['region'] ?? ''));

			if ($zone !== '' && $region !== '' && (str_contains($zone, $region) || str_contains($region, $zone))) {
				return (int)$city['code'];
			}
		}

		return (int)($cities[0]['code'] ?? 0);
	}

	/**
	 * Parcel of the cart: weight in grams, size in cm.
	 *
	 * Products without a weight weigh the grams of the settings each. If every product has its
	 * dimensions, the parcel is as long and as wide as the largest of them and as high as all of
	 * them laid flat on each other, else it has the size of the settings.
	 *
	 * @return array{weight: int, length: int, width: int, height: int}
	 */
	public function getPackage(): array {
		$gram = $this->getClassId('weight_class', ['g', 'г']);
		$kilogram = $gram ? 0 : $this->getClassId('weight_class', ['kg', 'кг']);
		$centimetre = $this->getClassId('length_class', ['cm', 'см']);

		$this->items = [];
		$weight = 0.0;
		$length = 0.0;
		$width = 0.0;
		$height = 0.0;
		$sized = (bool)$centimetre;

		foreach ($this->cart->getProducts() as $product) {
			if (!$product['shipping']) {
				continue;
			}

			$grams = 0.0;

			if ((float)$product['weight'] > 0) {
				if ($gram) {
					$grams = $this->weight->convert((float)$product['weight'], (int)$product['weight_class_id'], $gram);
				} elseif ($kilogram) {
					$grams = $this->weight->convert((float)$product['weight'], (int)$product['weight_class_id'], $kilogram) * 1000;
				}
			}

			$quantity = max(1, (int)$product['quantity']);
			$grams = $grams > 0 ? $grams : (float)$this->config->get('shipping_cdek_weight') * $quantity;
			$weight += $grams;
			$this->items[] = [
				'id' => (int)$product['product_id'],
				'quantity' => $quantity,
				'weight' => max(1, (int)round($grams / $quantity))
			];

			$sides = [(float)($product['length'] ?? 0), (float)($product['width'] ?? 0), (float)($product['height'] ?? 0)];

			if ($sized && min($sides) > 0) {
				$sides = array_map(fn(float $side): float => $this->length->convert($side, (int)$product['length_class_id'], $centimetre), $sides);

				rsort($sides);

				$length = max($length, $sides[0]);
				$width = max($width, $sides[1]);
				$height += $sides[2] * (int)$product['quantity'];
			} else {
				$sized = false;
			}
		}

		if (!$sized || $length <= 0) {
			$length = (float)$this->config->get('shipping_cdek_length');
			$width = (float)$this->config->get('shipping_cdek_width');
			$height = (float)$this->config->get('shipping_cdek_height');
		}

		return [
			'weight' => max(1, (int)ceil($weight)),
			'length' => max(1, (int)ceil($length)),
			'width'  => max(1, (int)ceil($width)),
			'height' => max(1, (int)ceil($height))
		];
	}

	/**
	 * Client of the API with the keys of the settings.
	 *
	 * @return \Opencart\System\Library\Extension\OcnCdek\Cdek
	 */
	public function getClient(): \Opencart\System\Library\Extension\OcnCdek\Cdek {
		if (!$this->registry->has('ocn_cdek')) {
			$this->registry->set('ocn_cdek', new \Opencart\System\Library\Extension\OcnCdek\Cdek((string)$this->config->get('shipping_cdek_account'), (string)$this->config->get('shipping_cdek_secret'), (bool)$this->config->get('shipping_cdek_test'), $this->cache));
		}

		return $this->registry->get('ocn_cdek');
	}

	/**
	 * Price for the buyer in the currency of the store: the price of CDEK in rubles with the
	 * markup, rounded up to a ruble; 0 from the subtotal of free delivery.
	 *
	 * @param float $sum
	 *
	 * @return ?float Null when no reliable price can be quoted.
	 */
	private function getCost(float $sum): ?float {
		$free = (float)$this->config->get('shipping_cdek_free_total');

		if ($free > 0 && $this->cart->getSubTotal() >= $free) {
			return 0.0;
		}

		$sum = ceil($sum * (1 + (float)$this->config->get('shipping_cdek_markup_percent') / 100) + (float)$this->config->get('shipping_cdek_markup_fixed'));

		$currency = (string)$this->config->get('config_currency');

		if ($currency !== 'RUB') {
			// OpenCart convert() silently substitutes 1 for an unknown currency.
			foreach (['RUB', $currency] as $code) {
				$rate = $this->currency->getValue($code);

				if (!is_finite($rate) || $rate <= 0) {
					return null;
				}
			}

			$sum = $this->currency->convert($sum, 'RUB', $currency);
		}

		return is_finite($sum) && $sum > 0 ? $sum : null;
	}

	/**
	 * Id of the weight or length class of a unit.
	 *
	 * @param string             $table  weight_class or length_class
	 * @param array<int, string> $units
	 *
	 * @return int 0 if the store has none
	 */
	private function getClassId(string $table, array $units): int {
		$table = $table == 'length_class' ? 'length_class' : 'weight_class';

		$query = $this->db->query("SELECT `" . $table . "_id` AS `id` FROM `" . DB_PREFIX . $table . "_description` WHERE LOWER(`unit`) IN ('" . implode("', '", array_map([$this->db, 'escape'], $units)) . "') LIMIT 1");

		return (int)($query->row['id'] ?? 0);
	}
}
