<?php

/*
Plugin Name: Clonable
Description: Official plugin for improving your clones made with Clonable.
Plugin URI: https://kb.clonable.net/en/introduction/getting-started/wordpress#de-clonable-plug-in-downloaden
Version: 2.16.0
Author: Clonable BV
Author URI: https://www.clonable.net
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires at least: 5.0
Requires PHP: 8.1
Tested up to: 7.1
*/

// If this file is called directly, abort.
if (!defined('WPINC')) {
	die;
}

use Clonable\Bootstrap;
use Clonable\Objects\ClonableConfig;
use Clonable\Services\AllowedHostsService;
use Clonable\Services\ClonableWooCommerceService;
use Clonable\Services\EmailTranslationsService;
use Clonable\Services\LanguageSwitcherService;
use Clonable\Helpers\UrlTranslator;
use Clonable\Services\LanguageTagService;
use Clonable\Services\MultiCurrencyService;
use Clonable\Services\WpRocketCacheService;
use Clonable\Services\ShortCodeService;
use Clonable\Services\SubfolderService;
use Clonable\Services\CacheService;
use Clonable\Services\SyncService;
use Clonable\Services\SearchEngineService;
use Clonable\Services\AdminUIService; // general admin UI service for additions, notices, etc.
use Clonable\Services\SupportChatService;
use Clonable\Services\Modules\ExclusionModule;
use Clonable\Services\Modules\TaxonomyModule;

// include traits
require_once 'traits/Validation.php';
require_once 'traits/Forms.php';
require_once 'traits/PluginCheck.php';
require_once 'traits/HasSections.php';

// include models
require_once 'models/ClonableWooCommerce.php';
require_once 'models/LanguageSwitcher.php';
require_once 'models/LanguageTag.php';
require_once 'models/Site.php';
require_once 'models/ApiKey.php';
require_once 'models/ClonedSite.php';
require_once 'models/Settings.php';
require_once 'models/EmailTranslations.php';
require_once 'models/Exclusions.php';
require_once 'models/MultiCurrency.php';
require_once 'models/SearchEngine.php';

// custom objects
require_once 'objects/CurlBuilder.php';
require_once 'objects/ClonableResponse.php';
require_once 'objects/ApiResponse.php';
require_once 'objects/ExcludedProductTerm.php';
require_once 'objects/ClonableConfig.php';
require_once 'objects/Notification.php';
require_once 'objects/CircuitBreaker.php';
require_once 'objects/MailHeaders.php';

// include views
require_once 'views/Layout.php';
require_once 'views/ViewInterface.php';
require_once 'views/SectionedViewInterface.php';
require_once 'views/DashboardView.php';
require_once 'views/LanguageSwitcherView.php';
require_once 'views/LanguageTagView.php';
require_once 'views/WoocommerceView.php';
require_once 'views/SettingsView.php';
require_once 'views/OnboardingView.php';
require_once 'views/EmailTranslationsView.php';
require_once 'views/ExclusionsView.php';
require_once 'views/MultiCurrencyView.php';
require_once 'views/SearchEngineView.php';

// include controllers
require_once 'controllers/Controller.php';
require_once 'controllers/DashboardController.php';
require_once 'controllers/WoocommerceController.php';
require_once 'controllers/LanguageTagController.php';
require_once 'controllers/LanguageSwitcherController.php';
require_once 'controllers/SettingController.php';
require_once 'controllers/SearchEngineController.php';
require_once 'controllers/LandingPageController.php';
require_once 'controllers/EmailTranslationsController.php';
require_once 'controllers/ExclusionsController.php';
require_once 'controllers/MultiCurrencyController.php';
// include_once "controllers/WithSections.php";


// include helper classes
require_once 'helpers/Locales.php';
require_once 'helpers/Json.php';
require_once 'helpers/Session.php';
require_once 'helpers/Html.php';
require_once 'helpers/Functions.php';
require_once 'helpers/MultiCurrency.php';
require_once 'helpers/PriceRounding.php';
require_once 'helpers/UrlTranslator.php';
require_once 'helpers/TextTranslator.php';

// middleware
require_once 'middleware/MiddlewareHandler.php';
require_once 'middleware/MiddlewareInterface.php';
require_once 'middleware/ClonedSite.php';
require_once 'middleware/WooCommerce.php';
require_once 'middleware/Auth.php';

