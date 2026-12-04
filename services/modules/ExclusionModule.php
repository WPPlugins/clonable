<?php

namespace Clonable\Services\Modules;

use Clonable\Helpers\Html;
use Clonable\Objects\ClonableConfig;
use Clonable\Objects\ExcludedProductTerm;
use Clonable\Traits\PluginCheck;
use Clonable\Enums\PostExclusionMethod;
use Clonable\Services\MigrationService;
use WP_Query;

defined('ABSPATH') || exit;

class ExclusionModule {

	use PluginCheck;

	/** Page caches skip requests carrying this cookie. */
	private const EXCLUSION_COOKIE = 'clonable_excluded';

	public function __construct() {
		add_action('init', [$this, 'init']);

		// Must be registered whenever WP Rocket rebuilds its config.
		add_filter('rocket_cache_reject_cookies', [$this, 'add_wp_rocket_exclusion_cookie']);

		// Existing installs: re-register the cookie with the fixed updaters.
		MigrationService::instance()->register_migration([$this, 'sync_cache_plugin_exclusion_cookies'], '2.14.0');
	}

	public function init() {
		$disable_exclusions = get_option('clonable_disable_exclusions', 'off') === 'on';

		if (is_admin()) {
			// If it's an admin page, then render the checkboxes for the tables, and do not apply the filter.
			// If we did apply the filter, some of the items could be invisible for admins.

			add_action('update_option_clonable_exclusion_enabled_post_types', [$this, 'sync_cache_plugin_exclusion_cookies'], 10, 2);

			if ($disable_exclusions) {
				return;
			}

			add_action('admin_enqueue_scripts', [$this, 'queue_clonable_admin_scripts']);

			$site = ClonableConfig::get_site();

			if ($site == null) {
				return;
			}

			$clones = ClonableConfig::get_clones();
			if (!empty($clones)) {
				new ExcludedProductTerm($site->get_id(), $site->get_locale());
				foreach ($clones as $clone) {
					// Each clone corresponds to an excluded term.
					new ExcludedProductTerm($clone['id'], $clone['lang_code']);
				}
			}
		} else {

			// if exclusions are disabled, then do not apply any of the filters or actions related to exclusions, this will make all items visible on all clones, and is useful for users who want to manage exclusions manually with a custom taxonomy or other method.
			if (filter_var($disable_exclusions, FILTER_VALIDATE_BOOLEAN)) {
				return;
			}

			// get the exclusion method selected in the settings, and apply the corresponding filters and actions.
			$exclusion_method = get_option('clonable_exclusion_method', 'redirect_home');

			// if it's a frontend page, then apply the custom taxonomy filter.
			add_action('pre_get_posts', [$this, 'apply_exclusion_taxonomy_filter'], 16);
			$method = PostExclusionMethod::tryFrom($exclusion_method);

			if ($method) {
				$method->hook($this);
			}

			// users expect menu items to be hidden when the corresponding posts are excluded in a specific language, so filter them from traditional and block menu's
			add_filter('wp_nav_menu_objects', [$this, 'filter_traditional_menu_items'], 10, 2);
			// if block navigation links are used, then filter those for excluded posts as well
			add_filter('render_block_core/navigation-link', [$this, 'filter_block_editor_menu_items'], 10, 3);

			// future improvement: also filter links to excluded items from the post content
			// add_filter('the_content', [$this, 'filter_excluded_links']);

			add_filter('woocommerce_product_is_visible', [$this, 'item_visibility_filter'], 10, 2);
			add_action('wp', [$this, 'preventExcludedUrlPageCaching'], 1);
		}
	}

	/**
	 * Registers the exclusion cookie with active page cache plugins.
	 * Runs when the enabled post types change, and once after a plugin update.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function sync_cache_plugin_exclusion_cookies($old_value = null, $new_value = null) {
		// Only run when at least one post type has exclusions enabled
		$enabled_post_types = $new_value ?? get_option('clonable_exclusion_enabled_post_types', []);
		if (empty($enabled_post_types)) {
			return;
		}

		$updaters = [
			'update_wpo_exclusion_cookie'              => $this->wpo_installed(),
			'update_wp_rocket_exclusion_cookie'        => $this->wp_rocket_installed(),
			'update_wp_super_cache_exclusion_cookie'   => $this->wp_super_cache_installed(),
			'update_w3_total_cache_exclusion_cookie'   => $this->w3_total_cache_installed(),
			'update_lightspeed_cache_exclusion_cookie' => $this->lightspeed_cache_installed(),
		];

		foreach ($updaters as $method => $installed) {
			if (!$installed) {
				continue;
			}

			// Third-party APIs: one failing cache must not block the others.
			try {
				$this->$method();
			} catch (\Throwable $throwable) {
				if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
					error_log("[Clonable] {$method} failed: {$throwable->getMessage()}");
				}
			}
		}
	}

	/**
	 * Adds the css scripts that are used on the WooCommerce pages.
	 *
	 * @return void
	 */
	public function queue_clonable_admin_scripts() {
		Html::flags();
		Html::include_css('clonable-woocommerce.css', CLONABLE_VERSION);
	}

