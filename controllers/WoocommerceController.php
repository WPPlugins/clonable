<?php

namespace Clonable\Controllers;

use Clonable\Helpers\Functions;
use Clonable\Helpers\Json;
use Clonable\Helpers\MultiCurrency;
use Clonable\Helpers\PriceRounding;
use Clonable\Models\ClonableWooCommerce;
use Clonable\Objects\ClonableConfig;
use Clonable\Traits\Validation;
use Clonable\Views\WoocommerceView;

/**
 * Controller for actions in the analytics view.
 */
class WoocommerceController extends Controller {

	use Validation;

	// <editor-fold desc="Singleton pattern">
	private static $instance = null;

	private function __construct() {
		// Keep constructor private
		$this->view = new WoocommerceView();
	}

	public static function get_instance() {
		if (self::$instance == null) {
			self::$instance = new WoocommerceController();
		}
		return self::$instance;
	}
	// </editor-fold>

	public function validate($request) {
		$this->validate_fields($request, ClonableWooCommerce::$fields);
	}

	public function clonable_woocommerce_analytics_validate($input) {
		if (empty($input)) {
			return $input;
		}
		$old_input = get_option('clonable_woocommerce_allowed_origins');

		$json_input = Json::handle_input($input);
		foreach ($json_input as $location) {
			$split_location = explode('/', $location, 2);
			$domain         = $split_location[0];

			// Validate each domain name
			if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, ['flags' => FILTER_FLAG_HOSTNAME])) {
				add_settings_error('clonable_woocommerce_allowed_origins', 'err_invalid_domain', 'The domain ' . esc_html($domain) . ' is invalid. Enter just the domain, without http://.');
				return $old_input;
			}

