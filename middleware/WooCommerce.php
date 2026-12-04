<?php

namespace Clonable;

use Clonable\Traits\PluginCheck;

class WooCommerce implements MiddlewareInterface {
	use PluginCheck;

	public function handle() {
		return $this->woocommerce_is_installed();
	}
}
