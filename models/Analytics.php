<?php

namespace Clonable\Models;

class Analytics {
    const PAGE = "analytics";

    public static $fields = [
	    "clonable_woocommerce_analytics_enabled" => [
		    "render" => "clonable_woocommerce_analytics_enabled_field",
		    "name" => "Enable Analytics (Woocommerce)",
		    "setting" => "clonable_woocommerce_analytics_enabled",
	    ],
        "clonable_woocommerce_analytics" => [
            "render" => "clonable_woocommerce_analytics_field",
            "name" => "Allowed order origins (Woocommerce)",
            "setting" => "clonable_woocommerce_allowed_origins",
        ],
    ];
}