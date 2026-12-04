<?php

/**
 * Clone cache key for page caches that run before plugins load (WP Rocket advanced-cache.php).
 * Be aware: no WordPress functions available there.
 *
 * @package Clonable
 */

defined('ABSPATH') || exit;

if (!function_exists('clonable_clone_cache_key')) {
    /**
     * Cache key per clone from the Clonable headers. '' = original.
     *
     * @param array $server $_SERVER (or copy).
     * @return string 10 hex chars, or '' without clone headers.
     */
    function clonable_clone_cache_key(array $server): string
    {
        $domain    = (string) ($server['HTTP_CLONABLE_CLONE_DOMAIN'] ?? '');
        $subfolder = (string) ($server['HTTP_CLONABLE_CLONE_SUBFOLDER'] ?? '');
        $domain    = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $subfolder = strtolower(trim(trim($subfolder), '/'));

        if ($domain === '' && $subfolder === '') {
            return '';
        }

        return substr(md5($domain . '/' . $subfolder), 0, 10);
    }
}
