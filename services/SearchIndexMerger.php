<?php

namespace Clonable\Services;

/**
 * Overlays translated text from the untrusted client payload onto the trusted
 * server-built source. Structure (ids, urls, prices) stays from the source; only
 * text fields are taken from the client, each sanitised.
 *
 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
 */
class SearchIndexMerger {

	/**
	 * @param array<string,mixed> $sourcePayload Trusted, server-built index.
	 * @param array<string,mixed> $clientPayload Untrusted, client-submitted index.
	 * @return array<string,mixed>|null Null when the payloads' text fields don't line up.
	 */
	public function merge(array $sourcePayload, array $clientPayload): ?array {
		if (!isset($sourcePayload['clonable_search'], $clientPayload['clonable_search'])
			|| !is_array($sourcePayload['clonable_search'])
			|| !is_array($clientPayload['clonable_search'])
		) {
			return null;
		}

		$client_strings = $this->collect($clientPayload['clonable_search']);
		$source_strings = $this->collect($sourcePayload['clonable_search']);

		// Same count = same fields in the same order; otherwise positional mapping is unsafe.
		if (count($client_strings) !== count($source_strings)) {
			return null;
		}

		$cursor  = 0;
		$applier = static function (string $value) use (&$cursor, $client_strings): string {
			$translated = $client_strings[$cursor] ?? $value;
			++$cursor;
			return sanitize_text_field($translated);
		};
		$this->walk($sourcePayload['clonable_search'], $applier);

		return $sourcePayload;
	}

	/**
	 * Every translatable string in deterministic order.
	 *
	 * @param array<string,mixed> $index
	 * @return string[]
	 */
	private function collect(array $index): array {
		$strings   = [];
		$collector = static function (string $value) use (&$strings): string {
			$strings[] = $value;
			return $value;
		};
		$this->walk($index, $collector);

		return $strings;
	}

	/**
	 * Replace each translatable string with $cb's result, in deterministic order.
	 *
	 * @param array<string,mixed> $index The 'clonable_search' sub-array (by reference).
	 */
	private function walk(array &$index, callable $cb): void {
		// Top-level category / tag indexes.
		foreach (['categories', 'tags'] as $group) {
			if (empty($index[$group]) || !is_array($index[$group])) {
				continue;
			}
			foreach ($index[$group] as &$term) {
				// Untrusted: skip non-array. Bad client = count mismatch = null.
				if (!is_array($term)) {
					continue;
				}
				$this->apply_field($term, 'title', $cb);
				$this->apply_field($term, 'description', $cb);
			}
			unset($term);
		}

		if (empty($index['posts']) || !is_array($index['posts'])) {
			return;
		}

		foreach ($index['posts'] as &$post) {
			if (!is_array($post)) {
				continue;
			}

			foreach (['title', 'short_description', 'description_excerpt'] as $field) {
				$this->apply_field($post, $field, $cb);
			}

			// Per-post term lists.
			foreach (['categories', 'tags'] as $group) {
				if (empty($post[$group]) || !is_array($post[$group])) {
					continue;
				}
				foreach ($post[$group] as &$term) {
					if (!is_array($term)) {
						continue;
					}
					$this->apply_field($term, 'title', $cb);
				}
				unset($term);
			}

			// WooCommerce attribute values: name => list of values.
			if (!empty($post['attributes']) && is_array($post['attributes'])) {
				foreach ($post['attributes'] as &$values) {
					if (!is_array($values)) {
						continue;
					}
					foreach ($values as &$value) {
						if (is_string($value) && trim($value) !== '') {
							$value = $cb($value);
						}
					}
					unset($value);
				}
				unset($values);
			}

			// Custom searchable-terms meta: must be translated for clone-language search to match. Stored as a single
			// string or a list of strings (serialized/JSON meta), never displayed.
			if (isset($post['meta']['clonable_search_terms'])
				&& is_array($post['meta'])
			) {
				$terms = $post['meta']['clonable_search_terms'];
				if (is_string($terms) && trim($terms) !== '') {
					$post['meta']['clonable_search_terms'] = $cb($terms);
				} elseif (is_array($terms)) {
					foreach ($terms as $i => $term_value) {
						if (is_string($term_value) && trim($term_value) !== '') {
							$terms[$i] = $cb($term_value);
						}
					}
					$post['meta']['clonable_search_terms'] = $terms;
				}
			}
		}
		unset($post);
	}

	/**
	 * Apply $cb to one string field; identical guard on both passes keeps collect/apply in lock-step.
	 *
	 * @param array<string,mixed> $arr
	 */
	private function apply_field(array &$arr, string $key, callable $cb): void {
		if (isset($arr[$key]) && is_string($arr[$key]) && trim($arr[$key]) !== '') {
			$arr[$key] = $cb($arr[$key]);
		}
	}
}
