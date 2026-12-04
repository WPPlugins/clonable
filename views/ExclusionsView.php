<?php

namespace Clonable\Views;

use Clonable\Models\Exclusions;
use Clonable\Traits\Forms;
use Clonable\Enums\PostExclusionMethod;

class ExclusionsView implements ViewInterface {

	use Forms;

	public function render() {
		$this->render_fields(Exclusions::PAGE, Exclusions::$fields, 'Post exclusion settings');
		$this->render_form(Exclusions::PAGE);
	}

	public function description() {
		echo 'These settings control exclusions of posts from clones.<br>You can exclude posts by their post type, this can be useful for excluding specific posts or pages from clones.<br>Excluded posts are filtered from WordPress traditional and block menus by default.<br><strong>Be careful</strong>, excluding posts from clonable translation can lead to issues with caching plugins in some instances.';
	}

	public function clonable_disable_exclusions_field() {
		$this->create_checkbox('clonable_disable_exclusions', 'off'); // defaults to off
	}

	public function clonable_exclusion_enabled_post_types_field() {
		$post_types = get_post_types(array('public' => true), 'objects');
		$values     = array_map(fn($pt) => $pt->label, $post_types);
		$this->create_multiselect('clonable_exclusion_enabled_post_types', $values);
	}

	// this field should offer 2 methods of exclusion result: 1) redirect to original homepage, 2) redirect to a 404 page
	public function clonable_exclusion_method_field() {
		$methods = [];
		foreach (PostExclusionMethod::cases() as $method) {
			$methods[$method->value] = $method->label();
		}
		$this->create_select('clonable_exclusion_method', $methods);
	}
}
