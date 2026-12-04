<?php

namespace Clonable\Services;

/**
 * Sends cached index to browser without proxy: ETag/304 + gzip. Caller exits.
 */
class SearchIndexResponder {

	/** Read + gzip chunk size. */
	private const CHUNK_BYTES = 65536;

	/**
	 * Header sink: (line, replace).
	 *
	 * @var callable(string, bool): void
	 */
	private $send_header;

	/**
	 * Status sink.
	 *
	 * @var callable(int): void
	 */
	private $send_status;

	/**
	 * Body stream; null = PHP output.
	 *
	 * @var resource|null
	 */
	private $output;

	/**
	 * Set up responder. Defaults = real response.
	 *
	 * @link https://developer.wordpress.org/reference/functions/status_header/
	 * @param callable|null $send_header Header sink (line, replace); default header().
	 * @param callable|null $send_status Status sink; default status_header().
	 * @param resource|null $output      Body stream; default PHP output.
	 */
	public function __construct(?callable $send_header = null, ?callable $send_status = null, $output = null) {
		$this->send_header = $send_header ?? static function (string $line, bool $replace): void {
			header($line, $replace);
		};
		$this->send_status = $send_status ?? static function (int $code): void {
			status_header($code);
		};
		$this->output      = is_resource($output) ? $output : null;
	}

	/**
	 * Send cached file: 304 when unchanged, else 200 (gzip when allowed). Closes $handle.
	 *
	 * @link https://www.php.net/manual/en/function.fstat.php
	 * @param resource             $handle  Open cache file, at start.
	 * @param string               $key     Cache key, part of ETag.
	 * @param array<string,string> $headers Name => value, sent with 200 and 304.
	 * @param array<string,mixed>  $server  Request vars, e.g. $_SERVER.
	 * @return int Status sent.
	 */
	public function send($handle, string $key, array $headers, array $server): int {
		$stat = fstat($handle);

		// Also on 304: caches key the stored variant on it.
		$headers['Vary'] = 'Accept-Encoding';

		// No stat: no validators, never 304.
		if (is_array($stat)) {
			$etag = self::etag($key, (int) $stat['mtime'], (int) $stat['size']);

			$headers['ETag']          = $etag;
			$headers['Last-Modified'] = gmdate('D, d M Y H:i:s', (int) $stat['mtime']) . ' GMT';
			$headers['Cache-Control'] = 'no-cache';

			if (self::etag_matches($etag, (string) ($server['HTTP_IF_NONE_MATCH'] ?? ''))) {
				($this->send_status)(304);
				$this->emit_headers($headers);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose($handle);

				return 304;
			}
		}

		$context = false;
		if (self::accepts_gzip( (string) ($server['HTTP_ACCEPT_ENCODING'] ?? '')) && self::can_gzip()) {
			$context = deflate_init(ZLIB_ENCODING_GZIP);
		}

		if ($context !== false) {
			$headers['Content-Encoding'] = 'gzip';
		} elseif (is_array($stat)) {
			$headers['Content-Length'] = (string) $stat['size'];
		}

		($this->send_status)(200);
		$this->emit_headers($headers);

		if ($context !== false) {
			$this->stream_gzip($handle, $context);
		} else {
			$this->stream_plain($handle);
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose($handle);

		return 200;
	}

	/**
	 * Weak ETag: same tag for gzip and plain body of one file.
	 *
	 * @param string $key   Cache key.
	 * @param int    $mtime File mtime.
	 * @param int    $size  File size in bytes.
	 */
	public static function etag(string $key, int $mtime, int $size): string {
		return 'W/"' . md5($key . '|' . $mtime . '|' . $size) . '"';
	}

	/**
	 * If-None-Match hit? Weak compare, list and '*' allowed.
	 *
	 * @param string $etag          Current ETag.
	 * @param string $if_none_match Request header value.
	 */
	public static function etag_matches(string $etag, string $if_none_match): bool {
		$if_none_match = trim($if_none_match);
		if ($if_none_match === '') {
			return false;
		}

		if ($if_none_match === '*') {
			return true;
		}

		$current = self::opaque_tag($etag);
		foreach (explode(',', $if_none_match) as $candidate) {
			if (self::opaque_tag(trim($candidate)) === $current) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Accept-Encoding allows gzip? 'gzip;q=0' = no.
	 *
	 * @param string $accept_encoding Request header value.
	 */
	public static function accepts_gzip(string $accept_encoding): bool {
		foreach (explode(',', strtolower($accept_encoding)) as $entry) {
			$params = array_map('trim', explode(';', $entry));
			$coding = array_shift($params);
			if ($coding !== 'gzip' && $coding !== 'x-gzip') {
				continue;
			}

			foreach ($params as $param) {
				if (preg_match('/^q\s*=\s*([0-9.]+)$/', $param, $matches) === 1 && (float) $matches[1] <= 0.0) {
					continue 2;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Server can gzip? Not when zlib.output_compression already does.
	 *
	 * @link https://www.php.net/manual/en/zlib.configuration.php
	 */
	private static function can_gzip(): bool {
		if (!function_exists('deflate_init')) {
			return false;
		}

		$output_compression = strtolower(trim( (string) ini_get('zlib.output_compression')));

		return in_array($output_compression, ['', '0', 'off'], true);
	}

	/**
	 * Tag without W/ prefix and host compression suffix (mod_deflate "-gzip").
	 *
	 * @param string $tag ETag value.
	 */
	private static function opaque_tag(string $tag): string {
		if (strncmp($tag, 'W/', 2) === 0) {
			$tag = substr($tag, 2);
		}

		return (string) preg_replace('/-(gzip|br|deflate)"$/', '"', $tag);
	}

	/**
	 * Emit headers. Vary appends: REST CORS may have sent Vary: Origin already.
	 *
	 * @param array<string,string> $headers Name => value.
	 */
	private function emit_headers(array $headers): void {
		foreach ($headers as $name => $value) {
			($this->send_header)($name . ': ' . $value, $name !== 'Vary');
		}
	}

	/**
	 * Stream plain bytes.
	 *
	 * @link https://www.php.net/manual/en/function.fpassthru.php
	 * @param resource $handle Open cache file.
	 */
	private function stream_plain($handle): void {
		if ($this->output === null) {
			fpassthru($handle);
			return;
		}

		stream_copy_to_stream($handle, $this->output);
	}

	/**
	 * Stream gzip in chunks.
	 *
	 * @link https://www.php.net/manual/en/function.deflate-add.php
	 * @param resource        $handle  Open cache file.
	 * @param \DeflateContext $context From deflate_init().
	 */
	private function stream_gzip($handle, $context): void {
		while (!feof($handle)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread($handle, self::CHUNK_BYTES);
			if ($chunk === false) {
				break;
			}

			$compressed = deflate_add($context, $chunk, ZLIB_NO_FLUSH);
			if ($compressed === false) {
				break;
			}

			$this->write($compressed);
		}

		$this->write( (string) deflate_add($context, '', ZLIB_FINISH));
	}

	/**
	 * Body bytes out.
	 *
	 * @param string $bytes Raw bytes.
	 */
	private function write(string $bytes): void {
		if ($bytes === '') {
			return;
		}

		if ($this->output === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary JSON/gzip body.
			echo $bytes;
			return;
		}

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fwrite($this->output, $bytes);
	}
}
