<?php

namespace Clonable\Services;

use Clonable\Enums\ContentType;
use Clonable\Helpers\Functions;
use Clonable\Helpers\Json;
use Clonable\Models\ClonableWooCommerce;
use Clonable\Objects\ClonableConfig;
use Clonable\Services\Modules\DataPanelModule;
use Clonable\Services\Modules\PriceAdjustmentModule;
use Clonable\Services\Modules\ProductImporterModule;
use Clonable\Traits\PluginCheck;
use Clonable\Helpers\TextTranslator;
use WC_Order;

defined('ABSPATH') || exit;

class ClonableWooCommerceService {

	use PluginCheck;

	private const PDF_REPLACEMENTS_BY_DOMAIN = 'clonable_wpo_replacements_by_domain';
	private const OPT_HEADERS_BY_DOMAIN      = 'clonable_email_headers_by_domain';

	/** WooCommerce session key: country this plugin last set for the guest. */
	private const SESSION_CLONE_COUNTRY = 'clonable_clone_country';

	public function __construct() {
		$module_enabled = get_option('clonable_woocommerce_module_enabled', 'on') === 'on';
		if (!$this->woocommerce_is_installed() || !$module_enabled) {
			return;
		}

		$include_woocommerce_analytics = get_option('clonable_woocommerce_analytics_enabled', 'on') === 'on';
		if ($include_woocommerce_analytics) {
			// Add hidden field with the domain. Will get replaced by Clonable automagically to match actual domain.
			// Billing section sits inside the checkout <form>, also when order notes are hidden.
			add_action('woocommerce_checkout_billing', array($this, 'add_origin_field'), 20);
			add_action('woocommerce_checkout_update_order_meta', array($this, 'save_origin_field'), 10, 1);
			// Fallback when the hidden field was not rendered (checkout builders without the billing hook).
			add_action('woocommerce_checkout_create_order', array($this, 'add_missing_origin'), 10, 1);
			add_action('woocommerce_admin_order_data_after_shipping_address', array($this, 'display_order_origin'));

			// Implement redirecting back to clone instead of original website
			add_filter('woocommerce_get_checkout_order_received_url', array($this, 'filter_return_url'), 999, 2);

			// Also intercept checkout_url as it is also used by some gateways to handle cancellations.
			add_filter('woocommerce_get_checkout_payment_url', array($this, 'filter_return_url'), 999, 2);

			// Add filter for Mollie's custom return url implementation
			add_filter('mollie-payments-for-woocommerce_return_url', array($this, 'filter_return_url'), 999, 2);

			// Most invoice/cheque/BACS-like gateways use this:
			add_filter('woocommerce_get_return_url', array($this, 'filter_return_url'), 999, 2);

			// Fallback response url handling for certain gateways
			add_filter('woocommerce_payment_successful_result', [$this, 'fallback_return_url'], 999, 2);

			// For gateways (or themes/plugins) that assemble endpoint URLs manually:
			add_filter('woocommerce_get_endpoint_url', [$this, 'manual_fallback_return_url'], 999, 4);
		}

		$include_product_exclusions = get_option('clonable_exclusions_enabled', 'on') === 'on';
		if ($include_product_exclusions) {
			$data_panel_module       = new DataPanelModule(); // data panel on the admin product page.
			$product_importer_module = new ProductImporterModule(); // enables bulk edit via the WooCommerce product importer
		}

		// Percentage on all product prices, per clone.
		if (get_option(ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED, 'off') === 'on') {
			$price_adjustment_module = new PriceAdjustmentModule();
		}

		// Guest default location follows the clone (taxes, shipping estimates). Opt-in, default off.
		if (get_option(ClonableWooCommerce::CUSTOMER_LOCATION_ENABLED, 'off') === 'on') {
			add_filter('woocommerce_customer_default_location_array', array($this, 'clone_default_location'), 20);
			add_action('woocommerce_cart_loaded_from_session', array($this, 'sync_guest_location_to_clone'));
		}

		// Set default checkout country filters (only when user not logged in so we don't interfere with existing user data)
		add_action(
			'plugins_loaded',
			function () {
				if (!is_user_logged_in()) {
					add_filter(
						'default_checkout_billing_country',
						function ($current) {
							return $this->get_default_checkout_country($current, 'billing');
						}
					);
					add_filter(
						'default_checkout_shipping_country',
						function ($current) {
							return $this->get_default_checkout_country($current, 'shipping');
						}
					);
				}
			}
		);

		// Add a hidden field containing the current clone ID for use in woocommerce email translations
		add_action('woocommerce_checkout_billing', array($this, 'add_clone_id_field'), 20);

		// Add the clone ID to the order meta when saving the order
		add_action('woocommerce_checkout_update_order_meta', array($this, 'save_order_clone_id'));

		// Fallback when the hidden field was not rendered (checkout builders without the billing hook).
		add_action('woocommerce_checkout_create_order', array($this, 'add_missing_clone_id'), 10, 1);

		// Save clone ID for WooCommerce Blocks checkout (Store API doesn't use $_POST)
		add_action('woocommerce_store_api_checkout_order_processed', array($this, 'save_clone_id_for_block_checkout'), 10, 1);

		// Save origin for WooCommerce Blocks checkout (Store API doesn't use $_POST)
		add_action('woocommerce_store_api_checkout_order_processed', array($this, 'save_origin_field_for_block_checkout'), 20, 1);

		// Support for WooCommerce PDF Invoices & Packing Slips plugin translation
		$pdf_translations_enabled = get_option('clonable_woocommerce_enable_pdf_invoice_translation', 'off') === 'on';
		if ($this->pdf_invoices_installed() && $pdf_translations_enabled) {
			add_action('plugins_loaded', [$this, 'register_pdf_translation_hooks'], 20, 0);
		}
	}

