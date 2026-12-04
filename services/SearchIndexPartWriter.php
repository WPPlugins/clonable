<?php

namespace Clonable\Services;

/**
 * Writes source index in parts, one cache entry per part. Terms in part 1 only.
 */
class SearchIndexPartWriter {

	/**
	 * Cache with own write session.
	 *
	 * @var SearchIndexCache
	 */
	private SearchIndexCache $cache;

	/**
	 * Build id, part of every key.
	 *
	 * @var string
	 */
	private string $build;

	/**
	 * Posts per part.
	 *
	 * @var int
	 */
	private int $part_size;

	/**
	 * Parts announced for this build.
	 *
	 * @var int
	 */
	private int $parts;

	/**
	 * Index meta, copied into every part.
	 *
	 * @var array
	 */
	private array $meta;

	/**
	 * Encoded category index, part 1 only.
	 *
	 * @var string
	 */
	private string $categories_json;

	/**
	 * Encoded tag index, part 1 only.
	 *
	 * @var string
	 */
	private string $tags_json;

	/**
	 * Number of open part; 0 = none open.
	 *
	 * @var int
	 */
	private int $open_part = 0;

	/**
	 * Posts in open part.
	 *
	 * @var int
	 */
	private int $in_part = 0;

	/**
	 * Highest part committed.
	 *
	 * @var int
	 */
	private int $committed = 0;

	/**
	 * Set up writer.
	 *
	 * @param SearchIndexCache $cache           Own instance: writer holds a write session.
	 * @param string           $build           Build id, part of every key.
	 * @param int              $part_size       Posts per part.
	 * @param int              $post_count      Expected posts.
	 * @param array            $meta            Index meta, copied into every part.
	 * @param string           $categories_json Encoded category index, part 1 only.
	 * @param string           $tags_json       Encoded tag index, part 1 only.
	 */
	public function __construct(
		SearchIndexCache $cache,
		string $build,
		int $part_size,
		int $post_count,
		array $meta,
		string $categories_json,
		string $tags_json
	) {
		$this->cache           = $cache;
		$this->build           = $build;
		$this->part_size       = max(1, $part_size);
		$this->parts           = self::part_count($post_count, $this->part_size);
		$this->meta            = $meta;
		$this->categories_json = $categories_json;
		$this->tags_json       = $tags_json;
	}

	/**
	 * Parts for $post_count posts. Min 1: empty index still has part 1.
	 *
	 * @param int $post_count Posts in the index.
	 * @param int $part_size  Posts per part.
	 */
	public static function part_count(int $post_count, int $part_size): int {
		return max(1, (int) ceil(max(0, $post_count) / max(1, $part_size)));
	}

	/** Parts announced for this build. */
	public function parts(): int {
		return $this->parts;
	}

	/**
	 * Add one encoded post. Opens next part when needed, commits full one.
	 *
	 * @param string $encoded_post JSON of one post entry.
	 */
	public function add(string $encoded_post): bool {
		if ($this->open_part === 0 && !$this->open($this->committed + 1)) {
			return false;
		}

		if (!$this->cache->append( ( ($this->in_part === 0) ? '' : ',') . $encoded_post)) {
			return false;
		}
		++$this->in_part;

		return $this->in_part < $this->part_size || $this->close();
	}

	/**
	 * Commit open part; pad skipped parts empty so 1..parts() all exist.
	 */
	public function finish(): bool {
		if ($this->open_part !== 0 && !$this->close()) {
			return false;
		}

		while ($this->committed < $this->parts) {
			if (!$this->open($this->committed + 1) || !$this->close()) {
				return false;
			}
		}

		return true;
	}

	/** Drop open part. */
	public function abort(): void {
		$this->cache->abort_write();
		$this->open_part = 0;
	}

	/**
	 * Start part: head with meta + part info, terms in part 1 only.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @param int $part Part number, from 1.
	 */
	private function open(int $part): bool {
		$meta_json = wp_json_encode(
			array_merge(
				$this->meta,
				[
					'part'  => $part,
					'parts' => $this->parts,
					'build' => $this->build,
				]
			)
		);
		if ($meta_json === false) {
			return false;
		}

		if (!$this->cache->begin_write(SearchIndexCache::part_key('source', $this->build, $part))) {
			return false;
		}

		$this->open_part = $part;
		$this->in_part   = 0;

		return $this->cache->append(
			'{"clonable_search":{'
			. '"meta":' . $meta_json
			. ',"categories":' . ( ($part === 1) ? $this->categories_json : '[]')
			. ',"tags":' . ( ($part === 1) ? $this->tags_json : '[]')
			. ',"posts":['
		);
	}

	/** Close JSON of open part, publish it. */
	private function close(): bool {
		if (!$this->cache->append(']}}') || !$this->cache->commit_write()) {
			return false;
		}

		$this->committed = $this->open_part;
		$this->open_part = 0;

		return true;
	}
}