	private function get_current_id() {
		$current_domain = ClonableConfig::current_clonable_domain();
		$site           = ClonableConfig::get_site();

		if ($current_domain === ClonableConfig::ORIGINAL_SHOP && !empty($site)) {
			// assume we are on the original site.
			return strtolower($site->get_id());
		}

		// Normalise the trailing slash on both sides: the live subfolder header
		// (e.g. "/fi" vs "/fi/") and the stored subfolder_clone can differ in their
		// trailing slash, which would break a strict === comparison.
		$current_domain = rtrim($current_domain, '/');

		foreach (ClonableConfig::get_clones() as $clone) {
			$clone_domain = rtrim($clone['domain'] . ($clone['subfolder_clone'] ?? ''), '/');
			if ($clone_domain === $current_domain) {
				return strtolower($clone['id']);
			}
		}
		return null;
	}

	/**
	 * Adds the clone's exclusion clause to the tax_query query var.
	 *
	 * @param WP_Query $query
	 * @return void
	 * @link https://developer.wordpress.org/reference/classes/wp_query/get/
	 * @link https://developer.wordpress.org/reference/classes/wp_query/set/
	 */
	public function apply_exclusion_taxonomy_filter($query) {
		if (!$query instanceof WP_Query) {
			return;
		}

		$current_id = $this->get_current_id();
		if ($current_id == null) {
			return;
		}

		$tax_query = $query->get('tax_query');
		$tax_query = is_array($tax_query) ? $tax_query : [];

		// Vars copied from an already filtered query
		if (in_array(ClonableConfig::EXCLUSION_TAXONOMY, array_column($tax_query, 'taxonomy'), true)) {
			return;
		}

		// term is equal to the clone or site id with the taxonomy prefix
		$exclusion = [
			'taxonomy' => ClonableConfig::EXCLUSION_TAXONOMY,
			'field'    => 'slug',
			'terms'    => sprintf(ClonableConfig::EXCLUSION_QUERY_ID, $current_id),
			'operator' => 'NOT IN',
		];

		// OR group: appending would widen results, so nest it.
		$relation = ($tax_query['relation'] ?? 'AND');
		if (is_string($relation) && strtoupper($relation) === 'OR') {
			$tax_query = [
				'relation' => 'AND',
				$tax_query,
				$exclusion,
			];
		} else {
			$tax_query[] = $exclusion;
		}

		$query->set('tax_query', $tax_query);
	}

	/**
	 * Add redirect logic to product pages, this will ensure that excluded products are
	 * not visited incidentally by a specific permalink or wierd filter.
	 *
	 * @return void
	 */
	public function item_exclusion_homepage_redirect() {
		if (!is_singular()) {
			return;
		}

		$exclusion_enabled_post_types = ClonableConfig::get_exclusion_enabled_post_types();
		$current_post_id              = get_the_ID();
		// before actually visiting an item, check if it's not excluded
		if (in_array(get_post_type($current_post_id), $exclusion_enabled_post_types)) {
			// if the product is not available for a clone, then redirect to the home page;
			// if you're on a subfolder, then the redirect will send you to the base subfolder
			if ($this->post_is_excluded($current_post_id)) {
				// make sure the redirect is not cached
				header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
				wp_safe_redirect('/', 302, 'WordPress - Clonable');
				exit();
			}
		}
	}