	public function register_pdf_translation_hooks() {
		$filter_function_map = [
			'wpo_wcpdf_shop_phone_number_settings_text'    => 'shop_phone_number',
			'wpo_wcpdf_shop_email_address_settings_text'   => 'shop_email_address',
			'wpo_wcpdf_shop_name_settings_text'            => 'shop_name',
			'wpo_wcpdf_vat_number_settings_text'           => 'vat_number',
			'wpo_wcpdf_coc_number_settings_text'           => 'coc_number',
			'wpo_wcpdf_shop_address_line_1_settings_text'  => 'shop_address_line_1',
			'wpo_wcpdf_shop_address_line_2_settings_text'  => 'shop_address_line_2',
			'wpo_wcpdf_shop_address_country_settings_text' => 'shop_address_country',
			'wpo_wcpdf_shop_address_state_settings_text'   => 'shop_address_state',
			'wpo_wcpdf_shop_address_city_settings_text'    => 'shop_address_city',
			'wpo_wcpdf_shop_address_postcode_settings_text' => 'shop_address_postcode',
		];

		add_filter(
			'wpo_wcpdf_get_html',
			function ($html, $document) {
				return $this->get_pdf_template_translation($html, $document);
			},
			10,
			2
		);

		foreach ($filter_function_map as $hook => $field_name) {
			add_filter(
				$hook,
				function ($text, $document) use ($field_name) {
					return $this->get_pdf_field_replacement($field_name, $text, $document);
				},
				10,
				2
			);
		}

		// Support different logos per language in PDF documents (use multiple filter names for compatibility)
		add_filter('wpo_wcpdf_logo', [$this, 'pdf_logo_url'], 10, 2);
		add_filter('wpo_wcpdf_document_logo', [$this, 'pdf_logo_url'], 10, 2);
		add_filter('wpo_wcpdf_header_logo', [$this, 'pdf_logo_url'], 10, 2);
		add_filter('wpo_wcpdf_template_logo', [$this, 'pdf_logo_url'], 10, 2);

		// logo ID filter
		add_filter('wpo_wcpdf_header_logo_id', [$this, 'pdf_logo_id'], 10, 2);
	}

	/**
	 * Get PDF replacements for a specific clone
	 *
	 * @param string $clone_id
	 * @param string $field_name
	 * @param string $default
	 *
	 * @return string field replacement value or default when not found
	 */
	public function get_pdf_field_replacement(string $field_name, string $text, $document): string {
		$order    = $document->order ?? null;
		$clone_id = $order ? $this->get_clone_id_from_order($order) : '';

		if (!$clone_id) {
			// check if we can get clone ID from the $_POST request
			$clone_id = $clone_id ?: $this->get_clone_id_from_request();
			if (!$clone_id) {
				// error_log('No clone ID found for PDF translation');
				return $text;
			}
		}

		$pdf_replacements = $this->get_pdf_replacements_for_clone($clone_id);

		if ($pdf_replacements === null) {
			return $text;
		}

		if (isset($pdf_replacements[$field_name]) && is_string($pdf_replacements[$field_name]) && trim($pdf_replacements[$field_name]) !== '') {
			return $pdf_replacements[$field_name];
		}

		return $text;
	}

