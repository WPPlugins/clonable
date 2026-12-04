<?php

namespace Clonable\Models;

use Clonable\Helpers\Locales;
use Clonable\Helpers\MultiCurrency;
use Clonable\Helpers\PriceRounding;
use Clonable\Objects\ClonableConfig;
use Clonable\Services\MultiCurrencyService;

class ClonableWooCommerce {

	public const PAGE = 'woocommerce';

	/** Price per clone. */
	public const PRICE_ADJUSTMENT_ENABLED = 'clonable_woocommerce_price_adjustment_enabled';

	/** JSON array, one row per clone. */
	public const PRICE_BY_CLONE = 'clonable_woocommerce_price_by_clone';

	/** Rejected below this; under -100 the factor would become negative. No upper bound. */
	public const PRICE_PERCENTAGE_MIN = -99.0;

	/** On = round adjusted prices up per clone. Default off. */
	public const PRICE_ROUNDING_ENABLED = 'clonable_woocommerce_price_rounding_enabled';

	/** Mode: no Clonable rounding, WooCommerce rounding only. */
	public const PRICE_ROUNDING_WOOCOMMERCE = 'default';

	/** Mode when none (or invalid) stored. */
	public const PRICE_ROUNDING_DEFAULT = self::PRICE_ROUNDING_WOOCOMMERCE;

	/** Mode => label. Other keys = PriceRounding modes. */
	public const PRICE_ROUNDING_OPTIONS = [
		self::PRICE_ROUNDING_WOOCOMMERCE => 'WooCommerce default',
		'2'                              => '2 decimals',
		'1'                              => '1 decimal',
		'0'                              => 'Whole numbers',
		'-1'                             => 'Tens',
		PriceRounding::MODE_ENDING       => 'Fixed ending',
	];

	/** Checked = guest default location follows the clone. Default off: opt-in. */
	public const CUSTOMER_LOCATION_ENABLED = 'clonable_woocommerce_customer_location_enabled';

	public static $fields = [
		'clonable_woocommerce_module_enabled'    => [
			'render'      => 'clonable_woocommerce_module_enabled_field',
			'name'        => 'Enable WooCommerce module',
			'setting'     => 'clonable_woocommerce_module_enabled',
			'description' => 'This is the master setting of the WooCommerce module, turn this off if you wish to disable this module.',
		],
		'clonable_woocommerce_analytics_enabled' => [
			'render'      => 'clonable_woocommerce_analytics_enabled_field',
			'name'        => 'Enable conversion tracking',
			'setting'     => 'clonable_woocommerce_analytics_enabled',
			'description' => 'Changes the redirect url of the payment provider to the domain of the last visited clone.',
		],
		self::CUSTOMER_LOCATION_ENABLED          => [
			'render'      => 'clonable_woocommerce_customer_location_enabled_field',
			'name'        => 'Enable customer location based on clone',
			'setting'     => self::CUSTOMER_LOCATION_ENABLED,
			'description' => 'Check this to give guests the country of the clone as their default customer location, so taxes and shipping estimates match the clone until the customer enters an address. Unchecked, the WooCommerce default location is used.',
		],
		'clonable_woocommerce_analytics'         => [
			'render'  => 'clonable_woocommerce_analytics_field',
			'name'    => 'Valid redirect locations',
			'setting' => 'clonable_woocommerce_allowed_origins',
		],
		'clonable_default_country_by_domain'     => [
			'render'  => 'clonable_default_country_by_domain_field',
			'name'    => 'Default checkout country by domain',
			'setting' => 'clonable_default_country_by_domain',
		],
		self::PRICE_ADJUSTMENT_ENABLED           => [
			'render'       => 'clonable_woocommerce_price_adjustment_enabled_field',
			'name'         => 'Enable price adjustment per clone',
			'setting'      => self::PRICE_ADJUSTMENT_ENABLED,
			'description'  => 'Apply a percentage markup or discount to all product prices on a clone. Please be advised, this is currently an experimental feature and page caching solutions might cause issues with prices displayed in the front-end in some cases. Use at your own discretion.',
			'experimental' => true,
		],
		self::PRICE_ROUNDING_ENABLED             => [
			'render'             => 'clonable_woocommerce_price_rounding_enabled_field',
			'name'               => 'Enable price rounding per clone',
			'setting'            => self::PRICE_ROUNDING_ENABLED,
			'description'        => 'Round prices up per clone: to tens, whole numbers, 1 or 2 decimals, or a fixed ending such as .99. \'WooCommerce default\' (the default per clone) applies no Clonable rounding. Rounds the price as shown to customers (including or excluding tax, as your shop displays it). Usually applied after currency conversion.',
			'hide_when_disabled' => self::PRICE_ADJUSTMENT_ENABLED,
			'experimental'       => true,
		],
		self::PRICE_BY_CLONE                     => [
			'render'             => 'clonable_woocommerce_price_by_clone_field',
			'name'               => 'Price adjustment per clone',
			'setting'            => self::PRICE_BY_CLONE,
			'hide_when_disabled' => self::PRICE_ADJUSTMENT_ENABLED,
			'experimental'       => true,
		],
	];