	/** Redirects excluded items to the same page on the original site if it exists, otherwise applies the homepage redirect.
	 *
	 * @return void
	 *  @see https://developer.wordpress.org/reference/functions/nocache_headers/
	 *  @see https://developer.wordpress.org/reference/functions/status_header/
	 *  @see https://developer.wordpress.org/reference/functions/get_query_template/
	 *  @see https://developer.wordpress.org/reference/functions/is_singular/
	 *  @see https://developer.wordpress.org/reference/functions/get_the_ID/
	 *  @see https://developer.wordpress.org/reference/functions/get_post_type/
	 *  @see https://developer.wordpress.org/reference/functions/wp_safe_redirect/
	 *  @see https://developer.wordpress.org/reference/functions/get_permalink/
	 */
	public function item_exclusion_return_404() {
		if (!is_singular()) {
			return;
		}

		$exclusion_enabled_post_types = ClonableConfig::get_exclusion_enabled_post_types();
		$current_post_id              = get_the_ID();

		if (in_array(get_post_type($current_post_id), $exclusion_enabled_post_types)) {
			if ($this->post_is_excluded($current_post_id)) {
				global $wp_query;
				$wp_query->set_404();
				status_header(404);
				nocache_headers();
				header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
				include get_query_template('404');
				exit();
			}
		}
	}

	/**
	 * Hides excluded products from WooCommerce product listings.
	 *
	 * @see woocommerce_product_is_visible
	 */
	public function item_visibility_filter(bool $visible, int $id): bool {
		if ($this->post_is_excluded($id)) {
			return false;
		}
		return $visible;
	}

	/* this function filters out excluded items from the traditional WordPress menu, this is needed because otherwise excluded items could still be visible in the menu and cause confusion for users. */
	public function filter_traditional_menu_items(array $items, $args): array {
		foreach ($items as $key => $item) {
			if ($this->post_is_excluded( (int) $item->object_id)) {
				unset($items[$key]);
			}
		}

		return $items;
	}

	/* this function filters out excluded items from WordPress block navigation menus */
	public function filter_block_editor_menu_items(string $block_content, array $block, $instance): string {
		// link items that contain a custom URL are not covered by the exclusion filter, because they can be used for custom links in the menu. Only items that link to existing posts are filtered.
		$post_id = $block['attrs']['id'] ?? null;
		// Custom URL links won't have this attr at all
		if ($post_id === null) {
			return $block_content;
		}

		if ($this->post_is_excluded( (int) $post_id)) {
			return '';
		}

		return $block_content;
	}

	public function post_is_excluded(int $post_id): bool {
		$current_id = $this->get_current_id();
		if ($current_id === null) {
			return false;
		}

		$term           = sprintf(ClonableConfig::EXCLUSION_QUERY_ID, strtolower($current_id));
		$excluded_terms = get_the_terms($post_id, ClonableConfig::EXCLUSION_TAXONOMY);
		// false = no terms; WP_Error = taxonomy missing or filtered by another plugin.
		if (!is_array($excluded_terms)) {
			return false;
		}

		return in_array($term, array_column($excluded_terms, 'slug'), true);
	}

	/*
	* This function tries to exlude excluded pages from caching, by sending the appropriate headers. This is needed because otherwise, if an excluded page gets cached, it could be served to users and cause confusion. This is a complex topic because of the wide variety of caching plugins and their different ways of handling caching, so this function is a best effort to try to prevent caching of excluded pages, but it cannot be guaranteed to work in all cases.
	*/
	public function preventExcludedUrlPageCaching() {
		if (isset($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER']) && !empty($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'])) {
			$path = $_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'];
		} else {
			$path = '/';
		}

		// Clear the cookie on every frontend request where it exists
		// If we are in a subfolder clone, then set the cookie for that specific path, this will allow caching plugins to exclude the page from caching based on the cookie and path.

