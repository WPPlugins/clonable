<?php

/*
Plugin Name: Clonable
Description: Official plugin for improving your clones made with Clonable.
Version: 1.3.0
Author: Clonable BV
Author URI: https://www.clonable.net
License: GPL v2 or later
Requires PHP: 7.0
Tested up to: 6.0
*/

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

include_once 'admin/clonable-wp-admin.php';
include_once 'language-tags/tags.php';
include_once 'analytics/woocommerce.php';

define('CLONABLE_NAME', 'Clonable');
define('CLONABLE_VERSION', '1.3.0');

$admin = new Clonable_Options_Page(CLONABLE_NAME, CLONABLE_VERSION);
$analytics = new Clonable_Woocommerce_Analytics();

// Add language tag hook
add_action('wp_head', 'clonable_echo_language_tags', 5);

// Add public key hook for cronjob
add_action('clonable_public_key_cron_hook', "clonable_get_public_key", 10, 1);

// Schedule cronjob for public key if it doesn't exist yet
if(wp_next_scheduled("clonable_public_key_cron_hook", array(true)) === false) {
    wp_schedule_event(time(), 'daily', 'clonable_public_key_cron_hook', array(true));
}
