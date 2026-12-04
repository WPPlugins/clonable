<?php

namespace Clonable\Helpers;

use Clonable\Objects\ClonableConfig;
use Clonable\Objects\Notification;
use Exception;
use Throwable;

/**
 * Translates URLs (such as language-tag and language-switcher hrefs) to their
 * clone equivalents via the Clonable URL translation API, with caching and debouncing.
 */
class UrlTranslator {

	/** Prefix of every translation transient. */
	private const TRANSLATION_TRANSIENT_PREFIX = 'clonable_url_translations_';

	/** Cache version in every transient key. Clear button bumps it. */
	private const CACHE_VERSION_OPTION = 'clonable_ut_cache_version';

	/** Clear-cache query-arg + nonce action. */
	private const CLEAR_CACHE_ACTION = 'clear_clonable_ut_cache';

	/** "Cache cleared" notice flag. */
	private const CLEAR_CACHE_NOTICE = 'clonable_ut_cache_cleared_notice';

	/**
	 * Default log filename (plugin root), used when logging is enabled without a custom name.
	 *
	 * New-API traffic logging is OPT-IN (off by default). Enable it in wp-config.php:
	 *   define('UT_API_LOG_FILE', true);            // log to clonable-ut-api.txt
	 *   define('UT_API_LOG_FILE', 'my-log.txt');    // log to a custom filename
	 *   // (undefined or false = disabled)
	 */
	private const DEFAULT_LOG_FILE = 'clonable-api.txt';

	/** Per-request memo: original => translated. Dedupes all call-sites. */
	private static array $request_memo = [];

	/**
	 * Clear-cache request. Hooked on admin_init.
	 *
	 * @link https://developer.wordpress.org/reference/functions/current_user_can/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/wp_verify_nonce/
	 * @link https://developer.wordpress.org/reference/functions/set_transient/
	 * @link https://developer.wordpress.org/reference/functions/wp_safe_redirect/
	 * @link https://developer.wordpress.org/reference/functions/remove_query_arg/
	 */
	public static function handle_clear_cache_request(): void {
		if (!isset($_GET[self::CLEAR_CACHE_ACTION])) {
			return;
		}

		if (!current_user_can('manage_options')) {
			return;
		}

		$nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
		if (!wp_verify_nonce($nonce, self::CLEAR_CACHE_ACTION)) {
			return;
		}

		self::clonable_clear_translation_cache();

		wp_safe_redirect(remove_query_arg([self::CLEAR_CACHE_ACTION, '_wpnonce']));
		Notification::add_notification(esc_html__('Clonable URL translation cache cleared.', 'clonable'), 'success');
		exit;
	}

	/**
	 * Show queued "cache cleared" notice. Hooked on admin_notices.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_transient/
	 * @link https://developer.wordpress.org/reference/functions/delete_transient/
	 * @link https://developer.wordpress.org/reference/functions/esc_html_e/
	 */
	public static function render_clear_cache_notice(): void {
		if (!get_transient(self::CLEAR_CACHE_NOTICE)) {
			return;
		}
		delete_transient(self::CLEAR_CACHE_NOTICE);
		?>
		<div class="notice notice-success is-dismissible">
			<p><?php esc_html_e('Clonable URL translation cache cleared.', 'clonable'); ?></p>
		</div>
		<?php
	}

	/**
	 * Nonce-protected clear-cache URL for the current page.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_nonce_url/
	 * @link https://developer.wordpress.org/reference/functions/add_query_arg/
	 */
	public static function clear_cache_url(): string {
		return wp_nonce_url(
			add_query_arg(self::CLEAR_CACHE_ACTION, '1'),
			self::CLEAR_CACHE_ACTION
		);
	}

