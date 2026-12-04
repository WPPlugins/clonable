<?php

namespace Clonable\Controllers;

use Clonable\Views\SectionedViewInterface;
use Clonable\Views\ViewInterface;

abstract class Controller {
	protected $view;

	abstract public static function get_instance();

	/**
	 * @return mixed
	 */
	public function get_view(): null|ViewInterface|SectionedViewInterface {
		return $this->view;
	}

	abstract public function validate($request);
}