	public function get_pdf_template_translation($html, $document) {
		$order    = $document->order ?? null;
		$clone_id = $order ? $this->get_clone_id_from_order($order) : '';

		if (!$clone_id) {
			// check if we can get clone ID from the $_POST request
			$clone_id = $clone_id ?: $this->get_clone_id_from_request();
			if (!$clone_id) {
				// error_log('No clone ID found for PDF translation');
				return $html;
			}
		}

		// make sure element with class shop-info and addresses are not translated by adding notranslate class
		$html = str_replace('class="shop-info', 'class="shop-info notranslate', $html);
		$html = str_replace('class="address billing-address', 'class="address billing-address notranslate', $html);
		$html = str_replace('class="address shipping-address', 'class="address shipping-address notranslate', $html);

		// Call translation API
		try {
			$translated_html = TextTranslator::translateText($html, (string) $clone_id, ContentType::TEXT_HTML->value);
		} catch (\Throwable $e) {
			TextTranslator::log_debug('ClonableWooCommerceService HTML translation error: ' . $e->getMessage());
			return $html;
		}
		return $translated_html ?: $html;
	}

	private function get_clone_id_from_order($orderObject) {
		if (!$orderObject || !($orderObject instanceof WC_Order)) {
			return '';
		}
		$clone_id = $orderObject->get_meta('clonable_clone_id');
		return $clone_id ? $clone_id : '';
	}

	/**
	 * Filter PDF logo URL based on Clone
	 *
	 * @param string $logo_url Original logo URL
	 * @param mixed  $document PDF document object
	 * @return string Custom logo URL or original
	 */
	public function pdf_logo_url($logo_url, $document) {
		$order    = $document->order ?? null;
		$clone_id = $order ? $this->get_clone_id_from_order($order) : '';
		if (!$clone_id) {
			$clone_id = $this->get_clone_id_from_request();
		}
		if (!$clone_id) {
			return $logo_url;
		}

		// get the logo URL for the current clone ID
		$headerInfo = $this->getHeaderInfoForClone($clone_id);
		if ($headerInfo === null) {
			return $logo_url;
		}

		$custom_logo_url = isset($headerInfo['email_logo']) && is_string($headerInfo['email_logo']) ? trim($headerInfo['email_logo']) : '';

		if ($custom_logo_url !== '') {
			return $custom_logo_url;
		}

		return $logo_url;
	}

	/**
	 * Filter PDF logo ID based on Clone
	 *
	 * @param int   $logo_id Original logo attachment ID
	 * @param mixed $document PDF document object
	 * @return int Custom logo attachment ID or original
	 */
	public function pdf_logo_id($logo_id, $document) {
		$order = $document->order ?? null;

		$clone_id = $order ? $this->get_clone_id_from_order($order) : '';
		if (!$clone_id) {
			$clone_id = $this->get_clone_id_from_request();
		}
		if (!$clone_id) {
			return $logo_id;
		}

		// get the logo URL for the current clone ID
		$headerInfo = $this->getHeaderInfoForClone($clone_id);
		if ($headerInfo === null) {
			return $logo_id;
		}

		$custom_logo_url = isset($headerInfo['email_logo']) && is_string($headerInfo['email_logo']) ? trim($headerInfo['email_logo']) : '';

		$custom_logo_id = attachment_url_to_postid($custom_logo_url);
		if ($custom_logo_id) {
			return $custom_logo_id;
		}

		return $logo_id;
	}

	/**
	 * Hidden clone ID field in checkout form.
	 *
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 * @link https://woocommerce.github.io/code-reference/hooks/hooks.html
	 */
	public function add_clone_id_field() {
		$clone_id = ClonableConfig::get_clone_id_by_current_url();
		echo '<input type="hidden" name="clonable_clone_id" value="' . esc_attr($clone_id) . '" />';
	}