// include application classes
require_once 'Bootstrap.php';
require_once 'routes/Router.php';

// include services
require_once 'services/LanguageSwitcherService.php';
require_once 'services/ApiService.php';
require_once 'services/SubfolderService.php';
require_once 'services/SyncService.php';
require_once 'services/LanguageTagService.php';
require_once 'services/ClonableWooCommerceService.php';
require_once 'services/AllowedHostsService.php';
require_once 'services/LocaleService.php';
require_once 'services/ShortCodeService.php';
require_once 'services/MultiCurrencyService.php';
require_once 'services/CacheService.php';
require_once 'services/WpRocketCacheService.php';
require_once 'services/AdminUIService.php'; // general admin UI service for additions, notices, etc.
require_once 'services/SupportChatService.php';
require_once 'services/EmailTranslationsService.php';
require_once 'services/MigrationService.php';
require_once 'services/SearchIndexCache.php';
require_once 'services/SearchIndexPartWriter.php';
require_once 'services/SearchIndexAssembler.php';
require_once 'services/SearchIndexResponder.php';
require_once 'services/SearchIndexMerger.php';
require_once 'services/SearchEngineService.php';

// include service modules
require_once 'services/modules/ExclusionModule.php';
require_once 'services/modules/TaxonomyModule.php';
require_once 'services/modules/DataPanelModule.php';
require_once 'services/modules/ProductImporterModule.php';
require_once 'services/modules/PriceAdjustmentModule.php';

// include Exceptions
require_once 'exceptions/ApiException.php';
require_once 'exceptions/CurlException.php';
require_once 'exceptions/ValidationException.php';

// include enums
require_once 'enums/ContentType.php';
require_once 'enums/DeploymentType.php';
require_once 'enums/ExclusionMethod.php';
require_once 'enums/PageType.php';
require_once 'enums/Route.php';

// include compat (pure PHP, also loaded by page caches before plugins)
require_once 'compat/clone-cache-key.php';


define('CLONABLE_NAME', 'Clonable');
define('CLONABLE_PLUGIN_BASE', plugin_basename(__FILE__));
define('CLONABLE_VERSION', '2.16.0');
define('CLONABLE_URL', plugin_dir_url(__FILE__));

// WP Rocket cache variant per clone (off: CLONABLE_WP_ROCKET_COMPAT false). Also in WP-CLI: WP Rocket rewrites its files there too.
WpRocketCacheService::register();
register_deactivation_hook(__FILE__, [WpRocketCacheService::class, 'deactivate']);

if ((defined('WP_CLI') && WP_CLI) || clonable_is_login_page()) {
	// Do nothing for now if CLI mode is enabled or on a WP login/registration screen. In case some customers need translation of these screens, this could be made optional)
} else {
	clonable_init_plugin();
}

/**
 * WordPress login/registration screen check.
 *
 * @link https://developer.wordpress.org/reference/functions/is_login/
 * @link https://developer.wordpress.org/reference/functions/wp_basename/
 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
 * @link https://developer.wordpress.org/reference/functions/apply_filters/
 */
function clonable_is_login_page(): bool {
	$screens = array('wp-login.php', 'wp-signup.php', 'wp-activate.php');

	// Core sets $pagenow in wp-includes/vars.php, before any plugin is loaded.
	$is_login = in_array($GLOBALS['pagenow'] ?? '', $screens, true);

	if (!$is_login) {
		$server_data = $_SERVER;
		foreach (array('SCRIPT_NAME', 'PHP_SELF', 'REQUEST_URI') as $key) {

			if (empty($server_data[$key])) {
				continue;
			}

			$path = sanitize_text_field(wp_unslash($server_data[$key]));
			$path = explode('?', $path, 2)[0];

			if (in_array(wp_basename($path), $screens, true)) {
				$is_login = true;
				break;
			}
		}
	}

	return (bool) apply_filters('clonable_is_login_page', $is_login);
}

