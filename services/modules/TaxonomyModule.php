<?php

namespace Clonable\Services\Modules;

use Clonable\Helpers\Locales;
use Clonable\Objects\ClonableConfig;
use Clonable\Services\MigrationService;
use Clonable\Traits\PluginCheck;

defined('ABSPATH') || exit;

class TaxonomyModule {


	use PluginCheck;

	public function __construct() {
		add_action('init', array($this, 'register_clonable_taxonomies'), 10, 1);
		add_action('init', array($this, 'reset_clonable_exclusions'), 10, 1);

		// Register the exclusion taxonomy migration with the MigrationService.
		// It will be executed after a Clonable plugin update (from version 2.9.6 onward).
		MigrationService::instance()->register_migration(
			array($this, 'migrate_old_exclusion_taxonomy'),
			'2.9.6', // minimal clonable verion to run this migration for
			'Clonable WooCommerce product exclusions have been migrated to the <a href="' . esc_url(admin_url('admin.php?page=clonable&tab=settings')) . '">general settings</a>. Please re-enable them there if necessary.'
		);
	}

	/**
	 * Register the custom exclude_products taxonomy that Clonable uses for product exclusions on specific clones.
	 * The terms of the taxonomy are automatically generated.
	 *
	 * @return void
	 */
	public function register_clonable_taxonomies($exclusion_enabled_post_types) {

		$args = array(
			'labels'              => array(
				// these are the strings that are actually visible, there are a lot more, be you don't see them anyway.
				/** @see https://developer.wordpress.org/reference/functions/__/ */
				'name'                   => __('Clonable excluded', 'clonable'),
				'singular_name'          => __('Exclusions', 'clonable'),
				'search_items'           => __('Search exclusions', 'clonable'),
				'popular_items'          => __('Popular exclusions', 'clonable'),
				'all_items'              => __('All exclusions', 'clonable'),
				'menu_name'              => __('Exclusions', 'clonable'),
				'choose_from_most_used ' => __('Choose from the most used exclusions', 'clonable'),
			),
			'capabilities'        => array(
				'manage_terms' => 'manage_categories',
				'edit_terms'   => 'edit_terms',     // '' empty string disables editing of taxonomy and terms
				'delete_terms' => 'delete_terms',   // '' empty string disables deletion of taxonomy and terms.
				'assign_terms' => 'edit_posts',
			),
			'hierarchical'        => false,   // non-hierarchical because of issues with the exclusion query
			'show_ui'             => WP_DEBUG,    // shows the admin pages if debug is enabled
			'show_admin_column'   => false,   // don't show in tables (we have custom function for that)
			'show_in_quick_edit ' => false, // don't show in quick/bulk edit panel
			'show_in_nav_menus'   => false,   // don't show in nav menus
			'query_var'           => false,           // don't allow users to visit the frontend page for the taxonomy
			'publicly_queryable'  => false,  // don't allow users to visit the frontend page for the taxonomy
			'rewrite'             => ['slug' => ClonableConfig::EXCLUSION_TAXONOMY], // just looks a little nicer
		);

		// register the actual taxonomy
		/** @see https://developer.wordpress.org/reference/functions/register_taxonomy/ for more information on the arguments and options for registering taxonomies. */
		$taxonomy = register_taxonomy(ClonableConfig::EXCLUSION_TAXONOMY, $exclusion_enabled_post_types, $args);

		foreach (ClonableConfig::get_clones() as $clone) {
			$name = Locales::get_display_name($clone['lang_code']);

			/** @see https://developer.wordpress.org/reference/functions/term_exists/ */
			if (term_exists($name, ClonableConfig::EXCLUSION_TAXONOMY)) {
				continue;
			}

			// create a term for each clone, terms are identified by their slug.
			/** @see https://developer.wordpress.org/reference/functions/wp_insert_term/ */
			wp_insert_term(
				sprintf('Excluded from %s', $name),
				$taxonomy->name,
				array(
					'description' => "This item is not available for $name.",
					'slug'        => sprintf(ClonableConfig::EXCLUSION_QUERY_ID, $clone['id']),
				)
			);
		}

		// also create a term for the original site, enables user to have clone specific items.
		$site = ClonableConfig::get_site();
		if ($site != null) {
			$name = Locales::get_display_name($site->get_locale());
			if (!term_exists($name, ClonableConfig::EXCLUSION_TAXONOMY)) {
				wp_insert_term(
					sprintf('Excluded from %s', $name),
					$taxonomy->name,
					array(
						'description' => "This is the original website, this item is not available for $name.",
						'slug'        => sprintf(ClonableConfig::EXCLUSION_QUERY_ID, $site->get_id()),
					)
				);
			}
		}
	}

