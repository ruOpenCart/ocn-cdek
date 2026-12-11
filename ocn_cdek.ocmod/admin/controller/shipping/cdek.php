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
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_cdek/shipping/cdek');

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

			$this->model_setting_setting->editSetting('shipping_cdek', $setting);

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
}
