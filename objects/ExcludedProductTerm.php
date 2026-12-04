<?php

namespace Clonable\Objects;

use Clonable\Helpers\Html;
use Clonable\Helpers\Locales;
use Clonable\Objects\ClonableConfig;

/**
 * This object represents a product exclusion group (a.k.a. term).
 * This term is directly linked to a Clonable clone.
 * Each Clonable clone that has synced with WordPress will have such an object.
 */
class ExcludedProductTerm {

	/* @var $id string */
	private $id;

	/* @var $lang_code string */
	private $lang_code;

	/* @var $column string */
	private $column;

	/**
	 * Construct an ExcludedProductTerm object.
	 *
	 * @param $id string the id of the object.
	 * @param $lang_code string the locale code.
	 */
	public function __construct($id, $lang_code) {
		$this->id        = $id;
		$this->lang_code = $lang_code;
		$this->column    = "clone-{$id}";

		$exclusion_enabled_post_types = ClonableConfig::get_exclusion_enabled_post_types();

		if (!empty($exclusion_enabled_post_types)) {
			foreach ($exclusion_enabled_post_types as $post_type) {
				// adds the column
				add_filter("manage_edit-{$post_type}_columns", array($this, 'add_column_to_table'), 20);
				// adds the checkbox for each row in the table
				add_action("manage_{$post_type}_posts_custom_column", array($this, 'fill_table_column'), 10, 2);
				// load the jquery script
				add_action('admin_footer', array($this, 'load_jquery'));
				// handles the jquery save event
				add_action(('wp_ajax_clonable_save_item_inclusion_' . $id), array($this, 'save'));
			}
		}
	}

	/**
	 * The Jquery save method that's called when the checkbox state changes in the table.
	 *
	 * @return void
	 */
	public function save() {
		if (!current_user_can('edit_posts')) {
			return;
		}

        // phpcs:disable WordPress.Security.NonceVerification.Missing
		$post_data = $_POST;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

		check_ajax_referer('clonable-change-item', 'ajax_nonce');
		$term = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, $this->id);
		if ($post_data['value'] === 'no') {
			wp_set_post_terms($post_data['item_id'], $term, ClonableConfig::EXCLUSION_TAXONOMY, true);
		} else {
			wp_remove_object_terms($post_data['item_id'], $term, ClonableConfig::EXCLUSION_TAXONOMY);
		}
		echo 'saved';
		die();
	}

	/**
	 * Adds a new column with the flag of the country to the table.
	 *
	 * @param $columns
	 * @return mixed
	 */
	public function add_column_to_table($columns) {
		$region       = Locales::get_region($this->lang_code);
		$display_name = Locales::get_display_name($this->lang_code);

		$image         = "<i title='Available in $display_name' class='fflag-$region fflag ff-sm' style='margin-top: 2px'></i>";
		$screen_reader = "<span class='screen-reader-text'>$display_name</span>";

		$columns[$this->column] = $image . $screen_reader;
		return $columns;
	}

	/**
	 * Makes sure the checkbox state is correctly set for each item.
	 *
	 * @param $column
	 * @return void
	 */
	public function fill_table_column($column) {
		if ($column == $this->column) {

			static $terms_store = [];
			static $nonce_value = null;

			$item_id = get_the_ID();

			if (!array_key_exists($item_id, $terms_store)) {
				$result                = wp_get_post_terms($item_id, ClonableConfig::EXCLUSION_TAXONOMY, ['fields' => 'slugs']);
				$terms_store[$item_id] = is_wp_error($result) ? null : $result;
			}

			// if there are no terms, or an error occurred, then just return.
			if ($terms_store[$item_id] === null) {
				return;
			}

			// due to the nature of slugs in WordPress, the Clonable id will automatically be lower case.
			// chance of a collision small enough that we can ignore this issue.
			$clone_id       = strtolower($this->id);
			$is_excluded    = in_array(sprintf(ClonableConfig::EXCLUSION_QUERY_ID, $clone_id), $terms_store[$item_id]);
			$checkbox_value = checked('yes', (($is_excluded) ? 'no' : 'yes'), false);

			if ($nonce_value === null) {
				$nonce_value = wp_create_nonce('clonable-change-item');
			}
			?>
			<input type='checkbox' class='clonable-language-checkbox'
				data-nonce='<?php echo esc_attr($nonce_value); ?>'
				data-clone='<?php echo esc_attr($this->id); ?>'
				data-item-id='<?php echo esc_attr($item_id); ?>'
				<?php echo esc_attr($checkbox_value); ?> />
			<?php
		}
	}

	/**
	 * This loads the script that binds the on state change of the checkbox to the save method.
	 *
	 * @return void
	 */
	public function load_jquery() {
		Html::include_jquery_script('woocommerce-clone-field.js');
	}
}