	/**
	 * Invalidate translation transients + reset debounce counter.
	 * Version bump orphans every older key, also in an external object cache: no wp_cache_flush(),
	 * that would wipe the whole object cache of the site. Orphans expire on their own (max 25 h).
	 * Rows in wp_options go right away.
	 *
	 * @return int Option rows removed (0 with external object cache).
	 * @see \wpdb::esc_like()
	 * @see \wpdb::prepare()
	 * @see \wpdb::query()
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/update_option/
	 */
	public static function clonable_clear_translation_cache(): int {
		global $wpdb;

		// Autoloaded: reading the version costs no query per request.
		update_option(self::CACHE_VERSION_OPTION, (int) get_option(self::CACHE_VERSION_OPTION, 0) + 1, true);

		$value_like   = $wpdb->esc_like('_transient_' . self::TRANSLATION_TRANSIENT_PREFIX) . '%';
		$timeout_like = $wpdb->esc_like('_transient_timeout_' . self::TRANSLATION_TRANSIENT_PREFIX) . '%';

		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$value_like,
				$timeout_like
			)
		);

		// Full request rate again.
		update_option('clonable_debounce_counter', 0);

		return $deleted;
	}

	/**
	 * Translate hrefs. Per-request memo => tags + switcher share one batch.
	 *
	 * @param array<int, array{o: string, r?: string}> $urls
	 * @return array<int, array{o: string, r: string}>
	 */
	public static function clonable_translate_hrefs($urls) {
		if (!is_array($urls) || $urls === []) {
			return $urls;
		}

		// Only un-memoised URLs hit the API.
		$unknown = [];
		foreach ($urls as $item) {
			$original = $item['o'] ?? null;
			if ($original !== null && !array_key_exists($original, self::$request_memo)) {
				$unknown[$original] = $item; // keyed: dedupe batch
			}
		}

		if ($unknown !== []) {
			$resolved = self::resolve_uncached_hrefs(array_values($unknown));
			foreach ($resolved as $pair) {
				if (isset($pair['o'])) {
					self::$request_memo[$pair['o']] = $pair['r'] ?? $pair['o'];
				}
			}
			// Fallback identity => no repeat fetch this request.
			foreach ($unknown as $original => $item) {
				if (!array_key_exists($original, self::$request_memo)) {
					self::$request_memo[$original] = $item['r'] ?? $original;
				}
			}
		}

		// Rebuild in original order.
		$output = [];
		foreach ($urls as $item) {
			$original = $item['o'] ?? '';
			$output[] = [
				'o' => $original,
				'r' => self::$request_memo[$original] ?? ($item['r'] ?? $original),
			];
		}

		return $output;
	}

	/**
	 * Resolve un-memoised URLs: transient cache + debounce + API.
	 *
	 * @param array<int, array{o: string, r?: string}> $urls
	 * @return array<int, array{o: string, r: string}>
	 * @link https://developer.wordpress.org/reference/functions/get_transient/
	 * @link https://developer.wordpress.org/reference/functions/set_transient/
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	private static function resolve_uncached_hrefs($urls) {
		try {
			$transient_key   = self::translation_transient_key($urls);
			$cached_response = get_transient($transient_key);

			// check if cache is empty/expired, or random cache refresh chance hits,
			// if one of these conditions fulfills, the cache gets filled with new data
			if ($cached_response === false) {
				$debounce_counter = intval(get_option('clonable_debounce_counter', 0));
				// if debounceCounter is null or 0, then there were no error requests, and you shouldn't debounce
				if ($debounce_counter !== 0) {
					$sample          = 100; // default 9/100
					$sample         -= $debounce_counter; // subtract debounceCounter from request chance percentage
					$should_debounce = rand(1, $sample);
					if ($should_debounce < 9) { // default debounce rate of 9% with a sample=100 and a maximum of 90% with sample=10
						return $urls;
					}
				}
				$cached_response = self::clonable_get_translated_urls($urls);
				if (empty($cached_response)) {
					self::clonable_handle_debounce_counter(true);
					return $urls;
				} else {
					$jitter = rand(1, 3600);
					set_transient($transient_key, $cached_response, (86400 + $jitter));
					self::clonable_handle_debounce_counter(false);
				}
			}
			return $cached_response;
		} catch (Throwable $e) {
			// increase the debounceCounter when an error occurs during the url translation
			self::clonable_handle_debounce_counter(true);
			return $urls;
		}
	}

	/**
	 * Transient key for a URL batch, cache version included.
	 * Version 0 (never cleared) keeps the key format from before versioning: no cold cache after the update.
	 *
	 * @param array<int, array{o: string, r?: string}> $urls URL batch, as sent to the API.
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/add_option/
	 */
	private static function translation_transient_key(array $urls): string {
		$version = get_option(self::CACHE_VERSION_OPTION);
		if ($version === false) {
			// Autoloaded: a missing option would cost a query on every request.
			add_option(self::CACHE_VERSION_OPTION, 0, '', true);
			$version = 0;
		}

		$version = (int) $version;
		$prefix  = self::TRANSLATION_TRANSIENT_PREFIX . ($version > 0 ? $version . '_' : '');

		return $prefix . substr(hash('sha256', json_encode($urls)), 0, 16);
	}

	private static function clonable_handle_debounce_counter($increment) {
		$debounce_counter = get_option('clonable_debounce_counter');
		if ($debounce_counter === false) {
			add_option('clonable_debounce_counter', 0);
			$debounce_counter = 0;
		} else {
			$debounce_counter = intval($debounce_counter);
		}

		if ($increment) {
			// maximum decrease amount of 90, so request are not completely impossible
			// this will result in a maximum debounce chance of 9/10
			if ($debounce_counter < 90) {
				// Add one (to prevent being stuck at 0) and multiply by 1.2, this reaches 90 in about 16 steps
				$debounce_counter = min(90, (int) round(($debounce_counter + 1) * 1.2));
				update_option('clonable_debounce_counter', $debounce_counter);
			}
		} else {
			if ($debounce_counter <= 0) {
				return;
			}
			if ($debounce_counter <= 1) { // if debounceCounter = 1, set it to 0 instead of dividing it by 2
				$debounce_counter = 0;
			} else {
				$debounce_counter = (int) round($debounce_counter / 2);
			}
			update_option('clonable_debounce_counter', $debounce_counter);
		}
	}

	/**
	 * Retrieve the translations for the given language tags.
	 *
	 * @param array $tags
	 * @return mixed
	 * @throws Exception
	 */
	public static function clonable_get_translated_urls($tags) {
		// make sure only the url are send to the url translation api
		$urls = [];
		foreach ($tags as $tag) {
			$urls[] = $tag['o'];
		}

		// If the new URL translation API is enabled, use it. It targets a different
		// endpoint. Handled by a dedicated method that returns early.
		if (get_option('clonable_enable_new_translation_api_enabled', 'on') === 'on') {
			return self::clonable_resolve_urls_new_api($urls);
		}

		$curl = curl_init();
		curl_setopt_array(
			$curl,
			[
				CURLOPT_URL               => 'http://' . ClonableConfig::get_ut_api_endpoint() . '/bulk',
				CURLOPT_POST              => true,
				CURLOPT_POSTFIELDS        => json_encode($urls),
				CURLOPT_RETURNTRANSFER    => true,
				CURLOPT_TIMEOUT_MS        => 800,
				CURLOPT_CONNECTTIMEOUT_MS => 200,
				CURLOPT_USERAGENT         => 'Clonable Wordpress ' . CLONABLE_VERSION . ' (curl)',
			]
		);

		$headers = [];
		curl_setopt(
			$curl,
			CURLOPT_HEADERFUNCTION,
			function ($curl, $header) use (&$headers) {
				$length = strlen($header);
				$header = explode(':', $header, 2);
				if (count($header) < 2) {
					return $length;
				}

				$headers[strtolower(trim($header[0]))][] = trim($header[1]);

				return $length;
			}
		);

		// retrieve body from curl request
		$response = curl_exec($curl);

		if ($response !== false) {
			curl_close($curl); // make sure to close the request
			// you need to manually strip the header from the body response

			// retrieve and decode the x-signature header
			if (empty($headers['x-signature'][0])) {
				throw new Exception('Missing x-signature header in response from Clonable API while translating URLS.');
			}
			$signature  = base64_decode($headers['x-signature'][0]);
			$public_key = self::clonable_get_public_key();

			// Fix corrupt public key
			if (Functions::str_starts_with($public_key, 'HTTP/')) {
				$public_key = self::clonable_get_public_key(true);
			}

			$ok = openssl_verify($response, $signature, $public_key, OPENSSL_ALGO_SHA256);
			if ($ok === 1) { // if verification is successful, return the result
				return json_decode($response, true);
			} else { // else return the original request
				throw new Exception('Failed to verify response from Clonable API while translating URLS.');
			}
		} else {
			$error = curl_error($curl);
			curl_close($curl);
			throw new Exception("Failed to fetch url translations from Clonable API: $error");
		}
	}

	/** Log path in plugin root */
	private static function api_log_path(): string {
		return dirname(__DIR__) . DIRECTORY_SEPARATOR . self::log_filename();
	}

	/** Effective log filename, or false when disabled. See UT_API_LOG_FILE on DEFAULT_LOG_FILE. */
	private static function log_filename() {
		if (!defined('UT_API_LOG_FILE')) {
			return false;
		}
		$value = \UT_API_LOG_FILE;
		return $value === true ? self::DEFAULT_LOG_FILE : $value;
	}

	/** Logging is on unless the effective filename is false or EMPTY. */
	private static function is_ut_api_logging_enabled(): bool {
		$file = self::log_filename();
		return is_string($file) && $file !== '';
	}

	/**
	 * Append a REQUEST/RESPONSE entry to the log. Never throws.
	 *
	 * @param array<string, mixed> $data
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 */
	private static function log_api_exchange(string $direction, array $data): void {
		// Off: nothing to write.
		if (!self::is_ut_api_logging_enabled()) {
			return;
		}

		$path = self::api_log_path();

		self::ensure_log_guard(dirname($path));

		$line = sprintf("[%s] %s %s\n", gmdate('Y-m-d H:i:s'), $direction, wp_json_encode($data));
		@file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
	}

	/** Apache guard so the log isn't web-served. No-op on nginx. */
	private static function ensure_log_guard(string $dir): void {
		$htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
		if (is_file($htaccess)) {
			return;
		}
		@file_put_contents($htaccess, '<Files "' . self::log_filename() . "\">\n  Require all denied\n</Files>\n");
	}

	/**
	 * Resolve URLs using the new bulk URL translation API.
	 *
	 * @param string[] $urls Original URLs to resolve.
	 * @return array<int, array{o: string, r: string}>
	 * @throws Exception When the request fails or the response cannot be parsed.
	 */
	private static function clonable_resolve_urls_new_api(array $urls): array {
		$payload = [
			'urls' => array_map(
				function ($url) {
					return ['url' => $url];
				},
				array_values($urls)
			),
		];

		$endpoint = 'https://' . ClonableConfig::get_gocapi_endpoint() . '/url-translations/resolve-bulk';

		self::log_api_exchange(
			'REQUEST',
			[
				'endpoint' => $endpoint,
				'payload'  => $payload,
			]
		);

		$curl = curl_init();
		curl_setopt_array(
			$curl,
			[
				CURLOPT_URL               => $endpoint,
				CURLOPT_POST              => true,
				CURLOPT_POSTFIELDS        => json_encode($payload),
				CURLOPT_RETURNTRANSFER    => true,
				CURLOPT_TIMEOUT_MS        => 2500,
				CURLOPT_CONNECTTIMEOUT_MS => 1500,
				CURLOPT_HTTPHEADER        => [
					'Content-Type: application/json',
					'Accept: application/json',
					// 'Authorization: Bearer ' . $api_key,
				],
				CURLOPT_USERAGENT         => 'Clonable Wordpress ' . CLONABLE_VERSION . ' (curl)',
			]
		);

		$response = curl_exec($curl);
		$errno    = curl_errno($curl);
		$error    = curl_error($curl);
		$status   = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
		curl_close($curl);

		self::log_api_exchange(
			'RESPONSE',
			[
				'status' => $status,
				'errno'  => $errno,
				'error'  => $error,
				'body'   => is_string($response) ? $response : null,
			]
		);

		if ($response === false || $errno !== 0) {
			error_log("Clonable v2 URL translation: transport error ($errno): $error");
			throw new Exception("Failed to fetch url translations from Clonable API: $error");
		}

		if ($status !== 200) {
			$body = trim( (string) $response);
			error_log("Clonable v2 URL translation: HTTP $status. API response: " . ($body !== '' ? $body : '(empty body)'));
			throw new Exception("Clonable URL translation API returned HTTP $status.");
		}

		$decoded = json_decode($response, true);
		if (!is_array($decoded)) {
			$snippet = substr( (string) $response, 0, 500);
			error_log("Clonable v2 URL translation: invalid JSON response. Body: $snippet");
			throw new Exception('Invalid response from Clonable URL translation API.');
		}

		if (isset($decoded['original'], $decoded['translation'])) {
			$items = [$decoded];
		} elseif (isset($decoded['urls']) && is_array($decoded['urls'])) {
			$items = $decoded['urls'];
		} else {
			$items = $decoded;
		}

		// The response 'original' field is the ORIGINAL-SITE URL, not the input URL
		// (all clone inputs of one page share it), so items cannot be keyed on it.
		// The API returns one item per input URL in input order: match by position.
		$items  = array_values($items);
		$inputs = array_values($urls);
		if (count($items) !== count($inputs)) {
			error_log('Clonable v2 URL translation: item count mismatch (sent ' . count($inputs) . ', received ' . count($items) . ').');
			return [];
		}

		$translations = [];
		$usable       = 0;
		foreach ($inputs as $index => $url) {
			$item       = $items[$index];
			$translated = (is_array($item) && !empty($item['translation'])) ? (string) $item['translation'] : '';
			if ($translated !== '') {
				++$usable;
			}
			$translations[] = [
				'o' => $url,
				'r' => ($translated !== '') ? $translated : $url,
			];
		}

		// No usable translations at all: return [] so the caller debounces; flags a contract mismatch.
		if ($usable === 0) {
			error_log("Clonable v2 URL translation: no usable 'translation' fields in response.");
			return [];
		}

		return $translations;
	}

	public static function clonable_get_full_url($site) {
		$domain = $site->domain;

		// Use fallback '/' for original site data, since there is no notion of subfolders there
		$original_subfolder = ($site->original_subfolder ?? '/');
		$clone_subfolder    = ($site->clone_subfolder ?? '/');

		if (empty($_SERVER)) {
			return $domain;
		}
		$server_data = wp_unslash($_SERVER);
		if (!isset($server_data['REQUEST_URI'])) {
			return $domain;
		}

		$url_parts = parse_url($server_data['REQUEST_URI']);
		$path      = $url_parts['path'] ?? '';

		// Check whether the language tag ends with an / when not on the homepage
		if (!($path === '' || $path === '/') && !Functions::str_ends_with($clone_subfolder, '/')) {
			$clone_subfolder .= '/';
		}

		// Swap subfolder if necessary
		if (Functions::str_starts_with($path, $original_subfolder)) {
			$path = substr($path, strlen($original_subfolder));
			$path = $clone_subfolder . $path;
		}

		return "https://$domain$path";
	}

	/**
	 * Gets the public openssl key for the url translation api
	 *
	 * @throws Exception
	 */
	public static function clonable_get_public_key($reset = false) {
		$public_key = get_option('clonable_public_key');
		if ($public_key === false || $reset) { // check if the public key is set
			$curl = curl_init();
			curl_setopt_array(
				$curl,
				[
					CURLOPT_URL            => 'https://' . ClonableConfig::get_ut_api_endpoint() . '/public-key',
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => array('Accept: text/plain'),
					CURLOPT_TIMEOUT        => 5,
					CURLOPT_USERAGENT      => 'Clonable Wordpress ' . CLONABLE_VERSION . ' (curl)',
				]
			);
			// retrieve body from curl request
			$public_key = curl_exec($curl);
			if ($public_key === false) {
				$error = curl_error($curl);
				curl_close($curl);
				throw new Exception($error);
			}

			curl_close($curl);
			update_option('clonable_public_key', $public_key, true);
		}

		return $public_key;
	}

	/**
	 * Cron entry point for refreshing the public key. Unlike clonable_get_public_key(),
	 * Cached key stays in place until next run.
	 */
	public static function refresh_public_key_cron(): void {
		try {
			self::clonable_get_public_key(true);
		} catch (Throwable $e) {
			error_log('Clonable public key cron: refresh failed: ' . $e->getMessage());
		}
	}
}