	public static function get_woocommerce_countries(): array {
		if (!class_exists('\WC_Countries')) {
			return [];
		}
		$wc_countries = new \WC_Countries();
		return array_keys($wc_countries->get_countries());
	}

	/**
	 * One row per clone, malformed values skipped
	 *
	 * @return array<int, array{clone_id: string, label: string, domain: string, percentage: float, rounding: string, ending: ?float}>
	 * @link https://www.php.net/manual/en/function.parse-url.php
	 */
	public static function get_price_rows(): array {
		$site = ClonableConfig::get_site();
		if ($site === null) {
			return [];
		}

		$saved_by_clone = self::get_saved_percentages();
		$roundings      = self::get_saved_roundings();

		$rows = [];
		foreach ($site->get_clones() as $index => $clone) {
			$clone_id = isset($clone['id']) ? (string) $clone['id'] : '';
			if ($clone_id === '') {
				continue;
			}

			$parsed = parse_url($site->get_clone_url($index));
			$domain = is_array($parsed) ? ($parsed['host'] ?? '') . ($parsed['path'] ?? '') : '';

			$rounding = ($roundings[$clone_id] ?? self::normalize_rounding(null, null));

			$rows[] = [
				'clone_id'   => $clone_id,
				'label'      => Locales::get_display_region($clone['lang_code'] ?? ''),
				'domain'     => $domain,
				'percentage' => $saved_by_clone[$clone_id] ?? 0.0,
				'rounding'   => $rounding['rounding'],
				'ending'     => $rounding['ending'],
			];
		}

		return $rows;
	}

	/**
	 * [clone_id => {rounding, ending}]. Invalid = default.
	 *
	 * @return array<string, array{rounding: string, ending: ?float}>
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public static function get_saved_roundings(): array {
		$decoded = json_decode( (string) get_option(self::PRICE_BY_CLONE, '[]'), true);
		if (!is_array($decoded)) {
			return [];
		}

		$roundings = [];
		foreach ($decoded as $row) {
			if (!is_array($row) || empty($row['clone_id'])) {
				continue;
			}
			$clone_id             = (string) $row['clone_id'];
			$roundings[$clone_id] = self::normalize_rounding(($row['rounding'] ?? null), ($row['ending'] ?? null));
		}

		return $roundings;
	}

	/**
	 * Clone's rounding rule. Null = 'WooCommerce default' or no row: no Clonable rounding.
	 *
	 * @param string $clone_id Clone id.
	 * @return array{rounding: string, ending: ?float}|null
	 */
	public static function get_clone_rounding(string $clone_id): ?array {
		$rule = (self::get_saved_roundings()[$clone_id] ?? null);
		if ($rule === null || $rule['rounding'] === self::PRICE_ROUNDING_WOOCOMMERCE) {
			return null;
		}

		return $rule;
	}

	/**
	 * Valid {rounding, ending}, else default. Ending only for mode 'ending'.
	 *
	 * @param mixed $rounding Stored or submitted mode.
	 * @param mixed $ending   Stored or submitted ending.
	 * @return array{rounding: string, ending: ?float}
	 */
	public static function normalize_rounding($rounding, $ending): array {
		$rounding = (is_scalar($rounding)) ? (string) $rounding : '';
		if (!array_key_exists($rounding, self::PRICE_ROUNDING_OPTIONS)) {
			return self::rounding_rule(self::PRICE_ROUNDING_DEFAULT, null);
		}

		if ($rounding !== PriceRounding::MODE_ENDING) {
			return self::rounding_rule($rounding, null);
		}

		if (!is_numeric($ending) || !PriceRounding::is_valid_ending( (float) $ending, 2)) {
			return self::rounding_rule(self::PRICE_ROUNDING_DEFAULT, null);
		}

		return self::rounding_rule($rounding, (float) $ending);
	}

	/**
	 * Rounding rule as stored per clone.
	 *
	 * @return array{rounding: string, ending: ?float}
	 */
	private static function rounding_rule(string $rounding, ?float $ending): array {
		return [
			'rounding' => $rounding,
			'ending'   => $ending,
		];
	}

	/**
	 * [clone_id => percentage]. Malformed rows skipped.
	 *
	 * @return array<string, float>
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public static function get_saved_percentages(): array {
		$decoded = json_decode( (string) get_option(self::PRICE_BY_CLONE, '[]'), true);
		if (!is_array($decoded)) {
			return [];
		}

		$percentages = [];
		foreach ($decoded as $row) {
			if (!is_array($row) || empty($row['clone_id']) || !isset($row['percentage'])) {
				continue;
			}
			if (!is_numeric($row['percentage'])) {
				continue;
			}
			$percentages[ (string) $row['clone_id']] = (float) $row['percentage'];
		}

		return $percentages;
	}
}
