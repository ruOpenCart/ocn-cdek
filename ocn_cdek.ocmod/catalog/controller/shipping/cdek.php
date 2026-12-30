<?php
namespace Opencart\Catalog\Controller\Extension\OcnCdek\Shipping;
/**
 * Class Cdek
 *
 * Choice of a CDEK pickup point or parcel locker in the checkout: the list of points (and the map
 * with a key of Yandex Maps) under the quote in the window of shipping methods; the chosen point
 * goes into the name of the shipping method of the order.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnCdek\Shipping
 */
class Cdek extends \Opencart\System\Engine\Controller {
	/**
	 * Error of the saving of the shipping method, for error().
	 */
	private static string $error = '';

	/**
	 * Event after the view of shipping methods of the checkout: the script of the choice of points.
	 *
	 * catalog/view/checkout/shipping_method/after
	 *
	 * @param string               $route
	 * @param array<string, mixed> $data
	 * @param string               $output
	 *
	 * @return void
	 */
	public function script(string &$route, array &$data, string &$output): void {
		if (!$this->config->get('shipping_cdek_status')) {
			return;
		}

		$this->load->language('extension/ocn_cdek/shipping/cdek');

		$script['language'] = $this->config->get('config_language');
		$script['map_key'] = (string)$this->config->get('shipping_cdek_map_key');
		$script['map_language'] = str_starts_with((string)$this->config->get('config_language'), 'ru') ? 'ru_RU' : 'en_US';

		$output .= $this->load->view('extension/ocn_cdek/shipping/cdek', $script);
	}

