<?php

namespace Clonable\Services\Modules;

use Clonable\Helpers\MultiCurrency;
use Clonable\Helpers\PriceRounding;
use Clonable\Models\ClonableWooCommerce;
use Clonable\Objects\ClonableConfig;

defined('ABSPATH') || exit;

/**
 * Price per clone: one percentage for the whole catalogue.
 * One factor per request, from the clone id.
 * In case of no clone headers is the default factor: 1.0.
 */
class PriceAdjustmentModule
{
    /**
     * Default priority for the price filter.
    */

    private const FILTER_PRIORITY = 999;

    /** Factor for this request; 1.0 = no change. Null until resolved. */
    private ?float $factor = null;

    /** Rule {rounding, ending} this request; null = currency decimals. */
    private ?array $rounding = null;

    /** $rounding resolved (null valid). */
    private bool $rounding_resolved = false;

    /** Target of the static helpers. */
    private static ?self $instance = null;

    /** Off-switch for the shared search-index build. */
    private static bool $suppressed = false;

    /** $_GET min/max price as the visitor sent them; put back after the main query. */
    private array $original_price_args = [];

    /** Re-entry guard: the raw block price range is fetched through the same filter. */
    private bool $in_block_price_range = false;

    /** Variation range filter => getter that yields the price the cart charges. */
    private const VARIATION_PRICE_GETTERS = [
        'woocommerce_variation_prices_price'         => 'get_price',
        'woocommerce_variation_prices_regular_price' => 'get_regular_price',
        'woocommerce_variation_prices_sale_price'    => 'get_sale_price',
    ];

    /**
     * All pricing filters are hooked with the same priority.
     *
     * @link https://developer.wordpress.org/reference/functions/apply_filters/
     * @link https://developer.wordpress.org/reference/functions/add_filter/
     */
    public function __construct()
    {
        self::$instance = $this;

        $priority = (int) apply_filters('clonable_price_adjustment_priority', self::FILTER_PRIORITY);

        // Product passed: rounding targets shown price (tax).
        $product_price_filters = [
            'woocommerce_product_get_price',
            'woocommerce_product_get_regular_price',
            'woocommerce_product_get_sale_price',
            'woocommerce_product_variation_get_price',
            'woocommerce_product_variation_get_regular_price',
            'woocommerce_product_variation_get_sale_price',
        ];

        foreach ($product_price_filters as $filter) {
            add_filter($filter, [$this, 'filter_price'], $priority, 2);
        }

        // Slider bounds match shown prices. No product.
        foreach (['woocommerce_price_filter_widget_min_amount', 'woocommerce_price_filter_widget_max_amount'] as $filter) {
            add_filter($filter, [$this, 'filter_price'], $priority, 1);
        }

        // Variation range reads meta directly, not get_price() > separate path.
        foreach (array_keys(self::VARIATION_PRICE_GETTERS) as $filter) {
            add_filter($filter, [$this, 'filter_variation_range_price'], $priority, 2);
        }

        // Curcy converts cached range after (99, B2BKing 99999): rebuild last.
        add_filter('woocommerce_variation_prices', [$this, 'rebuild_converted_variation_prices'], PHP_INT_MAX, 3);

        add_filter('woocommerce_get_variation_prices_hash', [$this, 'filter_prices_hash'], $priority, 1);
        add_action('wp_loaded', [$this, 'rescale_price_filter_query_args']);
        add_action('wp', [$this, 'restore_price_filter_query_args'], 1);

        // Product Filter: Price block bounds.
        add_filter('woocommerce_pre_product_filter_data', [$this, 'scale_block_price_range'], $priority, 3);
    }

    /**
     * Adjust one price. Currency decimals, or round up per clone rule (also at 0%).
     *
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     *
     * @param string|float|int|null $price
     * @param mixed                 $product WC_Product; null for slider bounds.
     * @return string|float|int|null
     */
    public function filter_price($price, $product = null)
    {
        // '' = no sale price. Turning that into 0.0 puts every product on sale.
        if (self::$suppressed || $price === '' || $price === null || !$this->is_active()) {
            return $price;
        }

        $product  = ($product instanceof \WC_Product) ? $product : null;
        $adjusted = ( (float) $price * $this->get_factor());

        return $this->round_adjusted($adjusted, $product);
    }

    /**
     * Work to do: factor, or rounding rule (also at 0%).
     */
    private function is_active(): bool
    {
        return $this->get_factor() !== 1.0 || $this->get_rounding() !== null;
    }

