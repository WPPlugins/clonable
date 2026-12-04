<?php

namespace Clonable\Controllers;

use Clonable\Traits\Validation;
use Clonable\Views\SearchEngineView;
use Clonable\Models\SearchEngine;
use Clonable\Services\SearchEngineService;

class SearchEngineController extends Controller {

	use Validation;

	// <editor-fold desc="Singleton pattern">
	private static $instance = null;

	public static function get_instance() {
		if (self::$instance === null) {
			self::$instance = new SearchEngineController();
		}

		return self::$instance;
	}

	private function __construct() {
		// Keep constructor private
		$this->view = new SearchEngineView();
	}
	// </editor-fold>

	public function validate($request) {
		$this->validate_fields($request, SearchEngine::$fields, SearchEngine::DEFAULT_SECTION);
	}

	public function clonable_search_translation_enabled_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_translation_enabled');
	}

	public function clonable_search_placeholder_text_validate($input) {
		return sanitize_text_field( (string) ($input ?? ''));
	}

	/**
	 * Validate expandable checkbox.
	 *
	 * @param mixed $input Submitted value.
	 * @return string|null
	 */
	public function clonable_search_widget_expandable_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_widget_expandable');
	}

	public function clonable_search_widget_disable_default_styles_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_widget_disable_default_styles');
	}

	public function clonable_search_widget_enable_custom_styles_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_widget_enable_custom_styles');
	}

	public function clonable_search_widget_custom_styles_validate($input) {

		$custom_search_styles_enabled = get_option('clonable_search_widget_enable_custom_styles', 'off') === 'on';
		if (!$custom_search_styles_enabled) {
			return;
		}

		/*
		* @link https://developer.wordpress.org/reference/functions/wp_files
		*/
		$css = wp_strip_all_tags( (string) ($input ?? ''));

		// remove styling for .clonable-search-widget-wrapper .clonable-search-input-wrapper::after to avoid conflicts with the default styling

		$path = dirname(__DIR__, 1) . '/assets/css/clonable-search_mod.css';

		global $wp_filesystem;
		if (empty($wp_filesystem)) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if (!$wp_filesystem->put_contents($path, $css, FS_CHMOD_FILE)) {
			add_settings_error(
				'clonable_search_widget_custom_styles',
				'err_file_write',
				'Could not write the custom stylesheet. Check that the plugin directory is writable by the correct system user.'
			);
			return false;
		}

		return $css;
	}

	public function clonable_search_results_enabled_fields_validate($input) {
		if (!is_array($input)) {
			return [];
		}

		$valid_values = ['title', 'description', 'thumbnail', 'post_type', 'categories', 'tags', 'sku', 'price', 'stock'];
		foreach ($input as $value) {
			if (!in_array($value, $valid_values)) {
				add_settings_error('clonable_search_results_enabled_fields', 'err_invalid_value', 'Invalid value in search results enabled fields.');
				return [];
			}
		}

		return $input;
	}

	public function clonable_search_enabled_post_types_validate($input) {
		if (!is_array($input)) {
			return [];
		}

		$post_types = get_post_types(array('public' => true), 'names');
		foreach ($input as $value) {
			if (!in_array($value, $post_types)) {
				add_settings_error('clonable_search_enabled_post_types', 'err_invalid_value', 'Invalid post type in search enabled post types.');
				return [];
			}
		}

		return $input;
	}

	public function clonable_search_translation_included_items_validate($input) {
		if (!is_array($input)) {
			return [];
		}

		foreach ($input as $value) {
			if (!is_numeric($value) || get_post_status( (int) $value) === false) {
				add_settings_error('clonable_search_translation_included_items', 'err_invalid_value', 'Invalid post ID in included items.');
				return [];
			}
		}

		return $input;
	}

	public function clonable_search_translation_excluded_items_validate($input) {
		if (!is_array($input)) {
			return [];
		}

		foreach ($input as $value) {
			if (!is_numeric($value) || get_post_status( (int) $value) === false) {
				add_settings_error('clonable_search_translation_excluded_items', 'err_invalid_value', 'Invalid post ID in excluded items.');
				return [];
			}
		}

		return $input;
	}

	public function clonable_search_only_on_clones_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_only_on_clones');
	}

	public function clonable_search_cache_enabled_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_cache_enabled');
	}

	public function clonable_search_add_all_meta_validate($input) {
		return $this->validate_checkbox($input, 'clonable_search_add_all_meta');
	}

	/**
	 * Posts per index part. Empty = default; invalid = error, stored value stays.
	 *
	 * @link https://www.php.net/manual/en/function.filter-var.php
	 * @link https://developer.wordpress.org/reference/functions/add_settings_error/
	 * @param mixed $input Submitted value.
	 * @return int|false
	 */
	public function clonable_search_part_size_validate($input) {
		if ($input === null || $input === '') {
			return SearchEngineService::PART_SIZE;
		}

		$size = filter_var(
			$input,
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => SearchEngineService::PART_SIZE_MIN,
					'max_range' => SearchEngineService::PART_SIZE_MAX,
				],
			]
		);
		if ($size === false) {
			add_settings_error(
				'clonable_search_part_size',
				'err_invalid_value',
				sprintf('The part size has to be a whole number from %d to %d.', SearchEngineService::PART_SIZE_MIN, SearchEngineService::PART_SIZE_MAX)
			);
			return false;
		}

		return $size;
	}

	public function clonable_search_enabled_taxonomies_validate($input) {
		if (!is_array($input)) {
			return [];
		}

		$registered = get_taxonomies(['public' => true], 'names');
		foreach ($input as $value) {
			if (!in_array($value, $registered, true)) {
				add_settings_error('clonable_search_enabled_taxonomies', 'err_invalid_value', 'Invalid taxonomy in search enabled taxonomies.');
				return [];
			}
		}

		return $input;
	}
}
