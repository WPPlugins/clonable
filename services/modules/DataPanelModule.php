<?php

namespace Clonable\Services\Modules;

use Clonable\Helpers\Functions;
use Clonable\Helpers\Locales;
use Clonable\Objects\ClonableConfig;

defined('ABSPATH') || exit;

class DataPanelModule {

	/** Nonce in the exclusion meta box: proves the form was actually submitted. */
	private const NONCE_ACTION = 'clonable_exclusion_meta_box';
	private const NONCE_FIELD  = 'clonable_exclusion_nonce';

	public function __construct() {
		add_action('woocommerce_product_data_tabs', [$this, 'clonable_add_product_data_tab']);
		add_action('woocommerce_product_data_panels', [$this, 'clonable_add_product_data_panels']);
		add_action('save_post', [$this, 'save_exclusion_meta_box_data']);
		add_action('woocommerce_process_product_meta', [$this, 'clonable_save_data_panels']);
		add_action('add_meta_boxes', [$this, 'clonable_add_meta_boxes']);
	}

	/**
	 * Add the product data panel tab, does not add the content.
	 *
	 * @param $tabs
	 * @return mixed
	 */
	public function clonable_add_product_data_tab($tabs) {
		$tabs['clonable'] = [
			'label'    => __('Clonable', 'clonable'),
			'target'   => 'clonable_product_data_panel',
			'priority' => 100,
		];
		return $tabs;
	}

	/**
	 * Create the content of the data panel.
	 *
	 * @return void
	 */
	public function clonable_add_product_data_panels() {
		$excluded_ids = get_the_terms(get_the_ID(), ClonableConfig::EXCLUSION_TAXONOMY);
		echo "<div id='clonable_product_data_panel' class='panel woocommerce_options_panel hidden'>";

		// generate a checkbox for the original shop.
		$site = ClonableConfig::get_site();
		if ($site != null) {
			$term = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($site->get_id()));
			$this->create_checkbox($term, $site->get_locale(), $excluded_ids);
		}

		// generate a checkbox for each clone.
		foreach (ClonableConfig::get_clones() as $clone) {
			$term = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($clone['id']));
			$this->create_checkbox($term, $clone['lang_code'], $excluded_ids);
		}
		echo '</div>';
	}

	// A similar function to add a WordPress meta box to exlusion enabled post types
	public function clonable_add_meta_boxes() {
		$exclusion_enabled_post_types = ClonableConfig::get_exclusion_enabled_post_types();
		if (!empty($exclusion_enabled_post_types)) {
			if (($product_key = array_search('product', $exclusion_enabled_post_types)) !== false) {
				// products should not be added as a meta box, because they already have the exclusion checkboxes in the data panel.
				unset($exclusion_enabled_post_types[$product_key]);
			}
			foreach ($exclusion_enabled_post_types as $post_type) {
				add_meta_box(
					'clonable_exclusion_meta_box',
					__('Clonable Exclusions', 'clonable'),
					[$this, 'clonable_render_exclusion_meta_box'],
					$post_type,
					'normal',
					'high'
				);
			}
		}
		return;
	}

	/**
	 * Exclusion checkboxes for non-product post types, plus the save nonce.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_nonce_field/
	 * @link https://developer.wordpress.org/reference/functions/get_the_terms/
	 */
	public function clonable_render_exclusion_meta_box($post) {
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

		$excluded_ids = get_the_terms($post->ID, ClonableConfig::EXCLUSION_TAXONOMY);
		$site         = ClonableConfig::get_site();
		if ($site != null) {
			$term = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($site->get_id()));
			$this->create_checkbox($term, $site->get_locale(), $excluded_ids);
		}

		foreach (ClonableConfig::get_clones() as $clone) {
			$term = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($clone['id']));
			$this->create_checkbox($term, $clone['lang_code'], $excluded_ids);
		}
	}


	/**
	 * Action save_post: store the meta box exclusions.
	 * Only when the meta box form came along (nonce). Quick Edit, block editor REST save,
	 * imports and other plugins' saves carry no checkboxes; saving then wiped every exclusion.
	 * Valid nonce + no checkboxes = user unchecked all: terms cleared on purpose.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/save_post/
	 * @link https://developer.wordpress.org/reference/functions/wp_is_post_revision/
	 * @link https://developer.wordpress.org/reference/functions/wp_verify_nonce/
	 * @link https://developer.wordpress.org/reference/functions/current_user_can/
	 * @link https://developer.wordpress.org/reference/functions/wp_set_post_terms/
	 */
	public function save_exclusion_meta_box_data($post_id) {
		if (wp_is_post_revision($post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the nonce being read.
		$nonce = isset($_POST[self::NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])) : '';
		if ($nonce === '') {
			return;
		}

		if (!wp_verify_nonce($nonce, self::NONCE_ACTION)) {
			if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log("[Clonable] Exclusion meta box: invalid nonce for post {$post_id}, not saved.");
			}
			return;
		}

		if (!current_user_can('edit_post', $post_id)) {
			return;
		}

		wp_set_post_terms($post_id, $this->submitted_exclusion_terms(), ClonableConfig::EXCLUSION_TAXONOMY, false);
	}

	/**
	 * Checked exclusion boxes from $_POST as comma separated term slugs. Field cb-<slug> = slug.
	 * Callers verified the nonce (ours, or WooCommerce's for the product data panel).
	 *
	 * @link https://developer.wordpress.org/reference/functions/sanitize_title/
	 */
	private function submitted_exclusion_terms(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the caller.
		$fields = array_filter(
			array_keys($_POST),
			static fn ($field) => is_string($field) && Functions::str_starts_with($field, 'cb-clonable-excluded')
		);

		return implode(',', array_map(static fn ($field) => sanitize_title(substr($field, 3)), $fields));
	}

	/**
	 * Create the actual checkboxes for the terms.
	 *
	 * @param $term string the slug of the term.
	 * @param $locale string the locale of the term (used for the flag)
	 * @param $excluded_ids array the excluded terms.
	 * @return void
	 */
	private function create_checkbox($term, $locale, $excluded_ids) {
		$current_post_type = get_post_type();
		$item              = ('product' === $current_post_type) ? 'product' : 'item';
		$region            = Locales::get_region($locale);
		$flag_html         = ($item === 'product') ? "<i class='fflag-$region fflag ff-sm' style='margin-top: 2px'></i>" : "<i class='fflag-$region fflag ff-sm' style='margin-right: 10px'></i>";

		// Checked when excluded. get_the_terms(): array, false or WP_Error.
		$value = is_array($excluded_ids) && in_array($term, array_column($excluded_ids, 'slug'), true);
		woocommerce_wp_checkbox(
			[
				'id'          => "cb-$term",
				'value'       => (($value) ? 'yes' : 'no'),
				'label'       => $flag_html,
				'description' => sprintf(__('Hide %1$s on %2$s', 'clonable'), $item, Locales::get_display_name($locale)),
			]
		);
	}

	/**
	 * Action woocommerce_process_product_meta: save the Clonable product data panel.
	 * Fires only after WooCommerce checked its own nonce and capability.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_set_post_terms/
	 *
	 * @param $post_id int the id of the post
	 * @return void
	 */
	public function clonable_save_data_panels($post_id) {
		wp_set_post_terms($post_id, $this->submitted_exclusion_terms(), ClonableConfig::EXCLUSION_TAXONOMY, false);
	}
}
