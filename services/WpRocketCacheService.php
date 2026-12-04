<?php

namespace Clonable\Services;

defined('ABSPATH') || exit;

/**
 * WP Rocket: own page cache variant per clone (subfolder + subdomain).
 *
 * Clone requests hit the origin with origin host + URL; only Clonable headers differ.
 * advanced-cache.php maps those headers to dynamic cookie `clonable_clone`, so WP Rocket
 * stores index-https-<key>.html next to index-https.html. Purge per URL removes all variants.
 * Hooks are inert without WP Rocket.
 *
 * Off switch: define('CLONABLE_WP_ROCKET_COMPAT', false)
 */
class WpRocketCacheService
{
    public const COOKIE          = 'clonable_clone';
    public const VERSION_OPTION  = 'clonable_wp_rocket_files_version';
    public const COMPAT_CONSTANT = 'CLONABLE_WP_ROCKET_COMPAT';

    // Failed rewrite: retry max once per hour, notice meanwhile.
    private const RETRY_TRANSIENT = 'clonable_wp_rocket_retry';

    // VERSION_OPTION value once Clonable parts are stripped (switch off).
    private const CLEANED = 'off';

    private const HOOKS = array(
        'rocket_advanced_cache_file'   => 'filter_advanced_cache_file',
        'rocket_cache_dynamic_cookies' => 'filter_dynamic_cookies',
        'rocket_htaccess_mod_rewrite'  => 'filter_htaccess_rules',
    );

    private const MARKER = '// BEGIN Clonable';

    // WP Rocket template line; our block goes right after it, before WP Rocket copies $_COOKIE.
    private const ABSPATH_GUARD = "defined( 'ABSPATH' ) || exit;";

    private const ADVANCED_CACHE_BLOCK = array(
        '// BEGIN Clonable: clone key as WP Rocket dynamic cookie.',
        'unset( $_COOKIE[%cookie%] );',
        'if ( is_file( %file% ) ) {',
        "\tinclude_once %file%;",
        '}',
        "if ( function_exists( 'clonable_clone_cache_key' ) ) {",
        "\t\$clonable_clone_key = clonable_clone_cache_key( \$_SERVER );",
        "\tif ( '' !== \$clonable_clone_key ) {",
        "\t\t\$_COOKIE[%cookie%] = \$clonable_clone_key;",
        "\t}",
        "\tunset( \$clonable_clone_key );",
        '}',
        '// END Clonable',
    );

    // Serving rule of WP Rocket's mod_rewrite block; clone conditions go in front.
    private const HTACCESS_ANCHOR = 'RewriteCond %{REQUEST_METHOD} GET';

    private const HTACCESS_CONDITIONS = array(
        'RewriteCond %{HTTP:Clonable-Clone-Domain} ^$',
        'RewriteCond %{HTTP:Clonable-Clone-Subfolder} ^$',
    );

    /**
     * Register WP Rocket hooks. Switch off: only strip earlier Clonable parts.
     *
     * @link https://developer.wordpress.org/reference/functions/add_filter/
     * @link https://developer.wordpress.org/reference/functions/add_action/
     */
    public static function register(): void
    {
        if (!self::enabled()) {
            add_action('admin_init', array(self::class, 'maybe_cleanup'));
            return;
        }

        foreach (self::HOOKS as $hook => $method) {
            add_filter($hook, array(self::class, $method));
        }

        add_action('admin_init', array(self::class, 'maybe_regenerate'));
        add_action('admin_notices', array(self::class, 'render_failed_notice'));
    }

    /**
     * On unless CLONABLE_WP_ROCKET_COMPAT is false (wp-config.php).
     */
    public static function enabled(): bool
    {
        return !defined(self::COMPAT_CONSTANT) || (bool) constant(self::COMPAT_CONSTANT);
    }

    /**
     * Inject header -> cookie block into advanced-cache.php. Once; unknown template = untouched.
     *
     * @param mixed $content advanced-cache.php content.
     * @return mixed
     */
    public static function filter_advanced_cache_file($content)
    {
        if (!is_string($content) || str_contains($content, self::MARKER)) {
            return $content;
        }

        $position = strpos($content, self::ABSPATH_GUARD);
        if ($position === false) {
            return $content;
        }

        $block = strtr(
            implode("\n", self::ADVANCED_CACHE_BLOCK),
            array(
                '%cookie%' => var_export(self::COOKIE, true),
                '%file%'   => var_export(self::key_file(), true),
            )
        );

        return substr_replace($content, "\n\n" . $block, ($position + strlen(self::ABSPATH_GUARD)), 0);
    }

    /**
     * Add clone cookie to WP Rocket dynamic cookies (cache file per value).
     *
     * @param mixed $cookies Dynamic cookies.
     * @return array
     */
    public static function filter_dynamic_cookies($cookies): array
    {
        $cookies = is_array($cookies) ? $cookies : array();
        if (!in_array(self::COOKIE, $cookies, true)) {
            $cookies[] = self::COOKIE;
        }
        return $cookies;
    }

    /**
     * Apache serves static files only without clone headers; clones go through advanced-cache.php.
     * Unknown rules: static serving off. Already off (false): keep.
     *
     * @param mixed $rules mod_rewrite rules.
     * @return mixed
     */
    public static function filter_htaccess_rules($rules)
    {
        if (!is_string($rules) || $rules === '' || str_contains($rules, self::HTACCESS_CONDITIONS[0])) {
            return $rules;
        }

        $position = strpos($rules, self::HTACCESS_ANCHOR);
        if ($position === false) {
            return false;
        }

        return substr_replace($rules, implode(PHP_EOL, self::HTACCESS_CONDITIONS) . PHP_EOL, $position, 0);
    }

