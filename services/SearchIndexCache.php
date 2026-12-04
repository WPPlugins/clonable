<?php

namespace Clonable\Services;

/**
 * On-disk JSON cache for the search index: uploads/clonable-cache/search-{key}.json.
 *
 * @link https://developer.wordpress.org/reference/functions/wp_upload_dir/
 * @link https://developer.wordpress.org/reference/functions/wp_mkdir_p/
 */
class SearchIndexCache {

	private const DIR    = 'clonable-cache';
	private const PREFIX = 'search-';

	/** @var resource|null Open incremental-write session handle. */
	private $writer_handle      = null;
	private string $writer_tmp  = '';
	private string $writer_path = '';

	// Resolved at call-time, not as class-const: WEEK_IN_SECONDS isn't guaranteed
	// defined at class-load (PHP 8 would fatal). Falls back to one week.
	private function ttl(): int {
		return defined('WEEK_IN_SECONDS') ? WEEK_IN_SECONDS : 7 * 24 * 60 * 60;
	}

	public function base_dir(): string {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit($uploads['basedir']) . self::DIR;

		if (!is_dir($dir)) {
			wp_mkdir_p($dir);
		}

		// Prevent directory listing of the public uploads folder.
		$index = $dir . '/index.html';
		if (!file_exists($index)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents($index, '');
		}

		return $dir;
	}

	public function path_for(string $key): string {
		return $this->base_dir() . '/' . self::PREFIX . $this->sanitize_key($key) . '.json';
	}

	/** Non-expired entry exists, without loading it. */
	public function is_fresh(string $key): bool {
		$path = $this->path_for($key);

		if (!is_file($path)) {
			return false;
		}

		return (time() - (int) filemtime($path)) <= $this->ttl();
	}

	/**
	 * Entry missing, or expires within $window seconds.
	 *
	 * @param string $key    Cache key.
	 * @param int    $window Seconds before expiry.
	 */
	public function expires_within(string $key, int $window): bool {
		$path = $this->path_for($key);

		if (!is_file($path)) {
			return true;
		}

		return (time() - (int) filemtime($path)) >= $this->ttl() - $window;
	}

