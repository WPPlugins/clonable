<?php

namespace Clonable\Objects;

/**
 * @property-read string|null $reply_to
 * @property-read string|null $from_address
 * @property-read string|null $sender_name
 * @property-read string|null $email_logo
 */
class MailHeaders {
	private array $headers;

	public function __construct(array $header_info) {
		$this->headers = $header_info;
	}

	public function __get(string $name): ?string {
		if (!in_array($name, ['reply_to', 'from_address', 'sender_name', 'email_logo'], true)) {
			throw new \LogicException('Unknown mail header property: ' . $name);
		}
		$value = $this->headers[$name] ?? null;
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value !== '' ? $value : null;
	}

	public function __isset(string $name): bool {
		return $this->__get($name) !== null;
	}

	public function __set(string $name, mixed $value): void {
		throw new \LogicException('Mail headers are read-only.');
	}
}
