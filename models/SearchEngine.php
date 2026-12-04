<?php

namespace Clonable\Models;

class SearchEngine {

	public const PAGE            = 'search_translation';
	public const DEFAULT_SECTION = 'general';

	public static $fields = [
		'clonable_search_translation_enabled'           => [
			'render'      => 'clonable_search_translation_enabled_field',
			'name'        => 'Enable Clonable Multilingual Search',
			'setting'     => 'clonable_search_translation_enabled',
			'description' => "Enable Clonable Multilingual Search. When enabled, searches on clone sites return results in the clone's language. You can add custom search terms per post via a post meta field named 'clonable_search_terms' with comma separated values, like 'term1, term2, term3'.",
		],
		'clonable_search_shortcode_info'                => [
			'render'      => 'clonable_search_shortcode_info_element',
			'name'        => 'Search widget shortcode',
			'setting'     => 'clonable_search_shortcode_info',
			'description' => 'You can find more information about search in the Clonable docs.',
		],
		'clonable_search_placeholder_text'              => [
			'render'      => 'clonable_search_placeholder_text_field',
			'name'        => 'Search widget placeholder text',
			'default'     => 'Search...',
			'setting'     => 'clonable_search_placeholder_text',
			'description' => "Set the search widget placeholder text. The default placeholder text is: 'Search...'",
		],
		'clonable_search_widget_expandable'             => [
			'section'     => 'styling',
			'render'      => 'clonable_search_widget_expandable_field',
			'name'        => 'Expandable search field',
			'setting'     => 'clonable_search_widget_expandable',
			'description' => 'When enabled, the search widget only shows a magnifier icon. A click on the icon expands the search field over the surrounding elements. Clear your page cache after changing this setting.',
		],
		'clonable_search_widget_disable_default_styles' => [
			'section'     => 'styling',
			'render'      => 'clonable_search_widget_disable_default_styles_field',
			'name'        => 'Disable default search widget styling',
			'setting'     => 'clonable_search_widget_disable_default_styles',
			'description' => 'When enabled, the default CSS styles for the search widget are not loaded. Use this when you want to apply fully custom styling to the search widget.',
		],
		'clonable_search_widget_enable_custom_styles'   => [
			'section'     => 'styling',
			'render'      => 'clonable_search_widget_enable_custom_styles_field',
			'name'        => 'Enable custom search widget styling',
			'setting'     => 'clonable_search_widget_enable_custom_styles',
			'description' => 'When enabled, a custom CSS editor appears below where you can override the default search widget styles. Your changes are saved to a separate file and will not affect the default stylesheet.',
		],
		'clonable_search_widget_custom_styles'          => [
			'section'            => 'styling',
			'render'             => 'clonable_search_widget_custom_styles_field',
			'name'               => 'Custom search widget styling',
			'setting'            => 'clonable_search_widget_custom_styles',
			'description '       => '',
			'hide_when_disabled' => 'clonable_search_widget_enable_custom_styles',
		],
		'clonable_search_enabled_post_types'            => [
			'render'      => 'clonable_search_enabled_post_types_field',
			'name'        => 'Enabled post types',
			'setting'     => 'clonable_search_enabled_post_types',
			'description' => 'Select the post types to include in the search index.',
		],
		'clonable_search_translation_included_items'    => [
			'section'     => 'advanced',
			'render'      => 'clonable_search_translation_included_items_field',
			'name'        => 'Included items',
			'setting'     => 'clonable_search_translation_included_items',
			'description' => 'Include specific items. When one or more items are added here, only these are indexed. If empty, all items of the selected post types are indexed.',
		],
		'clonable_search_translation_excluded_items'    => [
			'section'     => 'advanced',
			'render'      => 'clonable_search_translation_excluded_items_field',
			'name'        => 'Excluded items',
			'setting'     => 'clonable_search_translation_excluded_items',
			'description' => 'Exclude specific items. Items selected here are omitted from the search index even if they belong to the selected post types or appear in the included items list.',
		],
		'clonable_search_enabled_taxonomies'            => [
			'render'      => 'clonable_search_enabled_taxonomies_field',
			'name'        => 'Enabled taxonomies',
			'setting'     => 'clonable_search_enabled_taxonomies',
			'description' => "Select which taxonomies to include in the search index. Hierarchical taxonomies (e.g. categories) are grouped under the 'Categories' section; non-hierarchical ones (e.g. tags) under the 'Tags' section. Only public taxonomies are listed.",
		],
		'clonable_search_results_enabled_fields'        => [
			'render'      => 'clonable_search_results_enabled_fields_field',
			'name'        => 'Search results enabled item fields',
			'setting'     => 'clonable_search_results_enabled_fields',
			'description' => 'Select which fields should be displayed for each item in search results. <strong>Important</strong> - WooCommerce product prices displayed in search results are <strong>indicative</strong>.',
		],
		'clonable_search_only_on_clones'                => [
			'section'     => 'advanced',
			'default'     => 'off',
			'render'      => 'clonable_search_only_on_clones_field',
			'name'        => 'Only show Clonable Multilingual Search on clones',
			'setting'     => 'clonable_search_only_on_clones',
			'description' => 'Only show Clonable Multilingual Search on clones (and not on the main website)',
		],
		'clonable_search_cache_enabled'                 => [
			'section' => 'advanced',
			'render'  => 'clonable_search_cache_enabled_field',
			'name'    => 'Enable search results caching',
			'setting' => 'clonable_search_cache_enabled',
		],
		'clonable_search_part_size'                     => [
			'section'     => 'advanced',
			'render'      => 'clonable_search_part_size_field',
			'name'        => 'Search index part size',
			'setting'     => 'clonable_search_part_size',
			'description' => 'Number of posts per search index part. Clones load and translate a large search index in parts of this size through the Clonable proxy: smaller parts pass the proxy more reliably, larger parts need fewer requests. Default 300, between 50 and 1000.',
		],
		'clonable_search_add_all_meta'                  => [
			'section'     => 'advanced',
			'render'      => 'clonable_search_add_all_meta_field',
			'name'        => 'Include ALL meta fields in search feed',
			'setting'     => 'clonable_search_add_all_meta',
			'description' => "By default, only the 'clonable_search_terms' metafield is included in the search feed. Enable this setting to include ALL post meta fields in the search feed. Be carefull: this might significantly increase the size of the search feed and memory usage.",
		],
	];
}
