<?php

namespace Clonable\Models;

class LanguageSwitcher {
    const PAGE = "language_switcher";

    public static $fields = [
        "clonable_enable_language_switcher" => [
            "render" => "enable_language_switcher_field",
            "name" => "Enable language switcher",
            "setting" => "clonable_enable_language_switcher",
        ],
        "clonable_show_flag" => [
            "render" => "show_flag_field",
            "name" => "Show flag",
            "description" => "Check if the flag of the country should be shown.",
            "setting" => "clonable_show_flag",
        ],
        "clonable_rounded_flag" => [
            "render" => "rounded_flag_field",
            "name" => "Rounded flags",
            "setting" => "clonable_rounded_flag",
        ],
        "clonable_show_text" => [
            "render" => "show_text_field",
            "name" => "Show text",
            "setting" => "clonable_show_text",
        ],
        "clonable_background_color" => [
            "render" => "background_color_field",
            "name" => "Choose background color",
            "setting" => "clonable_background_color",
        ],
        "clonable_hover_background_color" => [
            "render" => "background_hover_color_field",
            "name" => "Choose hover background color",
            "setting" => "clonable_hover_background_color",
        ],
        "clonable_size" => [
            "render" => "size_field",
            "name" => "Choose language switcher size",
            "setting" => "clonable_size",
        ],
        "clonable_position" => [
            "render" => "position_field",
            "name" => "Choose a position",
            "setting" => "clonable_position",
        ],
        "clonable_language_switcher_items" => [
            "render" => "languages_field",
            "name" => "Languages",
            "setting" => "clonable_langswitch_data",
        ],
    ];
}