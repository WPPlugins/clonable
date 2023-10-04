<?php
// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

// Compatibility functions for WordPress < 5.9.0
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        if ($needle === '') {
            return true;
        }

        return strpos($haystack, $needle) === 0;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        if ($haystack === '' && $needle !== '') {
            return false;
        }
        $len = strlen($needle);

        return substr_compare($haystack, $needle, -$len, $len) === 0;
    }
}

/**
 * Debug function for printing data in a nice format
 * Will stop the current process
 * @param $value mixed the data you want to show
 * @return void no return, this function prints
 */
function dd($value) {
    echo "<pre>" . esc_html(print_r($value, true)) . "</pre>";
    die();
}

function is_clonable_page() {
    if (isset($_GET)) {
        $get_data = wp_unslash($_GET);
        $current_page = ($get_data['page'] ?? null);
        return $current_page == 'clonable';
    }
    return false;
}