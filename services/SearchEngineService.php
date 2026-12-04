<?php

namespace Clonable\Services;

use WP_REST_Request;
use WP_REST_Response;
use Clonable\Traits\PluginCheck;
use Clonable\Helpers\Functions;
use Clonable\Objects\ClonableConfig;
use Clonable\Services\Modules\PriceAdjustmentModule;

class SearchEngineService {

	use PluginCheck;

	/** Cache key for the untranslated main-site index. */
	private const SOURCE_KEY = 'source';

	/** Response header telling the Clonable proxy to pass the body through untranslated. */
	private const NO_TRANSLATE_HEADER = 'X-Clonable-No-Translate';

	/** Response header asking the client to post the proxy-translated body back for caching. */
	private const CAPTURE_HEADER = 'X-Clonable-Capture';

	/** Posts per index-build batch (fetched + written to disk). */
	private const INDEX_BATCH_SIZE = 100;

	/** Posts per index part: option (Search > Advanced), then filter clonable_search_part_size. */
	public const PART_SIZE        = 300;
	public const PART_SIZE_MIN    = 50;
	public const PART_SIZE_MAX    = 1000;
	public const PART_SIZE_OPTION = 'clonable_search_part_size';

	/** Current source build: ['build' => string, 'parts' => int]. */
	private const INDEX_STATE_OPTION = 'clonable_search_index_state';

	/** Part layout headers. */
	private const PARTS_HEADER = 'X-Clonable-Search-Parts';
	private const BUILD_HEADER = 'X-Clonable-Search-Build';

	/** Stampede lock: one index build at a time. */
	private const BUILD_LOCK_TRANSIENT = 'clonable_search_build_lock';

	/** Cooldown: no build retry after memory abort. */
	private const BUILD_COOLDOWN_TRANSIENT = 'clonable_search_build_cooldown';

	/** Cron hook that keeps the source index warm, off the request path. */
	private const PREWARM_HOOK = 'clonable_search_prewarm';

	/** Args of the one-off prewarm: daily event has none, so both can be scheduled. */
	private const PREWARM_NOW_ARGS = ['now'];

	/** Index route, relative to site root. */
	private const INDEX_ROUTE_PATH = 'wp-json/clonable/v1/search';

	/** Capture route, relative to site root. */
	private const CAPTURE_ROUTE_PATH = self::INDEX_ROUTE_PATH . '/cache';

	/** Option change here = all cached index files stale. */
	private const INDEX_SHAPING_OPTIONS = [
		'clonable_search_enabled_post_types',
		'clonable_search_translation_included_items',
		'clonable_search_translation_excluded_items',
		'clonable_search_enabled_taxonomies',
		'clonable_search_add_all_meta',
	];

	/**
	 * Panel id counter.
	 *
	 * @var int
	 */
	private static int $expandable_widget_count = 0;

	private SearchIndexCache $cache;
	private SearchIndexMerger $merger;

	/**
	 * Register the REST endpoints, asset enqueue and shortcode.
	 *
	 * @link https://developer.wordpress.org/plugins/hooks/actions/
	 * @link https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/
	 * @link https://developer.wordpress.org/plugins/hooks/actions/wp_enqueue_scripts/
	 */
	public function __construct() {
		// Index-shaping option change → flush all cached files (source + clones).
		// update_option_{option} fires on real change only. Hooked before
		// enabled-check: saves while feature off invalidate too.
		foreach (self::INDEX_SHAPING_OPTIONS as $option) {
			add_action(
				"update_option_{$option}",
				static function (): void {
					(new SearchIndexCache())->flush();
					delete_transient(self::BUILD_COOLDOWN_TRANSIENT);

					// Rebuild in the background instead of billing the next visitor
					self::schedule_prewarm_now();
				}
			);
		}

		// Part size change → new build, translations stay. First save adds the option.
		add_action(
			'add_option_' . self::PART_SIZE_OPTION,
			static function ($option, $value): void {
				self::part_size_changed(self::PART_SIZE, $value);
			},
			10,
			2
		);
		add_action(
			'update_option_' . self::PART_SIZE_OPTION,
			static function ($old_value, $value): void {
				self::part_size_changed($old_value, $value);
			},
			10,
			2
		);

		if (!$this->is_search_engine_enabled()) {
			// Feature switched off: drop the prewarm cron, its callback is not
			// registered below any more. Self-limiting, the check goes false after one run.
			if (wp_next_scheduled(self::PREWARM_HOOK)) {
				wp_unschedule_hook(self::PREWARM_HOOK);
			}

			return;
		}

		$this->cache  = new SearchIndexCache();
		$this->merger = new SearchIndexMerger();

		// Subfolder clone: serve cached index before the proxy request.
		add_action('clonable_before_page_translation', array($this, 'serve_subfolder_index'), 10, 2);

		// Subfolder clone: store the capture POST here, never via the gateway.
		add_action('clonable_before_page_translation', array($this, 'store_subfolder_capture'), 10, 2);

		add_action(
			'rest_api_init',
			function () {
				// Read endpoint: serves the cached (translated or source) index.
				register_rest_route(
					'clonable/v1',
					'search',
					array(
						'methods'             => 'GET',
						'callback'            => [$this, 'clonable_search_endpoint'],
						'permission_callback' => '__return_true',
					)
				);

				// Capture endpoint: stores the proxy-translated index posted back by a clone visitor.
				// This should only work when cache search results setting is enabled
				register_rest_route(
					'clonable/v1',
					'search/cache',
					array(
						'methods'             => 'POST',
						'callback'            => [$this, 'store_clone_cache'],
						'permission_callback' => '__return_true',
					)
				);
			}
		);

		// include search engine related assets on the front-end
		add_action('init', array($this, 'clear_search_cache_by_qs'));
		add_action('init', array($this, 'show_search_cache'));

		add_action('admin_init', array($this, 'set_clonable_search_defaults'));

		add_action('wp_enqueue_scripts', array($this, 'clonable_include_search_assets'));
		add_shortcode('clonable_search_widget', array($this, 'clonable_search_widget'));

		// Keep the source index warm
		add_action(self::PREWARM_HOOK, array($this, 'prewarm_source_index'));
		if (!wp_next_scheduled(self::PREWARM_HOOK)) {
			wp_schedule_event(time() + MINUTE_IN_SECONDS, 'daily', self::PREWARM_HOOK);
		}
	}

	/**
	 * Cron: build source index when missing or expiring within a day.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_schedule_event/
	 */
	public function prewarm_source_index(): void {
		$state = $this->fresh_index_state();

		// Part 1 = oldest file of a build, expires first.
		if ($state !== null && !$this->cache->expires_within(SearchIndexCache::part_key(self::SOURCE_KEY, $state['build'], 1), DAY_IN_SECONDS)) {
			return;
		}

		$error_payload = $this->buildSourceIndexFile();
		if ($error_payload !== null) {
			$this->logSearchDebug('prewarm skipped: ' . ($error_payload['clonable_search']['error'] ?? 'unknown reason'));
		}
	}


	public function set_clonable_search_defaults() {
		// if these options do not exist yet while search is enabled, set these default values to prevent confusion
		add_option('clonable_search_enabled_post_types', array('page'));
		add_option('clonable_search_results_enabled_fields', array('title', 'description'));
	}

	/**
	 * Cache key for the current request: the clone's target language (e.g. 'de'), or
	 * the source key on the untranslated main site.
	 *
	 * Keying on language (not clone id) lets all clones of the same language share one
	 * cached index — one translation round warms them all. Region variants ('de-AT',
	 * 'nl_BE') collapse onto the primary subtag, since the translated text is identical
	 * per language; region-specific data (currency, prices) lives in the source skeleton.
	 */
	private function current_cache_key(): string {
		$caching_enabled = $this->is_search_caching_enabled();
		$is_clone        = Functions::is_clone();

		if (!$caching_enabled || !$is_clone) {
			return self::SOURCE_KEY;
		}

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$language = self::language_key( (string) ($_SERVER['HTTP_CLONABLE_TARGET_LANGUAGE'] ?? ''));

		return $language === '' ? self::SOURCE_KEY : $language;
	}

	/**
	 * Language cache key: 'de-AT' / 'nl_BE' / 'FI' → 'de' / 'nl' / 'fi'.
	 *
	 * @param string $raw Language tag or locale.
	 */
	public static function language_key(string $raw): string {
		$raw = strtolower(trim($raw));
		if ($raw === '') {
			return '';
		}

		$language = strtok(strtr($raw, '_', '-'), '-');

		return $language === false ? '' : $language;
	}

	/**
	 * Delete every cached index file. Source rebuilds in the background; each clone's
	 * file is re-captured from the proxy on the next visit.
	 */
	public function clear_clonable_search_cache(): void {
		$this->cache->flush();

		// Manual flush = explicit rebuild request → lift build cooldown.
		delete_transient(self::BUILD_COOLDOWN_TRANSIENT);

		self::schedule_prewarm_now();
	}

	/**
	 * One-off source rebuild in the background, at the next cron run.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_next_scheduled/
	 * @link https://developer.wordpress.org/reference/functions/wp_schedule_single_event/
	 */
	private static function schedule_prewarm_now(): void {
		if (!wp_next_scheduled(self::PREWARM_HOOK, self::PREWARM_NOW_ARGS)) {
			wp_schedule_single_event(time(), self::PREWARM_HOOK, self::PREWARM_NOW_ARGS);
		}
	}

