<?php
/**
 * Yalda 1405 campaign (until the night of 30 Azar = 2026-12-21); bar + popup switch themselves off afterwards.
 *
 * - Listing = product tag «لباس یلدایی بچگانه» (indexable, clean URL, SEO text in its term description shown
 *   by archive-product.php «دربارهٔ …»). Names with the whole word «یلدا» are tagged automatically; any other product
 *   can be added by hand with the same tag in wp-admin (never auto-removed).
 * - Fixed top bar on storefront pages (not cart/checkout/account) linking to that listing.
 * - Product page popup (assets/js/yalda.js): after half the page is scrolled or 15 s, once per visitor.
 * - No delivery-date promises anywhere: dispatch depends on the supplier.
 */
defined('ABSPATH') || exit;

const KIDARA_YALDA_END = '2026-12-22 00:00:00';      // Tehran time, the morning after Yalda night
const KIDARA_YALDA_TAG = 'لباس-یلدایی-بچگانه';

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
    $c = get_transient('kidara_yalda_ids_v3');
    if (is_array($c)) return $c;
    global $wpdb;
    // Whole word «یلدا»/«یلدایی» only — «گیلدا» / «هیلدا» are model names, not Yalda pieces.
    $named = array_map('intval', $wpdb->get_col("SELECT p.ID FROM {$wpdb->posts} p
        WHERE p.post_type = 'product' AND p.post_status = 'publish'
          AND p.post_title REGEXP '(^|[[:space:]\x{200C}])یلدا'"));
    $t = kidara_yalda_sync_tag($named);
    // Listing / popup = everything carrying the tag (auto by name + added by hand in wp-admin), in stock, newest first.
    $ids = $t ? array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p
        JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID AND tr.term_taxonomy_id = %d
        JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID AND l.stock_status = 'instock'
        WHERE p.post_type = 'product' AND p.post_status = 'publish' ORDER BY p.post_date DESC", $t->term_taxonomy_id))) : [];
    $c = ['yalda' => $ids, 'red' => []];
    set_transient('kidara_yalda_ids_v3', $c, 30 * MINUTE_IN_SECONDS);
    return $c;
}

/**
 * Tag products named «…یلدا…» automatically (remembered in _kd_yalda_auto); untag only those auto-tagged ones
 * whose name no longer matches. Products an admin tags by hand are never touched.
 */
function kidara_yalda_sync_tag(array $ids): ?WP_Term
{
    $t = get_term_by('slug', KIDARA_YALDA_TAG, 'product_tag');
    // Term descriptions are saved through the strict kses filter (drops <p>/<h3>) → write ours unfiltered, once.
    $kd_kses = remove_filter('pre_term_description', 'wp_filter_kses');
    if (!$t) {
        $r = wp_insert_term('لباس یلدایی بچگانه', 'product_tag', ['slug' => KIDARA_YALDA_TAG, 'description' => kidara_yalda_seo_text()]);
        $t = is_wp_error($r) ? null : get_term($r['term_id'], 'product_tag');
    } elseif (strpos((string) $t->description, '<h3') === false) {
        wp_update_term($t->term_id, 'product_tag', ['description' => kidara_yalda_seo_text()]);
    }
    if ($kd_kses) add_filter('pre_term_description', 'wp_filter_kses');
    if (!$t) return null;
    $now = array_map('intval', get_objects_in_term($t->term_id, 'product_tag'));
    foreach ($ids as $id) {
        if (!in_array($id, $now, true)) wp_set_object_terms($id, (int) $t->term_id, 'product_tag', true);
        update_post_meta($id, '_kd_yalda_auto', 1);
    }
    foreach (array_diff($now, $ids) as $id) {
        if (get_post_meta($id, '_kd_yalda_auto', true)) {          // was ours, name changed → untag
            wp_remove_object_terms($id, (int) $t->term_id, 'product_tag');
            delete_post_meta($id, '_kd_yalda_auto');
        }
    }
    return $t;
}

// Changes in wp-admin show up at once (not after the 30-minute cache).
add_action('save_post_product', fn() => delete_transient('kidara_yalda_ids_v3'));
add_action('set_object_terms', function ($id, $terms, $tt_ids, $tax) {
    if ($tax === 'product_tag') delete_transient('kidara_yalda_ids_v3');
}, 10, 4);
add_action('deleted_term_relationships', function ($id, $tt_ids, $tax) {
    if ($tax === 'product_tag') delete_transient('kidara_yalda_ids_v3');
}, 10, 3);

function kidara_yalda_seo_text(): string
{
    return '<p>شب یلدا، بلندترین شب سال، بهانه‌ای است برای دور هم جمع شدن، انار و هندوانه و قصه‌های مادربزرگ. بچه‌ها بیشتر از همه منتظر این شب‌اند و دوست دارند لباسی بپوشند که با حال‌وهوای جشن جور باشد. در این بخش، لباس‌های یلدایی بچگانهٔ کیدارا را یک‌جا گذاشته‌ایم: پیراهن و سارافون دخترانه، ست بلوز و شلوار، کت و دامن و ست‌های چندتکهٔ مجلسی، بیشتر در رنگ‌های قرمز و اناری و با طرح‌هایی که حس شب چله را دارند.</p>'
        . '<h3>انتخاب لباس یلدایی برای کودک</h3>'
        . '<p>شب یلدا معمولاً شبی طولانی است و بچه‌ها ساعت‌ها بازی می‌کنند، پس راحتی لباس به‌اندازهٔ زیبایی‌اش مهم است. پارچهٔ نرم، دوخت تمیز و آستین و کمری که دست‌وپای کودک را نگیرد، لباس را برای کل شب قابل‌پوشیدن می‌کند. اگر مهمانی در خانهٔ گرم برگزار می‌شود، پیراهن یا بلوز نازک‌تر انتخاب کنید و برای رفت‌وآمد در هوای سرد آذرماه، یک کت یا ژاکت روی آن بپوشانید.</p>'
        . '<h3>راهنمای سایز</h3>'
        . '<p>برای بیشتر محصولات، جدول اندازه‌ها در صفحهٔ محصول با دکمهٔ «راهنمای سایز» در دسترس است. اندازه‌های جدول را با یکی از لباس‌های فعلی کودک مقایسه کنید و اگر بین دو سایز مردد بودید، سایز بزرگ‌تر را بردارید تا راحت‌تر باشد و فصل بعد هم اندازه بماند.</p>';
}

function kidara_yalda_url(): string
{
    $l = get_term_link(KIDARA_YALDA_TAG, 'product_tag');
    return is_wp_error($l) ? home_url('/') : $l;
}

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

/** Small hand-drawn Yalda icons for the bar (inline SVG, no extra requests). */
function kidara_yalda_icon(string $k): string
{
    $svg = [
        'melon' => '<svg viewBox="0 0 34 20" width="30" height="18" aria-hidden="true"><path d="M2 3a15 15 0 0 0 30 0z" fill="#5c9a46"/><path d="M4.2 3a12.8 12.8 0 0 0 25.6 0z" fill="#f6f1d9"/><path d="M5.6 3a11.4 11.4 0 0 0 22.8 0z" fill="#e8484f"/><g fill="#3a2a2a"><ellipse cx="11" cy="7" rx="1" ry="1.5" transform="rotate(-20 11 7)"/><ellipse cx="17" cy="9.5" rx="1" ry="1.5"/><ellipse cx="23" cy="7" rx="1" ry="1.5" transform="rotate(20 23 7)"/><ellipse cx="14" cy="12.5" rx=".9" ry="1.3" transform="rotate(-10 14 12.5)"/><ellipse cx="20" cy="12.5" rx=".9" ry="1.3" transform="rotate(10 20 12.5)"/></g></svg>',
        'pomhalf' => '<svg viewBox="0 0 64 64" width="58" height="58" aria-hidden="true"><path d="M26 7l3-5 3 4 3-4 3 5" fill="none" stroke="#b02e38" stroke-width="2.4" stroke-linejoin="round"/><circle cx="32" cy="36" r="26" fill="#c8323d"/><circle cx="32" cy="36" r="21" fill="#f6d7c8"/><g fill="#d62f3f"><circle cx="24" cy="28" r="3.2"/><circle cx="32" cy="25" r="3.2"/><circle cx="40" cy="28" r="3.2"/><circle cx="20" cy="36" r="3.2"/><circle cx="28" cy="34" r="3.2"/><circle cx="36" cy="34" r="3.2"/><circle cx="44" cy="36" r="3.2"/><circle cx="24" cy="43" r="3.2"/><circle cx="32" cy="42" r="3.2"/><circle cx="40" cy="43" r="3.2"/><circle cx="28" cy="50" r="3"/><circle cx="36" cy="50" r="3"/></g><g fill="#fff" opacity=".55"><circle cx="23" cy="27" r="1"/><circle cx="31" cy="24" r="1"/><circle cx="35" cy="33" r="1"/><circle cx="31" cy="41" r="1"/></g></svg>',
        'melonbig' => '<svg viewBox="0 0 70 40" width="66" height="38" aria-hidden="true"><path d="M2 4a33 33 0 0 0 66 0z" fill="#3f8f3a"/><path d="M5 4a30 30 0 0 0 60 0z" fill="#9fd07a"/><path d="M7.5 4a27.5 27.5 0 0 0 55 0z" fill="#fbf1d6"/><path d="M10 4a25 25 0 0 0 50 0z" fill="#ef4a52"/><g fill="#2b1b1b"><ellipse cx="22" cy="12" rx="1.6" ry="2.4" transform="rotate(-25 22 12)"/><ellipse cx="35" cy="17" rx="1.6" ry="2.4"/><ellipse cx="48" cy="12" rx="1.6" ry="2.4" transform="rotate(25 48 12)"/><ellipse cx="28" cy="22" rx="1.5" ry="2.2" transform="rotate(-12 28 22)"/><ellipse cx="42" cy="22" rx="1.5" ry="2.2" transform="rotate(12 42 22)"/></g></svg>',
        'pomsmall' => '<svg viewBox="0 0 24 26" width="24" height="26" aria-hidden="true"><path d="M9 5l1.3-3 1.7 2.3L13.7 2 15 5" fill="none" stroke="#b02e38" stroke-width="1.5" stroke-linejoin="round"/><circle cx="12" cy="15" r="10" fill="#d23a44"/><path d="M7 12a6 6 0 0 1 4-4" stroke="#fff" stroke-opacity=".5" stroke-width="1.5" fill="none" stroke-linecap="round"/></svg>',
        'arrow' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'pom'   => '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M9.5 4.5 10.6 2l1.4 1.8L13.4 2l1.1 2.5" fill="none" stroke="#a8323f" stroke-width="1.4" stroke-linejoin="round"/><circle cx="12" cy="13.5" r="8.5" fill="#c0392b"/><path d="M7.5 11.5a5 5 0 0 1 3.5-3.6" fill="none" stroke="#fff" stroke-opacity=".45" stroke-width="1.4" stroke-linecap="round"/></svg>',
        'dress' => '<svg viewBox="0 0 24 24" width="19" height="19" aria-hidden="true"><path d="M9 2.5h2l1 1.6 1-1.6h2l-.6 4.2 1.4 1.4L19.5 21h-15L8.2 8.1l1.4-1.4z" fill="#f3b6bf" stroke="#c46b78" stroke-width="1.1" stroke-linejoin="round"/><path d="M8.6 9.2h6.8" stroke="#c46b78" stroke-width="1.1"/><circle cx="12" cy="14.5" r="1" fill="#fff"/><circle cx="9.5" cy="17.5" r=".8" fill="#fff"/><circle cx="14.6" cy="17.6" r=".8" fill="#fff"/></svg>',
        'body'  => '<svg viewBox="0 0 24 24" width="19" height="19" aria-hidden="true"><path d="M8 3h8l4 3.5-2.4 2.8L16 8v7.5l-2.2 3.3h-3.6L8 15.5V8L6.4 9.3 4 6.5z" fill="#fbe3a6" stroke="#c99a3a" stroke-width="1.1" stroke-linejoin="round"/><path d="M10 3a2 2 0 0 0 4 0" fill="none" stroke="#c99a3a" stroke-width="1.1"/><circle cx="12" cy="11" r=".9" fill="#c99a3a"/><circle cx="12" cy="13.6" r=".9" fill="#c99a3a"/></svg>',
    ];
    return $svg[$k] ?? '';
}

// Top bar.
add_action('wp_body_open', function () {
    if (!kidara_yalda_storefront() || !kidara_yalda_ids()['yalda']) return;
    ?>
    <div class="kd-yb" role="region" aria-label="یلدا">
        <span class="kd-yb__art kd-yb__art--r"><?= kidara_yalda_icon('pomhalf') ?></span>
        <span class="kd-yb__art kd-yb__art--r2"><?= kidara_yalda_icon('pomsmall') ?></span>
        <span class="kd-yb__art kd-yb__art--l"><?= kidara_yalda_icon('melonbig') ?></span>
        <span class="kd-yb__art kd-yb__art--l2"><?= kidara_yalda_icon('pomsmall') ?></span>
        <a class="kd-yb__in" href="<?= esc_url(kidara_yalda_url()) ?>">
            <span class="kd-yb__title">یلدای کوچولوها</span>
            <span class="kd-yb__sep" aria-hidden="true"></span>
            <span class="kd-yb__sub">لباس یلدا برای کوچولوی شما</span>
            <span class="kd-yb__btn">دیدن محصولات<?= kidara_yalda_icon('arrow') ?></span>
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
    $pick = array_slice(array_values(array_diff($ids['yalda'], [$current])), 0, 12);
    if (count($pick) < 2) return;
    ?>
    <dialog id="kd-yalda" class="kd-yp" tabindex="-1" aria-labelledby="kd-yalda-title" data-yalda-popup>
        <div class="kd-yp__head">
            <div>
                <h2 id="kd-yalda-title" class="kd-yp__title"><?= kidara_yalda_icon('melon') ?> لباس یلدا برای کوچولوی شما</h2>
                <p class="kd-yp__sub">پیراهن، ست و لباس‌های یلدایی برای جشن شب چله</p>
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
                    <span class="kd-yp__price"><?= $p->is_type('variable') && $p->get_variation_price('min', true) !== $p->get_variation_price('max', true) ? 'از ' . wc_price($p->get_variation_price('min', true)) : $p->get_price_html() ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="kd-yp__foot">
            <a class="kd-yp__all" href="<?= esc_url(kidara_yalda_url()) ?>">همهٔ لباس‌های یلدایی</a>
        </div>
    </dialog>
    <?php
});
