<?php

namespace Clonable\Views;

use Clonable\Helpers\Session;
use Clonable\Traits\Forms;
use Clonable\Models\SearchEngine;
use Clonable\Services\SearchEngineService;
use Clonable\Traits\HasSections;

class SearchEngineView implements SectionedViewInterface {

	use Forms;
	use HasSections;

	private array $sections = [];

	public function render(?string $section): void {
		$resolved_section = $this->section($section);
		$fields           = $this->filter_sections(SearchEngine::$fields, $section);
		$this->render_sections($resolved_section, $this->sections);
		$this->render_fields(SearchEngine::PAGE, $fields, 'Multilingual Search Settings');
		$this->render_form(SearchEngine::PAGE);

		if ($resolved_section === 'advanced') {
			// figure out how to do this more cleanly
			$this->render_cache_management();
		}
	}

	public function default_section(): string {
		return SearchEngine::DEFAULT_SECTION;
	}

	/**
	 * Renders a standalone cache-management section below the settings form.
	 * Uses a plain link with a nonce so it stays outside the settings POST form.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_nonce_url/
	 * @link https://developer.wordpress.org/reference/functions/add_query_arg/
	 */
	private function render_cache_management(): void {
		$clear_url = wp_nonce_url(
			add_query_arg('clear_clonable_search_cache', '1'),
			'clear_clonable_search_cache'
		);
		?>
		<hr />
		<h2><?php esc_html_e('Cache Management', 'clonable'); ?></h2>
		<p><?php esc_html_e('The search index is cached for 1 week. Use this button to clear it immediately after making changes.', 'clonable'); ?></p>
		<a href="<?php echo esc_url($clear_url); ?>" class="button button-secondary">
			<?php esc_html_e('Clear search cache', 'clonable'); ?>
		</a>
		<?php
	}

	public function description(): void {
		echo '<p style="max-width: 75%">Configure Clonable Multilingual Search &mdash; an instant, translation-aware search across your content and WooCommerce products.<br>Place it anywhere with the [clonable_search_widget] shortcode.</p>';
	}

	public function clonable_search_translation_enabled_field() {
		$this->create_checkbox('clonable_search_translation_enabled', 'off');
	}

	public function clonable_search_placeholder_text_field(): void {
		$name  = 'clonable_search_placeholder_text';
		$value = get_option($name, 'Search...');
		echo '<input placeholder="Search..." id="' . esc_attr($name) . '" type="text" name="' . esc_attr($name) . '" value="' . esc_attr( (string) $value) . '" style="min-width:370px;" />';
		$this->render_error($name);
	}

	/**
	 * Expandable field checkbox.
	 */
	public function clonable_search_widget_expandable_field(): void {
		$this->create_checkbox('clonable_search_widget_expandable', 'off');
	}

	public function clonable_search_widget_disable_default_styles_field() {
		$this->create_checkbox('clonable_search_widget_disable_default_styles', 'off');
	}

	public function clonable_search_widget_enable_custom_styles_field(): void {
		$this->create_checkbox('clonable_search_widget_enable_custom_styles', 'off');
	}

	public function clonable_search_widget_custom_styles_field(): void {
		$custom_search_styles_enabled = get_option('clonable_search_widget_enable_custom_styles', 'off') === 'on';
		if (!$custom_search_styles_enabled) {
			return;
		}

		$css_path = plugin_dir_path(__DIR__) . 'assets/css/clonable-search.css';
		$default  = file_exists($css_path) ? (string) file_get_contents($css_path) : '';

		$value = Session::old('clonable_search_widget_custom_styles', $default);

		// if empty, use default
		if (empty(trim($value))) {
			$value = $default;
		}

		$name = 'clonable_search_widget_custom_styles';
		echo '<textarea name="' . esc_attr($name) . '" rows="20" style="width:100%;max-width:700px;font-family:monospace;font-size:13px;">' . esc_textarea( (string) $value) . '</textarea>';
		$this->render_error($name);
	}

	public function clonable_search_translation_included_items_field() {
		$this->render_post_multiselect(
			'clonable_search_translation_included_items'
		);
	}

	public function clonable_search_translation_excluded_items_field() {
		$this->render_post_multiselect(
			'clonable_search_translation_excluded_items'
		);
	}

	/**
	 * Shared renderer for a multi-select of all published posts of the enabled post types.
	 * Used by both the included and excluded post fields.
	 */
	private function render_post_multiselect(string $option_name): void {
		$enabled_post_types = get_option('clonable_search_enabled_post_types', array());
		$selected_ids       = get_option($option_name, array());
		$selected_ids       = is_array($selected_ids) ? array_map('intval', $selected_ids) : array();

		if (!is_array($enabled_post_types) || empty($enabled_post_types)) {
			echo '<p>Please select at least one post type in the field above first.</p>';
			return;
		}

		$posts = get_posts(
			array(
				'post_type'   => $enabled_post_types,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'post_type',
				'order'       => 'ASC',
			)
		);

		$name_attr = esc_attr($option_name);
		echo "<input type='hidden' name='{$name_attr}' value='' />";
		echo "<select multiple name='{$name_attr}[]' style='min-width: 370px; height: 150px;'>";
		foreach ($posts as $post) {
			$selected = in_array( (int) $post->ID, $selected_ids, true) ? 'selected' : '';
			$value    = esc_attr( (string) $post->ID);
			$label    = esc_html($post->post_type . ' - ' . $post->post_title);
			echo "<option value='{$value}' {$selected}>{$label}</option>";
		}
		echo '</select>';
	}

