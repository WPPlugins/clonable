<?php

namespace Clonable\Helpers;

use Clonable\Models\Analytics;
use Clonable\Models\ClonedSite;
use Clonable\Models\LanguageSwitcher;
use Clonable\Models\LanguageTag;
use Clonable\Models\Site;

class Uninstall {
    public static function delete_options() {
        $all_model_settings = [
            Analytics::$fields,
            ClonedSite::$fields,
            LanguageSwitcher::$fields,
            LanguageTag::$fields,
            Site::$fields,
        ];
        foreach ($all_model_settings as $model_settings) {
            foreach ($model_settings as $field) {
                if (array_key_exists('setting', $field)) {
                    delete_option($field['setting']);
                }
            }
        }
    }
}