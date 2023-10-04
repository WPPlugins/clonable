<?php

namespace Clonable\Controllers;

use Clonable\Models\Site;
use Clonable\Services\ApiService;
use Clonable\Services\SyncService;
use Clonable\Traits\Validation;
use Clonable\Traits\WooCommerceCheck;
use Clonable\Views\GeneralSettingsView;

class GeneralSettingController extends Controller {
    use Validation, WooCommerceCheck;
    //<editor-fold desc="Singleton pattern">
    private static $instance = null;

    public static function get_instance() {
        if (self::$instance == null) {
            self::$instance = new GeneralSettingController();
        }
        return self::$instance;
    }

    private function __construct() {
        // Keep constructor private
        $this->view = new GeneralSettingsView();
    }
    //</editor-fold>

    public function validate($request) {
        if (array_key_exists("clonable_site_domain", $request)) {
            $this->create_site($request);
        } else if (array_key_exists('clonable_clone_subfolder', $request)) {
            $this->create_clone($request);
        } else if (array_key_exists('clonable-sync', $request)) {
            $sync_service = new SyncService();
            $sync_service->sync_site();
        }
    }

    private function create_site($request) {
        $response = ApiService::create_site([
            "domain" => $request["clonable_site_domain"],
            "locale" => $request["clonable_site_locale"],
            "platform" => "WordPress",
            "preferred_domain" => (array_key_exists("clonable_site_preferred_domain", $request) ? 'www' : 'non-www'),
            "origin" => $request["clonable_site_origin"],
        ]);
        // api error handling
        if (isset($response['errors'])) {
            foreach ($response['errors'] as $field => $error) {
                add_settings_error("clonable_site_locale", 'err_invalid_value', $error[0]);
            }
        } else {
            update_option('clonable_site', $response);
            ApiService::connect_to_clone($response['clone']['id']);
        }
    }

    private function create_clone($request) {
        $site = new Site(get_option("clonable_site"));
        // make sure the subfolder field ends and starts with a slash.
        if (!str_starts_with($request["clonable_clone_subfolder"], "/")) {
            $request["clonable_clone_subfolder"] = str_pad($request["clonable_clone_subfolder"], (strlen($request["clonable_clone_subfolder"]) + 1), "/", STR_PAD_LEFT);
        }
        if (!str_ends_with($request["clonable_clone_subfolder"], "/")) {
            $request["clonable_clone_subfolder"] = str_pad($request["clonable_clone_subfolder"], (strlen($request["clonable_clone_subfolder"]) + 1), "/");
        }
        $response = ApiService::create_clone([
            "site_id" => $site->get_id(),
            "type" => "translate",
            "mode" => "SUBFOLDER",
            "domain" => $site->get_domain(),
            "locale" => $request["clonable_clone_locale"],
            "subfolder_clone" => $request["clonable_clone_subfolder"],
        ]);

        if ($response['clone'] == null) {
            if (isset($response['errors'])) {
                foreach ($response['errors'] as $field => $error) {
                    add_settings_error("clonable_clone_locale", 'err_invalid_value', $error[0]);
                }
            } else {
                add_settings_error("clonable_clone_locale", 'err_invalid_value', $response['message']);
            }
            return;
        }

        $sync_service = new SyncService();
        $sync_service->sync_site();
    }
}