	/**
	 * Default checkout country (billing or shipping) for the current clone domain.
	 *
	 * Returns the clone-specific country when configured, otherwise falls back to the
	 * WooCommerce "Default customer location" (woocommerce_default_customer_address) —
	 * which the WooCommerce filter already supplies as $current — instead of forcing an
	 * empty string and wiping the shop's configured default.
	 *
	 * @param string $current Current default country as provided by the WooCommerce filter.
	 * @param string $type    'billing' or 'shipping'.
	 */
	public function get_default_checkout_country(?string $current = '', string $type = 'billing'): string {
		$current = $current ?? '';

		$clone_country = $this->resolve_clone_checkout_country($type);
		if ($clone_country !== '') {
			return $clone_country;
		}

		return $current !== '' ? $current : $this->woocommerce_default_country();
	}

	/**
	 * Clone-specific checkout country for the current domain, or '' when none is configured.
	 */
	private function resolve_clone_checkout_country(string $type): string {
		$domain_defaults = get_option('clonable_default_country_by_domain');

		if (empty($domain_defaults)) {
			return '';
		}

		$domain_defaults = Json::handle_input($domain_defaults);
		if (empty($domain_defaults) || !is_array($domain_defaults)) {
			return '';
		}

		// Normalise the trailing slash on both sides: the live subfolder header
		// (e.g. "/fi" vs "/fi/") and the stored domain can differ in their trailing
		// slash, which would break a strict === comparison. See the same rtrim in
		// save_origin_field_for_block_checkout().
		$current_domain = rtrim(ClonableConfig::current_clonable_domain(), '/');

		foreach ($domain_defaults as $domain_default) {
			if (isset($domain_default->domain) && rtrim( (string) $domain_default->domain, '/') === $current_domain) {
				return $type === 'shipping' ? (string) ($domain_default->shipping_country ?? '') : (string) ($domain_default->billing_country ?? '');
			}
		}

		return '';
	}

	/**
	 * Country from the WooCommerce "Default customer location" setting
	 * (woocommerce_default_customer_address: base / geolocation / none).
	 */
	private function woocommerce_default_country(): string {
		return $this->woocommerce_default_location()['country'];
	}

	/**
	 * WooCommerce "Default customer location" as ['country' => string, 'state' => string].
	 * Own filter clone_default_location() leaves it alone on the origin.
	 *
	 * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_customer_default_location
	 */
	private function woocommerce_default_location(): array {
		$location = function_exists('wc_get_customer_default_location') ? wc_get_customer_default_location() : null;

		return array(
			'country' => is_array($location) ? (string) ($location['country'] ?? '') : '',
			'state'   => is_array($location) ? (string) ($location['state'] ?? '') : '',
		);
	}

	/**
	 * Filter woocommerce_customer_default_location_array: the clone decides the default country.
	 * Runs after geolocation, so it also wins over the "Geolocate" setting.
	 *
	 * @param mixed $location ['country' => string, 'state' => string].
	 * @return mixed
	 * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_customer_default_location
	 */
	public function clone_default_location($location) {
		$country = $this->resolve_clone_country();

		// Same country: keep its state.
		if ('' === $country || !is_array($location) || ($location['country'] ?? '') === $country) {
			return $location;
		}

		return array(
			'country' => $country,
			'state'   => '',
		);
	}

	/**
	 * Action woocommerce_cart_loaded_from_session: guest session follows the clone until the customer picks a location.
	 * WooCommerce only fills an empty country, so a session started elsewhere keeps its old one.
	 * Fires on every cart load (page, AJAX, Store API), before WooCommerce recalculates totals.
	 *
	 * Only a country this plugin set is changed; one the customer picked stays (any checkout, any plugin).
	 * Origin (or clone without allowed country) with a shared session, e.g. subfolder clones:
	 * the country this plugin set goes back to the WooCommerce default location.
	 *
	 * @param mixed $cart WC_Cart.
	 * @link https://developer.wordpress.org/reference/functions/is_user_logged_in/
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Customer.html#method_has_calculated_shipping
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Session.html#method_get
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Session.html#method_set
	 */
	public function sync_guest_location_to_clone($cart): void {
		if (is_user_logged_in()) {
			return;
		}

		// WooCommerce creates the customer before the cart.
		$customer = WC()->customer;
		$session  = WC()->session;
		if (!$customer instanceof \WC_Customer || $session === null) {
			return;
		}

		$country       = $this->resolve_clone_country();
		$set_by_plugin = (string) $session->get(self::SESSION_CLONE_COUNTRY, '');

		// Origin, never on a clone: nothing to undo.
		if ($country === '' && $set_by_plugin === '') {
			return;
		}

		// Entered address or shipping calculator: the customer's own choice.
		if ($customer->has_calculated_shipping() || $customer->get_billing_postcode() || $customer->get_billing_address_1()
			|| $customer->get_shipping_postcode() || $customer->get_shipping_address_1()) {
			return;
		}

		// Billing or shipping country no longer what we set: changed by the customer, e.g. in the checkout.
		if ('' !== $set_by_plugin
			&& ($customer->get_billing_country() !== $set_by_plugin || $customer->get_shipping_country() !== $set_by_plugin)) {
			return;
		}

		// Origin or clone without allowed country: back to the WooCommerce default, forget our country.
		if ($country === '') {
			$session->set(self::SESSION_CLONE_COUNTRY, null);
			$default = $this->woocommerce_default_location();
			$this->apply_guest_country($customer, $cart, $default['country'], $default['state']);
			return;
		}

		// Also when already equal, so a later switch by the customer is recognised. No write if unchanged.
		$session->set(self::SESSION_CLONE_COUNTRY, $country);

		// Country only; a state belongs to the old country.
		$this->apply_guest_country($customer, $cart, $country, '');
	}

