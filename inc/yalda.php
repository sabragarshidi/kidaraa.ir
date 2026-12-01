<?php
/**
 * Yalda 1405 campaign (until the night of 30 Azar = 2026-12-21), switches itself off afterwards.
 *
 * - Fixed top bar on every storefront page (not cart/checkout): message + link to the Yalda listing.
 * - Product page popup (assets/js/yalda.js): after scrolling half the page or 15 s, once per visitor;
 *   shows Yalda products (tag «yalda» or «یلدا» in the name) first, then products that come in red.
 * - Listing: /shop/?yalda=1 → only those products, title «لباس شب یلدا».
 */
defined('ABSPATH') || exit;

const KIDARA_YALDA_END = '2026-12-22 00:00:00';      // Tehran time, the morning after Yalda night
const KIDARA_YALDA_ORDER_BY = '۲۵ آذر';

function kidara_yalda_active(): bool
{
    if (!empty($_GET['kd_yalda_preview'])) return true;
    return current_time('timestamp') < strtotime(KIDARA_YALDA_END);
}

/** Days left until Yalda night (Persian digits). */
function kidara_yalda_days_left(): int
{
    return max(0, (int) ceil((strtotime('2026-12-21 18:00:00') - current_time('timestamp')) / DAY_IN_SECONDS));
}

/**
 * In-stock published product IDs: ['yalda' => [...], 'red' => [...]], cached 30 minutes.
 * Red = a published, in-stock variation whose colour value is a red shade.
 */
