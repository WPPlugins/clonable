<?php

namespace Clonable\Controllers;

use Clonable\Models\Exclusions;
use Clonable\Traits\Validation;
use Clonable\Views\ExclusionsView;

class ExclusionsController extends Controller {

	use Validation;

	// <editor-fold desc="Singleton pattern">
	private static $instance = null;

	public static function get_instance() {
		if (self::$instance == null) {
			self::$instance = new ExclusionsController();
		}
		return self::$instance;
	}

	private function __construct() {
		// Keep constructor private
		$this->view = new ExclusionsView();
	}
	// </editor-fold>

	public function validate($request) {
		$this->validate_fields($request, Exclusions::$fields);
	}

	public function clonable_exclusion_enabled_post_types_validate($input) {
		if (!$input || !is_array($input)) {
			return array();
		}
		$valid_post_types = array_keys(get_post_types(['public' => true]));
		return array_values(array_intersect($input, $valid_post_types));
	}

	public function clonable_exclusion_method_validate($input) {
		$valid_methods = ['redirect_home', 'redirect_404', 'redirect_origin'];
		if (!in_array($input, $valid_methods)) {
			add_settings_error('clonable_exclusion_method', 'err_invalid_value', 'Invalid exclusion method selected.');
			return 'redirect_home';
		}
		return $input;
	}

	public function clonable_disable_exclusions_validate($input) {
		return $this->validate_checkbox($input, 'clonable_disable_exclusions');
	}
}
