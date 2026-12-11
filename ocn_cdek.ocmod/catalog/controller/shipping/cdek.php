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

		$kind = (string)($this->request->get['kind'] ?? '');

		$this->load->model('extension/ocn_cdek/shipping/cdek');

		$model = $this->model_extension_ocn_cdek_shipping_cdek;

		if (!$this->config->get('shipping_cdek_status') || !in_array($kind, ['pvz', 'postamat']) || !isset($this->session->data['shipping_address'])) {
			$json['error'] = $this->language->get('error_points');
		} else {
			$quotes = $model->getQuotes($this->session->data['shipping_address']);

			if (!isset($quotes[$kind])) {
				$json['error'] = $this->language->get('error_points');
			} else {
				$points = $model->getPoints($kind, $quotes[$kind]['city_code']);

				if ($points === null) {
					$json['error'] = $this->language->get('error_connection');
				} elseif (!$points) {
					$json['error'] = $this->language->get('error_no_points');
				} else {
					$json['title'] = $quotes[$kind]['title'];
					$json['selected'] = $model->getPoint($kind, $quotes[$kind]['city_code'])['code'] ?? '';
					$json['points'] = [];

					foreach ($points as $point) {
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
		$code = (string)($this->request->post['shipping_method'] ?? '');

		if (!preg_match('/^cdek\.(pvz|postamat)$/', $code, $match) || !isset($this->session->data['shipping_methods']['cdek']['quote'][$match[1]]) || !isset($this->session->data['shipping_address'])) {
			return;
		}

		$kind = $match[1];

		$this->load->language('extension/ocn_cdek/shipping/cdek');

		$this->load->model('extension/ocn_cdek/shipping/cdek');

		$model = $this->model_extension_ocn_cdek_shipping_cdek;

		$quotes = $model->getQuotes($this->session->data['shipping_address']);

		$found = [];

		if (isset($quotes[$kind])) {
			$value = (string)($this->request->post['ocn_cdek_point'] ?? '');

			foreach ((array)$model->getPoints($kind, $quotes[$kind]['city_code']) as $point) {
				if ($point['code'] === $value) {
					$found = $point;

					break;
				}
			}
		}

		if (!$found) {
			self::$error = $this->language->get('error_point_' . $kind);

			$route = 'extension/ocn_cdek/shipping/cdek.error';

			return;
		}

		$this->session->data['ocn_cdek_point'][$kind] = [
			'code'      => $found['code'],
			'address'   => $found['address'],
			'city_code' => $quotes[$kind]['city_code']
		];

		$this->session->data['shipping_methods']['cdek']['quote'][$kind]['name'] = $model->getPointName($quotes[$kind]['title'], $this->session->data['ocn_cdek_point'][$kind]);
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
