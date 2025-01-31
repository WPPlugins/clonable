<?php

namespace Clonable\Helpers;

class Session {
    const CLONABLE_VALIDATION_KEY = "clonable-validation-data";

    public static function old($option_name, $default_value = false) {
        self::start_session_if_needed();
        if (isset($_SESSION[self::CLONABLE_VALIDATION_KEY][$option_name])) {
            return $_SESSION[self::CLONABLE_VALIDATION_KEY][$option_name];
        }
        return get_option($option_name, $default_value);
    }

    public static function put_validation_data($key, $data) {
        self::start_session_if_needed();
        $data = Json::handle_output(Json::handle_output($data));
        $_SESSION[self::CLONABLE_VALIDATION_KEY][$key] = $data;
    }

    public static function clear_validation_data() {
        self::start_session_if_needed();
        unset($_SESSION[self::CLONABLE_VALIDATION_KEY]);
    }

    public static function start_session_if_needed() {
        if (!session_id()) {
            session_start();
        }
    }
}