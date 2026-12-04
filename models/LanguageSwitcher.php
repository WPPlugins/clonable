<?php

namespace Clonable\Models;

class LanguageSwitcher {

	public const PAGE            = 'language_switcher';
	public const DEFAULT_SECTION = 'general';

	public static $fields = [
		'clonable_show_flag'                              => [
			'render'      => 'show_flag_field',
			'name'        => 'Show flag',
			'setting'     => 'clonable_show_flag',
			'description' => 'Show the flag of the country.',
		],
		'clonable_show_text'                              => [
			'render'      => 'show_text_field',
			'name'        => 'Show text',
			'setting'     => 'clonable_show_text',
			'description' => "Show the language name and the country name. In case you would like a custom display name, you can set this in the 'Languages' field at the bottom of this page.",
		],
		'clonable_show_country_code'                      => [
			'render'      => 'show_country_code_field',
			'name'        => 'Show country code',
			'setting'     => 'clonable_show_country_code',
			'description' => "Show the abbreviated country code instead of the language name. 'Show text' should be enabled for this setting to work! In case you would like a custom display name, you can set this in the 'Languages' field at the bottom of this page.",
		],
		'clonable_rounded_flag'                           => [
			'section'     => 'styling',
			'render'      => 'rounded_flag_field',
			'name'        => 'Rounded flags',
			'setting'     => 'clonable_rounded_flag',
			'description' => 'Should the flags be circular or rectangular',
		],
		'clonable_language_switcher_show_dropdown_icon'   => [
			'section'     => 'styling',
			'render'      => 'show_dropdown_icon_field',
			'name'        => 'Show dropdown icon',
			'setting'     => 'clonable_language_switcher_show_dropdown_icon',
			'description' => "Show a dropdown arrow next to the 'Languages' toggle (shortcode and WordPress menus).",
		],
		'clonable_disable_language_switcher_styles'       => [
			'section'     => 'styling',
			'render'      => 'disable_language_switcher_styles',
			'name'        => 'Disable default language switcher styles',
			'setting'     => 'clonable_disable_language_switcher_styles',
			'description' => 'Turn off the default styles of the language switcher, this allows you to fully customize the design of the language switcher. Custom language switcher styling is still loaded when enabled.',
		],
		'clonable_language_switcher_enable_custom_styles' => [
			'section'     => 'styling',
			'render'      => 'clonable_language_switcher_enable_custom_styles_field',
			'name'        => 'Enable custom language switcher styling',
			'setting'     => 'clonable_language_switcher_enable_custom_styles',
			'description' => 'When enabled, a custom CSS editor appears below. Its CSS replaces the default language switcher styles, also when the default styles are disabled. Your changes are saved to a separate file and will not affect the default stylesheet.',
		],
		'clonable_language_switcher_custom_styles'        => [
			'section'            => 'styling',
			'render'             => 'clonable_language_switcher_custom_styles_field',
			'name'               => 'Custom language switcher styling',
			'setting'            => 'clonable_language_switcher_custom_styles',
			'hide_when_disabled' => 'clonable_language_switcher_enable_custom_styles',
		],
		'clonable_language_switcher_shortcode'            => [
			'render'      => 'render_cls_shortcode',
			'name'        => 'Language switcher shortcode output preview',
			'setting'     => 'clonable_language_switcher_shortcode',
			'description' => 'This is a preview of the [clonable_language_switcher] shortcode output. You can use this shortcode to display the language switcher in any post, page or widget.',
		],
		'clonable_language_switcher_shortcode_info'       => [
			'render'      => 'shortcode_info_element',
			'name'        => 'Language switcher info',
			'setting'     => 'clonable_language_switcher_shortcode_info',
			'description' => 'You can find more information about the language switcher in the Clonable docs.',
		],
		'clonable_enable_language_switcher'               => [
			'section'     => 'floating',
			'render'      => 'enable_language_switcher_field',
			'name'        => 'Enable floating language switcher',
			'setting'     => 'clonable_enable_language_switcher',
			'description' => 'Turn the language switcher on or off.',
		],
		'clonable_position'                               => [
			'section'     => 'floating',
			'render'      => 'position_field',
			'name'        => 'Choose a position',
			'setting'     => 'clonable_position',
			'description' => 'The position of the language switcher on the page.',
		],
		'clonable_size'                                   => [
			'section'     => 'floating',
			'render'      => 'size_field',
			'name'        => 'Choose language switcher size',
			'setting'     => 'clonable_size',
			'description' => 'Controls the size of the flags in the floating language switcher.',
		],
		'clonable_background_color'                       => [
			'section'     => 'floating',
			'render'      => 'background_color_field',
			'name'        => 'Choose background color',
			'setting'     => 'clonable_background_color',
			'description' => 'Background color of the floating language switcher. While the floating language switcher is enabled, the language switcher in classic WordPress menus uses it too.',
		],
		'clonable_hover_background_color'                 => [
			'section'     => 'floating',
			'render'      => 'background_hover_color_field',
			'name'        => 'Choose hover background color',
			'setting'     => 'clonable_hover_background_color',
			'description' => 'Hover background color of the floating language switcher. While the floating language switcher is enabled, the language switcher in classic WordPress menus uses it too.',
		],
		'clonable_language_switcher_items'                => [
			'section' => 'languages',
			'render'  => 'languages_field',
			'name'    => 'Languages',
			'setting' => 'clonable_langswitch_data',
		],

	];
}