    /**
     * Once per Clonable version: rewrite WP Rocket files (install, update, FTP deploy).
     * Done only when the files carry our parts; else retry max once per hour.
     * No AJAX: no file writes during (anonymous) admin-ajax requests.
     *
     * @link https://developer.wordpress.org/reference/functions/wp_doing_ajax/
     * @link https://developer.wordpress.org/reference/functions/get_option/
     * @link https://developer.wordpress.org/reference/functions/update_option/
     * @link https://developer.wordpress.org/reference/functions/get_transient/
     * @link https://developer.wordpress.org/reference/functions/set_transient/
     * @link https://developer.wordpress.org/reference/functions/delete_transient/
     */
    public static function maybe_regenerate(): void
    {
        if (wp_doing_ajax() || get_option(self::VERSION_OPTION) === CLONABLE_VERSION || !self::rocket_active()) {
            return;
        }

        $retry_due = !get_transient(self::RETRY_TRANSIENT);
        if ($retry_due) {
            self::regenerate();
        }

        // Also picks up a fix in between, e.g. WP Rocket settings saved.
        if (self::files_ready()) {
            update_option(self::VERSION_OPTION, CLONABLE_VERSION);
            delete_transient(self::RETRY_TRANSIENT);
            return;
        }

        if ($retry_due) {
            set_transient(self::RETRY_TRANSIENT, 1, HOUR_IN_SECONDS);
        }
    }

    /**
     * Switch off: rewrite WP Rocket files without our hooks, once.
     *
     * @link https://developer.wordpress.org/reference/functions/wp_doing_ajax/
     * @link https://developer.wordpress.org/reference/functions/get_option/
     * @link https://developer.wordpress.org/reference/functions/update_option/
     */
    public static function maybe_cleanup(): void
    {
        if (wp_doing_ajax() || get_option(self::VERSION_OPTION) === self::CLEANED) {
            return;
        }

        if (self::regenerate()) {
            update_option(self::VERSION_OPTION, self::CLEANED);
        }
    }

    /**
     * WP Rocket files carry our parts: block in advanced-cache.php, cookie in config file(s).
     * advanced-cache.php not managed by WP Rocket (host filter): nothing to check there.
     *
     * @link https://developer.wordpress.org/reference/functions/apply_filters/
     */
    public static function files_ready(): bool
    {
        $manages_advanced_cache = (bool) apply_filters('rocket_generate_advanced_cache_file', true);
        if ($manages_advanced_cache && !str_contains(self::read_file(WP_CONTENT_DIR . '/advanced-cache.php'), self::MARKER)) {
            return false;
        }

        $config_files = function_exists('get_rocket_config_file') ? get_rocket_config_file()[0] : array();
        $config_files = is_array($config_files) ? $config_files : array();
        foreach ($config_files as $config_file) {
            if (!str_contains(self::read_file($config_file), self::COOKIE)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Warn admins while WP Rocket files lack our parts: clones share the original's page cache.
     *
     * @link https://developer.wordpress.org/reference/functions/current_user_can/
     * @link https://developer.wordpress.org/reference/functions/get_transient/
     * @link https://developer.wordpress.org/reference/functions/get_option/
     * @link https://developer.wordpress.org/reference/functions/esc_html_e/
     */
    public static function render_failed_notice(): void
    {
        $failed = get_transient(self::RETRY_TRANSIENT) && get_option(self::VERSION_OPTION) !== CLONABLE_VERSION;
        if (!$failed || !current_user_can('manage_options')) {
            return;
        }
        ?>
		<div class="notice notice-warning">
			<p><?php esc_html_e('Clonable could not prepare WP Rocket for clones: advanced-cache.php or the WP Rocket config file is not writable or was not updated. Until this is fixed, clones share the page cache of the original site. Saving the WP Rocket settings rewrites these files.', 'clonable'); ?></p>
		</div>
		<?php
    }

    /**
     * Clonable deactivation: drop hooks, rewrite WP Rocket files without them.
     *
     * @link https://developer.wordpress.org/reference/functions/remove_filter/
     * @link https://developer.wordpress.org/reference/functions/delete_option/
     */
    public static function deactivate(): void
    {
        foreach (self::HOOKS as $hook => $method) {
            remove_filter($hook, array(self::class, $method));
        }

        self::regenerate();
        delete_option(self::VERSION_OPTION);
    }

    /**
     * Rewrite .htaccess, config file and advanced-cache.php with current filters.
     *
     * @return bool false = WP Rocket not active.
     */
    public static function regenerate(): bool
    {
        if (!self::rocket_active()) {
            return false;
        }

        if (function_exists('flush_rocket_htaccess')) {
            flush_rocket_htaccess();
        }

        rocket_generate_config_file();

        if (function_exists('rocket_generate_advanced_cache_file')) {
            rocket_generate_advanced_cache_file();
        }

        return true;
    }

    private static function rocket_active(): bool
    {
        return function_exists('rocket_generate_config_file');
    }

    /**
     * Local file contents; '' when missing or unreadable.
     */
    private static function read_file(string $file): string
    {
        if (!is_readable($file)) {
            return '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        return (string) file_get_contents($file);
    }

    /**
     * Absolute path of the key helper, included by advanced-cache.php.
     */
    private static function key_file(): string
    {
        return dirname(__DIR__) . '/compat/clone-cache-key.php';
    }
}
