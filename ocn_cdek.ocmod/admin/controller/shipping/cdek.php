<?php
namespace Opencart\Admin\Controller\Extension\OcnCdek\Shipping;
/**
 * Class Cdek
 *
 * CDEK delivery (Extensions > Shipping): keys of the integration, the city of sending, the
 * tariffs to the door, to a pickup point and to a parcel locker, the parcel and the price.
 *
 * @package Opencart\Admin\Controller\Extension\OcnCdek\Shipping
 */
class Cdek extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_cdek/shipping/cdek';
	private const HISTORY_KIND = 'cdek';
	private const HISTORY_SOURCE = [
		'type' => 'setting',
		'group' => 'shipping_cdek',
		'stores' => false,
		'ignore' => ['shipping_cdek_account', 'shipping_cdek_secret', 'shipping_cdek_map_key']
	];

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_cdek/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			$this->load->model('extension/ocn_cdek/kit/setup');
			$this->model_extension_ocn_cdek_kit_setup->ensure();
			$this->load->model('extension/ocn_cdek/shipping/shipment');
			$this->model_extension_ocn_cdek_shipping_shipment->install();
			$this->load->model('setting/event');
			foreach ($this->getPackageConfig()['ocn_cdek_events'] as $event) {
				if (!$this->model_setting_event->getEventByCode($event['code'])) {
					$this->model_setting_event->addEvent($event);
				}
			}
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', $token)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', $token . '&type=shipping')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/ocn_cdek/shipping/cdek', $token)
		];

		$data['save'] = $this->url->link('extension/ocn_cdek/shipping/cdek.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=shipping');
		$data['shipment_url'] = $this->canShip() ? $this->url->link(self::ROUTE . '.shipment', $token) : '';
		$data['cities'] = $this->url->link('extension/ocn_cdek/shipping/cdek.cities', $token);

		$config = $this->getPackageConfig();

		foreach ($config['ocn_cdek_settings'] as $key => $value) {
			$data[$key] = $this->config->has($key) ? $this->config->get($key) : $value;
		}

		$data['tariffs'] = [];

		foreach ($config['ocn_cdek_tariffs'] as $kind => $codes) {
			foreach ($codes as $code) {
				$data['tariffs'][$kind][] = [
					'code' => $code,
					'name' => $this->language->get('text_tariff_' . $code)
				];
			}
		}

		$this->load->model('localisation/tax_class');

		$data['tax_classes'] = $this->model_localisation_tax_class->getTaxClasses();

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['user_token'] = $this->session->data['user_token'];

		$this->load->model('extension/ocn_cdek/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_cdek_kit_version->panel(self::ROUTE);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$view = DIR_EXTENSION . 'ocn_cdek/admin/view/';
		$data['settings_history_revision'] = filemtime($view . 'javascript/kit/settings-history.js');
		$this->document->addStyle('../extension/ocn_cdek/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));

		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_cdek/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_cdek/shipping/cdek', $data));
	}

	/**
	 * Save. Keys of a working shop are checked by a token of CDEK.
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/ocn_cdek/shipping/cdek');

		$json = [];

		$warning = '';

		if (!$this->user->hasPermission('modify', 'extension/ocn_cdek/shipping/cdek')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;

		$config = $this->getPackageConfig();

		$setting = [];

		foreach ($config['ocn_cdek_settings'] as $key => $value) {
			$setting[$key] = trim((string)($post[$key] ?? ''));
		}

		foreach (['status', 'test', 'period'] as $key) {
			$setting['shipping_cdek_' . $key] = !empty($post['shipping_cdek_' . $key]) ? '1' : '0';
		}

		foreach (['sort_order', 'tax_class_id', 'geo_zone_id', 'from_code'] as $key) {
			$setting['shipping_cdek_' . $key] = (string)(int)$setting['shipping_cdek_' . $key];
		}

		foreach ($config['ocn_cdek_tariffs'] as $kind => $codes) {
			if (!in_array((int)$setting['shipping_cdek_tariff_' . $kind], $codes)) {
				$setting['shipping_cdek_tariff_' . $kind] = '0';
			}
		}

		foreach (['weight', 'length', 'width', 'height'] as $key) {
			if (!preg_match('/^\d{1,6}$/', $setting['shipping_cdek_' . $key]) || !(int)$setting['shipping_cdek_' . $key]) {
				$json['error'][$key] = $this->language->get('error_' . $key);
			}
		}

		foreach (['markup_percent', 'markup_fixed', 'free_total'] as $key) {
			$value = str_replace(',', '.', $setting['shipping_cdek_' . $key]);

			if ($value === '') {
				$value = '0';
			}

			if (!is_numeric($value) || ($key != 'markup_percent' && $key != 'markup_fixed' && (float)$value < 0)) {
				$json['error'][$key] = $this->language->get('error_number');
			}

			$setting['shipping_cdek_' . $key] = $value;
		}

		if (!$setting['shipping_cdek_from_code']) {
			$json['error']['from'] = $this->language->get('error_from');
		}

		if (!$setting['shipping_cdek_test'] && ($setting['shipping_cdek_account'] === '' || $setting['shipping_cdek_secret'] === '')) {
			$json['error']['account'] = $this->language->get('error_keys');
		}

		if ($setting['shipping_cdek_map_key'] !== '' && !preg_match('/^[A-Za-z0-9-]{8,64}$/', $setting['shipping_cdek_map_key'])) {
			$json['error']['map_key'] = $this->language->get('error_map_key');
		}

		if (!$json) {
			$cdek = new \Opencart\System\Library\Extension\OcnCdek\Cdek($setting['shipping_cdek_account'], $setting['shipping_cdek_secret'], (bool)$setting['shipping_cdek_test'], $this->cache);

			if ($cdek->getToken(true) === '') {
				if ($cdek->getErrorCode() == 'auth') {
					$json['error']['account'] = $this->language->get('error_auth');
				} else {
					$warning = sprintf($this->language->get('error_connection'), $cdek->getError());
				}
			}
		}

		if (!isset($json['error'])) {
			$this->load->model('setting/setting');

			$this->load->model('extension/ocn_cdek/kit/settings_history');
			$before = $this->model_extension_ocn_cdek_kit_settings_history->read(self::HISTORY_KIND, 0, self::HISTORY_SOURCE);
			$this->model_setting_setting->editSetting('shipping_cdek', $setting);

			$this->model_extension_ocn_cdek_kit_settings_history->record(self::HISTORY_KIND, 0, $before, self::HISTORY_SOURCE);
			$json['success'] = $this->language->get('text_success') . ($warning !== '' ? ' ' . $warning : '');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Cities of CDEK for the field of the city of sending, as JSON.
	 *
	 * @return void
	 */
	public function cities(): void {
		$json = [];

		$name = trim((string)($this->request->get['filter_name'] ?? ''));

		if ($this->user->hasPermission('access', 'extension/ocn_cdek/shipping/cdek') && mb_strlen($name) >= 2) {
			$test = isset($this->request->get['test']) ? (bool)$this->request->get['test'] : (bool)$this->config->get('shipping_cdek_test');

			$cdek = new \Opencart\System\Library\Extension\OcnCdek\Cdek((string)$this->config->get('shipping_cdek_account'), (string)$this->config->get('shipping_cdek_secret'), $test, $this->cache);

			foreach (array_slice((array)$cdek->suggestCities(html_entity_decode($name, ENT_QUOTES, 'UTF-8')), 0, 10) as $city) {
				$json[] = $city;
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Install: events and the settings by default; the method is off until it is turned on.
	 *
	 * @return void
	 */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/shipping')) {
			return;
		}

		$config = $this->getPackageConfig();

		$this->load->model('setting/event');

		foreach ($config['ocn_cdek_events'] as $event) {
			$this->model_setting_event->deleteEventByCode($event['code']);
			$this->model_setting_event->addEvent($event);
		}

		$this->load->model('extension/ocn_cdek/kit/setup');
		$this->model_extension_ocn_cdek_kit_setup->install();
		$this->load->model('extension/ocn_cdek/shipping/shipment');
		$this->model_extension_ocn_cdek_shipping_shipment->install();
		$this->load->model('setting/setting');

		$this->model_setting_setting->editSetting('shipping_cdek', $config['ocn_cdek_settings']);
	}

	/**
	 * Uninstall: the events go, OpenCart deletes the settings.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/shipping')) {
			return;
		}

		$this->load->model('setting/event');

		foreach ($this->getPackageConfig()['ocn_cdek_events'] as $event) {
			$this->model_setting_event->deleteEventByCode($event['code']);
		}

		$this->load->model('extension/ocn_cdek/kit/setup');
		$this->model_extension_ocn_cdek_kit_setup->uninstall();
	}

	/**
	 * Events, tariffs and settings of the package.
	 *
	 * @return array<string, mixed>
	 */
	private function getPackageConfig(): array {
		$_ = [];

		require DIR_EXTENSION . 'ocn_cdek/system/config/cdek.php';

		return $_;
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_cdek/kit/settings_history');
		// Backups never supply credentials. Retain the keys currently saved on this store.
		$this->load->model('setting/setting');
		$current = $this->model_setting_setting->getSetting(self::HISTORY_SOURCE['group'], 0);
		$keys = array_intersect_key($current, array_flip(self::HISTORY_SOURCE['ignore']));

		$this->model_extension_ocn_cdek_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			'validate' => function (array $data, int $id) use ($keys): array {
				if (!empty($data['shipping_cdek_status']) && empty($data['shipping_cdek_test'])) {
					if (empty($keys['shipping_cdek_account']) || empty($keys['shipping_cdek_secret'])) {
						return [$this->language->get('error_restore_keys')];
					}
				}

				return [];
			},
			'write' => function (array $data, int $id) use ($keys): void {
				$this->model_setting_setting->editSetting(self::HISTORY_SOURCE['group'], $keys + $data, $id);
			}
		]);
	}

	public function shipment(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Cache-Control: no-store');
		$post = $this->request->post;
		$action = $post['action'] ?? '';
		$id = filter_var($post['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		$data = [];
		try {
			if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !$id
				|| empty($this->session->data['user_token']) || ($this->request->get['user_token'] ?? '') !== $this->session->data['user_token']
				|| !$this->canShip() || !in_array($action, ['read', 'create', 'cancel', 'refresh', 'invoice'], true)
				|| !is_string($post['origin'] ?? '') || !is_string($post['amount'] ?? '')) {
				throw new \DomainException('permission');
			}
			if (in_array($action, ['create', 'cancel'], true) && ($post['confirmed'] ?? '') !== '1') {
				throw new \DomainException('confirm');
			}
			$this->load->model('extension/ocn_cdek/shipping/shipment');
			$data = $this->model_extension_ocn_cdek_shipping_shipment->run($id, $action, $post);
			if (isset($data['pdf'])) {
				$this->response->addHeader('Content-Type: application/pdf');
				$this->response->addHeader('Content-Disposition: attachment; filename="cdek-' . $id . '.pdf"');
				$this->response->setOutput($data['pdf']);
				return;
			}
			$data['stage'] = $this->language->get('shipment_' . ($data['state']['stage'] ?? 'new'));
		} catch (\DomainException $e) {
			$data['error'] = $this->language->get('error_shipment_' . $e->getMessage());
		} catch (\Throwable $e) {
			$data['error'] = $this->language->get('error_shipment_api');
		}
		$this->response->addHeader('Content-Type: text/html; charset=utf-8');
		$this->response->setOutput($this->load->view('extension/ocn_cdek/shipping/shipment', $data));
	}

	private function canShip(): bool {
		foreach ([self::ROUTE, 'sale/order'] as $route) {
			if (!$this->user->hasPermission('access', $route) || !$this->user->hasPermission('modify', $route)) {
				return false;
			}
		}
		return true;
	}

	public function release(): void {
		$this->load->model('extension/ocn_cdek/kit/version');
		$this->model_extension_ocn_cdek_kit_version->endpoint(self::ROUTE);
	}
}