    /**
     * Final value: rule = round up, else currency decimals.
     * Tax changes shown price: round shown price, work stored price back from it.
     *
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_rounding_precision
     */
    private function round_adjusted(float $amount, ?\WC_Product $product = null): float
    {
        $decimals = wc_get_price_decimals();
        $rule     = $this->get_rounding();
        if ($rule === null) {
            return round($amount, $decimals);
        }

        $shown = ($product === null || $amount <= 0) ? null : $this->shown_price($product, $amount);
        if ($shown === null || $shown <= 0 || abs($shown - round($amount, $decimals)) < (0.5 / (10 ** $decimals))) {
            // Tax no effect: round amount itself.
            return PriceRounding::round_up($amount, $decimals, $rule['rounding'], $rule['ending']);
        }

        $target = PriceRounding::round_up($shown, $decimals, $rule['rounding'], $rule['ending']);

        return $this->stored_for_shown($product, $target, $decimals);
    }

    /**
     * Lowest stored price shown as $target (or just above if tax rounding skips it).
     * target / rate usually hits; else bisect (per-amount tax rounding = narrow window).
     *
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_rounding_precision
     */
    private function stored_for_shown(\WC_Product $product, float $target, int $decimals): float
    {
        $precision = function_exists('wc_get_rounding_precision') ? wc_get_rounding_precision() : 6;
        $half_cent = (0.5 / (10 ** $decimals));

        // Rate from large amount: tax rounding no skew.
        $ratio     = ( (float) $this->shown_price($product, 1000.0) / 1000.0);
        $candidate = round(($target / $ratio), $precision);
        $shown     = (float) $this->shown_price($product, $candidate);
        if (abs(($shown - $target)) < $half_cent) {
            return $candidate;
        }

        $cent = ( (1 / (10 ** $decimals)) / $ratio);
        $low  = ($candidate - (2 * $cent));
        $high = ($candidate + (2 * $cent));
        for ($i = 0; $i < 40 && ($high - $low) > (1 / (10 ** $precision)); $i++) {
            $mid       = (($low + $high) / 2);
            $mid_shown = (float) $this->shown_price($product, $mid);
            if ($mid_shown > ($target - $half_cent)) {
                $high = $mid;
            } else {
                $low = $mid;
            }
        }

        // Up: shown price never below target.
        return (ceil($high * (10 ** $precision)) / (10 ** $precision));
    }

    /**
     * Shown price per shop tax display. 'price' arg avoids get_price();
     * wc_get_price_to_display() would loop back here.
     *
     * @link https://developer.wordpress.org/reference/functions/get_option/
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_including_tax
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_excluding_tax
     */
    private function shown_price(\WC_Product $product, float $amount): ?float
    {
        if (!function_exists('wc_get_price_including_tax') || !function_exists('wc_get_price_excluding_tax')) {
            return null;
        }

        $args = ['price' => $amount];
        if (get_option('woocommerce_tax_display_shop', 'excl') === 'incl') {
            $shown = wc_get_price_including_tax($product, $args);
        } else {
            $shown = wc_get_price_excluding_tax($product, $args);
        }

        return (is_numeric($shown)) ? (float) $shown : null;
    }

    /**
     * Variation range price. Factor only if not applied upstream: some plugins (Aelia)
     * return $variation->get_price() here, which already holds the factor.
     * Equal to the cart price = done; else factor, so other plugins' range edits stay.
     *
     * @link https://developer.wordpress.org/reference/functions/current_filter/
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     *
     * @param string|float|int|null $price
     * @param mixed                 $variation WC_Product_Variation.
     * @return string|float|int|null
     */
    public function filter_variation_range_price($price, $variation = null)
    {
        if (self::$suppressed || $price === '' || $price === null || !$this->is_active()) {
            return $price;
        }

        $getter = self::VARIATION_PRICE_GETTERS[current_filter()] ?? null;
        if ($getter !== null && $variation instanceof \WC_Product) {
            $cart_price = $variation->$getter();
            $tolerance  = 0.5 / (10 ** wc_get_price_decimals());

            if (is_numeric($cart_price) && abs((float) $price - (float) $cart_price) < $tolerance) {
                return $price;
            }
        }

        return $this->filter_price($price, $variation);
    }