			// Make sure the location does not end in a /
			if (Functions::str_ends_with($location, '/')) {
				add_settings_error('clonable_woocommerce_allowed_origins', 'err_invalid_end', 'The location ' . esc_html($location) . '  should not end with a /');
				return $old_input;
			}
		}

		if (empty($json_input)) {
			return null;
		}
		return Json::handle_output(json_encode($json_input));
	}

	public function clonable_woocommerce_analytics_enabled_validate($input) {
		return $this->validate_checkbox($input, 'clonable_woocommerce_analytics_enabled');
	}

	public function clonable_woocommerce_module_enabled_validate($input) {
		return $this->validate_checkbox($input, 'clonable_woocommerce_module_enabled');
	}

	public function clonable_default_country_by_domain_validate($input) {

		if (empty($input)) {
			return $input;
		}

		$old_input = get_option('clonable_default_country_by_domain');
		$rows      = Json::handle_input($input);

		if (!is_array($rows)) {
			add_settings_error('clonable_default_country_by_domain', 'err_invalid_input', 'Invalid input format.');
			return $old_input;
		}

		foreach ($rows as $row) {
			if (empty($row->domain)) {
				add_settings_error('clonable_default_country_by_domain', 'err_empty_domain', 'Domain cannot be empty.');
				return $old_input;
			}

			$domain_part = preg_replace('/^https?:\/\//', '', $row->domain);
			$domain_part = explode('/', $domain_part, 2)[0];

			if (!filter_var($domain_part, FILTER_VALIDATE_DOMAIN, ['flags' => FILTER_FLAG_HOSTNAME])) {
				add_settings_error(
					'clonable_default_country_by_domain',
					'err_invalid_domain',
					'Het domein ' . esc_html($row->domain) . ' is niet valide.'
				);
				return $old_input;
			}

			if (!empty($row->billing_country) && !preg_match('/^[A-Z]{2}$/', $row->billing_country)) {
				add_settings_error('clonable_default_country_by_domain', 'err_invalid_billing_country', 'Landcode ' . esc_html($row->billing_country) . ' is niet valide. Gebruik een 2-letter ISO landcode.');
				return $old_input;
			}

			if (!empty($row->shipping_country) && !preg_match('/^[A-Z]{2}$/', $row->shipping_country)) {
				add_settings_error('clonable_default_country_by_domain', 'err_invalid_shipping_country', 'De verzendlandcode ' . esc_html($row->shipping_country) . ' is niet valide. Gebruik een 2-letter ISO landcode.');
				return $old_input;
			}
		}

		return Json::handle_output(json_encode($rows));
	}

	/**
	 * Checkbox; checked enables the clone-based customer location.
	 *
	 * @param mixed $input Submitted value.
	 * @return mixed
	 */
	public function clonable_woocommerce_customer_location_enabled_validate($input) {
		return $this->validate_checkbox($input, ClonableWooCommerce::CUSTOMER_LOCATION_ENABLED);
	}

	public function clonable_woocommerce_price_adjustment_enabled_validate($input) {
		return $this->validate_checkbox($input, ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED);
	}

	/**
	 * Rounding toggle. Price adjustment not posted = toggle hidden: keep stored value.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function clonable_woocommerce_price_rounding_enabled_validate($input) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in Bootstrap before validation.
		if ($input === null && !isset($_POST[ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED])) {
			return get_option(ClonableWooCommerce::PRICE_ROUNDING_ENABLED, 'off');
		}

		return $this->validate_checkbox($input, ClonableWooCommerce::PRICE_ROUNDING_ENABLED);
	}

	/**
	 * Percentage per clone.
	 *
	 * @link https://developer.wordpress.org/reference/functions/add_settings_error/
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 */
	public function clonable_woocommerce_price_by_clone_validate($input) {
		$setting   = ClonableWooCommerce::PRICE_BY_CLONE;
		$old_input = get_option($setting, '[]');

		// Hidden field (master toggle off). Returning null would wipe every percentage.
		if ($input === null || $input === '') {
			return $old_input;
		}

		$rows = Json::handle_input($input, true);
		if (!is_array($rows)) {
			add_settings_error($setting, 'err_invalid_input', 'Invalid input format for the price adjustment table.');
			return false;
		}

		$known_clone_ids = array_map(
			static fn ($clone) => (string) ($clone['id'] ?? ''),
			ClonableConfig::get_clones()
		);

		// Site not synced: every row would drop as unknown. Keep stored value.
		if (empty($known_clone_ids)) {
			return $old_input;
		}

		$validated = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				add_settings_error($setting, 'err_invalid_row', 'Invalid row in the price adjustment table.');
				return false;
			}

			$clone_id = isset($row['clone_id']) ? (string) $row['clone_id'] : '';
			if ($clone_id === '') {
				add_settings_error($setting, 'err_empty_clone_id', 'A price adjustment row without a clone was submitted.');
				return false;
			}

			// Clone removed since render: drop the row silently.
			if (!in_array($clone_id, $known_clone_ids, true)) {
				continue;
			}

			// Comma or point: '-1,5' = '-1.5'.
			$percentage = Functions::parse_decimal(($row['percentage'] ?? 0));
			if ($percentage === null) {
				add_settings_error(
					$setting,
					'err_invalid_percentage',
					'The percentage for clone ' . esc_html($clone_id) . ' is not a number.'
				);
				return false;
			}

			$percentage = round($percentage, 2);

			// Below -100% the factor turns negative. WooCommerce cannot handle negative prices.
			// Currently no ceiling.
			if ($percentage < ClonableWooCommerce::PRICE_PERCENTAGE_MIN) {
				add_settings_error(
					$setting,
					'err_percentage_out_of_range',
					sprintf(
						'The percentage %s is out of range. Use a value of %s or higher.',
						esc_html( (string) $percentage),
						esc_html( (string) ClonableWooCommerce::PRICE_PERCENTAGE_MIN)
					)
				);
				return false;
			}

			$rounding = (isset($row['rounding']) && is_scalar($row['rounding'])) ? (string) $row['rounding'] : ClonableWooCommerce::PRICE_ROUNDING_DEFAULT;
			if (!array_key_exists($rounding, ClonableWooCommerce::PRICE_ROUNDING_OPTIONS)) {
				add_settings_error(
					$setting,
					'err_invalid_rounding',
					'The rounding for clone ' . esc_html($clone_id) . ' is not a valid option.'
				);
				return false;
			}

			$ending = null;
			if ($rounding === PriceRounding::MODE_ENDING) {
				$ending = Functions::parse_decimal(($row['ending'] ?? null));
				if ($ending === null || !PriceRounding::is_valid_ending($ending, 2)) {
					add_settings_error(
						$setting,
						'err_invalid_ending',
						sprintf(
							'The fixed ending for clone %s must be a number above 0 and below %s, with at most 2 decimals (e.g. 0.99 or 9).',
							esc_html($clone_id),
							esc_html( (string) PriceRounding::ENDING_MAX)
						)
					);
					return false;
				}
			}

			$validated[] = [
				'clone_id'   => $clone_id,
				'percentage' => $percentage,
				'rounding'   => $rounding,
				'ending'     => $ending,
			];
		}

		return Json::handle_output(wp_json_encode($validated));
	}
}
