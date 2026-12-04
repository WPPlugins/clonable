<?php

namespace Clonable\Models;

class Site {
	const PAGE = 'site';

	public static $fields = [
		'clonable_site_domain'           => [
			'render' => 'site_domain_field',
			'name'   => 'Site domain',
		],
		'clonable_site_locale'           => [
			'render' => 'site_locale_field',
			'name'   => 'Site locale',
		],
		'clonable_site_preferred_domain' => [
			'render' => 'site_preferred_domain_field',
			'name'   => 'Site www or non-www',
			'hidden' => true,
		],
		'clonable_site_origin'           => [
			'render' => 'site_origin_field',
			'name'   => 'Site origin',
			'hidden' => true,
		],
	];

	/* @var array $site */
	private $site;

	/**
	 * @param mixed $site Non-array: empty site.
	 */
	public function __construct($site) {
		$this->site = is_array($site) ? $site : [];
	}

	public function get_id() {
		return $this->site['id'];
	}

	public function get_domain() {
		return $this->site['domain'];
	}

	public function get_locale() {
		return $this->site['lang_code'];
	}

	public function get_all_props() {
		return $this->site;
	}

	public function prefer_www() {
		return $this->site['prefer_www'] ?? false;
	}

	/**
	 * Gets the clones from a site, in the form of an associative array, in which the keys are
	 * the fields of the clone.
	 *
	 * @return array
	 */
	public function get_clones() {
		$clones = $this->site['clones'] ?? null;
		return is_array($clones) ? $clones : [];
	}

	public function is_validated() {
		return $this->site['validated'] === 1;
	}

	public function get_validation_hash() {
		return $this->site['validation_hash'];
	}

	public function get_subfolders() {
		$clones            = $this->get_clones();
		$domain            = $this->get_domain();
		$mapped_subdomains = array_map(
			function ($clone) use ($domain) {
				$is_subfolder_clone = ($clone['is_subfolder_clone'] ?? false);
				if ($is_subfolder_clone || $clone['domain'] === $domain) {
					return [
						'subfolder_clone'     => $clone['subfolder_clone'],
						'with_trailing_slash' => ($clone['use_subfolder_trailing_slash'] ?? true),
						// lang_code is used to find the translated search-cache file for the current language
						'lang_code'           => (string) ($clone['lang_code'] ?? ''),
					];
				}
				return null;
			},
			$clones
		);
		return array_filter(
			$mapped_subdomains,
			function ($mapped_domain) {
				return $mapped_domain != null;
			}
		);
	}

	public function get_url() {
		return 'https://' . $this->get_domain();
	}

	public function get_clone_url($index) {
		$clone = $this->site['clones'][$index];

		$prefix = '';
		if ($clone['prefer_www'] == 'www' || ($clone['prefer_www'] == 'inherit' && $this->site['prefer_www'] == 1)) {
			$prefix = 'www.';
		}

		$use_trailing_slash = ($clone['use_subfolder_trailing_slash'] ?? true);
		if ($use_trailing_slash) {
			return 'https://' . $prefix . $clone['domain'] . $clone['subfolder_clone'];
		} else {
			return 'https://' . $prefix . $clone['domain'] . substr($clone['subfolder_clone'], 0, -1);
		}
	}

	public function external_subfolders() {
		if (isset($this->site['external_subfolders'])) {
			return $this->site['external_subfolders'];
		}
		return [];
	}
}