	/**
	 * Function for resetting the post exclusions, this is useful for testing purposes, and for users that want to start over with their exclusions.
	 *
	 * @return string|null
	 **/
	public function reset_clonable_exclusions() {
		/** @see https://developer.wordpress.org/reference/functions/current_user_can/ */
		if (!current_user_can('manage_options') || !isset($_GET['reset_clonable_exclusions']) || $_GET['reset_clonable_exclusions'] !== '1') {
			return;
		}
		echo 'resetting clonable exclusions...';
		/** @see https://developer.wordpress.org/reference/functions/get_taxonomy/ */
		$taxonomy = get_taxonomy(ClonableConfig::EXCLUSION_TAXONOMY);
		if ($taxonomy) {
			/** @see https://developer.wordpress.org/reference/functions/get_terms/ */
			$terms = get_terms(
				array(
					'taxonomy'   => ClonableConfig::EXCLUSION_TAXONOMY,
					'hide_empty' => false,
				)
			);
			foreach ($terms as $term) {
				/** @see https://developer.wordpress.org/reference/functions/wp_delete_term/ */
				wp_delete_term($term->term_id, ClonableConfig::EXCLUSION_TAXONOMY);
			}
		}
		// also remove the taxonomy itself, this will be re-created when the module is re-initialized.
		/** @see https://developer.wordpress.org/reference/functions/unregister_taxonomy/ */
		unregister_taxonomy(ClonableConfig::EXCLUSION_TAXONOMY);
		exit;
	}

	/**
	 * Migrate products from the old 'clonable_excluded_products' taxonomy to the new exclusion taxonomy.
	 * This prevents data loss for users that used the exclusion feature before the taxonomy name change.
	 *
	 * @return void
	 */
	public function migrate_old_exclusion_taxonomy() {
		$old_taxonomy_name = 'clonable_excluded_products';
		$new_taxonomy      = ClonableConfig::EXCLUSION_TAXONOMY;

		// Check if the old taxonomy exists; if not, there is nothing to migrate.
		/** @see https://developer.wordpress.org/reference/functions/taxonomy_exists/ */
		if (!taxonomy_exists($old_taxonomy_name)) {
			return;
		}

		// Retrieve all product IDs that have terms in the old taxonomy.
		/** @see https://developer.wordpress.org/reference/functions/get_terms/ */
		$old_terms = get_terms(
			array(
				'taxonomy'   => $old_taxonomy_name,
				'hide_empty' => false,
			)
		);

		/** @see https://developer.wordpress.org/reference/functions/is_wp_error/ */
		if (is_wp_error($old_terms) || empty($old_terms)) {
			return;
		}

		$site = ClonableConfig::get_site();

		foreach ($old_terms as $old_term) {
			// Get all posts assigned to this old term.
			/** @see https://developer.wordpress.org/reference/functions/get_objects_in_term/ */
			$post_ids = get_objects_in_term($old_term->term_id, $old_taxonomy_name);

			if (is_wp_error($post_ids) || empty($post_ids)) {
				continue;
			}

			// Determine the new term slug based on the old term slug.
			if (strpos($old_term->slug, 'clonable-excluded-') !== false) {
				// Clone-specific exclusion: preserve the slug format for the new taxonomy.
				$new_term_slug = $old_term->slug;
			} else {
				// Original site exclusion: map to the site's exclusion term.
				if ($site === null) {
					continue;
				}
				$new_term_slug = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($site->get_id()));
			}

			// Ensure the new term exists in the new taxonomy.
			$new_term = term_exists($new_term_slug, $new_taxonomy);
			if (!$new_term) {
				continue;
			}

			// Assign each post to the corresponding new taxonomy term.
			foreach ($post_ids as $post_id) {
				/** @see https://developer.wordpress.org/reference/functions/wp_set_post_terms/ for more information on this function and its arguments. */
				wp_set_post_terms( (int) $post_id, array($new_term_slug), $new_taxonomy, true);
			}

			// Clean up: remove the old term after successful migration.
			/** @see https://developer.wordpress.org/reference/functions/wp_delete_term/ for more information on this function and its arguments. */
			wp_delete_term($old_term->term_id, $old_taxonomy_name);
		}

		// Unregister the old taxonomy after all terms have been migrated.
		/** @see https://developer.wordpress.org/reference/functions/unregister_taxonomy/ for more information on this function and its arguments. */
		unregister_taxonomy($old_taxonomy_name);

		return;
	}
}
