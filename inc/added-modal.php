<?php
/**
 * Product page: add to cart without a reload, then show a confirmation modal
 * (photo, name, طرح/سایز, price, qty, cart total, «مشاهده سبد» / «ادامه خرید»).
 * JS lives in assets/js/added-modal.js; it posts the real add-to-cart form here.
 * Validation stays WooCommerce's own (WC_Form_Handler::add_to_cart_action).
 */

// WC's own WC_Form_Handler::add_to_cart_action (wp_loaded) does the add; we only capture the result.
if (($_GET['wc-ajax'] ?? '') === 'kidara_add_to_cart') {
    add_action('woocommerce_add_to_cart', function ($k) { $GLOBALS['kidara_added_key'] = $k; }, 999);
    add_filter('woocommerce_add_to_cart_redirect', '__return_false', 999);
    add_filter('pre_option_woocommerce_cart_redirect_after_add', fn() => 'no', 999);
}
add_action('wc_ajax_kidara_add_to_cart', 'kidara_ajax_add_to_cart');

function kidara_ajax_add_to_cart(): void
{
    if (!function_exists('WC') || !WC()->cart) wp_send_json_error(['message' => 'خطا در سبد خرید.']);
    wc_nocache_headers();
    $key = $GLOBALS['kidara_added_key'] ?? '';
    $errors = wc_get_notices('error');
    wc_clear_notices();
    if (!$key || $errors) {
        $msg = $errors ? wp_strip_all_tags(implode(' ', array_map(fn($n) => is_array($n) ? $n['notice'] : $n, $errors))) : 'افزودن به سبد انجام نشد.';
        wp_send_json_error(['message' => html_entity_decode($msg, ENT_QUOTES, 'UTF-8')]);
    }

    $item = WC()->cart->get_cart_item($key);
    /** @var WC_Product $p */
    $p = $item['data'];
    $parent = $p->get_parent_id() ? wc_get_product($p->get_parent_id()) : $p;

    // Variation options as label/value rows; a fused «آبی6» splits into طرح + سایز.
    $opts = [];
    foreach ((array) ($item['variation'] ?? []) as $attr => $val) {
        if ($val === '') continue;
        $tax = substr($attr, 10); // drop "attribute_"
        $label = wc_attribute_label($tax, $parent);
        if (function_exists('kidara_attr_label_fa')) $label = kidara_attr_label_fa($label, $parent);
        if (taxonomy_exists($tax) && ($t = get_term_by('slug', $val, $tax))) $val = $t->name;
        $split = function_exists('kidara_split_option') ? kidara_split_option((string) $val) : null;
        if ($split && $label === 'طرح و سایز') {
            $opts[] = ['طرح', $split[0]];
            $opts[] = ['سایز', $split[1]];
        } else {
            $opts[] = [$label, $val];
        }
    }
    $opts = array_map(fn($o) => ['label' => $o[0], 'value' => kidara_fa((string) $o[1])], $opts);

    $img = wp_get_attachment_image_url($p->get_image_id() ?: $parent->get_image_id(), 'medium');

    ob_start();
    woocommerce_mini_cart(); // keeps WC's own fragment contract warm
    ob_end_clean();
    $fragments = apply_filters('woocommerce_add_to_cart_fragments', []);

    wp_send_json_success([
        'name'      => $parent->get_name(),
        'image'     => $img ?: wc_placeholder_img_src(),
        'options'   => $opts,
        'qty'       => kidara_fa((string) (int) $item['quantity']),
        'key'       => $key,
        'qty_n'     => (int) $item['quantity'],
        'max'       => (int) $p->get_max_purchase_quantity(),   // -1 = unlimited
        'vid'       => (int) $p->get_id(),
        'price'     => WC()->cart->get_product_price($p),
        'count'     => kidara_fa((string) WC()->cart->get_cart_contents_count()),
        'subtotal'  => WC()->cart->get_cart_subtotal(),
        'cart_url'  => wc_get_cart_url(),
        'fragments' => $fragments,
    ]);
}

/**
 * Mobile buy-bar counter: set one cart line's quantity (0 = remove). Capped at stock.
 * No nonce: WC swaps the guest nonce user once a session starts; the cart key itself is session-private.
 */