function clonable_init_plugin() {
	try {
		$clonable_plugin = new Bootstrap(CLONABLE_NAME, CLONABLE_VERSION);
		add_action('wp_head', array($clonable_plugin, 'verification'), 1);
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while initializing plug-in: {$exception->getMessage()}");
		return;
	}

	try {
		$allowed_hosts_service = new AllowedHostsService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting allowed hosts: {$exception->getMessage()}");
	}

	try {
		$language_tag_service = new LanguageTagService();
		add_action('wp_head', array($language_tag_service, 'clonable_echo_language_tags'), 5);

		$urlTranslator = new UrlTranslator();

		// Clear-cache button (Settings tab)
		add_action('admin_init', array(UrlTranslator::class, 'handle_clear_cache_request'));

		$should_fetch_public_key = get_option('clonable_enable_new_translation_api_enabled', 'on') !== 'on';
		if ($should_fetch_public_key) {
			// Use cron-safe wrapper: a failed key refresh is now catched and logged > not fatal.
			add_action('clonable_public_key_cron_hook', array($urlTranslator, 'refresh_public_key_cron'), 10, 1);

			// Schedule cronjob for public key if it doesn't exist yet
			if (wp_next_scheduled('clonable_public_key_cron_hook', array(true)) === false) {
				wp_schedule_event(time(), 'daily', 'clonable_public_key_cron_hook', array(true));
			}
		}
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while setting up language tags: {$exception->getMessage()}");
	}

	try {
		// Add language switcher hook
		$language_switcher_service = new LanguageSwitcherService();

		// if periodic syncing is enabled in clonable settings, schedule the sync service
		if (get_option('clonable_periodic_syncing_enabled', 'off') === 'on') {
			// Schedule periodic sync if not already scheduled. This ensures that the language switcher has up-to-date information about the clones and their languages.
			add_action('clonable_periodic_sync', array((new SyncService()), 'sync_site'), 10, 0);
			if (wp_next_scheduled('clonable_periodic_sync', array(true)) === false) {
				wp_schedule_event(time(), 'weekly', 'clonable_periodic_sync', array(true));
			}
		}
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while setting up LanguageSwitcherService: {$exception->getMessage()}");
	}

	try {
		// Constructor automatically fixes the initialisation of the subfolders
		$subfolder_service = new SubfolderService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while setting up Clonable subfolders: {$exception->getMessage()}");
	}

	try {
		$include_exclusions = get_option('clonable_exclusions_enabled', 'on') === 'on';
		if ($include_exclusions) {
			$taxonomy_module  = new TaxonomyModule();  // registers the exclusion taxonomy and terms.
			$exclusion_module = new ExclusionModule(); // applies exclusion filters to any post type.
		}
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while setting up exclusion modules: {$exception->getMessage()}");
	}

	try {
		// Instantiate all the services that are used for different kind of WooCommerce functionalities.
		$woocommerce_service = new ClonableWooCommerceService();
		add_action(
			'before_woocommerce_init',
			function () {
				if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
				}
			}
		);
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error while setting up WooCommerce modules: {$exception->getMessage()}");
	}

	try {
		$email_translations_service = new EmailTranslationsService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting up email translations: {$exception->getMessage()}");
	}

	try {
		$locale_service = new LocaleService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting locale: {$exception->getMessage()}");
	}

	try {
		$search_engine_service = new SearchEngineService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting up search engine translations: {$exception->getMessage()}");
	}

	try {
		$short_code_service = new ShortCodeService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting the Clonable shortcodes: {$exception->getMessage()}");
	}

	try {
		$multi_currency_service = new MultiCurrencyService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error setting the Multi currency settings: {$exception->getMessage()}");
	}

	try {
		$cache_service = new CacheService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error handling cache service: {$exception->getMessage()}");
	}

	try {
		if (!function_exists('clonable_current_domain')) {
			function clonable_current_domain(): string {
				$domain = ClonableConfig::current_clonable_domain();
				if ($domain === ClonableConfig::ORIGINAL_SHOP) {
					return $_SERVER['HTTP_HOST'] ?? ''; // return the standard host
				}
				return $domain;
			}
		}
	} catch (\Throwable $exception) {
		error_log("Could not setup global Clonable functions: {$exception->getMessage()}");
	}

	try {
		$admin_ui_service = new AdminUIService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error handling admin UI service: {$exception->getMessage()}");
	}

	try {
		$support_chat_service = new SupportChatService();
	} catch (\Throwable $exception) {
		error_log("[Clonable] Error handling support chat service: {$exception->getMessage()}");
	}
}
