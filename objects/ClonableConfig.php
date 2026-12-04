<?php

namespace Clonable\Objects;

use Clonable\Models\Site;

defined('ABSPATH') || exit;

/**
 * Class with constants and function that are used throughout
 * the entire plugin.
 */
class ClonableConfig {

	public const EXCLUSION_QUERY_ID = 'clonable-excluded-%s';
	public const EXCLUSION_TAXONOMY = 'clonable_excluded';


	public const UT_API_ENDPOINT = 'ut.api.clonable.net';
	public const GOCAPI_ENDPOINT = 'api.clonable.net/v2';

	public const SERVER_IP        = '89.41.171.180';
	public const SERVER_IPV6      = '2a01:7c8:e001:d9:0:0:0:e778';
	public const CP_API_ENDPOINT  = 'api.clonable.net';
	public const MODULES_ENDPOINT = 'modules.clonable.net';
	public const ORIGINAL_SHOP    = 'original';

	/**
	 * Return the Clonable clones from the WordPress option.
	 *
	 * @return array
	 */
	public static function get_clones() {
		$site = self::get_site();
		if (empty($site)) {
			return [];
		}
		return $site->get_clones();
	}

	/**
	 * Host of the legacy URL-translation API.
	 */
	public static function get_ut_api_endpoint() {
		return self::UT_API_ENDPOINT;
	}

	/**
	 * Host of the new URL-translation API (resolve-bulk).
	 */
	public static function get_gocapi_endpoint(): string {
		return self::GOCAPI_ENDPOINT;
	}

	/**
	 * Retrieves the Clonable site from the WordPress option.
	 * Non-array option: no site.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @return Site|null
	 */
	public static function get_site() {
		$response = get_option('clonable_site');
		if (empty($response) || !is_array($response)) {
			return null;
		}
		return new Site($response);
	}

	/**
	 * Gets the current clone domain including subfolder.
	 * This value is unique per clone.
	 *
	 * @return string returns the value of ClonableConfig::ORIGINAL_SHOP for the original site,
	 * or return the domain + subfolder for the clone.
	 */
	public static function current_clonable_domain() {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$server_data = $_SERVER;
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$domain = ($server_data['HTTP_CLONABLE_CLONE_DOMAIN'] ?? null);
		if (empty($domain)) {
			// return a static string when it's the original shop.
			// allows for easier checks in different places.
			return self::ORIGINAL_SHOP;
		}
		$subfolder = ($server_data['HTTP_CLONABLE_CLONE_SUBFOLDER'] ?? '');
		// each clone is uniquely identified by their domain in combination with subfolder.
		return $domain . $subfolder;
	}

	/**
	 * Clone ID for the current request: proxy headers, else host.
	 * Null on the source site or when unsure.
	 *
	 * @return string|null
	 */
	public static function get_clone_id_by_current_url(): ?string {
		$site   = self::get_site();
		$clones = $site ? $site->get_clones() : [];
		if (empty($clones)) {
			return null;
		}

		$site_domain       = str_replace('www.', '', trim( (string) ($site->get_all_props()['domain'] ?? '')));
		$current_subfolder = trim($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'] ?? '', '/');

		// Strip www. consistently
		$clonable_clone_domain = $_SERVER['HTTP_CLONABLE_CLONE_DOMAIN'] ?? null;
		if (!empty($clonable_clone_domain)) {
			$sanitized_host = str_replace('www.', '', trim($clonable_clone_domain));
		} else {
			$host_header    = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''));
			$sanitized_host = str_replace('www.', '', parse_url('https://' . trim($host_header), PHP_URL_HOST) ?? trim($host_header));
		}

		// collect all clones whose domain matches (strip www. too).
		$domain_matches = [];
		foreach ($clones as $clone) {
			if (str_replace('www.', '', trim($clone['domain'])) === $sanitized_host) {
				$domain_matches[] = $clone;
			}
		}

		if (empty($domain_matches)) {
			return null;
		}

		// When no subfolder is active, return the first non-subfolder clone directly.
		if (empty($current_subfolder)) {
			foreach ($domain_matches as $clone) {
				if (!self::is_subfolder_clone($clone, $site_domain)) {
					return $clone['id'];
				}
			}
		}

		// Disambiguate by subfolder; remember the main clone as a fallback.
		$main_domain_clone = null;
		foreach ($domain_matches as $clone) {
			if (self::is_subfolder_clone($clone, $site_domain)) {
				// No subfolder header: not on a subfolder clone, whatever its subfolder value.
				if ($current_subfolder !== '' && trim( (string) ($clone['subfolder_clone'] ?? ''), '/') === $current_subfolder) {
					return $clone['id'];
				}
			} else {
				$main_domain_clone = $clone;
			}
		}

		// No subfolder matched — return the main (non-subfolder) clone for this domain.
		return $main_domain_clone['id'] ?? null;
	}

	/**
	 * Subfolder clone: flagged, or on the source domain (no clone lives on the source root).
	 * Same rule as Site::get_subfolders(), www. stripped like the host match.
	 *
	 * @param array  $clone       Clone data from the clonable_site option.
	 * @param string $site_domain Source domain without www., '' when unknown.
	 * @return bool
	 */
	private static function is_subfolder_clone(array $clone, string $site_domain): bool {
		if (!empty($clone['is_subfolder_clone'])) {
			return true;
		}

		return $site_domain !== '' && str_replace('www.', '', trim( (string) ($clone['domain'] ?? ''))) === $site_domain;
	}

	public static function get_exclusion_enabled_post_types() {
		$exclusion_enabled_post_types = get_option('clonable_exclusion_enabled_post_types', array());
		return $exclusion_enabled_post_types;
	}

	/**
	 * Excluded lang-codes (lowercase, '-') for the current post. Shared by tags + switcher.
	 *
	 * @return array<int, string>
	 * @link https://developer.wordpress.org/reference/functions/is_singular/
	 * @link https://developer.wordpress.org/reference/functions/get_the_ID/
	 * @link https://developer.wordpress.org/reference/functions/get_the_terms/
	 * @link https://developer.wordpress.org/reference/functions/is_wp_error/
	 */
	public static function get_excluded_lang_codes_for_current_post(): array {
		if (!is_singular()) {
			return [];
		}

		$terms = get_the_terms(get_the_ID(), self::EXCLUSION_TAXONOMY);
		if (empty($terms) || is_wp_error($terms)) {
			return [];
		}

		$slugs = array_column($terms, 'slug');
		$site  = self::get_site();
		if (!$site) {
			return [];
		}

		$excluded = [];
		foreach ($site->get_clones() as $clone) {
			$slug = sprintf(self::EXCLUSION_QUERY_ID, strtolower($clone['id']));
			if (in_array($slug, $slugs, true)) {
				$excluded[] = strtolower(str_replace('_', '-', $clone['lang_code']));
			}
		}

		return $excluded;
	}
}
