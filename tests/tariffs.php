<?php
// php tests/tariffs.php — local responses only, no OpenCart installation required.
namespace Opencart\System\Library {
	class Cache {
		private array $data = [];

		public function get(string $key): mixed {
			return $this->data[$key] ?? [];
		}

		public function set(string $key, mixed $value, int $ttl): void {
			$this->data[$key] = $value;
		}
	}
}

namespace Opencart\System\Library\Extension\OcnCdek {
	use Opencart\System\Library\Cache;

	require dirname(__DIR__) . '/ocn_cdek.ocmod/system/library/cdek.php';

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
}
