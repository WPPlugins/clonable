<?php

namespace Clonable\Views;

use Clonable\Helpers\Functions;
use Clonable\Helpers\Html;
use Clonable\Helpers\Json;
use Clonable\Helpers\MultiCurrency;
use Clonable\Helpers\Session;
use Clonable\Models\ClonableWooCommerce;
use Clonable\Traits\Forms;

class WoocommerceView implements ViewInterface {

	use Forms;

	public function render() {
		Html::include_fomantic_dropdown();
		Html::include_alpine();
		$module_enabled = get_option('clonable_woocommerce_module_enabled', 'on') === 'on';
		if (!$module_enabled) {
			$this->render_disabled_banner();
		}
		$this->render_fields(ClonableWooCommerce::PAGE, ClonableWooCommerce::$fields, 'Clonable WooCommerce Settings');
		$this->render_form(ClonableWooCommerce::PAGE);
	}

	public function description() {
		echo '<p style="max-width: 75%">When using Clonable, Clonable can keep track of which clone an order did originate from. When a user finishes their payment,
                 they will be redirected back to the clone, so you can properly record conversions. Clonable will also add a field to the WooCommerce order, so
                 you can from which clone the order has been made.</p>';
	}

	public function clonable_woocommerce_analytics_enabled_field() {
		$this->create_checkbox('clonable_woocommerce_analytics_enabled', 'on');
	}

	public function clonable_woocommerce_module_enabled_field() {
		$this->create_checkbox('clonable_woocommerce_module_enabled', 'on');
	}

	public function clonable_woocommerce_analytics_field() {
		$option = get_option('clonable_woocommerce_allowed_origins', '');
		if (gettype($option) === 'string' && !str_contains($option, '[')) {
			$parsed_origins = array_map(
				function ($origin) {
					return "'" . trim($origin) . "'";
				},
				explode(',', $option)
			);
			$output         = esc_attr('[' . implode(',', $parsed_origins) . ']');
		} else {
			$output = esc_js($option);
		}

        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<p style="max-width: 75%">These locations will fix the problem clones have with redirecting from payment
			providers. It can happen that
			a payment provider will redirect the user to the original shop page instead of the clone. This often happens
			after a customer has ordered a product
			and lands on the so called 'Thank you' page. Enter all the domains on which you want a translated 'Thank
			you' page to exist. If a domain for a
			clone is not entered, the default 'Thank you' page will be used. Read
			<a target="_blank"
				href="https://kb.clonable.net/en/introduction/setup/platforms/woocommerce#conversie-metingen">our
				docs</a> for a detailed description.
			<br />
			<strong>Only the domain name is required, order received page will automatically be prefixed to the
				domain.</strong>
		</p>
		<div class="wrap">
			<div x-data="wooCommerceAllowedOrigins(<?php echo $output; ?>)">
				<!-- hidden input field for submitting the json value -->
				<label for="clonable_langtag_data"></label>
				<input x-model="JSON.stringify(origins)" name="clonable_woocommerce_allowed_origins"
					id="clonable_woocommerce_allowed_origins" style="display: none" />
				<!-- Display data -->
				<table class="wp-list-table fat striped" style="width: 75%">
					<thead>
						<tr>
							<th>Domain</th>
							<th style="width: 25px; text-align: center">Actions</th>
						</tr>
					</thead>
					<tbody>
						<template x-for="(origin, index) in origins" :key="index">
							<tr>
								<td><input x-model="origins[index]" style="width: 100%" /></td>
								<td style="width: 25px">
									<div style="display: flex; justify-content: space-around">
										<button type="button"
											style="display: flex; justify-content: center; align-items: center;"
											class="button" @click="removeRow(index)">
											<span class="dashicons dashicons-trash"></span>
										</button>
									</div>
								</td>
							</tr>
						</template>
					</tbody>
				</table>

				<button type="button" class="button action" @click="addRow">Add another domain</button>
			</div>
		</div>
		<?php
        // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->render_error('clonable_woocommerce_allowed_origins');
	}

