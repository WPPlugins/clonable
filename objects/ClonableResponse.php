<?php

namespace Clonable\Objects;

class ClonableResponse {
    /* @var string $body */
    private $body;
    /* @var array $headers */
    private $headers;
    /* @var integer $code */
    private $code;

    public function __construct($body, $headers, $code) {
        $this->body = $body;
        $this->headers = $headers;
        $this->code = $code;
    }

    /**
     * Get the request body
     * @return string
     */
    public function get_body() {
        return $this->body;
    }

    /**
     * Get the request headers
     * @return array
     */
    public function get_headers() {
        return $this->headers;
    }

    /**
     * Get the status code of the request
     * @return int
     */
    public function get_code() {
        return $this->code;
    }
}