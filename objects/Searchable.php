<?php

class Searchable {
	public static function schema(): array {
		return [
			'id',
			'type',
			'title',
			'url',
			'excerpt',
			'terms',
			'sku',
			'price',
			'image',
			'updated',
		];
	}

	private $id;
	private $type;
	private $title;
	private $url;
	private $excerpt;
	private $terms;
	private $sku;
	private $price;
	private $image;
	private $updated;

	public function __construct(array $args) {
		foreach ($args as $property => $value) {
			if (in_array($property, self::schema())) {
				$this->$property = $value;
			}
		}
	}

	/**
	 * Converts the object properties to an associative array based on the defined schema.
	 *
	 * @return array An associative array containing the non-empty properties of the object.
	 */
	public function toArray(): array {
		$to_return = [];
		foreach (self::schema() as $property) {
			if (!empty($this->$property)) {
				$to_return[$property] = $this->$property;
			}
		}
		return $to_return;
	}
}