    /**
     * Filter woocommerce_variation_prices: Curcy converting = rebuild range from getters.
     * Curcy converts cached range after our factor (fixed prices: no factor); variation
     * converts first. Getters = cart price. Steps as WooCommerce read_price_data().
     *
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_product
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_format_decimal
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     *
     * @param mixed $prices      ['price' => [id => price], 'regular_price' => [...], 'sale_price' => [...]].
     * @param mixed $product     Variable product.
     * @param mixed $for_display True: shown prices (tax per display setting).
     * @return mixed
     */
    public function rebuild_converted_variation_prices($prices, $product = null, $for_display = false)
    {
        if (self::$suppressed || !is_array($prices) || !is_array(($prices['price'] ?? null))
            || !$this->is_active() || !MultiCurrency::curcy_converts_prices()
        ) {
            return $prices;
        }

        $decimals = wc_get_price_decimals();
        foreach (array_keys($prices['price']) as $variation_id) {
            $variation = wc_get_product($variation_id);
            $price     = ($variation instanceof \WC_Product) ? $variation->get_price() : '';
            if ($price === '' || $price === null) {
                continue;
            }

            $regular = $variation->get_regular_price();
            $sale    = $variation->get_sale_price();

            // As WooCommerce: sale price only while active, else regular.
            if ($sale === '' || $sale === null || (float) $sale !== (float) $price) {
                $sale = $regular;
            }

            $row = [
                'price'         => $price,
                'regular_price' => $regular,
                'sale_price'    => $sale,
            ];
            foreach ($row as $type => $value) {
                if ($for_display && is_numeric($value)) {
                    $value = ($this->shown_price($variation, (float) $value) ?? $value);
                }

                $prices[$type][$variation_id] = wc_format_decimal($value, $decimals);
            }
        }

        return $prices;
    }

    /**
     * Factor into WooCommerce's variation-price cache key.
     *
     * @link https://developer.woocommerce.com/2026/01/08/variation-prices-caching-improvements-in-woocommerce-10-5/
     * @link https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/data-stores/class-wc-product-variable-data-store-cpt.php
     *
     * @param array $hash
     */
    public function filter_prices_hash($hash): array
    {
        $hash = is_array($hash) ? $hash : (array) $hash;

        if (self::$suppressed) {
            $hash['clonable_price_suppressed'] = true;

            return $hash;
        }

        // Cached range rounded to these; Curcy varies them per currency, no own hash entry.
        if ($this->is_active()) {
            $hash['clonable_price_decimals'] = wc_get_price_decimals();
        }

        $factor = $this->get_factor();
        if ($factor !== 1.0) {
            $hash['clonable_price_factor'] = $factor;
        }

        $rule = $this->get_rounding();
        if ($rule !== null) {
            $hash['clonable_price_rounding'] = [$rule['rounding'], $rule['ending']];

            // Worked back from shown price: depends on customer tax.
            if (class_exists('WC_Tax')) {
                $hash['clonable_price_tax'] = [get_option('woocommerce_tax_display_shop', 'excl'), \WC_Tax::get_rates()];
            }
        }

        return $hash;
    }

    /**
     * Slider min/max back to source values, before parse_request and the main query.
     * Query vars, Product Collection and Store API read them from here.
     * Originals kept for restore_price_filter_query_args().
     * Rounding only raises: min_price drops one step. max_price untouched.
     *
     * @link https://developer.wordpress.org/reference/hooks/wp_loaded/
     * @link https://developer.wordpress.org/reference/functions/wp_unslash/
     * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     */
    public function rescale_price_filter_query_args(): void
    {
        if (!$this->is_active()) {
            return;
        }

        $factor   = $this->get_factor();
        $rule     = $this->get_rounding();
        $min_step = ($rule === null) ? 0.0 : PriceRounding::step_size(wc_get_price_decimals(), $rule['rounding'], $rule['ending']);

        foreach (['min_price', 'max_price'] as $arg) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (!isset($_GET[$arg]) || !is_numeric($_GET[$arg])) {
                continue;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Kept verbatim, only written back to $_GET.
            $this->original_price_args[$arg] = $_GET[$arg];
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $value = (float) sanitize_text_field(wp_unslash($_GET[$arg]));
            if ($arg === 'min_price') {
                $value = max(0.0, ($value - $min_step));
            }

            $_GET[$arg] = (string) round($value / $factor, 6);
        }
    }

    /**
     * Main query done: visitor's values back in $_GET. Widgets, links and forms
     * render from $_GET; scaled values there divide again on every click.
     *
     * @link https://developer.wordpress.org/reference/hooks/wp/
     */
    public function restore_price_filter_query_args(): void
    {
        foreach ($this->original_price_args as $arg => $value) {
            $_GET[$arg] = $value;
        }

        $this->original_price_args = [];
    }

