<?php
defined('ABSPATH') || exit;

require_once get_template_directory() . '/inc/helpers.php';
require_once get_template_directory() . '/inc/otp.php';
require_once get_template_directory() . '/inc/sms-notify.php';
require_once get_template_directory() . '/inc/size-guide.php';
require_once get_template_directory() . '/inc/analytics.php';
require_once get_template_directory() . '/inc/seo.php';
require_once get_template_directory() . '/inc/variation-repair.php';
require_once get_template_directory() . '/inc/dropship.php';
if (is_file(get_template_directory() . '/inc/price-guard.php')) require_once get_template_directory() . '/inc/price-guard.php';
if (is_file(get_template_directory() . '/inc/added-modal.php')) require_once get_template_directory() . '/inc/added-modal.php';
if (is_file(get_template_directory() . '/inc/stock-order.php')) require_once get_template_directory() . '/inc/stock-order.php';
if (is_file(get_template_directory() . '/inc/mega-menu.php')) require_once get_template_directory() . '/inc/mega-menu.php';
if (is_file(get_template_directory() . '/inc/visit-stats.php')) require_once get_template_directory() . '/inc/visit-stats.php';
if (is_file(get_template_directory() . '/inc/price-uplift.php')) require_once get_template_directory() . '/inc/price-uplift.php';
if (is_file(get_template_directory() . '/inc/rubika.php')) require_once get_template_directory() . '/inc/rubika.php';
if (is_file(get_template_directory() . '/inc/housekeeping.php')) require_once get_template_directory() . '/inc/housekeeping.php';
if (is_file(get_template_directory() . '/inc/cart-recovery.php')) require_once get_template_directory() . '/inc/cart-recovery.php';
if (is_file(get_template_directory() . '/inc/torob-visibility.php')) require_once get_template_directory() . '/inc/torob-visibility.php';

add_action('after_setup_theme', function () {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('custom-logo', ['height' => 60, 'width' => 200, 'flex-width' => true, 'flex-height' => true]);
    add_theme_support('html5', ['search-form', 'gallery', 'caption', 'style', 'script']);
    add_theme_support('woocommerce');
    register_nav_menus(['primary' => 'Primary menu']);
});

add_action('wp_enqueue_scripts', function () {
    $dir = get_template_directory();
    $uri = get_template_directory_uri();
    wp_enqueue_style('swiper', $uri . '/assets/libs/swiper/swiper-bundle.min.css', [], '11');
    $css = $dir . '/assets/css/dist.css';
    wp_enqueue_style('kidara', $uri . '/assets/css/dist.css', ['swiper'], file_exists($css) ? filemtime($css) : null);
    wp_enqueue_script('swiper', $uri . '/assets/libs/swiper/swiper-bundle.min.js', [], '11', true);
    // Every assets/js/*.js file is enqueued (one file per section/component owner).
    foreach (glob($dir . '/assets/js/*.js') as $js) {
        $h = 'kidara-' . basename($js, '.js');
        wp_enqueue_script($h, $uri . '/assets/js/' . basename($js), ['swiper'], filemtime($js), true);
    }
});

// Disable WC block templates + WC default styles (theme restyles everything)
add_filter('wc_is_block_theme', '__return_false');
add_filter('use_block_template_for_woocommerce', '__return_false');
add_filter('woocommerce_enqueue_styles', '__return_empty_array');

add_filter('pre_option_woocommerce_checkout_phone_field', function () {
    return 'required';
});

// Product titles carry their sizes: «ست بلوز شلوار خرس سایز ۳۰ و ۴۰» (H1, document title, JSON-LD breadcrumb).
add_filter('the_title', function ($title, $id = 0) {
    if (is_admin() || !$id || get_post_type($id) !== 'product') return $title;
    $product = wc_get_product($id);
    return $product ? kidara_title_sizes((string) $title, $product) : $title;
}, 10, 2);

add_filter('woocommerce_default_address_fields', function ($fields) {
    $fields['postcode']['required'] = false;
    return $fields;
});

// Keep the postcode optional when WooCommerce reapplies the selected country's rules.
add_filter('woocommerce_get_country_locale', function ($locales) {
    foreach ($locales as &$fields) {
        $fields['postcode']['required'] = false;
    }
    return $locales;
}, 100);

