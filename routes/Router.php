<?php

namespace Clonable\Routes;

use Clonable\Controllers\MultiCurrencyController;
use Clonable\Controllers\SettingController;
use Clonable\Controllers\LandingPageController;
use Clonable\Controllers\LanguageSwitcherController;
use Clonable\Controllers\LanguageTagController;
use Clonable\Controllers\WooCommerceController;
use Clonable\Controllers\DashboardController;
use Clonable\Controllers\EmailTranslationsController;
use Clonable\Controllers\ExclusionsController;
use Clonable\Controllers\SearchEngineController;
use Clonable\Enums\PageType;
use Clonable\Enums\Route;
use Clonable\MiddlewareHandler;
use Clonable\Traits\PluginCheck;

/**
 * Class that contains all the available tabs/routes for the Clonable plugin
 */
class Router {

	use PluginCheck;

	/** Handles the middlewares. @var MiddlewareHandler $middleware_handler */
	private $middleware_handler;

	/**
	 * Keep this private, routes should not be modified by any other class.
	 *
	 * @var array[] associative array with all the routes
	 */
	private $routes;

	public function __construct($middleware_handler) {
		$this->middleware_handler = $middleware_handler;
		$this->setup();
	}

	/**
	 * Initiates the routes of the application.
	 * Can also be used the re-initiate the routes after some settings have been saved.
	 *
	 * @return void sets internal parameters
	 */
	public function setup($reset_middleware = false) {
		if ($reset_middleware) {
			// resets cached values in concrete middleware classes
			$this->middleware_handler->set_concrete_classes();
		}

		$this->routes = self::route_definitions();
	}

	/**
	 * Definition of all routes.
	 * Single source of truth for route metadata.
	 *
	 * @return array[] associative array with all the routes
	 */
	private static function route_definitions(): array {
		/**
		 * Key is used as the identifier/slug of the tab
		 * name is the name of the tab
		 * controller is a Controller class name
		 */
		$routes = [
			Route::Setup->value => [
				'name'       => 'Clonable Landing Page',
				'controller' => LandingPageController::class,
				'type'       => PageType::FullPage,
			],
		];

		$routes[Route::Dashboard->value] = [
			'name'       => 'Dashboard',
			'controller' => DashboardController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth'],
		];

		// these settings only are available when a site id is present.
		// this can either be achieved by creating or connecting a site.
		$routes[Route::LanguageTag->value] = [
			'name'       => 'Language Tags',
			'controller' => LanguageTagController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth', 'cloned_site'],
		];

		$routes[Route::LanguageSwitcher->value] = [
			'name'       => 'Language Switcher',
			'controller' => LanguageSwitcherController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth', 'cloned_site'],
			'sections'   => [
				'general'   => 'General',
				'styling'   => 'Styling',
				'floating'  => 'Floating widget',
				'languages' => 'Languages',
			],
		];

		// only add analytics route for WooCommerce clones
		$routes[Route::Woocommerce->value] = [
			'name'       => 'WooCommerce',
			'controller' => WooCommerceController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth', 'cloned_site', 'woocommerce'],
		];

		// only add analytics route for WooCommerce clones
		$routes[Route::MultiCurrency->value] = [
			'name'       => 'Multi-Currency',
			'controller' => MultiCurrencyController::class,
			'icon'       => 'dashicons-money-alt',
			'type'       => PageType::Tab,
			'middleware' => ['auth', 'cloned_site', 'woocommerce'],
		];

		// email translations tab
		$routes[Route::EmailTranslations->value] = [
			'name'       => 'Email Translations',
			'controller' => EmailTranslationsController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth', 'cloned_site'],
		];

		$routes[Route::Exclusions->value] = [
			'name'       => 'Post Exclusions',
			'controller' => ExclusionsController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth'],
		];

		$routes[Route::Search->value] = [
			'name'       => 'Multilingual Search',
			'controller' => SearchEngineController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth'],
			'icon'       => 'dashicons-search',
			'sections'   => [
				'general'  => 'General',
				'styling'  => 'Styling',
				'advanced' => 'Advanced',
			],
		];

		$routes[Route::Settings->value] = [
			'name'       => 'Settings',
			'controller' => SettingController::class,
			'type'       => PageType::Tab,
			'middleware' => ['auth'],
		];

		return $routes;
	}

	/**
	 * Determines whether the route belonging to the given tab slug is flagged as beta.
	 *
	 * @param string|null $tab the tab slug (route value), typically from the request.
	 * @return bool true when the route exists and has 'beta' set to true.
	 */
	public static function is_beta(?string $tab): bool {
		if ($tab === null || $tab === '') {
			return false;
		}

		return (self::route_definitions()[$tab]['beta'] ?? false) === true;
	}

	public function default_route(): Route {
		if (!$this->api_key_set()) {
			return Route::Setup;
		} else {
			return Route::Dashboard;
		}
	}

	/**
	 * Getter for the routes
	 *
	 * @return array[] all custom clonable tab routes
	 */
	public function get_routes() {
		return $this->routes;
	}

	public function get_tabs(): array {
		return array_filter(
			$this->routes,
			function ($route) {
				return $route['type'] === PageType::Tab;
			}
		);
	}

	private function api_key_set() {
		$api_key = get_option('clonable_api_key');
		if (!$api_key) {
			return false;
		}

		if (!preg_match('/^clonable_[a-z0-9]{8}_[a-z0-9]{24}$/', $api_key)) {
			return false;
		}

		return true;
	}
}
