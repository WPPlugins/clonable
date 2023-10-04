<?php

namespace Clonable\Controllers;

use Clonable\Models\Analytics;
use Clonable\Traits\Validation;
use Clonable\Views\AnalyticsView;

/**
 * Controller for actions in the analytics view.
 */
class AnalyticsController extends Controller {
    use Validation;
    //<editor-fold desc="Singleton pattern">
    private static $instance = null;

    private function __construct() {
        // Keep constructor private
        $this->view = new AnalyticsView();
    }

    public static function get_instance() {
        if (self::$instance == null) {
            self::$instance = new AnalyticsController();
        }
        return self::$instance;
    }
    //</editor-fold>

    public function validate($request) {
        $this->validate_fields($request, Analytics::$fields);
    }

    public function clonable_woocommerce_analytics_validate($input) {
        if ($input === null || $input === "") {
            return $input;
        }
        $old_input = get_option('clonable_woocommerce_allowed_origins');

        $domains = array_map('trim', explode(',', $input));
        foreach ($domains as $domain) {
            // Validate each domain name
            if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, ['flags' => FILTER_FLAG_HOSTNAME])) {
                add_settings_error('clonable_woocommerce_allowed_origins', 'err_invalid_domain', "The domain " . esc_html($domain) . " is invalid. Enter just the domain, without http:// or a trailing slash.");
                return $old_input;
            }
        }

        return implode(', ', $domains);
    }

	public function clonable_woocommerce_analytics_enabled_validate($input) {
		return $this->validate_checkbox($input, "clonable_woocommerce_analytics_enabled");
	}
}