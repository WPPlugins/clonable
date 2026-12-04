<?php

namespace Clonable\Models;

class Exclusions {

	const PAGE = 'exclusions';

	public static $fields = [
		'clonable_disable_exclusions'           => [
			'render'      => 'clonable_disable_exclusions_field',
			'name'        => 'Disable exclusions',
			'setting'     => 'clonable_disable_exclusions',
			'description' => 'Disable all exclusions. This will override all other exclusion settings and make sure no posts are excluded from clones.',
		],
		'clonable_exclusion_enabled_post_types' => [
			'render'      => 'clonable_exclusion_enabled_post_types_field',
			'name'        => 'Enable post type exclusion option for post types',
			'setting'     => 'clonable_exclusion_enabled_post_types',
			'description' => 'Allow excluding posts having the selected post types. This can be useful for excluding specific posts or pages from clones. Be careful, excluding posts from clonable translation can lead to issues with caching plugins in some instances.',
		],
		'clonable_exclusion_method'             => [
			'render'      => 'clonable_exclusion_method_field',
			'name'        => 'Exclusion method',
			'setting'     => 'clonable_exclusion_method',
			'description' => 'Select the method that should be used to exclude posts from clones. Redirect home will redirect the user to the homepage, redirect 404 will show a 404 page and redirect origin will redirect the user to the original post on the main site.',
		],

	];
}