add_action('wc_ajax_kidara_cart_qty', function () {
    if (!function_exists('WC') || !WC()->cart) wp_send_json_error(['message' => 'خطا در سبد خرید.']);
    wc_nocache_headers();
    $key  = wc_clean(wp_unslash($_POST['key'] ?? ''));
    $qty  = max(0, (int) ($_POST['qty'] ?? 0));
    $item = $key ? WC()->cart->get_cart_item($key) : null;
    if (!$item) wp_send_json_error(['message' => 'این کالا دیگر در سبد نیست.', 'gone' => 1]);
    $max = (int) $item['data']->get_max_purchase_quantity();
    $msg = '';
    if ($max > 0 && $qty > $max) { $qty = $max; $msg = 'از این کالا فقط ' . kidara_fa((string) $max) . ' عدد موجود است.'; }
    if ($qty === 0) WC()->cart->remove_cart_item($key);
    else WC()->cart->set_quantity($key, $qty, true);
    ob_start(); woocommerce_mini_cart(); ob_end_clean();
    wp_send_json_success([
        'qty'       => $qty,
        'qty_fa'    => kidara_fa((string) $qty),
        'max'       => $max,
        'msg'       => $msg,
        'fragments' => apply_filters('woocommerce_add_to_cart_fragments', []),
    ]);
});

// Modal shell (filled by JS). Product pages only.
add_action('wp_footer', function () {
    if (!function_exists('is_product') || !is_product()) return;
    ?>
    <dialog id="kd-added" tabindex="-1" class="kd-added outline-none m-auto w-[min(440px,calc(100%-24px))] rounded-2xl border-0 bg-white p-0 text-body shadow-2xl backdrop:bg-black/50 max-[767px]:mb-0 max-[767px]:w-full max-[767px]:max-w-full max-[767px]:rounded-b-none" aria-labelledby="kd-added-title">
        <div class="flex items-center justify-between gap-3 border-b border-border px-5 py-4">
            <h2 id="kd-added-title" class="m-0 flex items-center gap-2 text-base font-bold text-heading">
                <span class="inline-flex size-7 items-center justify-center rounded-full bg-accent text-white"><?= kidara_icon('check', 'text-[15px]') ?></span>
                به سبد خرید اضافه شد
            </h2>
            <button type="button" class="inline-flex size-9 cursor-pointer items-center justify-center rounded-full border-0 bg-[#f7f4f0] p-0 text-heading hover:bg-accent hover:text-white" data-added-close aria-label="بستن"><?= kidara_icon('x', 'text-[18px]') ?></button>
        </div>
        <div class="flex gap-4 px-5 py-4">
            <img data-added-img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="" class="h-28 w-20 shrink-0 rounded-xl bg-bg-light object-cover">
            <div class="min-w-0 flex-1">
                <p data-added-name class="m-0 mb-1.5 line-clamp-2 text-sm font-bold leading-6 text-heading"></p>
                <ul data-added-opts class="m-0 mb-1.5 flex list-none flex-wrap gap-x-4 gap-y-0.5 p-0 text-[13px]"></ul>
                <p class="m-0 text-[13px]">تعداد: <span data-added-qty class="font-bold text-heading"></span></p>
                <p data-added-price class="m-0 mt-1 text-sm font-bold text-heading"></p>
            </div>
        </div>
        <div class="flex items-center justify-between border-t border-border bg-[#f7f4f0] px-5 py-3 text-sm">
            <span>جمع سبد (<span data-added-count></span> کالا)</span>
            <span data-added-subtotal class="font-bold text-heading"></span>
        </div>
        <div class="grid grid-cols-2 gap-3 px-5 py-4">
            <a data-added-cart href="<?= esc_url(wc_get_cart_url()) ?>" class="inline-flex h-12 items-center justify-center rounded-full bg-accent text-sm font-bold text-white no-underline hover:bg-accent-dark">مشاهده سبد خرید</a>
            <button type="button" data-added-close class="h-12 cursor-pointer rounded-full border border-border bg-white text-sm font-bold text-heading hover:border-accent hover:text-accent">ادامه خرید</button>
        </div>
    </dialog>
    <?php
});
