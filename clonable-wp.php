<?php

/*
Plugin Name: Clonable
Description: Official plugin for improving your clones made with Clonable.
Version: 1.0.0
Author: Clonable BV
Author URI: https://www.clonable.net
License: GPL v2 or later
Requires PHP: 7.0
Tested up to: 5.9
*/

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

include_once 'admin/clonable-wp-admin.php';
include_once 'language-tags/tags.php';

define('CLONABLE_NAME', 'Clonable');
define('CLONABLE_VERSION', '1.0.0');

$admin = new Clonable_Options_Page(CLONABLE_NAME, CLONABLE_VERSION);

// Add language tag hook
add_action('wp_head', 'clonable_echo_language_tags', 5);