	public function render_disabled_banner() {
		?>
		<div class="clonable-banner">
			<p><strong>The Clonable WooCommerce module is disabled.</strong></p>
			<p><i>Enable it by using the setting below.</i></p>
		</div>
		<?php
	}

	public function clonable_default_country_by_domain_field() {
		$default_countries_per_domain = Functions::get_default_countries_per_domain();

		if ($default_countries_per_domain) {
			$output = esc_js(wp_json_encode($default_countries_per_domain));
		}

		// Build country list
		$available_countries = ClonableWooCommerce::get_woocommerce_countries();
		$countries           = array();
		foreach ($available_countries as $country_code) {
			$countries[$country_code] = WC()->countries->countries[$country_code] ?? $country_code;
		}

		?>
		<p style="max-width: 75%">
			Configure per domain which default billing and shipping country should be preselected during WooCommerce checkout.
			Domains are fixed and based on the Allowed Origins list above.
		</p>
		<div class="wrap">
			<div x-data="{ rows: <?php echo $output; ?> }">
				<!-- hidden input field for submitting the json value -->
				<label for="clonable_default_country_by_domain"></label>
				<input x-model="JSON.stringify(rows)"
					name="clonable_default_country_by_domain"
					id="clonable_default_country_by_domain"
					style="display: none" />

				<table class="wp-list-table fat striped" style="width: 75%">
					<thead>
						<tr>
							<th style="width: 30%">Domain</th>
							<th style="width: 25%">Default billing country</th>
							<th style="width: 25%">Default shipping country</th>
							<!-- <th style="width: 20%">Show only defaults</th> -->
						</tr>
					</thead>
					<tbody>
						<template x-for="(row, index) in rows" :key="index">
							<tr>
								<td>
									<input x-model="rows[index].domain" disabled readonly style="width: 100%" />
								</td>
								<td>
									<select x-model="rows[index].billing_country" style="width: 100%">
										<option value=""><?php echo esc_html__('Select a country', 'woocommerce'); ?></option>
										<?php foreach ($countries as $code => $name) : ?>
											<option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<select x-model="rows[index].shipping_country" style="width: 100%">
										<option value=""><?php echo esc_html__('Select a country', 'woocommerce'); ?></option>
										<?php foreach ($countries as $code => $name) : ?>
											<option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						</template>
					</tbody>
				</table>
			</div>
		</div>
		<?php
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->render_error('clonable_default_country_by_domain');
	}

	/**
	 * Opt-in for the clone-based customer location. Unchecked by default.
	 */
	public function clonable_woocommerce_customer_location_enabled_field() {
		$this->create_checkbox(ClonableWooCommerce::CUSTOMER_LOCATION_ENABLED, 'off');
	}

	/**
	 * Master toggle, plus the warnings that come with it.
	 */
	public function clonable_woocommerce_price_adjustment_enabled_field() {
		$this->create_checkbox(ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED, 'off');
	}

	public function clonable_woocommerce_price_rounding_enabled_field() {
		$this->create_checkbox(ClonableWooCommerce::PRICE_ROUNDING_ENABLED, 'off');
	}