function kidara_yalda_ids(): array
{
    $c = get_transient('kidara_yalda_ids_v1');
    if (is_array($c)) return $c;
    global $wpdb;
    $instock = "EXISTS (SELECT 1 FROM {$wpdb->wc_product_meta_lookup} l WHERE l.product_id = p.ID AND l.stock_status = 'instock')";
    $yalda = $wpdb->get_col("SELECT DISTINCT p.ID FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
        LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_tag'
        LEFT JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
        WHERE p.post_type = 'product' AND p.post_status = 'publish' AND $instock
          AND (t.slug = 'yalda' OR p.post_title LIKE '%یلدا%')
        ORDER BY p.post_date DESC");
    $red = $wpdb->get_col("SELECT DISTINCT p.ID FROM {$wpdb->posts} p
        JOIN {$wpdb->posts} v ON v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish'
        JOIN {$wpdb->postmeta} s ON s.post_id = v.ID AND s.meta_key = '_stock_status' AND s.meta_value = 'instock'
        JOIN {$wpdb->postmeta} a ON a.post_id = v.ID AND a.meta_key LIKE 'attribute\\_%'
        WHERE p.post_type = 'product' AND p.post_status = 'publish'
          AND (a.meta_value LIKE '%قرمز%' OR a.meta_value LIKE '%زرشکی%' OR a.meta_value LIKE '%لاکی%' OR a.meta_value LIKE '%جگری%' OR a.meta_value LIKE '%آلبالویی%' OR a.meta_value LIKE '%اناری%')
        ORDER BY p.post_date DESC");
    $c = ['yalda' => array_map('intval', $yalda), 'red' => array_values(array_diff(array_map('intval', $red), array_map('intval', $yalda)))];
    set_transient('kidara_yalda_ids_v1', $c, 30 * MINUTE_IN_SECONDS);
    return $c;
}

function kidara_yalda_url(): string
{
    return add_query_arg('yalda', '1', wc_get_page_permalink('shop'));
}

function kidara_yalda_is_listing(): bool
{
    return !empty($_GET['yalda']) && function_exists('is_shop') && is_shop();
}

// Listing: /shop/?yalda=1
add_action('pre_get_posts', function (WP_Query $q) {
    if (is_admin() || !$q->is_main_query() || empty($_GET['yalda']) || !kidara_yalda_active()) return;
    if (!$q->is_post_type_archive('product') && (int) $q->get('page_id') !== wc_get_page_id('shop')) return;
    $ids = kidara_yalda_ids();
    $q->set('post__in', array_merge($ids['yalda'], $ids['red']) ?: [0]);
    $q->set('orderby', 'post__in');                           // Yalda pieces first, then red ones
});
add_filter('woocommerce_page_title', fn($t) => kidara_yalda_is_listing() ? 'لباس شب یلدا' : $t);
add_filter('pre_get_document_title', fn($t) => kidara_yalda_is_listing() && kidara_yalda_active() ? 'لباس شب یلدا بچگانه | کیدارا' : $t, 20);

function kidara_yalda_storefront(): bool
{
    if (!kidara_yalda_active() || is_admin()) return false;
    if (function_exists('is_cart') && (is_cart() || is_checkout() || is_account_page())) return false;
    return true;
}

add_action('wp_enqueue_scripts', function () {
    if (!kidara_yalda_storefront()) return;
    $f = get_template_directory() . '/assets/css/yalda.css';
    wp_enqueue_style('kidara-yalda', get_template_directory_uri() . '/assets/css/yalda.css', ['kidara'], filemtime($f));
}, 20);

add_filter('body_class', function ($c) {
    if (kidara_yalda_storefront()) $c[] = 'kd-has-yalda';
    return $c;
});

// Top bar.
add_action('wp_body_open', function () {
    if (!kidara_yalda_storefront()) return;
    $days = kidara_yalda_days_left();
    ?>
    <div class="kd-yb" role="region" aria-label="یلدا">
        <a class="kd-yb__in" href="<?= esc_url(kidara_yalda_url()) ?>">
            <span class="kd-yb__dot" aria-hidden="true"></span>
            <span class="kd-yb__t">لباس شب یلدا<span class="kd-yb__sub"> · سفارش تا <?= esc_html(KIDARA_YALDA_ORDER_BY) ?>، تحویل پیش از یلدا</span></span>
            <?php if ($days > 0) : ?><span class="kd-yb__d"><?= esc_html(kidara_fa((string) $days)) ?> روز مانده</span><?php endif; ?>
            <span class="kd-yb__go">ببینید ←</span>
        </a>
    </div>
    <?php
}, 1);

// Product page popup.
add_action('wp_footer', function () {
    if (!kidara_yalda_storefront() || !function_exists('is_product') || !is_product()) return;
    $current = get_queried_object_id();
    $ids = kidara_yalda_ids();
    if (in_array($current, $ids['yalda'], true)) return;          // already looking at a Yalda piece
    $pick = array_slice(array_values(array_diff($ids['yalda'], [$current])), 0, 8);
    $pick = array_merge($pick, array_slice(array_values(array_diff($ids['red'], [$current])), 0, 12 - count($pick)));
    if (count($pick) < 3) return;
    ?>
    <dialog id="kd-yalda" class="kd-yp" tabindex="-1" aria-labelledby="kd-yalda-title" data-yalda-popup>
        <div class="kd-yp__head">
            <div>
                <h2 id="kd-yalda-title" class="kd-yp__title">برای شب یلدا</h2>
                <p class="kd-yp__sub">سفارش تا <?= esc_html(KIDARA_YALDA_ORDER_BY) ?>، پیش از یلدا به دستتان می‌رسد.</p>
            </div>
            <button type="button" class="kd-yp__x" data-yalda-close aria-label="بستن"><?= kidara_icon('x', 'text-[18px]') ?></button>
        </div>
        <div class="kd-yp__row">
            <?php foreach ($pick as $pid) :
                $p = wc_get_product($pid);
                if (!$p) continue;
                $img = wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail'); ?>
                <a class="kd-yp__card" href="<?= esc_url(get_permalink($pid)) ?>">
                    <span class="kd-yp__img"><?php if ($img) : ?><img src="<?= esc_url($img) ?>" alt="<?= esc_attr($p->get_name()) ?>" loading="lazy" decoding="async"><?php endif; ?></span>
                    <span class="kd-yp__name"><?= esc_html($p->get_name()) ?></span>
                    <span class="kd-yp__price"><?= $p->get_price_html() ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="kd-yp__foot">
            <a class="kd-yp__all" href="<?= esc_url(kidara_yalda_url()) ?>">همهٔ لباس‌های یلدایی</a>
        </div>
    </dialog>
    <?php
});
