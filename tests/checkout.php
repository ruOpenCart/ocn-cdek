<?php
require __DIR__ . '/tariffs.php';
require dirname(__DIR__) . '/ocn_cdek.ocmod/catalog/controller/shipping/cdek.php';

function check(bool $ok, string $name): void {
	if (!$ok) {
		throw new RuntimeException($name);
	}
}

$controller = new Opencart\Catalog\Controller\Extension\OcnCdek\Shipping\Cdek();
$controller->model_extension_ocn_cdek_shipping_cdek = $controller->language = $controller->load = $shop;
$controller->request = (object)['post' => ['shipping_method' => 'cdek.pvz', 'ocn_cdek_point' => 'TEST']];
$shop->tax = $shop->log = $shop;
$shop->settings = [
	'shipping_cdek_status' => 1, 'shipping_cdek_from_code' => 1, 'shipping_cdek_tariff_pvz' => 7,
	'config_currency' => 'RUB', 'text_pvz' => 'Pickup', 'error_connection' => 'Offline', 'error_changed' => 'Changed', 'error_no_points' => 'None'
];
$shop->session = $controller->session = (object)['data' => ['currency' => 'RUB', 'shipping_address' => ['city' => 'A']]];
$session = &$shop->session->data;
$rate = '{"tariff_codes":[{"tariff_code":7,"delivery_sum":123.45}]}';
$points = '[{"code":"TEST","location":{"address":"Road 1","city_code":3},"weight_max":1}]';
$session['shipping_methods']['cdek'] = $shop->getQuote($session['shipping_address']);
$responses = [$rate, $points];
$route = 'checkout/shipping_method.save';
$args = [];
$controller->save($route, $args);
$quote = $session['shipping_methods']['cdek']['quote']['pvz'];
check(!$responses && $quote['cost'] == 124 && $quote['cdek']['point']['address'] === 'Road 1' && str_contains($quote['name'], 'TEST'), 'Saved quote');
foreach (['valid', 'address', 'weight', 'cart', 'tariff', 'price', 'point', 'weight_limit', 'empty', 'failure'] as $case) {
	$session['shipping_method'] = json_decode(json_encode($quote), true);
	$session['shipping_address']['city'] = $case === 'address' ? 'B' : 'A';
	$shop->weight = $case === 'weight' ? 1100 : 1000;
	$shop->product = $case === 'cart' ? 2 : 1;
	$shop->settings['shipping_cdek_tariff_pvz'] = $case === 'tariff' ? 8 : 7;
	$responses = [$case === 'price' ? str_replace('123', '125', $rate) : $rate];
	if (in_array($case, ['valid', 'point', 'weight_limit', 'empty', 'failure'])) {
		$responses[] = match ($case) {
			'point' => str_replace('Road 1', 'Road 2', $points),
			'weight_limit' => str_replace('max":1', 'max":0.5', $points),
			'empty' => '[]', 'failure' => '{}', default => $points
		};
	}
	$controller->confirm($route, $args);
	check(!$responses && isset($session['shipping_method']) === ($case === 'valid'), $case);
}
$responses = ['[]', '{}', '{"errors":[{"message":"fixture"}]}'];
check($shop->getPoints('pvz', 3, true) === [], 'Empty');
check($shop->getPoints('pvz', 3, true) === null, 'Malformed');
check($shop->getQuote(['city' => 'A'], true)['error'] === 'Offline', 'Unavailable');
echo "Checkout validation passed.\n";