		if (isset($_COOKIE[self::EXCLUSION_COOKIE])) {
			setcookie(
				self::EXCLUSION_COOKIE,
				'',
				[
					'expires'  => time() - 3600,
					'path'     => $path,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
		}

		if (!is_singular()) {
			return;
		}

		$current_post_id              = get_the_ID();
		$exclusion_enabled_post_types = ClonableConfig::get_exclusion_enabled_post_types();

		if (!in_array(get_post_type($current_post_id), $exclusion_enabled_post_types)) {
			return;
		}

		if ($this->post_is_excluded($current_post_id)) {

			if (!defined('DONOTCACHEPAGE')) {
				define('DONOTCACHEPAGE', true);
			}

			setcookie(
				self::EXCLUSION_COOKIE,
				'1',
				[
					'expires'  => time() + 60,
					'path'     => $path,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				]
			);
		}
	}

	/**
	 * WP-Optimize serves from its config file, not the option. update() writes both.
	 * Always writes: earlier versions only updated the option.
	 */
	public function update_wpo_exclusion_cookie() {
		if (!class_exists('WPO_Cache_Config')) {
			return;
		}

		$cache_config = \WPO_Cache_Config::instance();
		$config       = $cache_config->get();
		$cookies      = is_array($config['cache_exception_cookies'] ?? null) ? $config['cache_exception_cookies'] : [];

		if (!in_array(self::EXCLUSION_COOKIE, $cookies, true)) {
			$cookies[] = self::EXCLUSION_COOKIE;
		}

		$config['cache_exception_cookies'] = $cookies;
		// true: page cache off (no config file yet) = don't create one.
		$cache_config->update($config, true);
	}

	/**
	 * WP Rocket: cookie comes in via add_wp_rocket_exclusion_cookie(); rebuild config + .htaccess.
	 * Also removes the cookie from cache_query_strings, where earlier versions wrongly put it.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/update_option/
	 */
	public function update_wp_rocket_exclusion_cookie() {
		$settings      = get_option('wp_rocket_settings');
		$query_strings = is_array($settings['cache_query_strings'] ?? null) ? $settings['cache_query_strings'] : [];

		if (in_array(self::EXCLUSION_COOKIE, $query_strings, true)) {
			$settings['cache_query_strings'] = array_values(array_diff($query_strings, [self::EXCLUSION_COOKIE]));
			update_option('wp_rocket_settings', $settings);
		}

		if (function_exists('rocket_generate_config_file')) {
			rocket_generate_config_file();
		}
		if (function_exists('flush_rocket_htaccess')) {
			flush_rocket_htaccess();
		}
	}

	/**
	 * Filter: add the exclusion cookie to WP Rocket's rejected cookies.
	 *
	 * @param mixed $cookies Rejected cookies.
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function add_wp_rocket_exclusion_cookie($cookies): array {
		$cookies = (array) $cookies;

		if (!empty(get_option('clonable_exclusion_enabled_post_types', []))) {
			$cookies[] = self::EXCLUSION_COOKIE;
		}

		return $cookies;
	}

	/**
	 * WP Super Cache reads $wpsc_rejected_cookies (newer versions), only when storing a page.
	 */
	public function update_wp_super_cache_exclusion_cookie() {
		global $wp_cache_config_file, $wpsc_rejected_cookies;

		if (!function_exists('wp_cache_setting') || empty($wp_cache_config_file)) {
			return;
		}

		$rejected = is_array($wpsc_rejected_cookies) ? $wpsc_rejected_cookies : [];

		if (in_array(self::EXCLUSION_COOKIE, $rejected, true)) {
			return;
		}

		$rejected[] = self::EXCLUSION_COOKIE;
		wp_cache_setting('wpsc_rejected_cookies', $rejected);
	}

	/**
	 * W3 Total Cache checks rejected cookies when serving.
	 * Disk: Enhanced rewrite rules are regenerated by W3TC itself, not here.
	 */
	public function update_w3_total_cache_exclusion_cookie() {
		if (!class_exists('W3TC\Config')) {
			return;
		}

		$config   = new \W3TC\Config();
		$rejected = $config->get_array('pgcache.reject.cookie');

		if (in_array(self::EXCLUSION_COOKIE, $rejected, true)) {
			return;
		}

		$rejected[] = self::EXCLUSION_COOKIE;
		$config->set('pgcache.reject.cookie', $rejected);
		$config->save();
	}

	/**
	 * LiteSpeed Cache 3.0+. update_confs() also rewrites .htaccess, so the server skips its cache too.
	 */
	public function update_lightspeed_cache_exclusion_cookie() {
		if (!class_exists('\LiteSpeed\Conf') || !class_exists('\LiteSpeed\Base')) {
			return;
		}

		$conf     = \LiteSpeed\Conf::cls();
		$rejected = (array) $conf->conf(\LiteSpeed\Base::O_CACHE_EXC_COOKIES);

		if (in_array(self::EXCLUSION_COOKIE, $rejected, true)) {
			return;
		}

		$rejected[] = self::EXCLUSION_COOKIE;
		$conf->update_confs([\LiteSpeed\Base::O_CACHE_EXC_COOKIES => $rejected]);
	}
}