	/**
	 * Points of a kind in the city of the shipping address, as JSON.
	 *
	 * @return void
	 */
	public function points(): void {
		$this->load->language('extension/ocn_cdek/shipping/cdek');

		$json = [];

		$kind = $this->request->get['kind'] ?? '';

		$this->load->model('extension/ocn_cdek/shipping/cdek');

		$model = $this->model_extension_ocn_cdek_shipping_cdek;

		if (!$this->config->get('shipping_cdek_status') || !in_array($kind, ['pvz', 'postamat'], true) || !isset($this->session->data['shipping_address'])) {
			$json['error'] = $this->language->get('error_points');
		} else {
			$methods = $model->getQuote($this->session->data['shipping_address']);
			$quotes = $methods['quote'] ?? [];

			if (!empty($methods['error'])) {
				$json['error'] = $methods['error'];
			} elseif (!isset($quotes[$kind])) {
				$json['error'] = $this->language->get('error_points');
			} else {
				$points = $model->getPoints($kind, $quotes[$kind]['cdek']['city_code']);

				if ($points === null) {
					$json['error'] = $this->language->get('error_connection');
				} elseif (!$points) {
					$json['error'] = $this->language->get('error_no_points');
				} else {
					$json['title'] = $quotes[$kind]['name'];
					$selected = $model->getPoint($kind, $quotes[$kind]['cdek']['city_code']);
					$json['selected'] = ($selected['context'] ?? '') === $quotes[$kind]['cdek']['context'] ? $selected['code'] : '';
					$this->session->data['ocn_cdek_list'][$kind] = [];
					$json['points'] = [];

					foreach ($points as $point) {
						$this->session->data['ocn_cdek_list'][$kind][$point['code']] = hash('sha256', $point['address']);
						$json['points'][] = [
							'code'      => $point['code'],
							'address'   => $point['address'],
							'metro'     => $point['metro'],
							'work_time' => $point['work_time'],
							'note'      => $point['note'],
							'latitude'  => $point['latitude'],
							'longitude' => $point['longitude']
						];
					}
				}
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Event before the saving of the shipping method: a quote to a point needs a point of the city
	 * of the address. The point is kept in the session and goes into the name of the quote,
	 * which the core copies into the shipping method of the order. Without one the answer is an
	 * error.
	 *
	 * catalog/controller/checkout/shipping_method.save/before
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function save(string &$route, array &$args): void {
		$code = $this->request->post['shipping_method'] ?? '';
		if (!is_string($code)) {
			unset($this->request->post['shipping_method']);
			return;
		}
		if (!str_starts_with($code, 'cdek.')) {
			return;
		}
		$kind = substr($code, 5);
		$previous = $this->session->data['shipping_methods']['cdek']['quote'][$kind] ?? [];
		$value = $this->request->post['ocn_cdek_point'] ?? '';
		$error = $this->validateSelection($kind, $previous, is_string($value) ? $value : '', false);
		if ($error !== '') {
			$this->invalidate($error);
			$route = 'extension/ocn_cdek/shipping/cdek.error';
		}
	}

	// Before core totals, both for initial rendering and the AJAX confirmation.
	public function confirm(string &$route, array &$args): void {
		$previous = $this->session->data['shipping_method'] ?? [];
		if (!str_starts_with($previous['code'] ?? '', 'cdek.')) {
			return;
		}
		$kind = substr($previous['code'], 5);
		$error = $this->validateSelection($kind, $previous, $previous['cdek']['point']['code'] ?? '', true);
		if ($error !== '') {
			$this->invalidate($error);
		}
	}

	public function warning(string &$route, array &$data, string &$output): void {
		if (self::$error !== '') {
			$output = '<div class="alert alert-warning" role="alert">' . htmlspecialchars(self::$error, ENT_QUOTES, 'UTF-8') . '</div>' . $output;
		}
	}

	private function invalidate(string $key): void {
		self::$error = $this->language->get($key);
		$session = &$this->session->data;
		unset($session['ocn_cdek_point']);
		if (!str_starts_with($key, 'error_point_')) {
			unset($session['shipping_methods']['cdek']);
		}
		if (str_starts_with($session['shipping_method']['code'] ?? '', 'cdek.')) {
			unset($session['shipping_method'], $session['payment_method'], $session['payment_methods']);
		}
	}

	private function validateSelection(string $kind, array $previous, string $value, bool $confirm): string {
		$this->load->language('extension/ocn_cdek/shipping/cdek');
		$address = $this->session->data['shipping_address'] ?? [];
		if (!$address || !$previous || !in_array($kind, ['door', 'pvz', 'postamat'], true)) {
			return 'error_changed';
		}
		$this->load->model('extension/ocn_cdek/shipping/cdek');
		$model = $this->model_extension_ocn_cdek_shipping_cdek;
		$result = $model->getQuote($address, true);
		if (!empty($result['error'])) {
			return 'error_connection';
		}

		$quote = $result['quote'][$kind] ?? [];
		$old = $previous['cdek'] ?? [];
		$oldPoint = $old['point'] ?? [];
		unset($old['point']);
		if (!$quote || $old !== $quote['cdek'] || $previous['cost'] != $quote['cost']
			|| $previous['tax_class_id'] != $quote['tax_class_id'] || $previous['text'] !== $quote['text']) {
			return 'error_changed';
		}

		if ($kind !== 'door') {
			$city = $quote['cdek']['city_code'];
			$points = $model->getPoints($kind, $city, true);
			if ($points === null) {
				return 'error_connection';
			}
			if (!$points) {
				return 'error_no_points';
			}
			foreach ($points as $point) {
				if ($point['code'] === $value) {
					$chosen = ['code' => $value, 'address' => $point['address'], 'city_code' => $city, 'cod' => $point['cod']];
					$shown = $this->session->data['ocn_cdek_list'][$kind] ?? null;
					if ((!$confirm && $shown !== null && ($shown[$value] ?? '') !== hash('sha256', $point['address']))
						|| ($confirm && $oldPoint !== $chosen)) {
						return 'error_changed';
					}
					$quote['cdek']['point'] = $chosen;
					$quote['name'] = $model->getPointName($quote['name'], $chosen);
					$this->session->data['ocn_cdek_point'][$kind] = $chosen + ['context' => $quote['cdek']['context']];
					break;
				}
			}
			if (!isset($quote['cdek']['point'])) {
				return 'error_point_' . $kind;
			}
		}
		if ($confirm && $previous['name'] !== $quote['name']) {
			return 'error_changed';
		}
		$this->session->data['shipping_methods']['cdek']['quote'][$kind] = $quote;
		return '';
	}

	/**
	 * Answer of the saving of the shipping method without a point.
	 *
	 * @return void
	 */
	public function error(): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => self::$error]));
	}
}
