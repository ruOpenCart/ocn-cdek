<?php
namespace Opencart\Admin\Model\Extension\OcnCdek\Shipping;

use Opencart\System\Library\Extension\OcnCdek\Cdek;

// One durable row per OpenCart order. Its primary key is the order ID.
class Shipment extends \Opencart\System\Engine\Model {
	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "ocn_cdek_shipment` (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, record TEXT NULL DEFAULT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function read(int $id): array {
		$row = $this->db->query("SELECT record FROM " . DB_PREFIX . "ocn_cdek_shipment WHERE id = " . $id)->row;
		return $row ? json_decode($row['record'], true, 32, JSON_THROW_ON_ERROR) : [];
	}

	private function write(int $id, array $state, bool $create = false): void {
		$data = $this->db->escape(json_encode($state, JSON_THROW_ON_ERROR));
		$table = DB_PREFIX . 'ocn_cdek_shipment';
		$this->db->query($create
			? "INSERT INTO $table SET id = $id, record = '$data'"
			: "UPDATE $table SET record = '$data' WHERE id = $id");
	}

	public function run(int $id, string $action, array $post): array {
		$lock = 'cdek_' . sha1(DB_PREFIX . ':' . $id);
		if (empty($this->db->query("SELECT GET_LOCK('$lock', 0) AS acquired")->row['acquired'])) {
			throw new \DomainException('busy');
		}
		try {
			$this->load->model('sale/order');
			$order = $this->model_sale_order->getOrder($id);
			if (!$order || (int)$order['store_id'] !== (int)$this->config->get('config_store_id')
				|| empty($order['order_status_id']) || empty($order['shipping_method']['cdek'])
				|| !in_array($order['shipping_method']['code'], ['cdek.pvz', 'cdek.door', 'cdek.postamat'], true)) {
				throw new \DomainException('order');
			}
			$state = $this->read($id);
			$meta = $order['shipping_method']['cdek'];
			$result = [
				'state' => $state,
				'order_id' => $id,
				'test' => $meta['test'],
				'tariff' => $meta['tariff_code'],
				'point' => $meta['point'] ?? [],
				'cod' => ($order['payment_method']['code'] ?? '') === 'cod.cod',
				'total' => number_format((float)$order['total'], 2, '.', ''),
				'currency' => $order['currency_code'],
				'warehouse' => in_array($meta['tariff_code'], [136, 137, 368, 482, 483, 486], true)
			];
			if ($action === 'read') {
				return $result;
			}
			$account = (string)$this->config->get('shipping_cdek_account');
			$secret = (string)$this->config->get('shipping_cdek_secret');
			$test = (bool)$this->config->get('shipping_cdek_test');
			$contract = hash('sha256', $account);
			if (!$account || !$secret || $account === Cdek::TEST_ACCOUNT || $test !== $meta['test']
				|| $contract !== $meta['account'] || ($state && ($state['account'] !== $contract || $state['test'] !== $test))) {
				throw new \DomainException('contract');
			}
			$api = new Cdek($account, $secret, $test, $this->cache);
			if ($action === 'create') {
				if ($state) {
					throw new \DomainException('duplicate');
				}
				$number = 'OC-' . $id . '-' . bin2hex(random_bytes(8));
				$payload = $this->payload($order, $result, $post, $number);
				if ($result['point']) {
					$type = $order['shipping_method']['code'] === 'cdek.pvz' ? 'PVZ' : 'POSTAMAT';
					$points = $api->getPoints($meta['city_code'], $type, true);
					if ($points === null) {
						throw new \DomainException('api');
					}
					$point = array_column($points, null, 'code')[$meta['point']['code']] ?? [];
					$weight = $meta['package']['weight'] / 1000;
					if (!$point || $point['address'] !== $meta['point']['address'] || $point['minimum'] > $weight
						|| ($point['weight'] > 0 && $point['weight'] < $weight)) {
						throw new \DomainException('point');
					}
					if ($result['cod'] && empty($point['cod'])) {
						throw new \DomainException('cod');
					}
				}
				$state = [
					'number' => $number, 'account' => $contract, 'test' => $test,
					'stage' => 'pending', 'uuid' => '', 'tracking' => '', 'history' => [], 'invoice' => ''
				];
				// Commit before transport. On timeout only a lookup by im_number is safe.
				$this->write($id, $state, true);
				$reply = $api->createShipment($payload);
				if (!$this->accepted($reply)) {
					throw new \DomainException('pending');
				}
				$state['uuid'] = $reply['entity']['uuid'];
			} elseif (!$state) {
				throw new \DomainException('order');
			} elseif ($action === 'refresh') {
				$reply = $api->shipment($state['uuid'], $state['number']);
				$state = $this->merge($state, $reply['entity'] ?? []);
			} elseif ($action === 'cancel' && $state['stage'] === 'created') {
				$state['stage'] = 'cancelling';
				$this->write($id, $state);
				$reply = $api->cancelShipment($state['uuid']);
				if (!$this->accepted($reply) || $reply['entity']['uuid'] !== $state['uuid']) {
					throw new \DomainException('pending');
				}
			} elseif ($action === 'invoice' && in_array($state['stage'], ['created', 'active'], true)) {
				if (!$state['invoice']) {
					$reply = $api->invoice($state['uuid']);
					if (!$this->accepted($reply)) {
						throw new \DomainException('api');
					}
					$state['invoice'] = $reply['entity']['uuid'];
				} else {
					$pdf = $api->downloadInvoice($state['invoice'], $state['uuid']);
					if (!$pdf) {
						throw new \DomainException('invoice');
					}
					return ['pdf' => $pdf];
				}
			} else {
				throw new \DomainException('order');
			}
			$this->write($id, $state);
			$result['state'] = $state;
			return $result;
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}

	private function accepted(?array $reply): bool {
		return $this->uuid($reply['entity']['uuid'] ?? '') && empty($reply['requests'][0]['errors'])
			&& ($reply['requests'][0]['state'] ?? '') !== 'INVALID';
	}

	private function uuid(mixed $id): bool {
		return is_string($id) && preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id);
	}

	public function merge(array $state, array $entity): array {
		if (!$this->uuid($entity['uuid'] ?? '') || ($entity['number'] ?? '') !== $state['number']
			|| ($state['uuid'] && $state['uuid'] !== $entity['uuid'])) {
			throw new \DomainException('pending');
		}
		$state['uuid'] = $entity['uuid'];
		if (preg_match('/^[0-9]{1,32}$/D', (string)($entity['cdek_number'] ?? ''))) {
			$state['tracking'] = (string)$entity['cdek_number'];
		}
		$history = $state['history'];
		foreach ((array)($entity['statuses'] ?? []) as $status) {
			$code = $status['code'] ?? '';
			$date = $status['date_time'] ?? '';
			if (is_string($code) && preg_match('/^[A-Z_0-9]{1,64}$/D', $code)
				&& is_string($date) && strlen($date) <= 40 && strtotime($date) !== false) {
				$history[$date . ':' . $code] = ['date' => $date, 'code' => $code];
			}
		}
		uasort($history, static fn($a, $b) => strtotime($b['date']) <=> strtotime($a['date']));
		$state['history'] = array_slice($history, 0, 150, true);
		$latest = reset($history)['code'] ?? '';
		if ($latest === 'REMOVED' || $latest === 'CANCELED') {
			$state['stage'] = 'cancelled';
		} elseif ($latest !== '' && !in_array($state['stage'], ['cancelling', 'cancelled'], true)) {
			$state['stage'] = $latest === 'CREATED' ? 'created' : 'active';
		}
		return $state;
	}

	public function payload(array $order, array $summary, array $post, string $number): array {
		$meta = $order['shipping_method']['cdek'];
		$origin = trim($post['origin'] ?? '');
		$name = trim($order['shipping_firstname'] . ' ' . $order['shipping_lastname']);
		$phone = preg_replace('/[^0-9+]/', '', $order['telephone']);
		$cod = $summary['cod'];
		if ($order['shipping_iso_code_2'] !== 'RU' || $order['currency_code'] !== 'RUB'
			|| (float)$order['currency_value'] !== 1.0 || $this->config->get('config_currency') !== 'RUB'
			|| !$name || !preg_match('/^\+?\d{10,15}$/D', $phone) || !$origin || mb_strlen($origin) > 240
			|| ($summary['warehouse'] && !preg_match('/^[A-Z0-9_-]{2,32}$/D', $origin))
			|| !$order['products'] || count($order['products']) !== count($meta['items'])) {
			throw new \DomainException('details');
		}
		if ($cod && (($summary['point'] && empty($summary['point']['cod']))
			|| str_replace(',', '.', $post['amount'] ?? '') !== $summary['total'] || $order['total'] <= 0)) {
			throw new \DomainException('cod');
		}
		$payload = [
			'type' => 1, 'number' => $number, 'tariff_code' => $meta['tariff_code'],
			'recipient' => ['name' => html_entity_decode($name, ENT_QUOTES, 'UTF-8'), 'phones' => [['number' => $phone]]]
		];
		if ($summary['warehouse']) {
			$payload['shipment_point'] = $origin;
		} else {
			$payload['from_location'] = ['code' => $meta['from_code'], 'address' => html_entity_decode($origin, ENT_QUOTES, 'UTF-8')];
		}
		if ($order['shipping_method']['code'] === 'cdek.door') {
			$address = trim($order['shipping_address_1'] . ' ' . $order['shipping_address_2']);
			if (!$address) {
				throw new \DomainException('details');
			}
			$payload['to_location'] = ['code' => $meta['city_code'], 'address' => html_entity_decode($address, ENT_QUOTES, 'UTF-8')];
		} elseif (!empty($meta['point']['code'])) {
			$payload['delivery_point'] = $meta['point']['code'];
		} else {
			throw new \DomainException('details');
		}

		$package = $meta['package'] + ['number' => '1', 'items' => []];
		$sum = 0;
		foreach ($order['products'] as $index => $product) {
			$item = $meta['items'][$index];
			$price = (int)round(((float)$product['price'] + (float)$product['tax']) * 100);
			if ($price < 0 || $item['id'] !== (int)$product['product_id'] || $item['quantity'] !== (int)$product['quantity']) {
				throw new \DomainException('details');
			}
			$sum += $price * $item['quantity'];
			$package['items'][] = [
				'name' => mb_substr(html_entity_decode($product['name'], ENT_QUOTES, 'UTF-8'), 0, 255),
				'ware_key' => (string)$product['order_product_id'], 'amount' => $item['quantity'],
				'weight' => $item['weight'], 'cost' => $price / 100, 'payment' => ['value' => $cod ? $price / 100 : 0]
			];
		}
		$payload['packages'] = [$package];
		if ($cod) {
			$shipping = (int)round($order['shipping_method']['cost'] * 100);
			if ($shipping < 0 || $sum + $shipping !== (int)round($order['total'] * 100)) {
				throw new \DomainException('cod');
			}
			$payload['delivery_recipient_cost'] = ['value' => $shipping / 100];
		}
		return $payload;
	}
}
