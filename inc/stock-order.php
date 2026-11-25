<?php
/**
 * Out-of-stock products sink to the end of every storefront product list:
 * shop, categories, tags, search, home sliders, related products.
 * The chosen sort (newest, price, popularity…) still applies inside each half.
 */
defined('ABSPATH') || exit;

/** Is this a storefront product listing query? */
function kidara_stock_sort_applies(WP_Query $q): bool
{
    if ($q->get('kd_no_stock_sort') || $q->is_singular()) return false;
    if (is_admin() && !wp_doing_ajax()) return false;
    $pt = (array) $q->get('post_type');
    if ($pt === ['product']) return true;
    if (!$q->get('post_type') && ($q->is_tax(get_object_taxonomies('product')) || $q->is_post_type_archive('product'))) return true;
    return false;
}

add_filter('posts_clauses', function ($c, $q) {
    global $wpdb;
    if (empty($wpdb->wc_product_meta_lookup) || !kidara_stock_sort_applies($q)) return $c;
    if (stripos($c['fields'], 'COUNT(') !== false) return $c;
    $c['join'] .= " LEFT JOIN {$wpdb->wc_product_meta_lookup} kd_stk ON kd_stk.product_id = {$wpdb->posts}.ID";
    $c['orderby'] = "(kd_stk.stock_status = 'outofstock') ASC" . (trim($c['orderby']) !== '' ? ', ' . $c['orderby'] : '');
    return $c;
}, 50, 2);

/** Stable partition of products or product IDs: in-stock first, original order kept. */
function kidara_stock_last(array $items): array
{
    $in = $out = [];
    foreach ($items as $k => $it) {
        $p = $it instanceof WC_Product ? $it : (function_exists('wc_get_product') ? wc_get_product($it) : null);
        if ($p && !$p->is_in_stock()) $out[$k] = $it; else $in[$k] = $it;
    }
    $keep_keys = array_keys($items) !== range(0, count($items) - 1);
    return $keep_keys ? $in + $out : array_merge(array_values($in), array_values($out));
}
