<?php

namespace Clonable\Services;

use Clonable\Objects\ClonableConfig;
use Clonable\Traits\PluginCheck;

defined('ABSPATH') or die();

/**
 * Add caching support for caching plugins.
 *
 * Currently supported plugins:
 * - WP Super Cache
 * - WP Rocket (WpRocketCacheService, registered in clonable-wp.php)
 */
class CacheService {

	use PluginCheck;

	public function __construct() {
		if ($this->wp_super_cache_installed()) {
			// this filter works only for subfolder clones and only with 'late init' situation
			add_filter('supercache_filename_str', [$this, 'wp_super_cache']);
		}

		add_filter('wp_headers', [$this, 'add_vary_header']);
		add_action('template_redirect', [$this, 'skip_cache_for_unknown_clone']);
	}

	/**
	 * Clone headers not matching a known clone (spoofed): don't cache, else each value adds a cache variant.
	 * Debug log shows the headers: real clone traffic here = key derivation mismatch.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/template_redirect/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 */
	public function skip_cache_for_unknown_clone(): void {
		if (defined('DONOTCACHEPAGE')) {
			return;
		}

		$key = clonable_clone_cache_key($_SERVER);
		if ($key === '' || self::is_known_clone_key($key, ClonableConfig::get_clones())) {
			return;
		}

		define('DONOTCACHEPAGE', true);

		if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
			$domain    = sanitize_text_field(wp_unslash(($_SERVER['HTTP_CLONABLE_CLONE_DOMAIN'] ?? '')));
			$subfolder = sanitize_text_field(wp_unslash(($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'] ?? '')));
			error_log("[Clonable] Unknown clone headers, page not cached: domain '{$domain}', subfolder '{$subfolder}'");
		}
	}

	/**
	 * Key belongs to a configured clone (domain + subfolder for subfolder clones).
	 *
	 * @param string $key    clonable_clone_cache_key() of the request.
	 * @param array  $clones Clones from ClonableConfig::get_clones().
	 */
	public static function is_known_clone_key(string $key, array $clones): bool {
		foreach ($clones as $clone) {
			$clone_key = clonable_clone_cache_key(
				[
					'HTTP_CLONABLE_CLONE_DOMAIN'    => ($clone['domain'] ?? ''),
					'HTTP_CLONABLE_CLONE_SUBFOLDER' => (!empty($clone['is_subfolder_clone']) ? ($clone['subfolder_clone'] ?? '') : ''),
				]
			);
			if ($clone_key === $key) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sets Vary so HTTP caches that respect 'Vary' (like: Varnish, nginx `fastcgi_cache`/`proxy_cache`) will vary per clone domain and subfolder.
	 * Filter, not an action: the return value must be the header array.
	 *
	 * @param $headers array header array from WP::send_headers()
	 * @return array header array with Vary added
	 *
	 * @link https://developer.wordpress.org/reference/hooks/wp_headers/
	 */
	public function add_vary_header($headers) {
		if (!is_array($headers)) {
			$headers = [];
		}

		$vary = 'Clonable-Clone-Domain, Clonable-Clone-Subfolder';
		// Don't wipe an existing Vary set by another plugin.
		$headers['Vary'] = empty($headers['Vary']) ? $vary : $headers['Vary'] . ', ' . $vary;

		return $headers;
	}

	public function wp_super_cache($cache_key) {
		if (isset($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'])) {
			$normalized = mb_strtolower(str_replace('/', '', $_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER']));
			$cache_key  = $cache_key . '-' . $normalized;
		}
		return $cache_key;
	}
}
