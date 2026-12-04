<?php

namespace Clonable\Objects;

class ClonableResponse {
	/* @var string $body */
	private $body;
	/* @var array $headers */
	private $headers;
	/* @var integer $code */
	private $code;
	/* @var boolean $is_error */
	private $is_connection_error;
	/* @var boolean $is_error */
	private $not_closed_cleanly;

	public function __construct($body, $headers, $code, $is_connection_error = false, bool $not_closed_cleanly = false) {
		$this->body                = $body;
		$this->headers             = $headers;
		$this->code                = $code;
		$this->is_connection_error = $is_connection_error;
		$this->not_closed_cleanly   = $not_closed_cleanly;
	}

	/**
	 * Get the request body
	 *
	 * @return string
	 */
	public function get_body() {
		return $this->body;
	}

	/**
	 * Get the request headers
	 *
	 * @return array
	 */
	public function get_headers() {
		return $this->headers;
	}

	/**
	 * Get the status code of the request
	 *
	 * @return int
	 */
	public function get_code() {
		return $this->code;
	}

	/**
	 * Returns true when there was a connection error within the cURL request.
	 * This makes more sense to check instead of the error code for the circuit breaker.
	 *
	 * @return bool|mixed
	 */
	public function is_connection_error() {
		return $this->is_connection_error;
	}

	public function probably_bot_failure() {
		return $this->not_closed_cleanly;
	}

	/**
	 * Status for failed upstream request. cURL gives 0 (or code sent before connection
	 * broke); status_header(0) sends nothing, so error page went out as 200.
	 * Upstream error code (400+) stays, rest becomes 504 (timeout) or 502.
	 *
	 * @param int  $http_code CURLINFO_RESPONSE_CODE of failed request.
	 * @param bool $timed_out Whether cURL error was a timeout.
	 * @return int
	 */
	public static function error_status(int $http_code, bool $timed_out): int {
		if ($http_code >= 400) {
			return $http_code;
		}

		return $timed_out ? 504 : 502;
	}
}
