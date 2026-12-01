<?php
/**
 * Flat uplift on every product price (shipping cost moved into prices: shipping 120,000 + 100,000 on each product).
 *
 * - Applied on the fly in the «view» context only: stored prices stay the base price, so Tamineto / supplier syncs,
 *   price-guard and wp-admin keep working with the real numbers (WC 'edit' context bypasses these filters).
 * - Skipped in wp-admin pages, cron, and the admin REST APIs (wc/v1-3, wp/v2) that Tamineto uses to read/write prices;
 *   storefront, cart, checkout (Store API), feeds and JSON-LD all see the uplifted price.
 * - Amount: option kidara_price_uplift (toman), default 100,000; 0 disables.
 */
defined('ABSPATH') || exit;

function kidara_uplift_amount(): int
{
    static $a = null;
    return $a ??= max(0, (int) get_option('kidara_price_uplift', 100000));
}

function kidara_uplift_active(): bool
{
    static $on = null;
    if ($on !== null) return $on;
    if (!kidara_uplift_amount() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) return $on = false;
    if (is_admin() && !wp_doing_ajax()) return $on = false;
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $route = (string) ($_GET['rest_route'] ?? '');
    if (preg_match('#/wc/v\d|/wp/v2/|/wc-analytics/#', $uri . ' ' . $route)) return $on = false;
    return $on = true;
}

function kidara_uplift($price, $product = null)
{
    if ($price === '' || $price === null || !is_numeric($price) || (float) $price <= 0) return $price;
    if (!kidara_uplift_active()) return $price;
    return (string) ((float) $price + kidara_uplift_amount());
}

foreach (['woocommerce_product_get_price', 'woocommerce_product_get_regular_price', 'woocommerce_product_get_sale_price',
          'woocommerce_product_variation_get_price', 'woocommerce_product_variation_get_regular_price', 'woocommerce_product_variation_get_sale_price',
          'woocommerce_variation_prices_price', 'woocommerce_variation_prices_regular_price', 'woocommerce_variation_prices_sale_price'] as $kd_hook) {
    add_filter($kd_hook, 'kidara_uplift', 99, 2);
}

// Variation price ranges are cached per hash → keep uplifted and base caches apart.
add_filter('woocommerce_get_variation_prices_hash', function ($hash) {
    $hash[] = 'kd_uplift_' . (kidara_uplift_active() ? kidara_uplift_amount() : 0);
    return $hash;
}, 99);
