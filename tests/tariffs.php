<?php
// php tests/tariffs.php — local responses only, no OpenCart installation required.
namespace Opencart\System\Library {
	class Cache {
		public array $data = [];

		public function get(string $key): mixed {
			return $this->data[$key] ?? [];
		}

		public function set(string $key, mixed $value, int $ttl): void {
			$this->data[$key] = $value;
		}
	}
}

namespace Opencart\System\Engine {
	class Controller {
		public object $load, $session, $language, $request, $model_extension_ocn_cdek_shipping_cdek;
	}
	class Model {
		public object $session, $tax, $log;
		public object $load;
		public object $config;
		public object $language;
		public object $currency;
		public object $cart;
	}
}

namespace Opencart\System\Library\Extension\OcnCdek {
	use Opencart\System\Library\Cache;

	require dirname(__DIR__) . '/ocn_cdek.ocmod/system/library/cdek.php';
	require dirname(__DIR__) . '/ocn_cdek.ocmod/catalog/model/shipping/cdek.php';

	// Intercept the namespaced call before cURL can send a request.
	function curl_exec(\CurlHandle $handle): string {
		global $responses;

		return array_shift($responses) ?? throw new \RuntimeException('Unexpected request');
	}

	function curl_getinfo(\CurlHandle $handle, int $option): int {
		return 200;
	}

	$responses = [
		'{"access_token":"fixture"}',
		'{"tariff_codes":[{"tariff_code":7,"delivery_sum":123.45}]}',
		'{"access_token":"fixture"}',
		'{"tariff_codes":[{"tariff_code":7,"delivery_sum":234.56}]}'
	];

	$cache = new Cache();
	$first = new Cdek('contract-a', 'fixture', false, $cache);
	$second = new Cdek('contract-b', 'fixture', false, $cache);

	foreach ([[$first, 123.45], [$second, 234.56], [$first, 123.45], [$second, 234.56]] as [$client, $price]) {
		$tariffs = $client->getTariffs(1, 2, ['weight' => 1000]);

		if (($tariffs[7]['delivery_sum'] ?? null) !== $price) {
			throw new \RuntimeException('Wrong contract tariff');
		}
	}

	echo "Contract tariff isolation passed.\n";

	$bad = ['null', 'true', 'false', '""', '"free"', '"15 RUB"', '[]', '{}', '-2', '"-2.50"', '0', '"0.0"', '1e999', '"1e999"'];
	$rows = ['{"tariff_code":"7","delivery_sum":"123.45"}', '{"tariff_code":"8bad","delivery_sum":10}'];

	foreach ($bad as $index => $price) {
		$rows[] = '{"tariff_code":' . (10 + $index) . ',"delivery_sum":' . $price . '}';
	}

	$responses[] = '{"tariff_codes":[' . implode(',', $rows) . ']}';
	$responses[] = '{"tariff_codes":[{"tariff_code":7,"delivery_sum":150},{"tariff_code":8,"delivery_sum":200}]}';
	$partial = $first->getTariffs(1, 3, ['weight' => 1000]);
	if (array_keys($partial) !== [7] || $partial[7]['delivery_sum'] !== 123.45) {
		throw new \RuntimeException('Invalid tariff accepted or valid tariff discarded');
	}
	$retry = $first->getTariffs(1, 3, ['weight' => 1000]);
	if (array_keys($retry) !== [7, 8] || $retry !== $first->getTariffs(1, 3, ['weight' => 1000])) {
		throw new \RuntimeException('Invalid tariff response persisted in cache');
	}
	$cache->data[array_key_last($cache->data)]['data'][7]['delivery_sum'] = 'invalid';
	$responses[] = '{"tariff_codes":[{"tariff_code":7,"delivery_sum":123.45}]}';
	$fresh = $first->getTariffs(1, 3, ['weight' => 1000]);
	if ($fresh !== $partial || $responses) {
		throw new \RuntimeException('Invalid cache entry was not refreshed');
	}
	echo "API and cache validation passed.\n";

	$shop = new class($first) extends \Opencart\Catalog\Model\Extension\OcnCdek\Shipping\Cdek {
		public array $settings = ['shipping_cdek_from_code' => 1, 'shipping_cdek_tariff_door' => 7, 'config_currency' => 'RUB'];
		public array $rates = [];

		public function __construct(private Cdek $client) {
			$this->load = $this->config = $this->language = $this->currency = $this->cart = $this;
		}
		public function getClient(): Cdek { return $this->client; }
		public function getCityCode(array $address): int { return 3; }
		public int $weight = 1000;
		public int $product = 1;
		public function getPackage(): array { return ['weight' => $this->weight]; }
		public function getProducts(): array { return [['product_id' => $this->product]]; }
		public function model(string $path): void {}
		public function write(string $message): void {}
		public function calculate(float $v): float { return $v; }
		public function format(float $v): string { return (string)$v; }
		public function language(string $path): void {}
		public function get(string $key): mixed { return $this->settings[$key] ?? null; }
		public function getSubTotal(): float { return 500; }
		public function getValue(string $code): float { return $this->rates[$code] ?? 0; }
		public function convert(float $value, string $from, string $to): float {
			return $value * ($this->rates[$to] / $this->rates[$from]);
		}
	};

	$check = static function (?float $expected) use ($shop): void {
		$quotes = $shop->getQuotes([]);
		if ($expected === null ? $quotes !== [] : ($quotes['door']['cost'] ?? null) !== $expected) {
			throw new \RuntimeException('Unexpected CDEK checkout price');
		}
	};
	$check(124.0);
	$shop->settings['shipping_cdek_markup_fixed'] = '-124';
	$check(null);
	$shop->settings['shipping_cdek_markup_fixed'] = '-3.45';
	$shop->settings['config_currency'] = 'USD';
	$shop->rates = ['USD' => 1];
	$check(null);
	foreach ([0, -1, INF, NAN] as $rate) {
		$shop->rates['RUB'] = $rate;
		$check(null);
	}
	$shop->rates = ['RUB' => 60];
	$check(null);
	$shop->rates['USD'] = 1;
	$check(2.0);
	unset($shop->rates['RUB']);
	$shop->settings['shipping_cdek_free_total'] = '501';
	$check(null);
	$shop->settings['shipping_cdek_free_total'] = '500';
	$check(0.0);
	echo "Store currency, markup and free threshold passed.\n";
}
