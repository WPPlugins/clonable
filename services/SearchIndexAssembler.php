<?php

namespace Clonable\Services;

/**
 * Joins translated parts of one build into the full translated index file.
 */
class SearchIndexAssembler {

	/**
	 * Cache with own write session.
	 *
	 * @var SearchIndexCache
	 */
	private SearchIndexCache $cache;

	/**
	 * Set up assembler.
	 *
	 * @param SearchIndexCache $cache Own instance: assembler opens a write session.
	 */
	public function __construct(SearchIndexCache $cache) {
		$this->cache = $cache;
	}

	/**
	 * Write full index from parts 1..$parts. False when a part is missing or broken.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @param string $language Clone language key, e.g. 'fi'.
	 * @param string $build    Build id of the parts.
	 * @param int    $parts    Parts in the build.
	 */
	public function assemble(string $language, string $build, int $parts): bool {
		if ($parts < 1) {
			return false;
		}

		// Stat only: cheap while parts still arrive.
		for ($part = 1; $part <= $parts; $part++) {
			if (!$this->cache->is_fresh(SearchIndexCache::part_key($language, $build, $part))) {
				return false;
			}
		}

		$first = true;
		for ($part = 1; $part <= $parts; $part++) {
			$data  = $this->cache->get(SearchIndexCache::part_key($language, $build, $part));
			$index = is_array($data) ? ($data['clonable_search'] ?? null) : null;
			if (!is_array($index) || !isset($index['posts']) || !is_array($index['posts'])) {
				$this->cache->abort_write();
				return false;
			}

			if ($part === 1 && !$this->begin($language, $index)) {
				$this->cache->abort_write();
				return false;
			}

			$chunk = '';
			foreach ($index['posts'] as $post) {
				$encoded = wp_json_encode($post);
				if ($encoded === false) {
					$this->cache->abort_write();
					return false;
				}

				$chunk .= ($first ? '' : ',') . $encoded;
				$first  = false;
			}

			if (!$this->cache->append($chunk)) {
				$this->cache->abort_write();
				return false;
			}
			unset($data, $index, $chunk);
		}

		if (!$this->cache->append(']}}')) {
			$this->cache->abort_write();
			return false;
		}

		return $this->cache->commit_write();
	}

	/**
	 * Open full file, write head from part 1.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @param string              $language Clone language key.
	 * @param array<string,mixed> $index    'clonable_search' of part 1.
	 */
	private function begin(string $language, array $index): bool {
		$meta = is_array($index['meta'] ?? null) ? $index['meta'] : [];
		unset($meta['part'], $meta['parts'], $meta['build']);

		// Empty meta stays an object, like in source file.
		$meta_json       = wp_json_encode( (object) $meta);
		$categories_json = wp_json_encode(array_values(is_array($index['categories'] ?? null) ? $index['categories'] : []));
		$tags_json       = wp_json_encode(array_values(is_array($index['tags'] ?? null) ? $index['tags'] : []));
		if ($meta_json === false || $categories_json === false || $tags_json === false) {
			return false;
		}

		if (!$this->cache->begin_write($language)) {
			return false;
		}

		return $this->cache->append(
			'{"clonable_search":{'
			. '"meta":' . $meta_json
			. ',"categories":' . $categories_json
			. ',"tags":' . $tags_json
			. ',"posts":['
		);
	}
}
