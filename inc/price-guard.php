<?php
/**
 * Price safety (incident 2026-11-23: store currency flipped IRT→IRR, Tamineto then pushed prices ×10).
 * 1. Currency is locked to Toman: all prices in this store (theme labels, Parsa Mod import, Zibal) assume IRT.
 * 2. A Tamineto price update that is ≈10× the previous value is treated as Rial and divided by 10 (logged).
 * 3. wp-admin notice when any published product costs more than KIDARA_PRICE_ALERT toman.
 */
if (!defined('ABSPATH')) exit;

const KIDARA_PRICE_ALERT = 6000000;

add_filter('pre_option_woocommerce_currency', fn() => 'IRT');
add_filter('pre_update_option_woocommerce_currency', fn() => 'IRT');

add_filter('update_post_metadata', function ($check, $object_id, $meta_key, $meta_value, $prev_value) {
    static $busy = false;
    if ($busy || !in_array($meta_key, ['_price', '_regular_price', '_sale_price'], true)) return $check;
    $new = is_numeric($meta_value) ? (float) $meta_value : 0;
    if ($new <= 0) return $check;
    $owner = (int) (get_post_type($object_id) === 'product_variation' ? wp_get_post_parent_id($object_id) : $object_id);
    if (!$owner || !get_post_meta($owner, '_tamineto_exported_by', true)) return $check;
    $old = (float) get_post_meta($object_id, $meta_key, true);
    if ($old <= 0) return $check;
    $ratio = $new / $old;
    if ($ratio < 9.5 || $ratio > 10.5) return $check;
    $fixed = (string) round($new / 10);
    $log = get_option('kidara_price_guard_log', []);
    $log = array_slice(array_merge(is_array($log) ? $log : [], [[time(), $object_id, $meta_key, $old, $new, $fixed]]), -200);
    update_option('kidara_price_guard_log', $log, false);
    $busy = true;
    update_post_meta($object_id, $meta_key, $fixed);
    $busy = false;
    return true;   // short-circuit the original (×10) write
}, 10, 5);

add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce')) return;
    $hits = get_transient('kidara_price_alert');
    if ($hits === false) {
        global $wpdb;
        $hits = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT p.ID, p.post_title FROM {$wpdb->posts} p
             JOIN {$wpdb->posts} c ON (c.ID = p.ID OR c.post_parent = p.ID)
             JOIN {$wpdb->postmeta} m ON m.post_id = c.ID AND m.meta_key = '_price'
             WHERE p.post_type = 'product' AND p.post_status = 'publish' AND CAST(m.meta_value AS UNSIGNED) > %d LIMIT 20", KIDARA_PRICE_ALERT));
        set_transient('kidara_price_alert', $hits, 10 * MINUTE_IN_SECONDS);
    }
    if (!$hits) return;
    echo '<div class="notice notice-warning"><p><b>بررسی قیمت:</b> این محصولات بیش از ' . esc_html(number_format(KIDARA_PRICE_ALERT)) . ' تومان قیمت دارند؛ مطمئن شوید ریال نیامده باشند: ';
    echo implode('، ', array_map(fn($h) => '<a href="' . esc_url(get_edit_post_link($h->ID)) . '">' . esc_html(mb_substr($h->post_title, 0, 40)) . '</a>', $hits));
    echo '</p></div>';
});
