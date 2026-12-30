<?php
require __DIR__ . '/tariffs.php';
require dirname(__DIR__) . '/ocn_cdek.ocmod/admin/model/shipping/shipment.php';

define('DB_PREFIX', 'fixture_');

function verify(bool $ok, string $name): void {
	if (!$ok) {
		throw new RuntimeException($name);
	}
}

function denied(string $reason, callable $fn): void {
	try {
		$fn();
	} catch (DomainException $e) {
		verify($e->getMessage() === $reason, 'Unexpected denial: ' . $e->getMessage());
		return;
	}
	throw new RuntimeException('Not denied: ' . $reason);
}

$model = new class extends Opencart\Admin\Model\Extension\OcnCdek\Shipping\Shipment {
	public object $db, $model_sale_order, $cache;
	public bool $busy = false;
	public array $order = [], $rows = [];
	public function __construct() {
		$this->db = $this->config = $this->load = $this->model_sale_order = $this;
		$this->cache = new Opencart\System\Library\Cache();
	}
	public function model(string $route): void {}
	public function getOrder(int $id): array { return $this->order; }
	public function get(string $key): mixed {
		return ['config_currency' => 'RUB', 'shipping_cdek_account' => 'fixture',
			'shipping_cdek_secret' => 'fixture', 'shipping_cdek_test' => true][$key] ?? 0;
	}
	public function escape(string $data): string { return $data; }
	public function query(string $sql): object {
		if (str_contains($sql, 'GET_LOCK')) {
			return (object)['row' => ['acquired' => !$this->busy]];
		}
		if (str_contains($sql, 'RELEASE_LOCK')) {
			return new stdClass();
		}
		if (preg_match('/SELECT record .*id = (\d+)/', $sql, $match)) {
			return (object)['row' => $this->rows[$match[1]] ?? []];
		}
		if (preg_match("/SET id = (\d+), record = '(.*)'$/", $sql, $match)) {
			verify(!isset($this->rows[$match[1]]), 'Duplicate row');
			$this->rows[$match[1]] = ['record' => $match[2]];
		} elseif (preg_match("/SET record = '(.*)' WHERE id = (\d+)/", $sql, $match)) {
			$this->rows[$match[2]] = ['record' => $match[1]];
		} else {
			throw new RuntimeException('Unexpected SQL');
		}
		return new stdClass();
	}
};
$model->order = [
	'store_id' => 0, 'order_status_id' => 1, 'currency_code' => 'RUB', 'currency_value' => 1, 'total' => 300,
	'shipping_iso_code_2' => 'RU', 'shipping_firstname' => 'Test', 'shipping_lastname' => 'Fixture', 'telephone' => '00000000000',
	'payment_method' => ['code' => 'cod.cod'],
	'shipping_method' => ['cost' => 100, 'code' => 'cdek.pvz', 'cdek' => [
		'account' => hash('sha256', 'fixture'), 'test' => true, 'city_code' => 3, 'tariff_code' => 136,
		'point' => ['code' => 'TEST1', 'address' => 'Fixture', 'cod' => true],
		'package' => ['weight' => 200], 'items' => [['id' => 5, 'weight' => 100, 'quantity' => 2]]
	]],
	'products' => [['product_id' => 5, 'name' => 'Test', 'price' => 90, 'tax' => 10, 'quantity' => 2, 'order_product_id' => 8]]
];
$post = ['origin' => 'TEST2', 'amount' => '300.00'];
$summary = $model->run(1, 'read', []);
$payload = $model->payload($model->order, $summary, $post, 'TEST');
verify($payload['shipment_point'] === 'TEST2' && $payload['delivery_point'] === 'TEST1'
	&& $payload['packages'][0]['items'][0]['payment']['value'] == 100 && $payload['delivery_recipient_cost']['value'] == 100, 'COD');
$prepaid = $model->payload($model->order, ['cod' => false] + $summary, $post, 'TEST');
verify(!isset($prepaid['delivery_recipient_cost']) && $prepaid['packages'][0]['items'][0]['payment']['value'] === 0, 'Prepaid');
denied('cod', fn() => $model->payload(['total' => 280] + $model->order, $summary, $post, 'TEST'));
denied('cod', fn() => $model->run(1, 'create', ['amount' => '200'] + $post));
$model->busy = true;
denied('busy', fn() => $model->run(1, 'create', $post));
$model->busy = false;
$point = '[{"code":"TEST1","allowed_cod":true,"location":{"address":"Fixture"}}]';
$responses = ['{"access_token":"fixture"}', '[]', $point, ''];
denied('point', fn() => $model->run(1, 'create', $post));
denied('pending', fn() => $model->run(1, 'create', $post));
denied('duplicate', fn() => $model->run(1, 'create', $post));
$state = $model->read(1);
verify(!$responses && $state['stage'] === 'pending' && !$state['uuid'], 'Unknown outcome');
$uuid = '11111111-1111-1111-1111-111111111111';
$print = '22222222-2222-2222-2222-222222222222';
$entity = ['uuid' => $uuid, 'number' => $state['number'], 'cdek_number' => '123456',
	'statuses' => [['code' => 'CREATED', 'date_time' => '2026-01-01T10:00:00+0300']]];
denied('pending', fn() => $model->merge($state, ['number' => 'other'] + $entity));
$responses = [json_encode(['entity' => $entity]), json_encode(['entity' => $entity]),
	json_encode(['entity' => ['uuid' => $print]]),
	json_encode(['entity' => ['uuid' => $print, 'orders' => [['order_uuid' => $uuid]], 'url' => 'fixture']]), '%PDF-fixture',
	json_encode(['entity' => ['uuid' => $uuid]])];
$model->run(1, 'refresh', []);
$state = $model->run(1, 'refresh', [])['state'];
verify($state['uuid'] === $uuid && $state['tracking'] === '123456' && count($state['history']) === 1, 'Reconciled');
$model->run(1, 'invoice', []);
verify($model->run(1, 'invoice', [])['pdf'] === '%PDF-fixture', 'Invoice');
$model->run(1, 'cancel', []);
denied('order', fn() => $model->run(1, 'cancel', []));
$entity['statuses'][] = ['code' => 'REMOVED', 'date_time' => '2026-01-01T10:01:00+0300'];
$responses[] = json_encode(['entity' => $entity]);
verify($model->run(1, 'refresh', [])['state']['stage'] === 'cancelled' && !$responses, 'Confirmed cancellation');
$responses = [$point, json_encode(['entity' => ['uuid' => $uuid]])];
verify($model->run(2, 'create', $post)['state']['uuid'] === $uuid && !$responses, 'Creation');
echo "Shipment lifecycle, unknown outcome, lock, COD and PDF passed.\n";
