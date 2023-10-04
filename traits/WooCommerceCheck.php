<?php

namespace Clonable\Traits;

/**
 * Contains helper functions for dealing with WooCommerce stuff
 */
trait WooCommerceCheck {
    /**
     * Checks if WooCommerce is installed.
     * @return bool true if WooCommerce is installed
     */
    public function woocommerce_is_installed() {
        // Test to see if WooCommerce is active (including network activated).
        $plugin_path = trailingslashit(WP_PLUGIN_DIR) . 'woocommerce/woocommerce.php';

        // A customer reported an error, so we built this failsafe
        $active_array = [];
        $network_array = [];
        if (function_exists('wp_get_active_and_valid_plugins')) {
            $active_array = wp_get_active_and_valid_plugins();
        }
        if (function_exists('wp_get_active_network_plugins')) {
            $network_array = wp_get_active_network_plugins();
        }

        return (in_array($plugin_path, $active_array) || in_array($plugin_path, $network_array));
    }
}