	/** @return array<string,mixed>|null Null when missing or expired. */
	public function get(string $key): ?array {
		if (!$this->is_fresh($key)) {
			return null;
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents($this->path_for($key));
		if ($raw === false || $raw === '') {
			return null;
		}

		$data = json_decode($raw, true);

		return is_array($data) ? $data : null;
	}

	/**
	 * Open fresh cache entry for reading. Callers open FIRST, send headers after
	 * success — kills is_fresh()/read race (output started, file unreadable, no
	 * clean fallback).
	 *
	 * @return resource|null Read handle; null when missing/expired/unreadable.
	 */
	public function open_read(string $key) {
		if (!$this->is_fresh($key)) {
			return null;
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = @fopen($this->path_for($key), 'rb');

		return $handle === false ? null : $handle;
	}

	/**
	 * Echo raw cached bytes in chunks — no decode, flat memory. False only when
	 * nothing emitted (missing/expired/unreadable), so caller can send fallback.
	 *
	 * @link https://www.php.net/manual/en/function.fpassthru.php
	 */
	public function stream_to_output(string $key): bool {
		$handle = $this->open_read($key);
		if ($handle === null) {
			return false;
		}

		// fpassthru(): whole file never in memory.
		$bytes = fpassthru($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose($handle);

		return $bytes !== false;
	}

	/**
	 * Start incremental write session: chunks append to temp file, commit_write()
	 * publishes via atomic rename (mirrors {@see set()}) — readers never see
	 * half-written entry. One session per instance.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_generate_password/
	 */
	public function begin_write(string $key): bool {
		if ($this->writer_handle !== null) {
			return false;
		}

		$this->sweep_orphaned_tmp_files();

		$path = $this->path_for($key);
		$tmp  = $path . '.' . wp_generate_password(8, false) . '.tmp';

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = @fopen($tmp, 'wb');
		if ($handle === false) {
			return false;
		}

		$this->writer_handle = $handle;
		$this->writer_tmp    = $tmp;
		$this->writer_path   = $path;

		return true;
	}

	/** Append chunk to open write session. */
	public function append(string $chunk): bool {
		if ($this->writer_handle === null) {
			return false;
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		return fwrite($this->writer_handle, $chunk) !== false;
	}

	/** Close session, publish temp file atomically as cache entry. */
	public function commit_write(): bool {
		if ($this->writer_handle === null) {
			return false;
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose($this->writer_handle);
		$this->writer_handle = null;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$published = @rename($this->writer_tmp, $this->writer_path);
		if (!$published) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($this->writer_tmp);
		}

		// Session closed either way: later abort_write() = no-op.
		$this->writer_tmp = '';

		return $published;
	}

	/** Discard open session + temp file; existing cache entry stays untouched. */
	public function abort_write(): void {
		if ($this->writer_handle !== null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose($this->writer_handle);
			$this->writer_handle = null;
		}

		if ($this->writer_tmp !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($this->writer_tmp);
			$this->writer_tmp = '';
		}
	}

	/**
	 * Atomic write: one-shot write session (temp file + rename via commit_write()).
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @param array<string,mixed> $payload
	 */
	public function set(string $key, array $payload): bool {
		$json = wp_json_encode($payload);
		if ($json === false) {
			return false;
		}

		if (!$this->begin_write($key)) {
			return false;
		}

		if (!$this->append($json)) {
			$this->abort_write();
			return false;
		}

		return $this->commit_write();
	}

	/**
	 * Part key: '{base}-{build}-p{part}'.
	 *
	 * @param string $base  'source' or language key.
	 * @param string $build Build id.
	 * @param int    $part  Part number, from 1.
	 */
	public static function part_key(string $base, string $build, int $part): string {
		return $base . '-' . $build . '-p' . $part;
	}

	/**
	 * Delete parts (source + translated) of every build except $build. Full files stay.
	 *
	 * @link https://www.php.net/manual/en/function.glob.php
	 * @param string $build Build id to keep; '' = delete all parts.
	 */
	public function delete_parts_except(string $build): void {
		$files = glob($this->base_dir() . '/' . self::PREFIX . '*-p*.json');
		if (!is_array($files)) {
			return;
		}

		foreach ($files as $file) {
			if (preg_match('/^' . self::PREFIX . '[a-z0-9_]+-([a-z0-9]+)-p[0-9]+\.json$/', basename($file), $matches) !== 1) {
				continue;
			}
			if ($matches[1] === $build) {
				continue;
			}

            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($file);
		}
	}

	/** Delete every cached index file. */
	public function flush(): void {
		/**  Also orphaned .tmp files (writer died before commit).
		 *
		* @link https://www.php.net/manual/en/function.glob.php
		*/
		$files = glob($this->base_dir() . '/' . self::PREFIX . '*.json*');
		if (!is_array($files)) {
			return;
		}

		foreach ($files as $file) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($file);
		}
	}

	/**
	 * Delete temp files left behind by a build that never finished.
	 *
	 * @link https://www.php.net/manual/en/function.glob.php
	 */
	private function sweep_orphaned_tmp_files(): void {
		$files = glob($this->base_dir() . '/' . self::PREFIX . '*.tmp');
		if (!is_array($files)) {
			return;
		}

		// Same reason as ttl(): the constant is not guaranteed to be defined.
		$cutoff = time() - (defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 60 * 60);

		foreach ($files as $file) {
			$modified = @filemtime($file);
			if ($modified === false || $modified > $cutoff) {
				continue;
			}

            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink($file);
		}
	}

	// Whitelist a key to a safe filename fragment (path-traversal guard).
	private function sanitize_key(string $key): string {
		$key = preg_replace('/[^a-z0-9_-]/', '', strtolower($key));

		return ($key === null || $key === '') ? 'source' : $key;
	}
}
