<?php

namespace Clonable\Helpers;

use Clonable\Services\ApiService;

class Locales {

	public static function get_display_name($locale) {
		return self::get_locale_attribute($locale, 'display_name');
	}

	public static function get_display_region($locale) {
		$display_name = self::get_locale_attribute($locale, 'display_name');
		if (preg_match('/\(([^)]+)\)/', $display_name, $matches)) {
			return $matches[1];
		}
		return $display_name;
	}

	/**
	 * @param $locale
	 * @return string
	 */
	public static function get_region($locale) {
		return self::get_locale_attribute($locale, 'region');
	}

	private static function get_locale_attribute($original_locale, $attribute) {
		$locales = ApiService::get_locales();

		if (!is_array($locales)) {
			return $original_locale;
		}

		$result = array_filter(
			$locales,
			function ($locale) use ($original_locale) {
				return $locale['locale'] == $original_locale;
			}
		);
		if (empty($result)) {
			return $original_locale;
		}
		$key = array_key_first($result);
		return $result[$key][$attribute];
	}

	/**
	 * Locale code to BCP 47 casing for hreflang output: language lower, region UPPER.
	 * Output only: stored codes + comparisons stay lowercase.
	 *
	 * @param string $code locale or hreflang code.
	 * @return string
	 */
	public static function to_hreflang(string $code): string {
		if ($code === '' || $code === 'x-default') {
			return $code;
		}

		$subtags = explode('-', $code);
		for ($i = 1, $count = count($subtags); $i < $count; $i++) {

			if (strlen($subtags[$i]) === 1) {
				break;
			}

			if (strlen($subtags[$i]) === 2) {
				$subtags[$i] = strtoupper($subtags[$i]);
			}
		}

		return implode('-', $subtags);
	}

	public static function filter_regions() {
		// TODO nice to have: filter the most correct language, currently the en_ version is
		// most likely but this would be nicer is the correct language code was chosen.
		$mapped_locales = array();
		foreach (ApiService::get_locales() as $locale) {
			if (preg_match('~^\X* \((.*)\)$~', $locale['display_name'], $matches)) {
				$locale['display_country'] = $matches[1];
				$mapped_locales[]          = $locale;
			}
		}
		return $mapped_locales;
	}

	/**
	 * Return a list of hardcodes locales as the locales API would return.
	 *
	 * Was added for performance improvement.
	 *
	 * @return array
	 */
	public static function get_all() {
		return include 'clonable-locales-list.php';
	}
}
