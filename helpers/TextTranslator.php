<?php

namespace Clonable\Helpers;

use Clonable\Enums\ContentType;
use Clonable\Objects\ClonableConfig;

/**
 * Translate text.
 *
 * @param array $content
 * @return array
 */

class TextTranslator {

	/**
	 * Max content the Translations API accepts, in characters
	 */
	private const MAX_CONTENT_CHARS = 65536;

	/**
	 * Max text/plain content the Translations API accepts, in characters
	 */
	private const MAX_PLAIN_TEXT_CHARS = 16384;

	/**
	 * Translate a given string (plain text, HTML or JSON) using Clonable's Translations API.
	 * One retry on a gateway failure (502) or an incomplete translation (translation_done false).
	 *
	 * @param string      $content      The text, HTML or JSON to translate.
	 * @param string|null $cloneId      The clone ID for the desired target language (required for private keys).
	 * @param string      $contentType  ContentType value: text/plain, text/html or application/json.
	 *
	 * @return string                   The translated content, or $content when it exceeds the API limit.
	 *
	 * @throws \RuntimeException        If the request fails, the API returns an error or the translation stays incomplete.
	 *
	 * @link https://docs.clonable.net/create-4501000e0
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public static function translateText(
		string $content,
		?string $cloneId = null,
		string $contentType = 'text/html'
	): string {

		/*
		 * Request context added to every error message. Holds the size of the content, not the
		 * content itself: subjects and invoice HTML are personal data. Logging the full request
		 * body on failure (WP_DEBUG_LOG only) is currently disabled (see the commented-out catch).
		 * Bytes and characters are both reported because the API limit counts characters while a
		 * payload-too-large response counts bytes — they diverge on multibyte content.
		 */
		$meta = [
			'clone'        => $cloneId ?? '(none)',
			'content_type' => $contentType,
			'bytes'        => strlen($content),
			'chars'        => self::content_length($content),
		];

		if ($content === '') {
			throw new \RuntimeException(self::log_failure('content cannot be empty', $meta));
		}

		$type = ContentType::tryFrom($contentType);
		if ($type === null) {
			throw new \RuntimeException(
				self::log_failure('invalid content_type, expected text/plain, text/html or application/json', $meta)
			);
		}

		$max_chars = $type === ContentType::TEXT_PLAIN ? self::MAX_PLAIN_TEXT_CHARS : self::MAX_CONTENT_CHARS;
		if (self::content_length($content) > $max_chars) {
			self::log_debug(
				sprintf(
					'content skipped, %d chars exceeds the %d character API limit for %s',
					self::content_length($content),
					$max_chars,
					$contentType
				)
			);

			return $content; // Content length exceeds limit, return original content
		}

		$api_key = get_option('clonable_api_key');
		if (!is_string($api_key) || $api_key === '') {
			throw new \RuntimeException(self::log_failure('the clonable_api_key option is empty', $meta));
		}

		$url = 'https://' . ClonableConfig::GOCAPI_ENDPOINT . '/translations';

		$payload = [
			'content'      => $content,
			'content_type' => $contentType,
		];

		if ($cloneId !== null) {
			$payload['clone_id'] = $cloneId;
		} else {
			// For private API keys, clone_id is required.
			throw new \RuntimeException(self::log_failure('clone_id is required', $meta));
		}

		$request_body = json_encode($payload, JSON_UNESCAPED_UNICODE);
		if ($request_body === false) {
			throw new \RuntimeException(
				self::log_failure('could not JSON-encode the request: ' . json_last_error_msg(), $meta)
			);
		}

		// Request-body logging on failure is disabled; uncomment this try and the catch below to re-enable.
		// try {
		$meta['attempts'] = 1;
		$response         = self::request($url, $request_body, $api_key, $meta);