	/**
	 * Set billing + shipping country (with state) on the guest; save + recalc only on change.
	 *
	 * @param mixed $cart WC_Cart.
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Customer.html#method_set_billing_country
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Customer.html#method_set_shipping_country
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Cart.html#method_calculate_totals
	 */
	private function apply_guest_country(\WC_Customer $customer, $cart, string $country, string $state): void {
		if ($customer->get_billing_country() === $country && $customer->get_shipping_country() === $country) {
			return;
		}

		if ($customer->get_billing_country() !== $country) {
			$customer->set_billing_country($country);
			$customer->set_billing_state($state);
		}
		if ($customer->get_shipping_country() !== $country) {
			$customer->set_shipping_country($country);
			$customer->set_shipping_state($state);
		}
		$customer->save();

		// Totals in the session were calculated for the old country (e.g. the mini cart).
		if ($cart instanceof \WC_Cart) {
			$cart->calculate_totals();
		}
	}

	/**
	 * Country of the current clone: the configured checkout country first, then the proxy's region header.
	 * '' on the origin, or when WooCommerce does not allow the country.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 * @link https://woocommerce.github.io/code-reference/classes/WC-Countries.html#method_get_allowed_countries
	 */
	private function resolve_clone_country(): string {
		if (!Functions::is_clone()) {
			return '';
		}

		$region     = isset($_SERVER['HTTP_CLONABLE_TARGET_REGION']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_CLONABLE_TARGET_REGION'])) : '';
		$candidates = array($this->resolve_clone_checkout_country('billing'), $region);
		$allowed    = WC()->countries->get_allowed_countries();

		foreach ($candidates as $candidate) {
			$country = strtoupper(trim($candidate));
			if ('' !== $country && isset($allowed[$country])) {
				return $country;
			}
		}

		return '';
	}

	/**
	 * Hidden origin field in checkout form. Hook passes no args.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_site_url/
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 * @link https://woocommerce.github.io/code-reference/hooks/hooks.html
	 */
	public function add_origin_field() {
		$value = parse_url(get_site_url(), PHP_URL_HOST);
		echo '<input type="hidden" name="clonable_origin" value="' . esc_attr($value) . '" />';
	}

	public function save_origin_field($order_id) {
		$post_data = wp_unslash($_POST);
		if (!empty($post_data['clonable_origin'])) {
			if ($this->is_valid_origin($post_data['clonable_origin'])) {
				$order = wc_get_order($order_id);
				if (!$order) {
					return;
				}
				$order->update_meta_data('clonable_origin', sanitize_text_field($post_data['clonable_origin']));
				$order->save();
			}
		}
	}

	public function save_order_clone_id($order_id) {
		$post_data = wp_unslash($_POST);
		if (!empty($post_data['clonable_clone_id'])) {
			$order = wc_get_order($order_id);
			if (!$order) {
				return;
			}
			$order->update_meta_data('clonable_clone_id', sanitize_text_field($post_data['clonable_clone_id']));
			$order->save();
		}
	}

	/**
	 * Origin fallback: hidden field absent from POST means the billing hook did not render it.
	 * Resolve from request headers. Runs before the first order save: no extra save().
	 *
	 * @param WC_Order|mixed $order Order being created.
	 * @link https://woocommerce.github.io/code-reference/hooks/hooks.html
	 */
	public function add_missing_origin($order): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by WC_Checkout::process_checkout().
		if (!$order instanceof WC_Order || isset($_POST['clonable_origin']) || $order->get_meta('clonable_origin')) {
			return;
		}

		$this->log_checkout_fallback('clonable_origin');

		$origin = $this->resolve_origin_from_request();
		if ($origin !== null) {
			$order->update_meta_data('clonable_origin', $origin);
		}
	}

