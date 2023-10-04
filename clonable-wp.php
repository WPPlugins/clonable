<?php

/*
Plugin Name: Clonable
Description: Official plugin for improving your clones made with Clonable.
Version: 2.0.0
Author: Clonable BV
Author URI: https://www.clonable.net
License: GPL v2 or later
Requires PHP: 7.0
Tested up to: 6.3.1
*/

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

use Clonable\Bootstrap;
use Clonable\Helpers\Uninstall;
use Clonable\Services\ClonableWooCommerceService;
use Clonable\Services\LanguageSwitcherService;
use Clonable\Services\LanguageTagService;
use Clonable\Services\SubfolderService;

include "helpers/missing_functions.php";

// include traits
include_once "traits/Validation.php";
include_once "traits/Forms.php";
include_once "traits/WooCommerceCheck.php";

// include models
include_once "models/Analytics.php";
include_once "models/LanguageSwitcher.php";
include_once "models/LanguageTag.php";
include_once "models/Site.php";
include_once "models/ApiKey.php";
include_once "models/ClonedSite.php";

// custom objects
include_once "objects/CurlBuilder.php";
include_once "objects/ClonableResponse.php";

// include views
include_once "views/Layout.php";
include_once "views/ViewInterface.php";
include_once "views/LanguageSwitcherView.php";
include_once "views/LanguageTagView.php";
include_once "views/AnalyticsView.php";
include_once "views/GeneralSettingsView.php";
include_once "views/OnboardingView.php";

// include controllers
include_once "controllers/Controller.php";
include_once "controllers/AnalyticsController.php";
include_once "controllers/LanguageTagController.php";
include_once "controllers/LanguageSwitcherController.php";
include_once "controllers/GeneralSettingController.php";
include_once "controllers/LandingPageController.php";

// include helper classes
include_once "helpers/Locales.php";
include_once "helpers/Json.php";
include_once "helpers/Session.php";
include_once "helpers/Html.php";
include_once "helpers/Uninstall.php";

// middleware
include_once "middleware/MiddlewareHandler.php";
include_once "middleware/MiddlewareInterface.php";
include_once "middleware/ClonedSite.php";
include_once "middleware/WooCommerce.php";
include_once "middleware/Auth.php";

// include application classes
include_once "Bootstrap.php";
include_once "routes/Router.php";

// include services
include_once "services/LanguageSwitcherService.php";
include_once "services/ApiService.php";
include_once "services/SubfolderService.php";
include_once "services/SyncService.php";
include_once "services/LanguageTagService.php";
include_once "services/ClonableWooCommerceService.php";

define('CLONABLE_NAME', 'Clonable');
define('CLONABLE_VERSION', '2.0.0');

try {
    $clonable_plugin = new Bootstrap(CLONABLE_NAME, CLONABLE_VERSION);
    add_action('wp_head', array($clonable_plugin, 'verification'), 1);
} catch (Throwable $throwable) {
    error_log("Error while initializing Clonable plug-in: {$throwable->getMessage()}");
    return;
}

// just instantiate the WooCommerce service, the constructor handles the rest
$analytics = new ClonableWooCommerceService();

$language_tag_service = new LanguageTagService();
add_action('wp_head', array($language_tag_service, 'clonable_echo_language_tags'), 5);
add_action('clonable_public_key_cron_hook', array($language_tag_service, 'clonable_get_public_key'), 10, 1);
// Schedule cronjob for public key if it doesn't exist yet
if(wp_next_scheduled("clonable_public_key_cron_hook", array(true)) === false) {
    wp_schedule_event(time(), 'daily', 'clonable_public_key_cron_hook', array(true));
}

// Add language switcher hook
$language_switcher_service = new LanguageSwitcherService();
add_action("wp_head", array($language_switcher_service, 'print_language_switcher'));

// Constructor automatically fixes the initialisation of the subfolders
$subfolder_service = new SubfolderService();

// delete all option values when the plugin gets uninstalled
register_uninstall_hook(__FILE__, [Uninstall::class, 'delete_options']);