		// Docs: retry the entire request. Clonable reuses the parts it already translated.
		$retry_reason = self::retry_reason($response);
		if ($retry_reason !== null) {
			self::log_debug('retrying, ' . $retry_reason . ' | ' . self::format_meta($meta));
			$meta['attempts'] = 2;
			$response         = self::request($url, $request_body, $api_key, $meta);
		}

		return self::parse_response($response, $meta);
		// } catch (\RuntimeException $e) {
		// Exact payload that was sent, so the failure can be replayed against the API.
		// self::log_debug('request body (' . self::format_meta($meta) . '): ' . $request_body);
		// throw $e;
		// }
	}

	/**
	 * POST request body to Translations API. Adds request time to $meta['ms'].
	 *
	 * @param string               $url          Translations endpoint.
	 * @param string               $request_body JSON payload.
	 * @param string               $api_key      Private API key.
	 * @param array<string, mixed> $meta         Request context, ms added.
	 * @return array{status: int, body: string, content_type: string, curl_err_no: int, curl_err_msg: string}
	 *
	 * @throws \RuntimeException When cURL cannot start.
	 */
	private static function request(string $url, string $request_body, string $api_key, array &$meta): array {
		$curl_handle = curl_init($url);
		if ($curl_handle === false) {
			throw new \RuntimeException(self::log_failure('could not initialise cURL', $meta));
		}

		curl_setopt_array(
			$curl_handle,
			[
				CURLOPT_POST           => true,
				CURLOPT_HTTPHEADER     => [
					'Content-Type: application/json',
					'Authorization: Bearer ' . $api_key,
				],
				CURLOPT_POSTFIELDS     => $request_body,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 30,
				CURLOPT_USERAGENT      => 'Clonable Wordpress ' . CLONABLE_VERSION . ' (curl)',
			]
		);

		$response_body = curl_exec($curl_handle);
		$response      = [
			'status'       => (int) curl_getinfo($curl_handle, CURLINFO_HTTP_CODE),
			'body'         => is_string($response_body) ? $response_body : '',
			'content_type' => (string) curl_getinfo($curl_handle, CURLINFO_CONTENT_TYPE),
			'curl_err_no'  => curl_errno($curl_handle),
			'curl_err_msg' => curl_error($curl_handle),
		];
		$meta['ms']    = ($meta['ms'] ?? 0) + (int) round(curl_getinfo($curl_handle, CURLINFO_TOTAL_TIME) * 1000);
		curl_close($curl_handle);

		return $response;
	}

	/**
	 * Why a retry is worth it: gateway failure or incomplete translation. Null = no retry.
	 * No retry on cURL errors: a timeout retried doubles the wait.
	 *
	 * @param array{status: int, body: string, content_type: string, curl_err_no: int, curl_err_msg: string} $response Response from request().
	 */
	private static function retry_reason(array $response): ?string {
		if ($response['curl_err_no'] !== 0) {
			return null;
		}

		if ($response['status'] === 502) {
			return 'gateway failure (HTTP 502)';
		}

		if ($response['status'] !== 200) {
			return null;
		}

		$json = json_decode($response['body'], true);

		return is_array($json) && ($json['translation_done'] ?? true) === false ? 'translation incomplete' : null;
	}

	/**
	 * Translation from API response. Missing translation_done = done (API still in development).
	 *
	 * @param array{status: int, body: string, content_type: string, curl_err_no: int, curl_err_msg: string} $response Response from request().
	 * @param array<string, mixed>                                                                           $meta     Request context.
	 *
	 * @throws \RuntimeException On cURL error, API error, invalid response or incomplete translation.
	 */
	private static function parse_response(array $response, array $meta): string {
		$status       = $response['status'];
		$body         = $response['body'];
		$content_type = $response['content_type'];

		if ($response['curl_err_no'] !== 0) {
			throw new \RuntimeException(
				self::log_failure(
					sprintf('cURL error (%d): %s', $response['curl_err_no'], $response['curl_err_msg']),
					$meta
				)
			);
		}

		if ($body === '') {
			throw new \RuntimeException(self::log_failure('empty response from API', $meta, $status));
		}

		// Status is checked before the JSON decode, so an HTML error page from a proxy is
		// reported with its real status instead of as "invalid JSON".
		if ($status !== 200) {
			throw new \RuntimeException(self::log_failure('API error', $meta, $status, $body, $content_type));
		}

		// A 200 $body may hold personal data: do not log it.
		$meta['response_type']  = $content_type;
		$meta['response_bytes'] = strlen($body);

		$json = json_decode($body, true);
		if (!is_array($json)) {
			throw new \RuntimeException(self::log_failure('invalid JSON response', $meta, $status));
		}

		if (!isset($json['translation']) || !is_string($json['translation'])) {
			throw new \RuntimeException(self::log_failure("missing or non-string 'translation' in API response", $meta, $status));
		}

		// Partial translation or out of credits: callers keep the original, never a half-translated text.
		if (($json['translation_done'] ?? true) === false) {
			throw new \RuntimeException(self::log_failure('translation incomplete (translation_done false)', $meta));
		}

		return $json['translation'];
	}

	/**
	 * Character count, byte count when mbstring is missing.
	 */
	private static function content_length(string $content): int {
		return function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
	}

	/**
	 * Debug-log a message, API key masked. WP_DEBUG_LOG only: production stays clean.
	 * Callers log failed translations here too, never with a bare error_log().
	 */
	public static function log_debug(string $message): void {
		if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
			return;
		}

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(self::mask_api_key('Clonable translator ' . $message));
	}

	/**
	 * Request context as "key=value key=value".
	 *
	 * @param array<string, mixed> $meta Request context (clone, sizes, duration).
	 */
	private static function format_meta(array $meta): string {
		$context = [];
		foreach ($meta as $key => $value) {
			$context[] = $key . '=' . $value;
		}

		return implode(' ', $context);
	}

	/**
	 * Replace the API key with *** so it never lands in a log, even when echoed back.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	private static function mask_api_key(string $message): string {
		$api_key = get_option('clonable_api_key');
		if (is_string($api_key) && $api_key !== '') {
			$message = str_replace($api_key, '***', $message);
		}

		return $message;
	}

	/**
	 * single-line message for a failed translation call.
	 *
	 * @param string               $headline    What went wrong, in a few words.
	 * @param array<string, mixed> $meta        Request context (clone, sizes, duration).
	 * @param int                  $status      HTTP status, 0 when there was no response.
	 * @param string               $body        Raw response body, empty when there was none.
	 * @param string               $contentType Response content type, used to spot HTML error pages.
	 */
	private static function log_failure(
		string $headline,
		array $meta,
		int $status = 0,
		string $body = '',
		string $contentType = ''
	): string {
		$parts = [$headline . ($status > 0 ? ' (HTTP ' . $status . ')' : '')];

		if ($body !== '') {
			$json = json_decode($body, true);
			$json = is_array($json) ? $json : null;

			$code        = '';
			$description = '';
			$fields      = [];

			if ($json !== null) {
				foreach (['error_code', 'code'] as $key) {
					if (isset($json[$key]) && is_scalar($json[$key]) && (string) $json[$key] !== '') {
						$code = (string) $json[$key];
						break;
					}
				}

				// error_message is the odd one out in the API, but a documented shape.
				foreach (['error_description', 'error_message', 'message', 'detail', 'title', 'error'] as $key) {
					if (isset($json[$key]) && is_scalar($json[$key]) && (string) $json[$key] !== '') {
						$description = (string) $json[$key];
						break;
					}
				}

				// errors is the documented key (list of {field, rule, message}); error_fields is the older shape.
				foreach (['error_fields', 'errors'] as $key) {
					if (isset($json[$key]) && is_array($json[$key]) && $json[$key] !== []) {
						$fields = $json[$key];
						break;
					}
				}
			}

			/*
			 * Body was not JSON
			*/
			if ($description === '' && $json === null) {
				$trimmed = ltrim($body);
				$is_html = stripos($contentType, 'text/html') !== false
					|| ($trimmed !== '' && $trimmed[0] === '<');

				if ($is_html) {
					if ($code === '') {
						$code = 'html_response';
					}
					// On a proxy error page the <title> is the informative part.
					$text = preg_match('#<title[^>]*>(.*?)</title>#is', $trimmed, $matches) === 1 ? $matches[1] : (string) preg_replace('/<[^>]*>/', ' ', $trimmed);
				} else {
					$text = $trimmed;
				}

				$text        = trim( (string) preg_replace('/\s+/', ' ', $text));
				$description = strlen($text) > 200 ? substr($text, 0, 200) . '…' : $text;
			}

			if ($description === '') {
				$description = match (true) {
					$status === 400 => 'Bad request.',
					$status === 401 => 'Unauthenticated (check the Clonable API key).',
					$status === 403 => 'Forbidden.',
					$status === 404 => 'Endpoint not found.',
					$status === 413 => 'Payload too large.',
					$status === 422 => 'Validation failed.',
					$status === 429 => 'Rate limited.',
					$status >= 500  => 'Upstream server error.',
					default         => 'No error description returned.',
				};
			}

			$parts[] = ($code !== '' ? $code : 'http_' . $status) . ': ' . $description;

			if ($fields !== []) {
				$flat = [];
				foreach ($fields as $field => $messages) {
					// Documented shape: {field, rule, message} per error.
					if (is_array($messages) && isset($messages['field']) && is_scalar($messages['field'])) {
						$message = isset($messages['message']) && is_scalar($messages['message']) ? (string) $messages['message'] : '';
						$rule    = isset($messages['rule']) && is_scalar($messages['rule']) ? ' (' . $messages['rule'] . ')' : '';
						$flat[]  = $messages['field'] . ': ' . $message . $rule;
						continue;
					}
					$flat[] = $field . ': ' . implode(', ', array_filter( (array) $messages, 'is_scalar'));
				}
				$parts[] = 'fields: ' . implode('; ', $flat);
			}

			$snippet = trim( (string) preg_replace('/\s+/', ' ', $body));
			$parts[] = 'body: ' . (strlen($snippet) > 500 ? substr($snippet, 0, 500) . '…' : $snippet);
		}

		$parts[] = self::format_meta($meta);

		return self::mask_api_key(implode(' | ', $parts));
	}

	/*
		* Translate a document (HTML or plain text) using the TextTranslator.
		* @param string $clone_id The clone ID to translate for.
		* @param string|null $content The content to translate.
		* @param bool $minify_html Whether to minify HTML content before translation.
		* @return string|null The translated content, or original if no translation occurred.
	*/
	public static function translate_document(string $clone_id, ?string $content, $minify_html = false): ?string {
		if (empty($content) || empty($clone_id)) {
			return $content;
		}

		$content      = trim($content);
		$content_type = Functions::determine_content_type($content);
		if ($content_type === null) {
			return $content;
		}
		$is_html = $content_type === ContentType::TEXT_HTML->value;

		// if HTML, minify and clean it first
		if ($is_html && $minify_html) {
			$content = Functions::minify_html($content);
		}

		// Checked after minifying: that can bring content back under the limit.
		if (self::content_length($content) > self::MAX_CONTENT_CHARS) {
			self::log_debug(
				sprintf(
					'document skipped, %d chars exceeds the %d character API limit',
					self::content_length($content),
					self::MAX_CONTENT_CHARS
				)
			);

			// Content length exceeds limit, return original content
			return $content;
		}

		// $translate function that translates a single chunk
		$translate = static function (string $text) use ($clone_id, $content_type): string {
			return TextTranslator::translateText($text, $clone_id, $content_type);
		};

		// Content within charlength limits: translate in one go.
		try {
			return $translate($content);
		} catch (\Throwable $e) {
			self::log_debug('translate_document error: ' . $e->getMessage());
			return $content;
		}
	}
}
