<?php

namespace Clonable\Controllers;

use Clonable\Helpers\Functions;
use Clonable\Models\LanguageSwitcher;
use Clonable\Services\LanguageSwitcherService;
use Clonable\Traits\Validation;
use Clonable\Views\LanguageSwitcherView;

class LanguageSwitcherController extends Controller {
	use Validation;

	// <editor-fold desc="Singleton pattern">
	private static $instance = null;

	public static function get_instance() {
		if (self::$instance == null) {
			self::$instance = new LanguageSwitcherController();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->view = new LanguageSwitcherView();
	}
	// </editor-fold>

	protected $view;

	public function validate($request) {
		$this->validate_fields($request, LanguageSwitcher::$fields, LanguageSwitcher::DEFAULT_SECTION);
	}

	public function clonable_enable_language_switcher_validate($input) {
		return $this->validate_checkbox($input, 'clonable_enable_language_switcher');
	}

	public function clonable_show_flag_validate($input) {
		return $this->validate_checkbox($input, 'clonable_show_flag');
	}

	public function clonable_rounded_flag_validate($input) {
		return $this->validate_checkbox($input, 'clonable_rounded_flag');
	}

	public function clonable_show_text_validate($input) {
		return $this->validate_checkbox($input, 'clonable_show_text');
	}

	public function clonable_show_country_code_validate($input) {
		return $this->validate_checkbox($input, 'clonable_show_country_code');
	}

	public function clonable_background_color_validate($input) {
		return $this->validate_color_input($input, 'clonable_background_color');
	}

	public function clonable_hover_background_color_validate($input) {
		return $this->validate_color_input($input, 'clonable_hover_background_color');
	}

	public function clonable_language_switcher_show_dropdown_icon_validate($input) {
		return $this->validate_checkbox($input, 'clonable_language_switcher_show_dropdown_icon');
	}

	public function clonable_disable_language_switcher_styles_validate($input) {
		return $this->validate_checkbox($input, 'clonable_disable_language_switcher_styles');
	}

	public function clonable_language_switcher_enable_custom_styles_validate($input) {
		return $this->validate_checkbox($input, 'clonable_language_switcher_enable_custom_styles');
	}

	/**
	 * Write custom CSS to uploads. Unslash: $_POST is magic-quoted.
	 * Off or null (textarea not rendered): stored CSS. Empty: default CSS.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/wp_strip_all_tags/
	 * @link https://developer.wordpress.org/reference/classes/wp_filesystem_base/get_contents/
	 * @link https://developer.wordpress.org/reference/functions/add_settings_error/
	 *
	 * @param mixed $input Submitted CSS, null when not rendered.
	 * @return mixed CSS, false on write error.
	 */
	public function clonable_language_switcher_custom_styles_validate($input) {
		$stored = get_option('clonable_language_switcher_custom_styles', '');

		$custom_styles_enabled = get_option('clonable_language_switcher_enable_custom_styles', 'off') === 'on';
		if (!$custom_styles_enabled) {
			return $stored;
		}

		$submitted = is_string($input) ? wp_unslash($input) : null;
		$css       = wp_strip_all_tags( (string) ($submitted ?? $stored ?? ''));
		if (trim($css) === '') {
			$default = LanguageSwitcherService::filesystem()?->get_contents(dirname(__DIR__, 1) . '/assets/css/clonable-language-switcher.css');
			$css     = is_string($default) ? $default : '';
		}

		$path = LanguageSwitcherService::custom_stylesheet()['path'];

		if (!LanguageSwitcherService::write_custom_stylesheet($path, $css)) {
			add_settings_error(
				'clonable_language_switcher_custom_styles',
				'err_file_write',
				'Could not write the custom stylesheet. Check that the uploads directory is writable by the correct system user.'
			);
			return false;
		}

		return $css;
	}

	public function clonable_size_validate($input) {
		return $this->validate_select($input, array('sm', 'md', 'lg'), 'clonable_size');
	}

	public function clonable_position_validate($input) {
		return $this->validate_select($input, array('bottom-left', 'bottom-right'), 'clonable_position');
	}

	/**
	 * Validate switcher JSON: unslash, re-encode without escapes (view esc_js() strips backslashes).
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @link https://developer.wordpress.org/reference/functions/add_settings_error/
	 */
	public function clonable_language_switcher_items_validate($input) {
		if (!$input) {
			return null;
		}

		$languages = is_string($input) ? json_decode(wp_unslash($input)) : null;
		if ($languages === null) {
			add_settings_error('clonable_langswitch_data', 'err_invalid_json', 'The supplied JSON string was invalid. Please check its syntax and try again.');
			return false;
		}

		if (!is_array($languages)) {
			add_settings_error('clonable_langswitch_data', 'err_invalid_languages_array', 'The languages list is invalid.');
			return false;
		}

		$failed = false;
		foreach ($languages as $language) {
			// @codingStandardsIgnoreStart
			if (!Functions::str_starts_with($language->clonableUrl, 'https://')) {
				add_settings_error('clonable_langswitch_data', 'err_invalid_domain_value', "The domain '$language->clonableUrl' should start with https://");
				$failed = true;
			}
			// @codingStandardsIgnoreEnd
		}
		if ($failed) {
			return false;
		}

		$encoded = wp_json_encode($languages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($encoded === false) {
			add_settings_error('clonable_langswitch_data', 'err_invalid_json', 'The supplied JSON string was invalid. Please check its syntax and try again.');
			return false;
		}

		return $encoded;
	}
}
