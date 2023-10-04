<?php

namespace Clonable\Views;

use Clonable\Models\Analytics;
use Clonable\Traits\Forms;

class AnalyticsView implements ViewInterface {
    use Forms;

    public function render() {
        $this->render_fields(Analytics::PAGE, Analytics::$fields, 'Analytics Settings');
        $this->render_form(Analytics::PAGE);
    }

    public function description() {
        echo '<p>When using Woocommerce, Clonable can keep track of which clone an order did originate from. When a user finishes their payment,
                 they will be redirected back to the clone so you can properly record conversions. Use the field below to give a comma-separated list
                 of domains that are allowed.</p>';
    }

	public function clonable_woocommerce_analytics_enabled_field() {
		$this->create_checkbox('clonable_woocommerce_analytics_enabled');
	}
    public function clonable_woocommerce_analytics_field() {
        $option = get_option('clonable_woocommerce_allowed_origins');
	    echo "<input id='clonable_woocommerce_allowed_origins' name='clonable_woocommerce_allowed_origins' placeholder='comma-separeted list of allowed domains' type='text' value='" . esc_attr($option) . "' style='min-width: min-width: 500px; width:50%; max-width: 100%;'>";
		$this->render_error('clonable_woocommerce_allowed_origins');
    }
}