	/**
	 * Percentage per clone; rows = site clones. Rounding column only when on (values stay in JSON).
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 * @link https://developer.wordpress.org/reference/functions/esc_js/
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 * @link https://developer.wordpress.org/reference/functions/esc_html/
	 */
	public function clonable_woocommerce_price_by_clone_field() {
		$rows             = ClonableWooCommerce::get_price_rows();
		$field_name       = ClonableWooCommerce::PRICE_BY_CLONE;
		$rounding_enabled = get_option(ClonableWooCommerce::PRICE_ROUNDING_ENABLED, 'off') === 'on';

		if (empty($rows)) {
			echo '<p>' . esc_html__('No clones found for this site yet. Sync your site first.', 'clonable') . '</p>';
			return;
		}

		// Show a rejected submission instead of silently reverting.
		$old_input = Session::old($field_name);
		if (!empty($old_input)) {
			$submitted = Json::handle_input($old_input, true);
			if (is_array($submitted)) {
				$rows = $this->merge_submitted_rows($rows, $submitted);
			}
		}

		$output = esc_js(wp_json_encode($rows));
		?>
		<p style="max-width: 75%">
			<?php
			esc_html_e(
				'Set a percentage per clone to raise or lower all product prices on that
            clone. Use a positive number to increase prices (so 5 = +5%) or a negative value for
            a discount (so -5 = &minus;5%). Leave a clone at 0 to keep the
            source prices (rounding still applies when enabled). The percentage is applied to the price as entered in WooCommerce, so
            including tax when your shop prices include taxes.'
			);
			?>
		</p>
		<div class="wrap">
			<div x-data="clonablePricePerClone(<?php echo $output; ?>)">
				<!-- hidden input field for submitting the json value -->
				<label for="<?php echo esc_attr($field_name); ?>"></label>
				<input x-model="JSON.stringify(rows)"
					name="<?php echo esc_attr($field_name); ?>"
					id="<?php echo esc_attr($field_name); ?>"
					style="display: none" />

				<table class="wp-list-table fat striped" style="width: 75%">
					<thead>
						<tr>
							<th style="width: <?php echo ($rounding_enabled) ? '25%' : '30%'; ?>">Clone</th>
							<th style="width: <?php echo ($rounding_enabled) ? '35%' : '45%'; ?>">Domain</th>
							<th style="width: <?php echo ($rounding_enabled) ? '20%' : '25%'; ?>">Percentage (%)</th>
							<?php if ($rounding_enabled) : ?>
								<th style="width: 20%">Rounding (up)</th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<template x-for="(row, index) in rows" :key="row.clone_id">
							<tr>
								<td><span x-text="row.label"></span></td>
								<td><span x-text="row.domain"></span></td>
								<td>
									<!-- Text, not number: a number input rejects a decimal point or comma depending on the browser language. -->
									<input type="text"
										inputmode="decimal"
										aria-label="Percentage"
										x-model="rows[index].percentage"
										@change="normalize(index)"
										style="width: 100%" />
								</td>
								<?php if ($rounding_enabled) : ?>
									<td>
										<select x-model="rows[index].rounding" style="width: 100%">
											<?php foreach (ClonableWooCommerce::PRICE_ROUNDING_OPTIONS as $mode => $label) : ?>
												<option value="<?php echo esc_attr( (string) $mode); ?>"><?php echo esc_html($label); ?></option>
											<?php endforeach; ?>
										</select>
										<input type="text"
											inputmode="decimal"
											placeholder="0.99"
											aria-label="Fixed ending"
											x-show="rows[index].rounding === 'ending'"
											x-model="rows[index].ending"
											@change="normalizeEnding(index)"
											style="width: 100%; margin-top: 4px" />
									</td>
								<?php endif; ?>
							</tr>
						</template>
					</tbody>
				</table>
			</div>
		</div>
		<?php
		$this->render_error($field_name);
	}

	/**
	 * Overlay submitted percentage/rounding/ending on clone rows; unknown ids ignored.
	 * Display only (Alpine escapes), never stored here.
	 *
	 * @param array $rows      Rows built from the site's clones.
	 * @param array $submitted Decoded submission, untrusted.
	 */
	private function merge_submitted_rows(array $rows, array $submitted): array {
		$by_clone = [];
		foreach ($submitted as $row) {
			if (!is_array($row) || empty($row['clone_id'])) {
				continue;
			}
			$clone_id = (string) $row['clone_id'];

			$percentage = Functions::parse_decimal(($row['percentage'] ?? null));
			if ($percentage !== null) {
				$by_clone[$clone_id]['percentage'] = $percentage;
			}
			if (isset($row['rounding']) && is_scalar($row['rounding'])) {
				$by_clone[$clone_id]['rounding'] = (string) $row['rounding'];
			}
			if (array_key_exists('ending', $row)) {
				$by_clone[$clone_id]['ending'] = Functions::parse_decimal($row['ending']);
			}
		}

		foreach ($rows as $index => $row) {
			if (isset($by_clone[$row['clone_id']])) {
				$rows[$index] = array_merge($row, $by_clone[$row['clone_id']]);
			}
		}

		return $rows;
	}
}