	/**
	 * Stored part size option as valid size, else default.
	 *
	 * @link https://www.php.net/manual/en/function.filter-var.php
	 * @param mixed $raw Option value.
	 */
	public static function configured_part_size($raw): int {
		$size = filter_var(
			$raw,
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => self::PART_SIZE_MIN,
					'max_range' => self::PART_SIZE_MAX,
				],
			]
		);

		return $size === false ? self::PART_SIZE : $size;
	}

	/**
	 * Other part size: drop index state, prewarm builds new parts. Full translated files stay.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/add_option_option/
	 * @link https://developer.wordpress.org/reference/hooks/update_option_option/
	 * @link https://developer.wordpress.org/reference/functions/delete_option/
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 */
	private static function part_size_changed($old_value, $value): void {
		if (self::configured_part_size($old_value) === self::configured_part_size($value)) {
			return;
		}

		delete_option(self::INDEX_STATE_OPTION);
		self::schedule_prewarm_now();
	}

	/**
	 * Flush the cache via a nonce-protected ?clear_clonable_search_cache query arg.
	 *
	 * @link https://developer.wordpress.org/reference/functions/current_user_can/
	 * @link https://developer.wordpress.org/reference/functions/wp_verify_nonce/
	 * @link https://developer.wordpress.org/reference/functions/wp_safe_redirect/
	 * @link https://developer.wordpress.org/reference/functions/remove_query_arg/
	 */
	public function clear_search_cache_by_qs() {
		if (isset($_GET['clear_clonable_search_cache']) &&
			current_user_can('manage_options') &&
			wp_verify_nonce(
				sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')),
				'clear_clonable_search_cache'
			)
		) {
			$this->clear_clonable_search_cache();
			wp_safe_redirect(remove_query_arg(['clear_clonable_search_cache', '_wpnonce']));
			exit;
		}
	}

	/**
	 * Dump the current cache entry via ?show_search_cache (admins only).
	 *
	 * @link https://developer.wordpress.org/reference/functions/current_user_can/
	 */
	public function show_search_cache() {
		if (!isset($_GET['show_search_cache']) || !current_user_can('manage_options')) {
			return;
		}

		// Stream raw JSON, no decode: file can be huge, must not hit memory limit.
		// Open before any output → missing file = clean 'null', never partial bytes.
		$handle = $this->cache->open_read($this->current_cache_key());

		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		header('Content-Type: application/json; charset=' . get_option('blog_charset'));

		if ($handle === null) {
			echo 'null';
		} else {
			fpassthru($handle);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose($handle);
		}
		exit();
	}


	/**
	 * Whether the search engine feature is enabled.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function is_search_engine_enabled(): bool {
		return get_option('clonable_search_translation_enabled', 'off') === 'on';
	}

	/*
	* Whether search caching is enabled.
	*/
	public function is_search_caching_enabled(): bool {
		if (!Functions::is_clone()) {
			// when on the main site (not on a clone), search caching should allways be enabled
			return true;
		}
		return get_option('clonable_search_cache_enabled', 'off') === 'on';
	}

	/**
	 * Whether the widget should be restricted to clone sites only.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function search_only_on_clones(): bool {
		return get_option('clonable_search_only_on_clones', 'off') === 'on';
	}

	/**
	 * Expandable mode on?
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function is_expandable_widget_enabled(): bool {
		return get_option('clonable_search_widget_expandable', 'off') === 'on';
	}

	/**
	 * Enqueue front-end search assets (styles, fuse.js and clonable-search.js).
	 * Skipped on the main site when the widget is clones-only: nothing to drive.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_enqueue_script/
	 * @link https://developer.wordpress.org/reference/functions/wp_enqueue_style/
	 * @link https://developer.wordpress.org/reference/functions/wp_localize_script/
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function clonable_include_search_assets() {
		if ($this->search_only_on_clones() && !Functions::is_clone()) {
			return;
		}

		$expandable_style_deps = [];

		if (get_option('clonable_search_widget_disable_default_styles', 'off') !== 'on') {

			// Custom stylesheet when enabled and present, otherwise the default.
			$base_handle = '';
			if (get_option('clonable_search_widget_enable_custom_styles', 'off') == 'on') {
				if (file_exists(dirname(__DIR__, 1) . '/assets/css/clonable-search_mod.css')) {
					wp_enqueue_style(
						'clonable-search-mod-css',
						CLONABLE_URL . 'assets/css/clonable-search_mod.css',
						[],
						self::asset_version('assets/css/clonable-search_mod.css')
					);
					$base_handle = 'clonable-search-mod-css';
				}
			} else {
				wp_enqueue_style(
					'clonable-search-css',
					CLONABLE_URL . 'assets/css/clonable-search.css',
					[],
					self::asset_version('assets/css/clonable-search.css')
				);
				$base_handle = 'clonable-search-css';
			}

			wp_enqueue_style(
				'clonable-search-icon-css',
				CLONABLE_URL . 'assets/css/clonable-search-icon.css',
				$base_handle ? [$base_handle] : [],
				self::asset_version('assets/css/clonable-search-icon.css')
			);

			$expandable_style_deps = ['clonable-search-icon-css'];
		}

		if ($this->is_expandable_widget_enabled()) {
			wp_enqueue_style(
				'clonable-search-expandable-css',
				CLONABLE_URL . 'assets/css/clonable-search-expandable.css',
				$expandable_style_deps,
				self::asset_version('assets/css/clonable-search-expandable.css')
			);

			wp_enqueue_script(
				'clonable-search-expandable',
				CLONABLE_URL . 'assets/js/clonable-search-expandable.js',
				[],
				self::asset_version('assets/js/clonable-search-expandable.js'),
				true
			);
		}

		wp_enqueue_script(
			'fuse',
			CLONABLE_URL . 'assets/js/fuse.js',
			[],
			self::asset_version('assets/js/fuse.js'),
			true
		);
		wp_enqueue_script(
			'clonable-search',
			CLONABLE_URL . 'assets/js/clonable-search.js',
			['fuse'],
			self::asset_version('assets/js/clonable-search.js'),
			true
		);

		// Subfolder clones (e.g. /fi) are served under a path prefix the index URLs
		// (origin-relative) don't carry. Pass it to the client so result hrefs point
		// at the clone, not the clone root. Per-request — never baked into the cache.
		// Price factor rides along for the same reason: index is shared per language,
		// so the clone percentage (and its rounding) is applied client-side, not baked in.
		wp_localize_script(
			'clonable-search',
			'clonableSearch',
			[
				'basePath'      => $this->current_clone_base_path(),
				'priceFactor'   => PriceAdjustmentModule::current_factor(),
				'priceRounding' => PriceAdjustmentModule::current_rounding(),
				'directIndex'   => $this->direct_index_url(),
			]
		);
	}

	/**
	 * Site-relative path prefix for the current subfolder clone (e.g. '/fi'), or ''
	 * for the main site and domain clones. Resolved per request from proxy headers.
	 */
	private function current_clone_base_path(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$subfolder = sanitize_text_field(wp_unslash($_SERVER['HTTP_CLONABLE_CLONE_SUBFOLDER'] ?? ''));
		$subfolder = trim($subfolder, '/');

		return $subfolder === '' ? '' : '/' . $subfolder;
	}

	/**
	 * Subdomain clone: base64 URL of its cached translated index on the main site, else ''.
	 * Base64: proxy rewrites plain main-site URLs to the clone domain.
	 *
	 * @link https://developer.wordpress.org/reference/functions/rest_url/
	 * @link https://developer.wordpress.org/reference/functions/add_query_arg/
	 */
	private function direct_index_url(): string {
		if (!Functions::is_clone() || $this->current_clone_base_path() !== '' || get_option('clonable_search_cache_enabled', 'off') !== 'on') {
			return '';
		}

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$language = self::language_key( (string) ($_SERVER['HTTP_CLONABLE_TARGET_LANGUAGE'] ?? ''));
		if ($language === '') {
			return '';
		}

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode(add_query_arg('lang', $language, rest_url('clonable/v1/search')));
	}

	/**
	 * Asset ?ver: plugin version + file mtime, so a changed file busts browser and CDN caches.
	 *
	 * @link https://www.php.net/manual/en/function.filemtime.php
	 * @param string $relative Path below the plugin root.
	 */
	private static function asset_version(string $relative): string {
		$path  = dirname(__DIR__) . '/' . $relative;
		$mtime = is_file($path) ? filemtime($path) : false;

		return $mtime ? CLONABLE_VERSION . '.' . $mtime : CLONABLE_VERSION;
	}

	/**
	 * Subfolder clone: serve cached translated index without proxy. Returns = proxy goes on.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @param mixed $request_path Path + query, e.g. '/fi/wp-json/clonable/v1/search?parts=1'.
	 * @param mixed $subfolder    Matched Site::get_subfolders() entry.
	 */
	public function serve_subfolder_index($request_path, $subfolder = null): void {
		if (!is_string($request_path) || !is_array($subfolder)) {
			return;
		}

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
			return;
		}

		if (!self::is_subfolder_index_request($request_path, (string) ($subfolder['subfolder_clone'] ?? ''))) {
			return;
		}

		// Direct option read: no proxy headers yet.
		if (get_option('clonable_search_cache_enabled', 'off') !== 'on') {
			return;
		}

		$language = self::language_key( (string) ($subfolder['lang_code'] ?? ''));
		if ($language === '') {
			return;
		}

		$this->streamCacheFile($language, self::NO_TRANSLATE_HEADER); // Exits on success.
	}

	/**
	 * Whole-index GET (no ?part=N) below this subfolder?
	 *
	 * @param string $request_path Path + query.
	 * @param string $subfolder    Subfolder, e.g. '/fi/'.
	 */
	public static function is_subfolder_index_request(string $request_path, string $subfolder): bool {
		if (self::subfolder_route($request_path, $subfolder) !== self::INDEX_ROUTE_PATH) {
			return false;
		}

		parse_str(explode('?', $request_path, 2)[1] ?? '', $query);
		$part = $query['part'] ?? '0';

		return is_scalar($part) && (int) $part === 0;
	}

	/**
	 * Capture path (whole index or part) below this subfolder?
	 *
	 * @param string $request_path Path + query.
	 * @param string $subfolder    Subfolder, e.g. '/fi/'.
	 */
	public static function is_subfolder_capture_request(string $request_path, string $subfolder): bool {
		return self::subfolder_route($request_path, $subfolder) === self::CAPTURE_ROUTE_PATH;
	}

	/**
	 * Route below subfolder, slashes trimmed: '/fi/wp-json/x/?a=1' → 'wp-json/x'.
	 * Null = empty subfolder or path not below it.
	 *
	 * @param string $request_path Path + query.
	 * @param string $subfolder    Subfolder, e.g. '/fi/'.
	 */
	private static function subfolder_route(string $request_path, string $subfolder): ?string {
		$prefix = rtrim($subfolder, '/');
		if ($prefix === '') {
			return null;
		}

		$path = explode('?', $request_path, 2)[0];
		if (strpos($path, $prefix . '/') !== 0) {
			return null;
		}

		return trim(substr($path, strlen($prefix)), '/');
	}

	/**
	 * Subfolder clone: store capture POST here, then exit. Skips gateway hop, which
	 * refused these POSTs (nginx 400) so cache never filled. Returns = proxy goes on.
	 *
	 * @param mixed $request_path Path + query, e.g. '/fi/wp-json/clonable/v1/search/cache?part=1&build=b'.
	 * @param mixed $subfolder    Matched Site::get_subfolders() entry.
	 */
	public function store_subfolder_capture($request_path, $subfolder = null): void {
		$response = $this->subfolder_capture_response($request_path, $subfolder);
		if ($response === null) {
			return;
		}

		$this->send_json_response($response); // Exits.
	}

	/**
	 * Local capture answer; null = not ours, proxy goes on. Key = lang_code, same key
	 * serve_subfolder_index() reads. Runs on plugins_loaded: never rebuilds source
	 * (post types not registered yet).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/classes/wp_rest_request/
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 * @link https://developer.wordpress.org/reference/functions/absint/
	 * @param mixed $request_path Path + query.
	 * @param mixed $subfolder    Matched Site::get_subfolders() entry.
	 */
	public function subfolder_capture_response($request_path, $subfolder = null): ?WP_REST_Response {
		if (!is_string($request_path) || !is_array($subfolder)) {
			return null;
		}

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			return null;
		}

		if (!self::is_subfolder_capture_request($request_path, (string) ($subfolder['subfolder_clone'] ?? ''))) {
			return null;
		}

		$language = self::language_key( (string) ($subfolder['lang_code'] ?? ''));
		if ($language === '' || $language === self::SOURCE_KEY) {
			return null;
		}

		// Direct option read: no proxy headers, is_search_caching_enabled() would see main site.
		if (get_option('clonable_search_cache_enabled', 'off') !== 'on') {
			return $this->capture_refused('cache_disabled', 403);
		}

		parse_str(explode('?', $request_path, 2)[1] ?? '', $query);

		$request = new WP_REST_Request('POST', '/clonable/v1/search/cache');
		$request->set_query_params($query);
		$request->set_header('content-type', sanitize_text_field(wp_unslash($_SERVER['CONTENT_TYPE'] ?? '')));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$request->set_body( (string) file_get_contents('php://input'));

		// Same part read as store_clone_cache().
		$part = absint($request->get_param('part'));
		if ($part > 0) {
			return $this->store_clone_part($request, $language, $part);
		}

		return $this->store_clone_index($request, $language, false);
	}

	/**
	 * Send REST response as JSON outside REST server, then exit.
	 *
	 * @link https://developer.wordpress.org/reference/functions/nocache_headers/
	 * @link https://developer.wordpress.org/reference/functions/wp_send_json/
	 * @param WP_REST_Response $response Answer.
	 */
	private function send_json_response(WP_REST_Response $response): void {
		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		nocache_headers();
		foreach ($response->get_headers() as $name => $value) {
			header($name . ': ' . $value);
		}

		wp_send_json($response->get_data(), $response->get_status()); // Exits.
	}


	/**
	 * GET endpoint: return the cached index, or build it and ask the proxy/client to
	 * translate-and-capture on a clone's first visit. Config comes from the
	 * SearchTranslationView options (post types, in/excluded items, taxonomies).
	 *
	 * @link https://developer.wordpress.org/reference/classes/wp_rest_request/
	 * @link https://developer.wordpress.org/reference/functions/get_post_types/
	 * @link https://developer.wordpress.org/reference/functions/get_posts/
	 * @link https://developer.wordpress.org/reference/functions/get_object_taxonomies/
	 * @link https://developer.wordpress.org/reference/functions/get_taxonomies/
	 * @link https://developer.wordpress.org/reference/functions/absint/
	 * @param WP_REST_Request $request ?parts=1: client loads parts. ?part=N&build=B: one part.
	 */
	public function clonable_search_endpoint(WP_REST_Request $request): WP_REST_Response {
		if (!$this->is_search_engine_enabled()) {
			return new WP_REST_Response(['clonable_search' => ['error' => 'Search translation is disabled.']], 403);
		}

		// Subdomain clone visitor, straight to the main site.
		$lang = $request->get_param('lang');
		if (is_string($lang) && $lang !== '' && !Functions::is_clone()) {
			return $this->serve_direct_index($lang);
		}

		$part = absint($request->get_param('part'));
		if ($part > 0) {
			return $this->serve_index_part($part, $request->get_param('build'));
		}

		$key = $this->current_cache_key();

		// No ?parts = older script: full index.
		if ($key !== self::SOURCE_KEY && !empty($request->get_param('parts'))) {
			return $this->serve_clone_split($key);
		}

		// Cache hit: stream raw file bytes (translated for clones, source on main
		// site), proxy must not re-translate. No decode → re-encode = no two
		// payload copies in memory.
		$this->streamCacheFile($key, self::NO_TRANSLATE_HEADER); // Exits on success.

		// Clone miss: source for the proxy to translate.
		if ($key !== self::SOURCE_KEY) {
			$this->streamCacheFile(self::SOURCE_KEY, self::CAPTURE_HEADER); // Exits on success.
		}

		// Cache miss: (re)build source skeleton, batched, streamed to disk. Trusted
		// base for capture-endpoint overlay + served file on main site.
		// Config errors return uncached so corrected setup works on next request.
		$error_payload = $this->buildSourceIndexFile();
		if ($error_payload !== null) {
			return new WP_REST_Response($error_payload, 200);
		}

		// Clone: proxy translates, client posts back.
		$this->streamCacheFile(self::SOURCE_KEY, $key === self::SOURCE_KEY ? self::NO_TRANSLATE_HEADER : self::CAPTURE_HEADER); // Exits on success.

		// Build ok but file not servable.
		return $this->index_not_servable();
	}

	/**
	 * GET ?lang=xx on the main site: cached translated index for a subdomain clone,
	 * no proxy between. Never builds; 404 = client loads parts via the proxy.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @param string $lang Requested language.
	 */
	private function serve_direct_index(string $lang): WP_REST_Response {
		$language = self::direct_index_language($lang, ClonableConfig::get_clones());

		if ($language !== '' && get_option('clonable_search_cache_enabled', 'off') === 'on') {
			// Public index, no cookies: any origin may read it.
			$this->streamCacheFile($language, self::NO_TRANSLATE_HEADER, ['Access-Control-Allow-Origin' => '*']); // Exits on success.
		}

		return new WP_REST_Response(['clonable_search' => ['error' => 'Search index not cached.']], 404);
	}

	/**
	 * Language key of $raw when a clone has that language, else ''.
	 *
	 * @param string $raw    Requested language.
	 * @param array  $clones Clones from ClonableConfig::get_clones().
	 */
	public static function direct_index_language(string $raw, array $clones): string {
		$language = self::language_key($raw);
		if ($language === '') {
			return '';
		}

		foreach ($clones as $clone) {
			if (is_array($clone) && self::language_key( (string) ($clone['lang_code'] ?? '')) === $language) {
				return $language;
			}
		}

		return '';
	}

	/**
	 * Clone ?parts=1 via proxy. 2+ parts: always part 1 + layout
	 *
	 * @param string $language Clone language key.
	 */
	private function serve_clone_split(string $language): WP_REST_Response {
		$state = $this->fresh_index_state();

		// No layout: build first. Never the full file here.
		if ($state === null) {
			$error_payload = $this->buildSourceIndexFile();
			if ($error_payload !== null) {
				return new WP_REST_Response($error_payload, 200);
			}

			$state = $this->fresh_index_state();
		}

		if ($state !== null && $state['parts'] >= 2) {
			// Heal missing full file. Skip when fresh: assembling rewrites it.
			if (!$this->cache->is_fresh($language)) {
				$this->assemble_clone_index($language, $state);
			}

			$this->stream_index_part($language, $state, 1); // Exits on success.

			return $this->index_not_servable();
		}

		// One part: full file is small.
		$this->streamCacheFile($language, self::NO_TRANSLATE_HEADER); // Exits on success.
		$this->streamCacheFile(self::SOURCE_KEY, self::CAPTURE_HEADER); // Exits on success.

		return $this->index_not_servable();
	}

	/** Index on disk, but could not be opened. */
	private function index_not_servable(): WP_REST_Response {
		return new WP_REST_Response(
			['clonable_search' => ['error' => 'Search index could not be served.']],
			500
		);
	}

	/**
	 * GET ?part=N&build=B: one part of current build; other build = 409. Never builds.
	 *
	 * @param int   $part  Part number, from 1.
	 * @param mixed $build Build id from part 1.
	 */
	private function serve_index_part(int $part, $build): WP_REST_Response {
		$state = $this->fresh_index_state();
		if ($state === null || !is_string($build) || $build !== $state['build']) {
			return new WP_REST_Response(['clonable_search' => ['error' => 'Search index was rebuilt.']], 409);
		}

		if ($part > $state['parts']) {
			return new WP_REST_Response(['clonable_search' => ['error' => 'Unknown part.']], 404);
		}

		$this->stream_index_part($this->current_cache_key(), $state, $part); // Exits on success.

		return $this->index_not_servable();
	}

	/**
	 * Stream one part + layout headers, then exit. Untranslated: source part for capture.
	 *
	 * @param string                           $key   Language or source key.
	 * @param array{build: string, parts: int} $state Current build.
	 * @param int                              $part  Part number, from 1.
	 */
	private function stream_index_part(string $key, array $state, int $part): void {
		$layout = [
			self::PARTS_HEADER => (string) $state['parts'],
			self::BUILD_HEADER => $state['build'],
		];

		$this->streamCacheFile(SearchIndexCache::part_key($key, $state['build'], $part), self::NO_TRANSLATE_HEADER, $layout); // Exits on success.

		if ($key !== self::SOURCE_KEY) {
			$this->streamCacheFile(SearchIndexCache::part_key(self::SOURCE_KEY, $state['build'], $part), self::CAPTURE_HEADER, $layout); // Exits on success.
		}
	}

	/**
	 * Current build when source + part 1 are fresh; null = build again.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @return array{build: string, parts: int}|null
	 */
	private function fresh_index_state(): ?array {
		$state = get_option(self::INDEX_STATE_OPTION);
		if (!is_array($state) || !isset($state['build'], $state['parts']) || !is_string($state['build'])) {
			return null;
		}

		$build = $state['build'];
		$parts = (int) $state['parts'];
		if ($build === '' || $parts < 1) {
			return null;
		}

		if (!$this->cache->is_fresh(self::SOURCE_KEY) || !$this->cache->is_fresh(SearchIndexCache::part_key(self::SOURCE_KEY, $build, 1))) {
			return null;
		}

		return [
			'build' => $build,
			'parts' => $parts,
		];
	}

	/**
	 * Join translated parts into full file. Filter clonable_search_assemble_index false = parts only.
	 *
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 * @param string                           $language Clone language key.
	 * @param array{build: string, parts: int} $state    Current build.
	 */
	private function assemble_clone_index(string $language, array $state): bool {
		if (!apply_filters('clonable_search_assemble_index', true)) {
			return false;
		}

		// Own write session.
		return (new SearchIndexAssembler(new SearchIndexCache()))->assemble($language, $state['build'], $state['parts']);
	}

	/**
	 * Stream cached index file to client, then exit. Returns without output when
	 * entry missing/expired/unreadable — caller falls back to build or REST response.
	 * Without proxy: ETag/304 + gzip.
	 *
	 * @link https://developer.wordpress.org/reference/functions/status_header/
	 * @param string               $key           Cache key.
	 * @param string               $header_name   Proxy header, value 1.
	 * @param array<string,string> $extra_headers Name => value, e.g. part layout.
	 */
	private function streamCacheFile(string $key, string $header_name, array $extra_headers = []): void {
		$handle = $this->cache->open_read($key);
		if ($handle === null) {
			return;
		}

		// Drop output buffers: file must pass through in chunks, not collect in ob_* memory.
		while (ob_get_level() > 0) {
			ob_end_clean();
		}

		$headers = array_merge(
			[
				'Content-Type' => 'application/json; charset=' . get_option('blog_charset'),
				$header_name   => '1',
			],
			$extra_headers
		);

		if (!Functions::is_clone()) {
			(new SearchIndexResponder())->send($handle, $key, $headers, $_SERVER);
			exit;
		}

		status_header(200);
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}

		fpassthru($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose($handle);
		exit;
	}

	/**
	 * POST endpoint: store the proxy-translated index a clone posts back.
	 *
	 * The body is untrusted, so it is never stored verbatim: we rebuild the trusted
	 * source skeleton and overlay only its sanitised text via {@see SearchIndexMerger::merge()}.
	 * The key comes from request headers (never the body), so a client can only write
	 * its own language file. Rate-limited and write-once until expiry/flush.
	 * ?part=N&build=B: body = one part.
	 *
	 * @link https://developer.wordpress.org/reference/classes/wp_rest_request/
	 * @link https://developer.wordpress.org/reference/functions/absint/
	 * @param WP_REST_Request $request Body: translated index or part.
	 */
	public function store_clone_cache(WP_REST_Request $request): WP_REST_Response {
		if (!$this->is_search_engine_enabled()) {
			return new WP_REST_Response(
				[
					'stored' => false,
					'reason' => 'disabled',
				],
				403
			);
		}

		if (!$this->is_search_caching_enabled()) {
			return new WP_REST_Response(
				[
					'stored' => false,
					'reason' => 'cache_disabled',
				],
				403
			);
		}

		$key = $this->current_cache_key();

		// Only real clones capture translations; the main site serves source directly.
		if ($key === self::SOURCE_KEY) {
			return new WP_REST_Response(
				[
					'stored' => false,
					'reason' => 'not_a_clone',
				],
				400
			);
		}

		$part = absint($request->get_param('part'));
		if ($part > 0) {
			return $this->store_clone_part($request, $key, $part);
		}

		return $this->store_clone_index($request, $key, true);
	}

	/**
	 * Capture whole translated index (no ?part).
	 *
	 * @param WP_REST_Request $request   Body = translated index.
	 * @param string          $language  Clone language key.
	 * @param bool            $may_build Rebuild missing source? False = 503 no_source.
	 */
	private function store_clone_index(WP_REST_Request $request, string $language, bool $may_build): WP_REST_Response {
		// Write-once until expiry/flush. is_fresh(): existence check must not
		// load/decode huge stored file.
		if ($this->cache->is_fresh($language)) {
			return $this->capture_refused('exists', 200);
		}

		$refused = $this->capture_guard($language);
		if ($refused !== null) {
			return $refused;
		}

		$client_payload = $request->get_json_params();
		if (!is_array($client_payload)) {
			return $this->capture_refused('invalid_body', 400);
		}

		// Trusted skeleton: reuse stored source, rebuild (batched, to disk) only if
		// gone. Merge still decodes both payloads in memory — runs max once per
		// language per TTL.
		$source = $this->cache->get(self::SOURCE_KEY);
		if ($source === null && $may_build && $this->buildSourceIndexFile() === null) {
			$source = $this->cache->get(self::SOURCE_KEY);
		}

		return $this->merge_and_store($client_payload, $source, $language);
	}

	/**
	 * Capture one part of current build. Last part in = full file assembled.
	 *
	 * @param WP_REST_Request $request  ?part=N&build=B, body = translated part.
	 * @param string          $language Clone language key.
	 * @param int             $part     Part number, from 1.
	 */
	private function store_clone_part(WP_REST_Request $request, string $language, int $part): WP_REST_Response {
		$build = $request->get_param('build');
		$state = $this->fresh_index_state();
		if ($state === null || $part > $state['parts'] || !is_string($build) || $build !== $state['build']) {
			return $this->capture_refused('stale', 409);
		}

		$target = SearchIndexCache::part_key($language, $state['build'], $part);
		if ($this->cache->is_fresh($target)) {
			return $this->capture_refused('exists', 200);
		}

		// Per part, else part 1 blocks the rest.
		$refused = $this->capture_guard($target);
		if ($refused !== null) {
			return $refused;
		}

		$client_payload = $request->get_json_params();
		if (!is_array($client_payload)) {
			return $this->capture_refused('invalid_body', 400);
		}

		$source   = $this->cache->get(SearchIndexCache::part_key(self::SOURCE_KEY, $state['build'], $part));
		$response = $this->merge_and_store($client_payload, $source, $target);

		if ($response->get_status() === 201) {
			$this->assemble_clone_index($language, $state);
		}

		return $response;
	}

	/**
	 * Rate limit + memory guard before capture; null = go ahead.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_transient/
	 * @link https://developer.wordpress.org/reference/functions/set_transient/
	 * @link https://developer.wordpress.org/reference/functions/wp_raise_memory_limit/
	 * @param string $target Cache key to write.
	 */
	private function capture_guard(string $target): ?WP_REST_Response {
		$rate_key = 'clonable_search_capture_' . md5($target);
		if (get_transient($rate_key)) {
			$response = $this->capture_refused('rate_limited', 429);
			$response->header('Retry-After', (string) (5 * MINUTE_IN_SECONDS));
			return $response;
		}
		set_transient($rate_key, 1, 5 * MINUTE_IN_SECONDS);

		// Merge eat client + source whole. Grab big memory first. Guard + merge share it.
		wp_raise_memory_limit('clonable_search');

		// Strained request: 503, not fatal.
		if ($this->memoryExceeded()) {
			$this->logSearchDebug('capture skipped: memory threshold exceeded');
			$response = $this->capture_refused('memory', 503);
			$response->header('Retry-After', (string) (5 * MINUTE_IN_SECONDS));
			return $response;
		}

		return null;
	}

	/**
	 * Capture refused; reason goes to client.
	 *
	 * @param string $reason Machine-readable reason.
	 * @param int    $status HTTP status.
	 */
	private function capture_refused(string $reason, int $status): WP_REST_Response {
		return new WP_REST_Response(
			[
				'stored' => false,
				'reason' => $reason,
			],
			$status
		);
	}

	/**
	 * Overlay client's translated text on trusted source, store as $target.
	 *
	 * @param array      $client_payload Untrusted client body.
	 * @param array|null $source         Trusted source (part); null = not on disk.
	 * @param string     $target         Cache key to store under.
	 */
	private function merge_and_store(array $client_payload, ?array $source, string $target): WP_REST_Response {
		if ($source === null) {
			return $this->capture_refused('no_source', 503);
		}

		$merged = $this->merger->merge($source, $client_payload);
		if ($merged === null) {
			return $this->capture_refused('mismatch', 422);
		}

		$stored = $this->cache->set($target, $merged);
		return new WP_REST_Response(['stored' => $stored], $stored ? 201 : 500);
	}

	/**
	 * Resolve configured post types / taxonomies / exclusions for index.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/get_post_types/
	 * @link https://developer.wordpress.org/reference/functions/get_posts/
	 * @link https://developer.wordpress.org/reference/functions/get_object_taxonomies/
	 * @link https://developer.wordpress.org/reference/functions/get_taxonomies/
	 * @return array{post_types: string[], excluded_ids: int[], taxonomies: string[], include_all_meta: string}|array{error: string}
	 */
	private function resolveIndexConfig(): array {
		$configured = get_option('clonable_search_enabled_post_types', []);
		if (!is_array($configured) || empty($configured)) {
			return ['error' => 'No post types enabled.'];
		}

		$post_types = $this->enabled_post_types();
		if (empty($post_types)) {
			return ['error' => 'No valid post types enabled.'];
		}

		// Convert the "included posts" whitelist into an "excluded ids" list,
		// since the index build only accepts exclusions. An empty whitelist
		// means "include all posts of the enabled types" (narrowing is opt-in).
		$included_posts = get_option('clonable_search_translation_included_items', []);
		$excluded_ids   = [];
		if (is_array($included_posts) && !empty($included_posts)) {
			$all_post_ids = get_posts(
				[
					'post_type'   => $post_types,
					'post_status' => 'publish',
					'numberposts' => -1,
					'fields'      => 'ids',
				]
			);

			$included_ids_int = array_map('intval', $included_posts);
			$excluded_ids     = array_values(array_diff($all_post_ids, $included_ids_int));
		}

		// Merge in the explicit "excluded posts" list (takes precedence over inclusions).
		$excluded_posts = get_option('clonable_search_translation_excluded_items', []);
		if (is_array($excluded_posts) && !empty($excluded_posts)) {
			$excluded_ids = array_values(
				array_unique(
					array_merge(
						$excluded_ids,
						array_map('intval', $excluded_posts)
					)
				)
			);
		}

		// Resolve the user-selected taxonomy list. Empty/unset means
		// "auto-discover all taxonomies attached to the enabled post types".
		$allowed_taxonomies = get_option('clonable_search_enabled_taxonomies', []);
		if (!is_array($allowed_taxonomies) || empty($allowed_taxonomies)) {
			$allowed_taxonomies = [];
			foreach ($post_types as $pt) {
				$allowed_taxonomies = array_merge(
					$allowed_taxonomies,
					get_object_taxonomies($pt, 'names')
				);
			}
			$allowed_taxonomies = array_values(array_unique($allowed_taxonomies));
		} else {
			// Drop any taxonomies that aren't currently registered.
			$registered         = get_taxonomies(['public' => true], 'names');
			$allowed_taxonomies = array_values(array_intersect($allowed_taxonomies, $registered));
		}

		return [
			'post_types'       => $post_types,
			'excluded_ids'     => array_map('intval', $excluded_ids),
			'taxonomies'       => $allowed_taxonomies,
			'include_all_meta' => (string) get_option('clonable_search_add_all_meta', 'off'),
		];
	}

	/**
	 * Enabled search post types still registered + public. Stale values from removed
	 * plugins / CPTs dropped. Shared by index build and widget labels.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/get_post_types/
	 * @return string[]
	 */
	private function enabled_post_types(): array {
		$post_types = get_option('clonable_search_enabled_post_types', []);
		if (!is_array($post_types) || empty($post_types)) {
			return [];
		}

		return array_values(array_intersect($post_types, get_post_types(['public' => true], 'names')));
	}

	/**
	 * Readable post type label for result badge: singular name, else label, else slug.
	 * Filter 'clonable_search_post_type_label' overrides; '' hides badge for that type.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 * @link https://developer.wordpress.org/reference/functions/get_post_type_object/
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 */
	private function post_type_label(string $post_type): string {
		$object = get_post_type_object($post_type);

		$label = '';
		if (is_object($object)) {
			$label = (string) ($object->labels->singular_name ?? '');
			if ($label === '') {
				$label = (string) ($object->label ?? '');
			}
		}
		if ($label === '') {
			$label = $post_type;
		}

		$filtered = apply_filters('clonable_search_post_type_label', $label, $post_type);

		return is_string($filtered) ? $filtered : $label;
	}

	/**
	 * Taxonomies whose terms may show as result pills: post + product categories / tags,
	 * WooCommerce brands and global product attributes (pa_*). Registered ones only.
	 * Index puts hierarchical ones in 'categories' (product_cat, product_brand), flat ones
	 * in 'tags' (post_tag, product_tag, pa_*), so they share the same two pill groups.
	 * List order = pill order: BRAND first, so it never hides behind "+N".
	 * Fixed list keeps internal taxonomies (product_visibility, post_format) out.
	 * Filter 'clonable_search_result_term_taxonomies' narrows, extends or reorders the list.
	 *
	 * @return string[]
	 * @link https://developer.wordpress.org/reference/functions/taxonomy_exists/
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 * @link https://woocommerce.github.io/code-reference/files/woocommerce-includes-wc-attribute-functions.html
	 */
	private function displayed_term_taxonomies(): array {
		$candidates = ['product_brand', 'category', 'post_tag', 'product_cat', 'product_tag'];
		if (function_exists('wc_get_attribute_taxonomy_names')) {
			// Read from the attribute table: a row can outlive its registered taxonomy.
			$candidates = array_merge($candidates, wc_get_attribute_taxonomy_names());
		}

		$taxonomies = array_values(
			array_filter(
				array_unique($candidates),
				static fn ($taxonomy): bool => is_string($taxonomy) && taxonomy_exists($taxonomy)
			)
		);

		$filtered = apply_filters('clonable_search_result_term_taxonomies', $taxonomies);

		return is_array($filtered) ? array_values(array_filter($filtered, 'is_string')) : $taxonomies;
	}

	/**
	 * Terms never shown as result pills, as "taxonomy:term_id": default post category and
	 * default product category ("Uncategorized" fallback buckets). Matched on ID, so renamed
	 * or translated titles still hit. Registered taxonomies only.
	 * Filter 'clonable_search_result_hidden_terms' adds or removes keys.
	 *
	 * @return string[]
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/taxonomy_exists/
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 */
	private function hidden_result_terms(): array {
		$default_options = [
			'category'    => 'default_category',
			'product_cat' => 'default_product_cat',
		];

		$hidden = [];
		foreach ($default_options as $taxonomy => $option) {
			$term_id = get_option($option, 0);
			$term_id = is_numeric($term_id) ? (int) $term_id : 0;
			if ($term_id > 0 && taxonomy_exists($taxonomy)) {
				$hidden[] = $taxonomy . ':' . $term_id;
			}
		}

		$filtered = apply_filters('clonable_search_result_hidden_terms', $hidden);

		return is_array($filtered) ? array_values(array_filter($filtered, 'is_string')) : $hidden;
	}

	/**
	 * [clonable_search_widget] shortcode: renders the input and a row <template> that
	 * clonable-search.js clones per result. Visible fields follow the saved options.
	 * Post type labels render as hidden page text: proxy translates them on clones,
	 * JS copies them into the row badge (index stays untouched). Category / tag pills
	 * sit at bottom of text link, use term titles from index; wrapper lists which
	 * taxonomies may show and which terms never show (default "Uncategorized").
	 *
	 * @link https://developer.wordpress.org/reference/functions/add_shortcode/
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function clonable_search_widget(): string {
		/* Don't show the search widget on the main site if the option is enabled */
		if ($this->search_only_on_clones() && !Functions::is_clone()) {
			return '';
		}

		// Which result fields to render. An empty/unsaved option means "show
		// everything" so fresh installs don't render a blank search widget.
		$enabled_fields = get_option('clonable_search_results_enabled_fields', []);
		$enabled_fields = is_array($enabled_fields) ? $enabled_fields : [];

		$show_thumbnail   = empty($enabled_fields) || in_array('thumbnail', $enabled_fields, true);
		$show_title       = empty($enabled_fields) || in_array('title', $enabled_fields, true);
		$show_description = empty($enabled_fields) || in_array('description', $enabled_fields, true);
		$show_sku         = empty($enabled_fields) || in_array('sku', $enabled_fields, true);
		$show_price       = empty($enabled_fields) || in_array('price', $enabled_fields, true);
		$show_stock       = empty($enabled_fields) || in_array('stock', $enabled_fields, true);
		$show_meta        = $show_sku || $show_price || $show_stock;

		// Post type badge: explicit opt-in, so not part of "empty = show all" above.
		// No labels (no registered enabled type) = no badge.
		$post_type_labels = [];
		if (in_array('post_type', $enabled_fields, true)) {
			foreach ($this->enabled_post_types() as $post_type) {
				$post_type_labels[$post_type] = $this->post_type_label($post_type);
			}
		}
		$show_post_type = !empty($post_type_labels);

		// Category / tag chips: explicit opt-in too. Term titles come from the index
		// (already translated on clones), so no hidden label list needed.
		$show_categories = in_array('categories', $enabled_fields, true);
		$show_tags       = in_array('tags', $enabled_fields, true);
		$show_terms      = $show_categories || $show_tags;
		$term_taxonomies = $show_terms ? implode(',', $this->displayed_term_taxonomies()) : '';
		$hidden_terms    = $show_terms ? implode(',', $this->hidden_result_terms()) : '';

		$placeholder = (string) get_option('clonable_search_placeholder_text', 'Search...');

		$expandable   = $this->is_expandable_widget_enabled();
		$panel_id     = $expandable ? 'clonable-search-panel-' . (++self::$expandable_widget_count) : '';
		$toggle_label = $expandable ? $this->expandable_toggle_label($placeholder) : '';

		ob_start();
		?>
		<div class="clonable-search-widget-wrapper<?php echo $expandable ? ' clonable-search-expandable' : ''; ?>"<?php echo $show_terms ? ' data-clonable-term-taxonomies="' . esc_attr($term_taxonomies) . '" data-clonable-hidden-terms="' . esc_attr($hidden_terms) . '"' : ''; ?>>
			<?php if ($expandable) : ?>
				<button type="button" class="clonable-search-toggle" data-clonable-search-toggle aria-expanded="false" aria-controls="<?php echo esc_attr($panel_id); ?>">
					<svg class="clonable-search-toggle-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M15.5 14h-.79l-.28-.27A6.471 6.471 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/></svg>
					<span class="clonable-search-toggle-label"><?php echo esc_html($toggle_label); ?></span>
				</button>
				<div class="clonable-search-expand-panel" id="<?php echo esc_attr($panel_id); ?>">
			<?php endif; ?>
			<span class="clonable-search-input-wrapper">
				<input type="text" data-clonable-search placeholder="<?php echo esc_attr($placeholder); ?>" />
			</span>
			<?php if ($expandable) : ?>
					<div data-clonable-search-results></div>
				</div>
			<?php endif; ?>

			<template>
				<div class="clonable-search-result-row">
					<a data-url="" class="clonable-search-result-text">
						<?php if ($show_post_type) : ?>
							<span class="clonable-search-result-type" data-post_type=""></span>
						<?php endif; ?>
						<?php if ($show_title) : ?>
							<span class="clonable-search-result-title" data-title=""></span>
						<?php endif; ?>
						<?php if ($show_meta) : ?>
							<span class="clonable-search-result-meta">
								<?php if ($show_sku) : ?>
									<span class="clonable-search-result-sku" data-sku=""></span>
								<?php endif; ?>
								<?php if ($show_price) : ?>
									<span class="clonable-search-result-price" data-price=""></span>
								<?php endif; ?>
								<?php if ($show_stock) : ?>
									<span class="clonable-search-result-stock" data-stock_quantity=""></span>
								<?php endif; ?>
							</span>
						<?php endif; ?>
						<?php if ($show_description) : ?>
							<p data-description_excerpt=""></p>
						<?php endif; ?>
						<?php if ($show_terms) : ?>
							<span class="clonable-search-result-terms">
								<?php if ($show_categories) : ?>
									<span class="clonable-search-result-categories" data-categories=""></span>
								<?php endif; ?>
								<?php if ($show_tags) : ?>
									<span class="clonable-search-result-tags" data-tags=""></span>
								<?php endif; ?>
							</span>
						<?php endif; ?>
					</a>
					<?php if ($show_thumbnail) : ?>
						<a data-url="" class="clonable-search-result-image">
							<img data-image="" alt="">
						</a>
					<?php endif; ?>
				</div>
			</template>

			<?php if ($show_post_type) : ?>
				<ul class="clonable-search-post-type-labels" data-clonable-post-type-labels hidden style="display:none">
					<?php foreach ($post_type_labels as $post_type => $label) : ?>
						<li data-post-type="<?php echo esc_attr($post_type); ?>"><?php echo esc_html($label); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if (!$expandable) : ?>
				<div data-clonable-search-results></div>
			<?php endif; ?>
		</div>
		<?php
				return (string) ob_get_clean();
	}

	/**
	 * Toggle label: placeholder without trailing dots.
	 *
	 * @param string $placeholder Placeholder text.
	 * @return string
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 */
	private function expandable_toggle_label(string $placeholder): string {
		// rtrim() breaks multibyte.
		$label = preg_replace('/[\s.\x{2026}]+$/u', '', $placeholder);
		$label = is_string($label) ? trim($label) : trim($placeholder);
		if ('' === $label) {
			$label = 'Search';
		}

		$filtered = apply_filters('clonable_search_toggle_label', $label, $placeholder);

		return is_string($filtered) && '' !== trim($filtered) ? $filtered : $label;
	}

	/**
	 * (Re)build source index, streamed to cache file in batches.
	 *
	 * Never materialises whole index: posts fetched per {@see self::INDEX_BATCH_SIZE},
	 * each entry JSON-encoded + appended to writer immediately, runtime caches
	 * flushed between batches. Peak memory flat regardless of catalogue size.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_posts/
	 * @link https://developer.wordpress.org/reference/functions/current_time/
	 * @link https://developer.wordpress.org/reference/functions/get_site_url/
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @return array|null Null on success; ['clonable_search' => ['error' => ...]]
	 *                    payload (return uncached) on config or write failure.
	 */
	private function buildSourceIndexFile(): ?array {
		// Cooldown after memory abort: else every request repeats expensive
		// failing build. Lifted by manual flush / settings change.
		if (get_transient(self::BUILD_COOLDOWN_TRANSIENT)) {
			return ['clonable_search' => ['error' => 'Search index build is cooling down after a failed attempt.']];
		}

		// Stampede lock: concurrent misses must not each walk whole catalogue.
		// check+set not atomic, transients not guaranteed persistent —
		// best-effort, worst case = duplicate build (old behaviour).
		if (get_transient(self::BUILD_LOCK_TRANSIENT)) {
			return ['clonable_search' => ['error' => 'Search index build already in progress.']];
		}
		set_transient(self::BUILD_LOCK_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);

		// One file, shared by every clone of a language, often built from a clone request.
		// Without this, that clone's prices get served to all the others. Factor is
		// re-applied per request client-side, see enqueue + clonable-search.js.
		PriceAdjustmentModule::suppress();

		try {
			return $this->writeSourceIndexFile();
		} finally {
			PriceAdjustmentModule::restore();
			delete_transient(self::BUILD_LOCK_TRANSIENT);
		}
	}

	/**
	 * Actual build; locking in {@see buildSourceIndexFile()}.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_raise_memory_limit/
	 * @link https://developer.wordpress.org/reference/functions/wp_doing_cron/
	 * @link https://developer.wordpress.org/reference/functions/wp_generate_password/
	 * @link https://developer.wordpress.org/reference/functions/update_option/
	 * @return array|null Null on success; error payload (uncached) otherwise.
	 */
	private function writeSourceIndexFile(): ?array {
		// Heavy build. Grab WP big memory (WP_MAX_MEMORY_LIMIT, filter
		// clonable_search_memory_limit). Only raise. ini_set blocked? guard still safe.
		wp_raise_memory_limit('clonable_search');

		// Set time limit for cron only
		if (wp_doing_cron() && function_exists('set_time_limit')) {
			@set_time_limit(10 * MINUTE_IN_SECONDS);
		}

		$config = $this->resolveIndexConfig();
		if (isset($config['error'])) {
			return ['clonable_search' => ['error' => $config['error']]];
		}

		if (!$this->cache->begin_write(self::SOURCE_KEY)) {
			return $this->abortIndexWrite();
		}

		$started_at = microtime(true);

		// Site language, not the clone's (LocaleService).
		$site_locale = (string) get_option('WPLANG', '');

		$meta = [
			'generated_at' => current_time('c'),
			'site_url'     => get_site_url(),
			'locale'       => $site_locale !== '' ? $site_locale : 'en_US',
			'post_types'   => $config['post_types'],
			'version'      => 1,
		];

		// Term indexes small vs posts: encode whole. Posts array opened here, filled per batch.
		$meta_json       = wp_json_encode($meta);
		$categories_json = wp_json_encode($this->buildTermIndex($config['post_types'], 'category', $config['taxonomies']));
		$tags_json       = wp_json_encode($this->buildTermIndex($config['post_types'], 'tag', $config['taxonomies']));

		// Unguarded false concatenates as '' → invalid JSON cached a week.
		if ($meta_json === false || $categories_json === false || $tags_json === false) {
			return $this->abortIndexWrite('Search index could not be encoded.');
		}

		$header = '{"clonable_search":{'
			. '"meta":' . $meta_json
			. ',"categories":' . $categories_json
			. ',"tags":' . $tags_json
			. ',"posts":[';

		if (!$this->cache->append($header)) {
			return $this->abortIndexWrite();
		}

		// IDs only: few bytes per post, catalogue size irrelevant.
		$id_query = new \WP_Query(
			[
				'post_type'              => $config['post_types'],
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'post__not_in'           => $config['excluded_ids'],
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		$post_ids = $id_query->posts;

		// Drop parts of dead builds.
		$live_state = get_option(self::INDEX_STATE_OPTION);
		$this->cache->delete_parts_except(is_array($live_state) && is_string($live_state['build'] ?? null) ? $live_state['build'] : '');

		// Same posts in parts.
		$build       = strtolower(wp_generate_password(12, false));
		$parts_cache = new SearchIndexCache(); // Own write session.
		$parts       = new SearchIndexPartWriter($parts_cache, $build, $this->part_size(), count($post_ids), $meta, $categories_json, $tags_json);

		$first = true;
		foreach (array_chunk($post_ids, self::INDEX_BATCH_SIZE) as $batch_ids) {
			// Full objects per batch; primes meta/term caches for batch only.
			$batch_query = new \WP_Query(
				[
					'post_type'      => $config['post_types'],
					'post_status'    => 'publish',
					'posts_per_page' => count($batch_ids),
					'post__in'       => $batch_ids,
					'orderby'        => 'post__in',
					'no_found_rows'  => true,
				]
			);

			$chunk = '';
			foreach ($batch_query->posts as $post) {
				if (empty($post->post_type)) {
					continue;
				}

				$encoded = wp_json_encode(
					$this->buildPostEntry($post, $config['taxonomies'], $config['include_all_meta'])
				);
				if ($encoded === false) {
					continue;
				}

				$chunk .= ($first ? '' : ',') . $encoded;
				$first  = false;

				if (!$parts->add($encoded)) {
					$parts->abort();
					return $this->abortIndexWrite();
				}
			}

			if (!$this->cache->append($chunk)) {
				$parts->abort();
				return $this->abortIndexWrite();
			}
			unset($batch_query, $chunk);

			// Else meta/term cache entries accumulate → peak grows with catalogue.
			$this->flushRuntimeCaches();

			if ($this->memoryExceeded()) {
				$parts->abort();
				$this->cache->abort_write();
				$this->logIndexBuild('aborted: memory threshold exceeded', $started_at, count($post_ids));

				// Immediate retry fails same way → back off until cooldown
				// lapses or cache flushed.
				set_transient(self::BUILD_COOLDOWN_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS);

				return ['clonable_search' => ['error' => 'Search index build aborted: memory threshold exceeded.']];
			}
		}

		if (!$parts->finish() || !$this->cache->append(']}}') || !$this->cache->commit_write()) {
			$parts->abort();
			return $this->abortIndexWrite();
		}

		// Switch to this build, drop previous parts.
		update_option(
			self::INDEX_STATE_OPTION,
			[
				'build' => $build,
				'parts' => $parts->parts(),
			],
			false
		);
		$this->cache->delete_parts_except($build);

		$this->logIndexBuild('completed', $started_at, count($post_ids));

		return null;
	}

	/**
	 * Posts per index part: setting, filter has last word.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 */
	private function part_size(): int {
		$configured = self::configured_part_size(get_option(self::PART_SIZE_OPTION, self::PART_SIZE));

		return max(self::PART_SIZE_MIN, (int) apply_filters('clonable_search_part_size', $configured));
	}

	/** Abort write session (no-op if closed), return uncached error payload. */
	private function abortIndexWrite(string $error = 'Search index cache is not writable.'): array {
		$this->cache->abort_write();

		return ['clonable_search' => ['error' => $error]];
	}

	/**
	 * Clear runtime object cache between batches. Full wp_cache_flush() only
	 * without persistent object cache — index build never wipes site-wide Redis/Memcached.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_cache_flush_runtime/
	 * @link https://developer.wordpress.org/reference/functions/wp_using_ext_object_cache/
	 */
	private function flushRuntimeCaches(): void {
		if (function_exists('wp_cache_flush_runtime')) {
			wp_cache_flush_runtime();
		} elseif (!wp_using_ext_object_cache()) {
			wp_cache_flush();
		}
	}

	/**
	 * Guard. Stop near 85% of real PHP limit. Limit already hold any raise from below.
	 * Trust ini value, never WP constant.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_convert_hr_to_bytes/
	 */
	private function memoryExceeded(): bool {
		$limit_bytes = wp_convert_hr_to_bytes( (string) ini_get('memory_limit'));

		return $limit_bytes > 0 && memory_get_usage(true) >= (int) ($limit_bytes * 0.85);
	}

	/** Debug-log build outcome, duration, peak memory (WP_DEBUG_LOG only). */
	private function logIndexBuild(string $outcome, float $started_at, int $post_count): void {
		$this->logSearchDebug(
			sprintf(
				'index build %s: %d posts, %.2fs, peak %.1f MB',
				$outcome,
				$post_count,
				microtime(true) - $started_at,
				memory_get_peak_usage(true) / 1048576
			)
		);
	}

	/** Debug-log search message. WP_DEBUG_LOG only — production stays clean. */
	private function logSearchDebug(string $message): void {
		if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
			return;
		}

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log('Clonable search ' . $message);
	}

	/**
	 * Build a single post entry (URLs are stored relative to home_url).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_permalink/
	 * @link https://developer.wordpress.org/reference/functions/wp_trim_words/
	 * @link https://developer.wordpress.org/reference/functions/get_the_post_thumbnail_url/
	 */
	private function buildPostEntry(\WP_Post $post, ?array $allowed_taxonomies, ?string $include_all_meta): array {
		$permalink = get_permalink($post->ID);
		$url       = $permalink ? str_replace(home_url(), '', $permalink) : '';

		$entry = [
			'id'                  => $post->ID,
			'post_type'           => $post->post_type,
			'title'               => $post->post_title,
			'slug'                => $post->post_name,
			'url'                 => $url,
			'date'                => $post->post_date,
			'date_modified'       => $post->post_modified,
			'short_description'   => !empty($post->post_excerpt) ? wp_trim_words($this->toPlainText(apply_filters('the_excerpt', $post->post_excerpt)), 40, '…') : wp_trim_words($this->toPlainText($post->post_content), 40, '…'),
			'description_excerpt' => !empty($post->post_content) ? wp_trim_words($this->toPlainText($post->post_content), 80, '…') : '',
			'image'               => get_the_post_thumbnail_url($post->ID, 'medium') ?: null,
		];

		$entry['categories'] = $this->getPostTermData($post->ID, $post->post_type, 'category', $allowed_taxonomies);
		$entry['tags']       = $this->getPostTermData($post->ID, $post->post_type, 'tag', $allowed_taxonomies);

		if ($post->post_type === 'product' && function_exists('wc_get_product')) {
			$product = wc_get_product($post->ID);
			if ($product) {
				$entry = array_merge($entry, $this->buildWcProductData($product));
			}
		}

		if ($include_all_meta === 'on') {
			$entry['meta'] = $this->getAllPostMeta($post->ID);
		} else {
			// 'meta'shaped as an object
			$entry['meta'] = ['clonable_search_terms' => $this->getClonableSearchTerms($post->ID)];
		}
		return $entry;
	}

	/**
	 * Reduce post content/excerpt to a plain-text string for the search index.
	 * (strip_shortcodes() only removes shortcodes registered in the current request).
	 *
	 * @link https://developer.wordpress.org/reference/functions/strip_shortcodes/
	 * @link https://developer.wordpress.org/reference/functions/wp_strip_all_tags/
	 */
	private function toPlainText(string $content): string {
		$content = strip_shortcodes($content);

		// Fallback for unregistered shortcodes: matches on shortcode syntax instead of registered tag name.
		// The first character must be a valid shortcode tag character (no space/=/<>&).
		$content = preg_replace(
			'#\[/?[^<>&/\[\]\x00-\x20=][^\[\]]*\]#',
			'',
			(string) $content
		);

		return html_entity_decode(
			wp_strip_all_tags( (string) $content),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);
	}

	/**
	 * WooCommerce-specific product data (price, stock, attributes, variants, …).
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_get_attachment_url/
	 */
	private function buildWcProductData(\WC_Product $product): array {
		$data = [
			'sku'            => $product->get_sku() ?: null,
			'product_type'   => $product->get_type(),
			'price'          => $this->getDisplayPrice($product, (float) $product->get_price()),
			'regular_price'  => $this->getDisplayPrice($product, $product->get_regular_price() !== '' ? (float) $product->get_regular_price() : null),
			'sale_price'     => $this->getDisplayPrice($product, $product->get_sale_price() !== '' ? (float) $product->get_sale_price() : null),
			'currency'       => get_woocommerce_currency(),
			'in_stock'       => $product->is_in_stock(),
			'stock_quantity' => $product->get_stock_quantity(),
			'average_rating' => (float) $product->get_average_rating(),
			'review_count'   => (int) $product->get_review_count(),
			'weight'         => $product->get_weight() ?: null,
			'dimensions'     => null,
		];

		if ($product->has_dimensions()) {
			$data['dimensions'] = [
				'length' => $product->get_length(),
				'width'  => $product->get_width(),
				'height' => $product->get_height(),
			];
		}

		$attributes = [];
		foreach ($product->get_attributes() as $attribute) {
			if (!($attribute instanceof \WC_Product_Attribute)) {
				continue;
			}

			if ($attribute->is_taxonomy()) {
				// get_terms(): null when the pa_* taxonomy is gone.
				$attributes[$attribute->get_name()] = array_map(
					fn ($term) => $term->name,
					$attribute->get_terms() ?? []
				);
			} else {
				$attributes[$attribute->get_name()] = $attribute->get_options();
			}
		}
		$data['attributes'] = $attributes;

		$gallery_ids    = $product->get_gallery_image_ids();
		$data['images'] = array_filter(
			array_map(
				function ($img_id) {
					return wp_get_attachment_url($img_id) ?: null;
				},
				$gallery_ids
			)
		);

		if ($product->is_type('variable')) {
			$data['variants'] = [];
			foreach ($product->get_available_variations() as $variation) {
				$data['variants'][] = [
					'id'         => $variation['variation_id'],
					'sku'        => $variation['sku'] ?? null,
					'attributes' => $variation['attributes'] ?? [],
					'price'      => (float) ($variation['display_price'] ?? 0),
					'in_stock'   => $variation['is_in_stock'] ?? false,
					'image'      => $variation['image']['url'] ?? null,
				];
			}
		}

		return $data;
	}

	/**
	 * Display price (incl. or excl. tax per the woocommerce_tax_display_shop setting).
	 *
	 * Tax is calculated against the shop base location. This is a deliberate design
	 * choice, not a limitation to fix: the search index is a per-language, shared,
	 * cached JSON feed built without a customer session and distributed via the
	 * Clonable proxy, so customer-address-based rates (woocommerce_tax_based_on =
	 * 'shipping' | 'billing') cannot be — and intentionally are not — reflected here.
	 * The exact, address-dependent tax is resolved at cart/checkout, where the
	 * customer context exists. Feed prices are therefore base-location indicative.
	 *
	 * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_to_display
	 */
	private function getDisplayPrice(\WC_Product $product, ?float $price = null): ?float {
		if ($price === null) {
			return null;
		}

		return (float) wc_get_price_to_display($product, ['price' => $price]);
	}

	/**
	 * clonable_search_terms post meta value.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_post_meta/
	 */
	private function getClonableSearchTerms(int $post_id): string {
		$meta = get_post_meta($post_id, 'clonable_search_terms', true);
		return is_string($meta) ? $meta : '';
	}

	/**
	 * Post meta with internal/private keys filtered out (a few WC keys whitelisted).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_post_meta/
	 * @link https://developer.wordpress.org/reference/functions/maybe_unserialize/
	 */
	private function getAllPostMeta(int $post_id): array {
		$raw_meta = get_post_meta($post_id);
		if (!is_array($raw_meta)) {
			return [];
		}

		$meta            = [];
		$allowed_private = ['_sku', '_price', '_regular_price', '_sale_price', '_stock', '_stock_status'];

		foreach ($raw_meta as $key => $values) {
			if (str_starts_with($key, '_wp_')
				|| str_starts_with($key, '_edit_')
				|| str_starts_with($key, '_oembed_')
				|| $key === '_encloseme'
				|| $key === '_pingme'
			) {
				continue;
			}

			if (str_starts_with($key, '_') && !in_array($key, $allowed_private, true)) {
				continue;
			}

			$value = (count($values) === 1) ? $values[0] : $values;

			if (is_string($value)) {
				$value = maybe_unserialize($value);
				if (is_string($value)) {
					$decoded = json_decode($value, true);
					if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
						$value = $decoded;
					}
				}
			}

			$meta[$key] = $value;
		}

		return $meta;
	}

	/**
	 * Term data (categories or tags) for one post.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_the_terms/
	 * @param array|null $allowed_taxonomies Taxonomy-slug filter; null = no filter.
	 */
	private function getPostTermData(int $post_id, string $post_type, string $term_type, ?array $allowed_taxonomies = null): array {
		$taxonomies = $this->resolveTaxonomy($post_type, $term_type);
		if ($allowed_taxonomies !== null) {
			$taxonomies = array_values(array_intersect($taxonomies, $allowed_taxonomies));
		}
		$result = [];

		foreach ($taxonomies as $taxonomy) {
			$terms = get_the_terms($post_id, $taxonomy);
			if (!is_array($terms)) {
				continue;
			}
			foreach ($terms as $term) {
				$result[] = [
					'id'       => $term->term_id,
					'title'    => $term->name,
					'slug'     => $term->slug,
					'taxonomy' => $taxonomy,
				];
			}
		}

		return $result;
	}

	/**
	 * Deduplicated term index (categories or tags) across all post types.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_terms/
	 * @link https://developer.wordpress.org/reference/functions/is_wp_error/
	 * @link https://developer.wordpress.org/reference/functions/get_term_link/
	 * @param array|null $allowed_taxonomies Taxonomy-slug filter; null = no filter.
	 */
	private function buildTermIndex(array $post_types, string $term_type, ?array $allowed_taxonomies = null): array {
		$items       = [];
		$seen        = [];
		$is_category = ($term_type === 'category');

		foreach ($post_types as $post_type) {
			$taxonomies = $this->resolveTaxonomy($post_type, $term_type);
			if ($allowed_taxonomies !== null) {
				$taxonomies = array_values(array_intersect($taxonomies, $allowed_taxonomies));
			}
			foreach ($taxonomies as $taxonomy) {
				$terms = get_terms(
					[
						'taxonomy'   => $taxonomy,
						'hide_empty' => true,
					]
				);
				if (is_wp_error($terms)) {
					continue;
				}
				foreach ($terms as $term) {
					$key = $taxonomy . ':' . $term->term_id;
					if (isset($seen[$key])) {
						continue;
					}
					$seen[$key] = true;

					$term_link = get_term_link($term);
					$url       = is_wp_error($term_link) ? '' : str_replace(home_url(), '', $term_link);

					$entry = [
						'id'       => $term->term_id,
						'title'    => $term->name,
						'slug'     => $term->slug,
						'taxonomy' => $taxonomy,
						'url'      => $url,
						'count'    => $term->count,
					];

					if ($is_category) {
						$entry['parent_id']   = $term->parent;
						$entry['description'] = $term->description;
						$entry['image']       = $this->getTermImage($term->term_id, $taxonomy);
					}

					$items[] = $entry;
				}
			}
		}

		return $items;
	}

	/**
	 * Resolve taxonomy names for a post type + term type (preferred slugs first).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_object_taxonomies/
	 */
	private function resolveTaxonomy(string $post_type, string $term_type): array {
		// Preferred slugs for well-known post types — these are guaranteed to appear first
		// in the returned list when applicable. Auto-discovery below catches custom
		// taxonomies (e.g. 'brand' on products) that were previously dropped.
		$preferred = [
			'product' => [
				'category' => 'product_cat',
				'tag'      => 'product_tag',
			],
			'post'    => [
				'category' => 'category',
				'tag'      => 'post_tag',
			],
		];

		$result = [];
		if (isset($preferred[$post_type][$term_type])) {
			$result[] = $preferred[$post_type][$term_type];
		}

		$all_taxonomies = get_object_taxonomies($post_type, 'objects');
		foreach ($all_taxonomies as $tax) {
			$matches = ($term_type === 'category' && $tax->hierarchical)
				|| ($term_type === 'tag' && !$tax->hierarchical);
			if ($matches && !in_array($tax->name, $result, true)) {
				$result[] = $tax->name;
			}
		}

		return $result;
	}

	/**
	 * Term thumbnail URL (WooCommerce product_cat only).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_term_meta/
	 * @link https://developer.wordpress.org/reference/functions/wp_get_attachment_url/
	 */
	private function getTermImage(int $term_id, string $taxonomy): ?string {
		if ($taxonomy === 'product_cat') {
			$thumbnail_id = get_term_meta($term_id, 'thumbnail_id', true);
			if ($thumbnail_id) {
				return wp_get_attachment_url($thumbnail_id) ?: null;
			}
		}
		return null;
	}
}
