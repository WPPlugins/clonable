<?php

namespace Clonable\Helpers;

class Json {
	public static function handle_input($input, $associative = null) {
		// str_replace needed because of incorrect inline character escaping of php json parsing
		// good explanation: https://stackoverflow.com/questions/32056940/how-to-deal-with-backslashes-in-json-strings-php/32057601#32057601
		return json_decode(str_replace('\\', '', $input), $associative);
	}

	public static function handle_output($input) {
		return str_replace('\\"', '"', $input);
	}

	/**
	 * JSON list to array, never null. Junk gives [].
	 * Fallback strips backslashes: repairs legacy d\'Italia.
	 *
	 * @param mixed $raw Option value.
	 * @return array
	 */
	public static function decode_array(mixed $raw): array {
		if (!is_string($raw)) {
			return [];
		}

		$decoded = json_decode($raw);
		if (!is_array($decoded)) {
			$decoded = self::handle_input($raw);
		}

		return is_array($decoded) ? $decoded : [];
	}
}
