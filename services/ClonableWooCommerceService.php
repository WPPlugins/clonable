<?php

namespace Clonable\Services;

class ClonableWooCommerceService {
    public function __construct() {
        if (get_option('clonable_woocommerce_analytics_enabled') === "") {
            return;
        }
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

        if (in_array($plugin_path, $active_array) || in_array($plugin_path, $network_array)) {
            // WooCommerce is installed and active

            // Add hidden field with the domain. Will get replaced by Clonable automagically to match actual domain.
            add_action('woocommerce_after_order_notes', array($this, 'add_origin_field'));
            add_action('woocommerce_checkout_update_order_meta', array($this, 'save_origin_field'));
            add_action('woocommerce_admin_order_data_after_shipping_address', array($this, 'display_order_origin'));

            // Implement redirecting back to clone instead of original website
            add_filter('woocommerce_get_checkout_order_received_url', array($this, 'filter_return_url'), 10, 2);

            // Also intercept checkout_url as it is also used by some gateways to handle cancellations.
            add_filter('woocommerce_get_checkout_payment_url', array($this, 'filter_return_url'), 10 , 2);

            // Add filter for Mollie's custom return url implementation
            add_filter('mollie-payments-for-woocommerce_return_url', array($this, 'filter_return_url'), 10, 2);
        }
    }

    public function add_origin_field($checkout) {
        $http_data = wp_unslash($_SERVER);
        if (isset($http_data['HTTP_HOST'])) {
            $value = $http_data['HTTP_HOST'];
        } else {
            $value = '';
        }
        echo "<input type=\"hidden\" name=\"clonable_origin\" value=\"" . esc_html($value) . "\" />";
    }

    public function save_origin_field($order_id) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $post_data = wp_unslash($_POST);
        if (!empty($post_data['clonable_origin'])) {
            if ($this->is_valid_origin($post_data['clonable_origin'])) {
                update_post_meta($order_id, 'clonable_origin', sanitize_text_field($post_data['clonable_origin']));
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    /**
     * Shows the order origin in the admin overview
     * @param WC_Order $order
     * @return void
     */
    public function display_order_origin($order) {
        echo '<p><strong>Clonable Origin:</strong> ' . esc_html(get_post_meta($order->get_id(), 'clonable_origin', true)) . '</p>';
    }


    /** Change the return url to point to the clone site */
    public function filter_return_url($return_url, $order) {
        // Check if order is set
        if (!$order) {
            return $return_url;
        }

        // Check if order origin was recorded. No validation is needed here, as it is done when saving the attribute.
        $order_origin = get_post_meta($order->get_id(), 'clonable_origin', true);
        $server_data = wp_unslash($_SERVER);
        $host = $server_data['HTTP_HOST'];

        if ($order_origin) {
            // Make sure both have www. or not
            if (strpos($host, 'www.') !== 0 && strpos($order_origin, 'www.') === 0) {
                // origin has www., host not
                $order_origin = substr($order_origin, 4);
            } else if (strpos($host, 'www.') === 0 && strpos($order_origin, 'www.') !== 0) {
                // host has www., origin not
                $order_origin = 'www.' . $order_origin;
            }


            if (strpos($return_url, '/') === 0) {
                // Starts with slash, prepend domain
                return 'https://' . $order_origin . $return_url;
            } else if (strpos($return_url, 'http') === 0) {
                // Probably already starts with http, just replace domain
                return str_replace($host, $order_origin, $return_url);
            } else {
                // Some weird scenario, do nothing
                return $return_url;
            }


        } else {
            // Setting not set
            return $return_url;
        }
    }

    public function is_valid_origin($origin) {
        $allowed = array_map('trim', explode(',', get_option('clonable_woocommerce_allowed_origins', '')));

        if (in_array($origin, $allowed)) {
            return true;
        } else {
            // No direct hit, toggle www.
            if (strpos($origin, 'www.') === 0) {
                return in_array(substr($origin, 4), $allowed);
            } else {
                return in_array('www.' . $origin, $allowed);
            }
        }
    }
}