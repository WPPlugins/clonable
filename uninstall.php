<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

// phpcs:disable Squiz.PHP.GlobalKeyword.NotAllowed
global $wpdb;
// phpcs:enable Squiz.PHP.GlobalKeyword.NotAllowed

/*
 * Remove scheduled cron events. These live in the `cron` option, so the clonable_%
 * option cleanup below does not reach them. wp_unschedule_hook (not
 * wp_clear_scheduled_hook) because some of these are scheduled with arguments.
 */
$cron_hooks = array(
    'clonable_public_key_cron_hook',
    'clonable_periodic_sync',
    'clonable_search_prewarm',
);

foreach ($cron_hooks as $cron_hook) {
    wp_unschedule_hook($cron_hook);
}

/*
 * Delete plugin options AND transients.
*/

$patterns = array(
	$wpdb->esc_like('clonable_') . '%',
	$wpdb->esc_like('clonable-') . '%',
	$wpdb->esc_like('_transient_clonable_') . '%',
	$wpdb->esc_like('_transient_clonable-') . '%',
	$wpdb->esc_like('_transient_timeout_clonable_') . '%',
	$wpdb->esc_like('_transient_timeout_clonable-') . '%',
);

foreach ($patterns as $pattern) {
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$pattern
		)
	);
}

// Remove the exclusion taxonomy terms and term-taxonomy rows.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->terms} WHERE slug LIKE %s",
		$wpdb->esc_like('clonable-') . '%'
	)
);
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE %s",
		$wpdb->esc_like('clonable_') . '%'
	)
);

$delete_terms    = $wpdb->get_results("DELETE FROM $wpdb->terms WHERE slug LIKE 'clonable-%'");
$delete_taxonomy = $wpdb->get_results("DELETE FROM $wpdb->term_taxonomy WHERE taxonomy LIKE 'clonable_%'");

// Remove the search-index file cache (wp-content/uploads/clonable-cache/).
$uploads   = wp_upload_dir();
$cache_dir = trailingslashit($uploads['basedir']) . 'clonable-cache';
if (is_dir($cache_dir)) {
	$files = glob($cache_dir . '/*');
	if (is_array($files)) {
		foreach ($files as $file) {
			if (is_file($file)) {
				wp_delete_file($file);
			}
		}
	}
    // phpcs:ignore WordPress.WP.AlternativeFunctions.dir_system_operations_rmdir
	@rmdir($cache_dir);
}