    /**
     * Filter woocommerce_pre_product_filter_data: block price slider bounds in clone prices.
     * WooCommerce caches the range per query, not per clone: fetch the raw (cached) range
     * here, scale it after. Unknown internals or errors: $pre unchanged, block as before.
     * Rule: bounds rounded like prices (round_up() monotone), slider ends on shown prices.
     *
     * @link https://developer.wordpress.org/reference/functions/apply_filters/
     *
     * @param mixed $pre         Null, or results another plugin already supplied.
     * @param mixed $filter_type price|stock|rating|attribute.
     * @param mixed $query_vars  Query vars of the filtered collection.
     * @return mixed
     */
    public function scale_block_price_range($pre, $filter_type = '', $query_vars = [])
    {
        if ($pre !== null || $filter_type !== 'price' || !is_array($query_vars)
            || $this->in_block_price_range || self::$suppressed
        ) {
            return $pre;
        }

        if (!$this->is_active()) {
            return $pre;
        }

        $factor         = $this->get_factor();
        $provider_class = 'Automattic\\WooCommerce\\Internal\\ProductFilters\\FilterDataProvider';
        $clauses_class  = 'Automattic\\WooCommerce\\Internal\\ProductFilters\\QueryClauses';
        if (!function_exists('wc_get_container') || !class_exists($provider_class) || !class_exists($clauses_class)) {
            return $pre;
        }

        $this->in_block_price_range = true;
        try {
            $container = wc_get_container();
            $range     = $container->get($provider_class)->with($container->get($clauses_class))->get_filtered_price($query_vars);
        } catch (\Throwable $exception) {
            return $pre;
        } finally {
            $this->in_block_price_range = false;
        }

        if (!is_array($range)) {
            return $pre;
        }

        $rule = $this->get_rounding();
        foreach (['min_price', 'max_price'] as $key) {
            if (isset($range[$key]) && is_numeric($range[$key])) {
                $scaled      = (float) $range[$key] * $factor;
                $range[$key] = ($rule === null) ? $scaled : $this->round_adjusted($scaled);
            }
        }

        return $range;
    }

    /**
     * Factor for this request. 1.0 = nothing to adjust.
     *
     * @link https://developer.wordpress.org/reference/functions/get_option/
     */
    public function get_factor(): float
    {
        if ($this->factor !== null) {
            return $this->factor;
        }

        $this->factor = 1.0;

        if (get_option(ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED, 'off') !== 'on') {
            return $this->factor;
        }

        $clone_id = ClonableConfig::get_clone_id_by_current_url();
        if (empty($clone_id)) {
            return $this->factor;
        }

        // Stored rounded to 2 decimals, so 0 check is safe.
        $percentage = ClonableWooCommerce::get_saved_percentages()[(string) $clone_id] ?? null;
        if ($percentage === null || $percentage === 0.0) {
            return $this->factor;
        }

        // Corrupt option guard: factor <= 0 means free or negative prices.
        $this->factor = max(0.01, 1.0 + ($percentage / 100));

        return $this->factor;
    }

    /**
     * Rule {rounding, ending} this request, also at 0%. Null = off, not a clone,
     * no row, or 'WooCommerce default'.
     *
     * @link https://developer.wordpress.org/reference/functions/get_option/
     */
    public function get_rounding(): ?array
    {
        if ($this->rounding_resolved) {
            return $this->rounding;
        }

        $this->rounding_resolved = true;

        if (get_option(ClonableWooCommerce::PRICE_ADJUSTMENT_ENABLED, 'off') !== 'on'
            || get_option(ClonableWooCommerce::PRICE_ROUNDING_ENABLED, 'off') !== 'on'
        ) {
            return $this->rounding;
        }

        $clone_id = (string) ClonableConfig::get_clone_id_by_current_url();
        if ($clone_id === '') {
            return $this->rounding;
        }

        // 'WooCommerce default' = null: no rounding path.
        $this->rounding = ClonableWooCommerce::get_clone_rounding($clone_id);

        return $this->rounding;
    }

    /**
     * Off for the rest of this request.
     *
     * For the search-index build: one file, shared by every clone of a language.
     */
    public static function suppress(): void
    {
        self::$suppressed = true;
    }

    /** Undo suppress(). */
    public static function restore(): void
    {
        self::$suppressed = false;
    }

    /** Factor, also safe when the module is off. */
    public static function current_factor(): float
    {
        return self::$instance?->get_factor() ?? 1.0;
    }

    /**
     * Search widget rule: {decimals, mode, ending} or null. Safe when module off.
     *
     * @link https://woocommerce.github.io/code-reference/namespaces/default.html#function_wc_get_price_decimals
     */
    public static function current_rounding(): ?array
    {
        $rule = self::$instance?->get_rounding();
        if ($rule === null) {
            return null;
        }

        return [
            'decimals' => wc_get_price_decimals(),
            'mode'     => $rule['rounding'],
            'ending'   => $rule['ending'],
        ];
    }
}
