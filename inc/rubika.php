<?php
/**
 * Rubika contact + «کارت به کارت» payment.
 * - Card number is never printed on the site: buyers message the shop on Rubika and get it there.
 * - «کارت به کارت» = WooCommerce's built-in BACS gateway, renamed; orders land «در انتظار بررسی» (on-hold)
 *   until the owner sees the deposit and moves them to «در حال انجام».
 * Rubika username (option kidara_rubika_id) turns the number into a direct link; empty = number + copy button.
 * NOTE: rubika.ir/<id> opens the Rubino page, not a chat (kidara_shop tried 2026-12-06) → keep empty until a real chat link is known.
 */
defined('ABSPATH') || exit;

function kidara_rubika_phone(): string { return defined('KIDARA_PHONE') ? KIDARA_PHONE : '09337456906'; }

function kidara_rubika_url(): string
{
    $id = trim((string) get_option('kidara_rubika_id', ''), "@ \t");
    return $id !== '' ? 'https://rubika.ir/' . rawurlencode($id) : '';
}

/** Small boxed notice: text + Rubika number (tap to copy, or link when the Rubika ID is set). */
function kidara_rubika_box(string $text): string
{
    $url = kidara_rubika_url();
    if ($url) {   // direct chat link instead of a number
        return '<div class="kd-rb"><p class="kd-rb-tx">' . esc_html($text) . '</p>'
            . '<a class="kd-rb-btn kd-rb-wide" href="' . esc_url($url) . '" target="_blank" rel="noopener">پیام در روبیکا</a></div>';
    }
    $ph = kidara_rubika_phone();
    $fa = function_exists('kidara_fa') ? kidara_fa($ph) : $ph;
    return '<div class="kd-rb"><p class="kd-rb-tx">' . esc_html($text) . '</p>'
        . '<div class="kd-rb-row"><span class="kd-rb-num">روبیکا: <b dir="ltr">' . esc_html($fa) . '</b></span>'
        . '<button type="button" class="kd-rb-btn" data-rb-copy="' . esc_attr($ph) . '">کپی شماره</button></div></div>';
}

/** Where to message us, as plain text (emails / gateway instructions). */
function kidara_rubika_where(): string
{
    $url = kidara_rubika_url();
    return $url ? 'در روبیکا (' . preg_replace('#^https://#', '', $url) . ')' : 'در روبیکا به ' . kidara_fa(kidara_rubika_phone());
}

// BACS → «کارت به کارت» (settings forced in code so they survive and stay versioned).
$kd_bacs = function ($s) {
    $s = is_array($s) ? $s : [];
    $msg = 'برای دریافت شماره کارت، ' . kidara_rubika_where() . ' به ما پیام بدهید و شماره سفارش را بگویید. بعد از واریز، عکس رسید را همان‌جا بفرستید تا سفارش شما ارسال شود.';
    return array_merge($s, [
        'enabled'      => 'no',   // OFF since 2026-12-24 (owner paid supplier on an unpaid on-hold order)
        'title'        => 'کارت به کارت',
        'description'  => 'سفارش ثبت می‌شود و شماره کارت را در روبیکا برایتان می‌فرستیم.',
        'instructions' => $msg,
    ]);
};
add_filter('option_woocommerce_bacs_settings', $kd_bacs);
add_filter('default_option_woocommerce_bacs_settings', $kd_bacs);
add_filter('option_woocommerce_bacs_accounts', fn() => []);   // never print account/card details

// Checkout: notice right above the payment methods.
add_action('woocommerce_review_order_before_payment', function () {
    echo kidara_rubika_box('سؤالی دارید؟ در روبیکا به ما پیام بدهید.');
});

// Thank-you page of a card-to-card order: the same box, prominently.
// (the gateway's own instructions paragraph is dropped there to avoid saying it twice; emails still carry it)
add_action('woocommerce_thankyou_bacs', function ($order_id) {
    $gw = WC()->payment_gateways() ? (WC()->payment_gateways()->payment_gateways()['bacs'] ?? null) : null;
    if ($gw) remove_action('woocommerce_thankyou_bacs', [$gw, 'thankyou_page']);
    echo kidara_rubika_box('شماره سفارش شما ' . kidara_fa((string) $order_id) . ' است. این شماره را در روبیکا برای ما بفرستید تا شماره کارت را بفرستیم. بعد از واریز، عکس رسید را همان‌جا بفرستید.');
}, 5);

add_action('wp_head', function () {
    if (!function_exists('is_checkout') || !(is_checkout() || is_product())) return; ?>
<style>
.kd-rb{margin:0 0 18px;padding:14px 16px;border:1.5px solid #cfe0d2;border-radius:14px;background:#f3f7f3;color:#2f3b31;font-size:13.5px;line-height:1.9}
.kd-rb-tx{margin:0 0 8px}
.kd-rb-row{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.kd-rb-num b{font-size:16px;letter-spacing:.5px;color:#222}
.kd-rb-btn{display:inline-flex;align-items:center;height:36px;padding:0 14px;border:0;border-radius:10px;background:#719378;color:#fff!important;font:inherit;font-size:13px;font-weight:700;text-decoration:none;cursor:pointer}
.kd-rb-btn.ok{background:#4d6b53}
.kd-rb-wide{display:flex;justify-content:center;width:100%;height:44px;font-size:14.5px}
</style>
<script>
document.addEventListener('click',function(e){var b=e.target.closest('[data-rb-copy]');if(!b)return;var t=b.getAttribute('data-rb-copy'),done=function(){b.textContent='کپی شد';b.classList.add('ok');setTimeout(function(){b.textContent='کپی شماره';b.classList.remove('ok')},1800)};
if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,function(){prompt('شماره روبیکا',t)})}else{var i=document.createElement('input');i.value=t;document.body.appendChild(i);i.select();try{document.execCommand('copy');done()}catch(x){prompt('شماره روبیکا',t)}i.remove()}});
</script>
<?php });

// Checkout: button label + bank hint follow the chosen method (the review block is re-rendered by AJAX, so run late).
add_action('wp_footer', function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) return; ?>
<script>
jQuery(function($){
    var def = 'پرداخت و ثبت سفارش';
    function sync(){
        var c = $('input[name=payment_method]:checked'), bacs = c.val() === 'bacs';
        $('.kd-pay-hint').toggle(!bacs);
        var t = bacs ? 'ثبت سفارش (کارت به کارت)' : def;   // set here: WC's AJAX re-render drops per-gateway labels
        $('#place_order').text(t).val(t).attr('data-value', t).data('value', t);
    }
    $(document.body).on('updated_checkout payment_method_selected', sync).on('change click', 'input[name=payment_method]', function(){ setTimeout(sync, 0); });
    sync();
});
</script>
<?php });