// Iran only: WC then renders the country as fixed text + hidden input (state/city JS keeps working); the row itself is hidden.
add_filter('woocommerce_countries_allowed_countries', fn() => ['IR' => 'ایران']);
add_filter('woocommerce_countries_shipping_countries', fn() => ['IR' => 'ایران']);
add_filter('woocommerce_billing_fields', function ($f) {
    if (isset($f['billing_country'])) { $f['billing_country']['default'] = 'IR'; $f['billing_country']['class'][] = 'kd-hide-row'; }
    if (isset($f['billing_email'])) $f['billing_email']['required'] = false;      // many buyers have no email
    return $f;
}, 20);
add_filter('woocommerce_shipping_fields', function ($f) {
    if (isset($f['shipping_country'])) { $f['shipping_country']['default'] = 'IR'; $f['shipping_country']['class'][] = 'kd-hide-row'; }
    return $f;
}, 20);
add_action('wp_head', function () {
    if (function_exists('is_checkout') && (is_checkout() || is_account_page())) echo '<style>.kd-hide-row{display:none!important}</style>';
});

// Persian/Arabic keyboards type ۰-۹ / ٠-٩; WC's postcode and phone validators accept ASCII digits only
// ("کد پستی معتبر نیست" for a correct code). Convert before validation, at checkout and in account addresses.
function kidara_ascii_digits($v) {
    if (!is_string($v) || $v === '') return $v;
    return strtr($v, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9', "\u{200C}" => '', "\u{200F}" => '', "\u{200E}" => '']);
}
add_filter('woocommerce_checkout_posted_data', function ($data) {
    foreach (['billing_postcode', 'shipping_postcode', 'billing_phone', 'shipping_phone'] as $k) {
        if (isset($data[$k])) $data[$k] = trim(kidara_ascii_digits($data[$k]));
    }
    return $data;
}, 5);
foreach (['billing_postcode', 'shipping_postcode', 'billing_phone', 'shipping_phone'] as $kd_k) {
    add_filter('woocommerce_process_myaccount_field_' . $kd_k, fn($v) => trim(kidara_ascii_digits($v)));
}

// Checkout: say up front that the button leads to the bank page (buyers bounced off it within seconds).
add_filter('woocommerce_order_button_text', function () {
    return 'پرداخت و ثبت سفارش';
});
add_action('woocommerce_review_order_after_submit', function () {
    echo '<p class="kd-pay-hint" style="margin:10px 0 0;text-align:center;font-size:12.5px;line-height:1.9;color:#6b6b6b">با زدن این دکمه به درگاه امن بانک سامان منتقل می‌شوید و با کارت بانکی پرداخت می‌کنید.</p>';
});

// Template routing for WooCommerce + inner pages (templates live in woocommerce/ and template-parts/)
add_filter('template_include', function ($t) {
    if (function_exists('is_woocommerce')) {
        $d = get_template_directory();
        if ((is_shop() || is_product_taxonomy()) && file_exists($d . '/woocommerce/archive-product.php')) return $d . '/woocommerce/archive-product.php';
        if (is_product() && file_exists($d . '/woocommerce/single-product.php')) return $d . '/woocommerce/single-product.php';
    }
    return $t;
}, 999);

// Favicon / app icon from the theme (unless a Site Icon is set in the Customizer)
add_action('wp_head', function () {
    if (has_site_icon()) return;
    $u = get_template_directory_uri() . '/assets/img/icon-512.png';
    echo '<link rel="icon" href="' . esc_url($u) . '" sizes="512x512" type="image/png">' . "\n" . '<link rel="apple-touch-icon" href="' . esc_url($u) . '">' . "\n";
}, 5);

// Unpaid order kept open longer on purpose (e.g. after a manual payment-reminder SMS): order meta _kd_hold_until = unix time.
add_filter('woocommerce_cancel_unpaid_order', function ($cancel, $order) {
    $until = (int) $order->get_meta('_kd_hold_until');
    return ($until && time() < $until) ? false : $cancel;
}, 10, 2);