	public function clonable_search_enabled_post_types_field() {
		/*
		* @see https://developer.wordpress.org/reference/functions/get_post_types/ for the get_post_types function used here to retrieve all public post types. We use 'objects' as the second parameter to get the full post type objects, which include the labels we use for display in the select options.
		*/
		$post_types         = get_post_types(array('public' => true), 'objects');
		$enabled_post_types = get_option('clonable_search_enabled_post_types', array());
		$enabled_post_types = is_array($enabled_post_types) ? $enabled_post_types : array();

		echo "<input type='hidden' name='clonable_search_enabled_post_types' value='' />";
		echo "<select multiple name='clonable_search_enabled_post_types[]' style='min-width: 370px; height: 150px;'>";
		foreach ($post_types as $post_type) {
			$selected = in_array($post_type->name, $enabled_post_types, true) ? 'selected' : '';
			$value    = esc_attr($post_type->name);
			$label    = esc_html($post_type->labels->singular_name);
			echo "<option value='{$value}' {$selected}>{$label}</option>";
		}
		echo '</select>';
	}

	/**
	 * Multi-select of public taxonomies attached to the enabled post types.
	 * Public only: validator + index accept public ones, so a non-public pick
	 * (e.g. product attribute without archives) would wipe the whole selection.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/get_object_taxonomies/
	 */
	public function clonable_search_enabled_taxonomies_field() {
		$enabled_post_types  = get_option('clonable_search_enabled_post_types', array());
		$selected_taxonomies = get_option('clonable_search_enabled_taxonomies', array());
		$selected_taxonomies = is_array($selected_taxonomies) ? $selected_taxonomies : array();

		if (!is_array($enabled_post_types) || empty($enabled_post_types)) {
			echo '<p>Please select at least one post type in the field above first.</p>';
			return;
		}

		// Collect every public taxonomy attached to any of the enabled post types, dedup by slug.
		$available = array();
		foreach ($enabled_post_types as $post_type) {
			$taxes = get_object_taxonomies($post_type, 'objects');
			foreach ($taxes as $tax) {
				if (empty($tax->public) || isset($available[$tax->name])) {
					continue;
				}
				$available[$tax->name] = $tax;
			}
		}

		if (empty($available)) {
			echo '<p>No public taxonomies are attached to the selected post types.</p>';
			return;
		}

		echo "<input type='hidden' name='clonable_search_enabled_taxonomies' value='' />";
		echo "<select multiple name='clonable_search_enabled_taxonomies[]' style='min-width: 370px; height: 150px;'>";
		foreach ($available as $tax_name => $tax) {
			$selected = in_array($tax_name, $selected_taxonomies, true) ? 'selected' : '';
			$value    = esc_attr($tax_name);
			$hier     = $tax->hierarchical ? 'category' : 'tag';
			$label    = esc_html($tax->labels->singular_name . ' (' . $tax_name . ', ' . $hier . ')');
			echo "<option value='{$value}' {$selected}>{$label}</option>";
		}
		echo '</select>';
	}

	public function clonable_search_results_enabled_fields_field() {
		$fields         = [
			'thumbnail'   => 'Thumbnail',
			'post_type'   => 'Post type',
			'title'       => 'Title',
			'categories'  => 'Categories',
			'tags'        => 'Tags',
			'description' => 'Description',
			'sku'         => 'SKU',
			'price'       => 'Price',
			'stock'       => 'Stock',
		];
		$enabled_fields = get_option('clonable_search_results_enabled_fields', array());
		$enabled_fields = is_array($enabled_fields) ? $enabled_fields : array();

		echo "<input type='hidden' name='clonable_search_results_enabled_fields' value='' />";
		echo "<select multiple name='clonable_search_results_enabled_fields[]' style='min-width: 370px; height: 205px;'>";
		foreach ($fields as $field_key => $field_label) {
			$selected = in_array($field_key, $enabled_fields, true) ? 'selected' : '';
			$value    = esc_attr($field_key);
			$label    = esc_html($field_label);
			echo "<option value='{$value}' {$selected}>{$label}</option>";
		}
		echo '</select>';
	}

	public function clonable_search_only_on_clones_field(): void {
		$this->create_checkbox('clonable_search_only_on_clones', 'off');
	}

	public function clonable_search_cache_enabled_field(): void {
		$this->create_checkbox('clonable_search_cache_enabled', 'off');
	}

	/**
	 * Posts per index part, number input.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function clonable_search_part_size_field(): void {
		$name  = SearchEngineService::PART_SIZE_OPTION;
		$value = SearchEngineService::configured_part_size(get_option($name, SearchEngineService::PART_SIZE));
		echo '<input id="' . esc_attr($name) . '" type="number" name="' . esc_attr($name) . '"'
			. ' min="' . (int) SearchEngineService::PART_SIZE_MIN . '" max="' . (int) SearchEngineService::PART_SIZE_MAX . '" step="1"'
			. ' value="' . (int) $value . '" class="small-text" />';
		$this->render_error($name);
	}

	public function clonable_search_shortcode_info_element() {
		?>
		<div style="display:inline-block; max-width:340px; background-color:#f9f9f9; padding:15px;">
			You can use the <a style="text-decoration:none;" href="#" onclick="navigator.clipboard.writeText('[clonable_search_widget]'); var el = this; el.textContent='Copied!'; setTimeout(function(){ el.innerHTML='&lt;strong&gt;[clonable_search_widget]&lt;/strong&gt;'; }, 1500); return false;" style="cursor:pointer;"><strong>[clonable_search_widget]</strong></a> shortcode to display the Clonable Multilingual Search widget in a suitable location anywhere on your site.<br>
		</div>
		<?php
	}

	public function clonable_search_add_all_meta_field(): void {
		$this->create_checkbox('clonable_search_add_all_meta', 'off');
	}
}
