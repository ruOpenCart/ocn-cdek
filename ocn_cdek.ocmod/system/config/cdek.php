<?php
// Events, tariffs and default settings of the ocn_cdek extension.
// Read by admin/controller/shipping/cdek.php, catalog/model/shipping/cdek.php and by
// ocn/re/build.php, which writes the events and settings into the install SQL of the Russian Edition.

$_['ocn_cdek_events'] = [
	[
		'code'        => 'ocn_cdek_script',
		'description' => 'Choice of a CDEK pickup point or parcel locker in the list of shipping methods of the checkout.',
		'trigger'     => 'catalog/view/checkout/shipping_method/after',
		'action'      => 'extension/ocn_cdek/shipping/cdek.script',
		'status'      => 1,
		'sort_order'  => 0
	],
	[
		'code'        => 'ocn_cdek_save',
		'description' => 'Checks and keeps the chosen CDEK pickup point when the shipping method is saved.',
		'trigger'     => 'catalog/controller/checkout/shipping_method.save/before',
		'action'      => 'extension/ocn_cdek/shipping/cdek.save',
		'status'      => 1,
		'sort_order'  => 0
	]
];

foreach ([
	'confirm' => ['controller/checkout/confirm/before', 'confirm'],
	'ajax' => ['controller/checkout/confirm.confirm/before', 'confirm'],
	'warning' => ['view/checkout/confirm/after', 'warning']
] as $key => [$trigger, $method]) {
	$_['ocn_cdek_events'][] = [
		'code' => 'ocn_cdek_' . $key,
		'description' => 'Check current CDEK availability and price before order confirmation.',
		'trigger' => 'catalog/' . $trigger,
		'action' => 'extension/ocn_cdek/shipping/cdek.' . $method,
		'status' => 1,
		'sort_order' => 0
	];
}

// Tariffs of CDEK by the kind of delivery to the buyer: door (courier), pvz (pickup point),
// postamat (parcel locker). From the warehouse: the shop brings parcels to CDEK; from the door:
// a CDEK courier takes them at the shop. Codes and modes as calculator/tarifflist returns them.
$_['ocn_cdek_tariffs'] = [
	'door'     => [137, 139, 482, 480],
	'pvz'      => [136, 138, 483, 481],
	'postamat' => [368, 366, 486, 485]
];

// status, sort_order, tax_class_id, geo_zone_id: as other shipping methods; test: the test
// environment of CDEK with its public account; account, secret: keys of the integration;
// from_code, from_name: city the parcels go from; tariff_*: code of the tariff of each kind,
// 0 for none; period: days of delivery in the name; weight: grams of an item without a weight;
// length, width, height: cm of the parcel when products have no dimensions; markup_percent,
// markup_fixed: added to the price of CDEK; free_total: order subtotal from which delivery is
// free, 0 for never; map_key: key of the JavaScript API of Yandex Maps for the map of points.
$_['ocn_cdek_settings'] = [
	'shipping_cdek_status'          => '0',
	'shipping_cdek_sort_order'      => '1',
	'shipping_cdek_tax_class_id'    => '0',
	'shipping_cdek_geo_zone_id'     => '0',
	'shipping_cdek_test'            => '1',
	'shipping_cdek_account'         => '',
	'shipping_cdek_secret'          => '',
	'shipping_cdek_from_code'       => '44',
	'shipping_cdek_from_name'       => 'Москва, Россия',
	'shipping_cdek_tariff_door'     => '137',
	'shipping_cdek_tariff_pvz'      => '136',
	'shipping_cdek_tariff_postamat' => '368',
	'shipping_cdek_period'          => '1',
	'shipping_cdek_weight'          => '500',
	'shipping_cdek_length'          => '20',
	'shipping_cdek_width'           => '15',
	'shipping_cdek_height'          => '10',
	'shipping_cdek_markup_percent'  => '0',
	'shipping_cdek_markup_fixed'    => '0',
	'shipping_cdek_free_total'      => '0',
	'shipping_cdek_map_key'         => ''
];