	/**
	 * Clone ID fallback: hidden field absent from POST means the billing hook did not render it.
	 * Resolve from request headers. Runs before the first order save: no extra save().
	 *
	 * @param WC_Order|mixed $order Order being created.
	 * @link https://woocommerce.github.io/code-reference/hooks/hooks.html
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 */
	public function add_missing_clone_id($order): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by WC_Checkout::process_checkout().
		if (!$order instanceof WC_Order || isset($_POST['clonable_clone_id']) || $order->get_meta('clonable_clone_id')) {
			return;
		}

		$this->log_checkout_fallback('clonable_clone_id');

		$clone_id = ClonableConfig::get_clone_id_by_current_url();
		if ($clone_id) {
			$order->update_meta_data('clonable_clone_id', sanitize_text_field($clone_id));
		}
	}

	/**
	 * Origin from Clonable proxy headers (domain + subfolder), else ORIGINAL_SHOP.
	 * Null when not in the allowed origins.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 */
	private function resolve_origin_from_request(): ?string {
		$origin = rtrim(sanitize_text_field(wp_unslash(ClonableConfig::current_clonable_domain())), '/');

		return ($origin !== '' && $this->is_valid_origin($origin)) ? $origin : null;
	}

	/**
	 * Debug-log checkout fallback use (WP_DEBUG_LOG only): billing hook not rendered on this site.
	 */
	private function log_checkout_fallback(string $field): void {
		if (!defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
			return;
		}

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log("[Clonable] Checkout field {$field} missing (woocommerce_checkout_billing not rendered); using request headers.");
	}

	/**
	 * Save clone ID for orders placed via the WooCommerce Blocks checkout.
	 * The blocks checkout uses the Store API instead of $_POST, so we determine
	 * the clone ID server-side from the current request headers.
	 *
	 * @param WC_Order $order
	 */
	public function save_clone_id_for_block_checkout($order) {
		// Skip if clone_id was already saved (e.g. classic checkout fallback)
		if ($order->get_meta('clonable_clone_id')) {
			return;
		}
		$clone_id = ClonableConfig::get_clone_id_by_current_url();
		if ($clone_id) {
			$sanitized = sanitize_text_field($clone_id);
			$order->update_meta_data('clonable_clone_id', $sanitized);
			$order->save();
		}
	}

	/**
	 * Save order origin for orders placed via the WooCommerce Blocks checkout.
	 * The blocks checkout uses the Store API instead of $_POST, so we determine
	 * the origin server-side from the current request headers.
	 *
	 * @param WC_Order $order
	 */
	public function save_origin_field_for_block_checkout($order) {
		// Skip if origin was already saved (e.g. classic checkout fallback)
		if ($order->get_meta('clonable_origin')) {
			return;
		}

		$origin = $this->resolve_origin_from_request();
		if ($origin === null) {
			return;
		}

		// save the origin in the order meta
		$order->update_meta_data('clonable_origin', $origin);
		$order->save();
	}

	/**
	 * Shows the order origin in the admin overview
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function display_order_origin($order) {
		$clonable_origin = $order->get_meta('clonable_origin');
		echo '<p><strong>Clonable Origin:</strong> ' . esc_html($clonable_origin) . '</p>';
	}

	/** Change the return url to point to the clone site */
	public function filter_return_url($return_url, $order) {
		// Check if order is set
		if (!$order) {
			return $return_url;
		}

		// Check if order origin was recorded. No validation is needed here, as it is done when saving the attribute.
		$order_origin = $order->get_meta('clonable_origin');
		$server_data  = $_SERVER;
		$host         = $server_data['HTTP_HOST'] ?? null;

		if ($order_origin && $host != null) {
			// Make sure both have www. or not
			if (strpos($host, 'www.') !== 0 && strpos($order_origin, 'www.') === 0) {
				// origin has www., host not
				$order_origin = substr($order_origin, 4);
			} elseif (strpos($host, 'www.') === 0 && strpos($order_origin, 'www.') !== 0) {
				// host has www., origin not
				$order_origin = 'www.' . $order_origin;
			}

			if (str_contains($return_url, $order_origin)) {
				// if the return url already contains the order origin, then is fine to return
				return $return_url;
			} elseif (Functions::str_starts_with($return_url, '/')) {
				// Starts with slash, prepend domain
				return 'https://' . $order_origin . $return_url;
			} elseif (Functions::str_starts_with($return_url, 'http')) {
				// Probably already starts with http, just replace domain
				return str_replace($host, $order_origin, $return_url);
			} else {
				// Some weird scenario, do nothing
				return $return_url;
			}
		} else {
			// Setting not set
			return $return_url;
		}
	}

	/**
	 * It's basically the filter_return_url function with an extra check for a redirect option
	 *
	 * @param $result
	 * @param $order_id
	 * @return mixed
	 */
	public function fallback_return_url($result, $order_id) {
		if (!empty($result['redirect'])) {
			$order              = $order_id ? wc_get_order($order_id) : null;
			$result['redirect'] = $this->filter_return_url($result['redirect'], $order);
		}
		return $result;
	}

	/**
	 * Fallback for generic WooCommerce endpoint URLs.
	 * There might be some plugins that build their return URL manually.
	 *
	 * @param $url
	 * @param $endpoint
	 * @param $value
	 * @param $permalink
	 * @return array|mixed|string|string[]
	 */
	public function manual_fallback_return_url($url, $endpoint, $value, $permalink) {
		$actions = ['order-received', 'thank-you'];
		if (in_array($endpoint, $actions, true)) {
			// For the order-received endpoint WooCommerce passes the order ID as $value.
			// Resolve it so filter_return_url has an order to read the origin from;
			// wc_get_order() returns false for any non-order value, in which case
			// filter_return_url safely returns the URL unchanged.
			$order = $value ? wc_get_order($value) : null;
			$url   = $this->filter_return_url($url, $order ?: null);
		}
		return $url;
	}

	public function is_valid_origin($origin) {
		$input   = get_option('clonable_woocommerce_allowed_origins', '[]');
		$allowed = Json::handle_input($input) ?? [];

		if (in_array($origin, $allowed)) {
			return true;
		} else {
			// No direct hit, toggle www.
			if (strpos($origin, 'www.') === 0) {
				return in_array(substr($origin, 4), $allowed);
			} else {
				return in_array('www.' . $origin, $allowed);
			}
		}
	}

	private function get_clone_id_from_request(): string {
		return isset($_POST['clonable_clone_id']) ? (string) $_POST['clonable_clone_id'] : '';
	}

	private function get_pdf_replacements_for_clone(string $clone_id): ?array {
		foreach ($this->get_pdf_replacements_by_domain() as $domain_pdf_replacements) {
			if (!is_array($domain_pdf_replacements)) {
				continue;
			}

			$db_clone_id = isset($domain_pdf_replacements['clone_id']) ? \trim( (string) $domain_pdf_replacements['clone_id']) : '';
			if ($db_clone_id && $clone_id === $db_clone_id) {
				return $domain_pdf_replacements;
			}
		}

		return null;
	}

	private function get_pdf_replacements_by_domain(): array {
		$raw     = get_option(self::PDF_REPLACEMENTS_BY_DOMAIN, '[]');
		$decoded = json_decode( (string) $raw, true);
		return is_array($decoded) ? $decoded : [];
	}


	private function getHeadersByDomain(): array {
		$raw     = get_option(self::OPT_HEADERS_BY_DOMAIN, '[]');
		$decoded = json_decode( (string) $raw, true);
		return is_array($decoded) ? $decoded : [];
	}

	private function getHeaderInfoForClone(string $clone_id): ?array {
		foreach ($this->getHeadersByDomain() as $header_info) {
			if (!is_array($header_info)) {
				continue;
			}

			$header_clone_id = isset($header_info['clone_id']) ? trim( (string) $header_info['clone_id']) : '';
			if ($header_clone_id !== '' && $header_clone_id === $clone_id) {
				return $header_info;
			}
		}

		return null;
	}
}
