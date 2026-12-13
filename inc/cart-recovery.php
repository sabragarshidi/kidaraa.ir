<?php
/**
 * Abandoned-cart recovery.
 *  - Checkout asks for the mobile number first; as soon as a valid number is typed it is saved with the cart
 *    (wc-ajax=kidara_cr_capture). Logged-in shoppers with a billing phone are captured automatically.
 *  - One row per phone in {prefix}kidara_carts; it follows the cart (items/total) until the order is paid.
 *  - Cron (5 min): a cart (or an unpaid order) idle for KIDARA_CR_DELAY and still purchasable gets ONE SMS
 *    with a link /?kdc=<token> that refills the cart and opens checkout. Quiet hours 22:00–09:00 Tehran.
 *    Same phone is reminded at most once per 7 days; staff/shop phones are never messaged.
 *  - Admin: WooCommerce → «سبدهای رهاشده».
 * SMS: pattern option kidara_sms_p_cart (vars name, link) if set, else free text on kidara_sms_line
 * (free text is reviewed by the operator before delivery).
 */
defined('ABSPATH') || exit;

const KIDARA_CR_DB    = '1';
const KIDARA_CR_DELAY = 3600;   // seconds of inactivity before the reminder

function kidara_cr_table(): string { global $wpdb; return $wpdb->prefix . 'kidara_carts'; }

add_action('init', function () {
    if (get_option('kidara_cr_db') === KIDARA_CR_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . kidara_cr_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phone varchar(11) NOT NULL,
  name varchar(120) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  token varchar(12) NOT NULL,
  items longtext NOT NULL,
  total bigint(20) NOT NULL DEFAULT 0,
  status varchar(12) NOT NULL DEFAULT 'open',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created datetime NOT NULL,
  updated datetime NOT NULL,
  sent_at datetime NULL,
  clicked_at datetime NULL,
  recovered_order bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY phone (phone),
  KEY status (status)
) " . $wpdb->get_charset_collate() . ';');
    update_option('kidara_cr_db', KIDARA_CR_DB, false);
}, 5);

/** Current cart as a compact list; [] when empty. */
function kidara_cr_cart_items(): array
{
    if (!function_exists('WC') || !WC()->cart) return [];
    $out = [];
    foreach (WC()->cart->get_cart() as $it) {
        $p = $it['data'] ?? null;
        if (!$p instanceof WC_Product) continue;
        $out[] = [
            'p' => (int) $it['product_id'], 'v' => (int) $it['variation_id'], 'q' => (int) $it['quantity'],
            'a' => (array) ($it['variation'] ?? []), 'n' => wp_strip_all_tags($p->get_name()), 't' => (int) round((float) $it['line_total']),
        ];
    }
    return $out;
}

/** Phones that must never get a reminder: shop line, owner, staff accounts. */
function kidara_cr_blocked_phone(string $phone): bool
{
    if ($phone === kidara_phone_norm((string) get_option('kidara_sms_admin_phone'))) return true;
    if (defined('KIDARA_PHONE') && $phone === KIDARA_PHONE) return true;
    $u = function_exists('kidara_otp_find_user') ? kidara_otp_find_user($phone) : null;
    if ($u && $u->has_cap('edit_posts')) return true;
    // Staff numbers stored as +98… / with spaces don't match the lookup above.
    static $staff = null;
    if ($staff === null) {
        $staff = [];
        foreach (get_users(['role__in' => ['administrator', 'shop_manager', 'editor', 'author'], 'fields' => 'ID']) as $sid) {
            foreach ([get_user_meta($sid, 'billing_phone', true), get_userdata($sid)->user_login] as $v) {
                if ($n = kidara_phone_norm((string) $v)) $staff[$n] = true;
            }
        }
    }
    return isset($staff[$phone]);
}

/** Save/refresh the cart row for $phone. Returns row id or 0. */
function kidara_cr_capture(string $phone, string $name = ''): int
{
    global $wpdb;
    $phone = kidara_phone_norm($phone);
    $items = kidara_cr_cart_items();
    if (!$phone || !$items) return 0;
    $t = kidara_cr_table();
    $now = current_time('mysql', true);
    $total = (int) round((float) WC()->cart->get_total('edit'));
    $row = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM $t WHERE phone=%s AND status IN ('open','ordered','sent') AND (sent_at IS NULL OR sent_at > %s) ORDER BY id DESC LIMIT 1", $phone, gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)));
    $data = ['items' => wp_json_encode($items, JSON_UNESCAPED_UNICODE), 'total' => $total, 'updated' => $now, 'user_id' => get_current_user_id()];
    if ($name !== '') $data['name'] = mb_substr($name, 0, 120);
    if ($row) {
        $wpdb->update($t, $data, ['id' => $row->id]);
        $id = (int) $row->id;
    } else {
        $data += ['phone' => $phone, 'token' => strtolower(wp_generate_password(8, false)), 'created' => $now, 'status' => 'open'];
        $wpdb->insert($t, $data);
        $id = (int) $wpdb->insert_id;
    }
    if ($id && WC()->session) WC()->session->set('kd_cr_id', $id);
    return $id;
}

// Checkout JS → save the number as soon as it is valid.
add_action('wc_ajax_kidara_cr_capture', function () {
    wc_nocache_headers();
    $ipk = 'kd_cr_ip_' . md5($_SERVER['REMOTE_ADDR'] ?? '');
    if ((int) get_transient($ipk) > 30) wp_send_json_error();
    set_transient($ipk, (int) get_transient($ipk) + 1, HOUR_IN_SECONDS);
    $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
    $id = kidara_cr_capture(sanitize_text_field(wp_unslash($_POST['phone'] ?? '')), $name);
    $id ? wp_send_json_success() : wp_send_json_error();
});

// Keep the row in step with the cart (qty changes, removals). An emptied cart (order placed) keeps the last items.
add_action('woocommerce_cart_updated', function () {
    if (!WC()->session || wp_doing_cron()) return;
    $id = (int) WC()->session->get('kd_cr_id');
    if ($id) {
        global $wpdb;
        $phone = $wpdb->get_var($wpdb->prepare('SELECT phone FROM ' . kidara_cr_table() . " WHERE id=%d AND status IN ('open','ordered','sent')", $id));
        if ($phone && kidara_cr_cart_items()) kidara_cr_capture($phone);
    } elseif (is_user_logged_in() && !current_user_can('edit_posts') && ($ph = kidara_phone_norm((string) get_user_meta(get_current_user_id(), 'billing_phone', true)))) {
        if (!kidara_cr_blocked_phone($ph)) kidara_cr_capture($ph);
    }
});

// Order placed → row 'ordered' (still unpaid: the bank-page bounce case keeps it eligible for a reminder).
add_action('woocommerce_checkout_order_created', function ($order) {
    global $wpdb;
    $t = kidara_cr_table();
    $phone = kidara_phone_norm((string) $order->get_billing_phone());
    $id = WC()->session ? (int) WC()->session->get('kd_cr_id') : 0;
    if (!$id && $phone) $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE phone=%s AND status IN ('open','ordered','sent') AND (sent_at IS NULL OR sent_at > %s) ORDER BY id DESC LIMIT 1", $phone, gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)));
    if (!$id && $phone) $id = kidara_cr_capture($phone, trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()));
    if ($id) {
        $wpdb->update($t, ['status' => 'ordered', 'order_id' => $order->get_id(), 'updated' => current_time('mysql', true)], ['id' => $id]);
        // Came back after the reminder SMS → count it as recovered.
        $wpdb->query($wpdb->prepare("UPDATE $t SET recovered_order=%d WHERE id=%d AND sent_at IS NOT NULL", $order->get_id(), $id));
    }
});

// Paid (or card-to-card on-hold) → every open row of that phone is done.
add_action('woocommerce_order_status_changed', function ($oid, $from, $to) {
    if (!in_array($to, ['processing', 'on-hold', 'completed'], true)) return;
    $o = wc_get_order($oid);
    $phone = $o ? kidara_phone_norm((string) $o->get_billing_phone()) : '';
    global $wpdb;
    $t = kidara_cr_table();
    $wpdb->query($wpdb->prepare("UPDATE $t SET status='paid', updated=%s WHERE (order_id=%d OR phone=%s) AND status IN ('open','ordered','sent')", current_time('mysql', true), $oid, $phone ?: '-'));
}, 20, 3);

/* ---------- step 1 of checkout: mobile number on its own page ---------- */

/** True while the shopper still owes us a number (guest without one, cart not empty, plain /checkout/). */
function kidara_cr_needs_phone_step(): bool
{
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url() || !WC()->cart || WC()->cart->is_empty()) return false;
    if (!WC()->session) return false;
    if (WC()->session->get('kd_cr_phone_change')) return true;
    if (WC()->session->get('kd_cr_phone_ok')) return false;
    if (is_user_logged_in()) {
        $ph = kidara_phone_norm((string) get_user_meta(get_current_user_id(), 'billing_phone', true));
        if ($ph || current_user_can('edit_posts')) {
            WC()->session->set('kd_cr_phone_ok', $ph ?: '1');
            return false;
        }
    }
    return true;
}

/** Number given in step 1 (or the account's), '' if none. */
function kidara_cr_step_phone(): string
{
    if (!WC()->session) return '';
    $ok = (string) WC()->session->get('kd_cr_phone_ok');
    if ($ok !== '' && $ok !== '1') return kidara_phone_norm($ok);
    return WC()->customer ? kidara_phone_norm((string) WC()->customer->get_billing_phone()) : '';
}

add_action('template_redirect', function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url() || !WC()->session) return;
    // «تغییر» link on the checkout form → back to step 1.
    if (isset($_GET['kd_phone']) && $_GET['kd_phone'] === 'change') {
        WC()->session->set('kd_cr_phone_change', 1);
        wp_safe_redirect(wc_get_checkout_url());
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['kd_phone_step'])) return;
    if (!wp_verify_nonce($_POST['_kdps'] ?? '', 'kd_phone_step')) { wp_safe_redirect(wc_get_checkout_url()); exit; }
    $raw = sanitize_text_field(wp_unslash($_POST['kd_phone'] ?? ''));
    $phone = kidara_phone_norm($raw);
    if (!$phone) {
        WC()->session->set('kd_cr_phone_err', $raw === '' ? ' ' : $raw);
        wp_safe_redirect(wc_get_checkout_url());
        exit;
    }
    kidara_cr_capture($phone);
    if (WC()->customer) { WC()->customer->set_billing_phone($phone); WC()->customer->save(); }
    WC()->session->set('kd_cr_phone_ok', $phone);
    WC()->session->set('kd_cr_phone_err', null);
    WC()->session->set('kd_cr_phone_change', null);
    wp_safe_redirect(wc_get_checkout_url());
    exit;
}, 5);

/** Step-1 markup for page-checkout.php; '' when the shopper already gave a number. */
function kidara_cr_phone_step_html(): string
{
    if (!kidara_cr_needs_phone_step()) return '';
    // «… به سبد اضافه شد» notices belong to the product page; don't let them pile up above the checkout form.
    if (WC()->session && is_array($nt = WC()->session->get('wc_notices'))) { unset($nt['success']); WC()->session->set('wc_notices', $nt); }
    $err  = (string) WC()->session->get('kd_cr_phone_err');
    $val  = $err !== '' ? trim($err) : kidara_cr_step_phone();
    $cart = WC()->cart;
    $n    = $cart->get_cart_contents_count();
    $thumbs = [];
    foreach ($cart->get_cart() as $it) {
        $p = $it['data'] ?? null;
        if (!$p instanceof WC_Product) continue;
        $img = $p->get_image_id() ?: (($par = wc_get_product($p->get_parent_id())) ? $par->get_image_id() : 0);
        $thumbs[] = $img ? wp_get_attachment_image_url($img, 'woocommerce_thumbnail') : wc_placeholder_img_src();
    }
    $more = max(0, count($thumbs) - 3);
    $thumbs = array_slice($thumbs, 0, 3);
    ob_start(); ?>
<style>
.kd-ps{max-width:440px;margin:0 auto;text-align:center}
.kd-ps-steps{display:flex;justify-content:center;gap:0;margin:0 auto 34px;max-width:340px;list-style:none;padding:0}
.kd-ps-steps li{flex:1;position:relative;font-size:12px;color:#9a9a9a;padding-top:30px}
.kd-ps-steps li::before{content:attr(data-n);position:absolute;top:0;right:50%;transform:translateX(50%);width:24px;height:24px;border-radius:50%;background:#fff;border:1.5px solid #d9d9d9;font-size:12px;line-height:21px;color:#9a9a9a;z-index:1}
.kd-ps-steps li+li::after{content:"";position:absolute;top:12px;left:calc(50% + 16px);right:calc(-50% + 16px);height:1.5px;background:#e3e3e3}
.kd-ps-steps li.on{color:#222;font-weight:700}
.kd-ps-steps li.on::before{background:#719378;border-color:#719378;color:#fff}
.kd-ps-cart{display:flex;justify-content:center;align-items:center;margin:0 0 22px;position:relative;height:96px}
.kd-ps-cart::before{content:"";position:absolute;width:190px;height:92px;border-radius:48% 52% 45% 55%/60% 50% 50% 40%;background:#f3dfe3;top:4px;left:50%;transform:translateX(-50%) rotate(-4deg)}
.kd-ps-cart img,.kd-ps-cart span{position:relative;width:78px;height:78px;border-radius:50%;object-fit:cover;border:4px solid #fff;background:#f5f5f5;margin:0 -12px;box-shadow:0 6px 16px rgba(113,147,120,.18)}
.kd-ps-cart img:nth-child(1){transform:rotate(-6deg)}
.kd-ps-cart img:nth-child(3){transform:rotate(6deg)}
.kd-ps-cart span{display:inline-flex;align-items:center;justify-content:center;width:56px;height:56px;font-size:14px;font-weight:700;color:#5a7760;background:#fff}
.kd-ps h2{font-size:22px;line-height:1.6;margin:0 0 6px;color:#222}
.kd-ps-sub{margin:0 0 24px;font-size:14px;color:#666}
.kd-ps-field{display:flex;align-items:center;gap:10px;height:62px;padding:0 20px;border:1.5px solid #dcdcdc;border-radius:999px;background:#fff;transition:border-color .15s,box-shadow .15s}
.kd-ps-field:focus-within{border-color:#719378;box-shadow:0 0 0 4px rgba(113,147,120,.15)}
.kd-ps-field.err{border-color:#e03232;box-shadow:0 0 0 4px rgba(224,50,50,.08)}
.kd-ps-field svg{flex:none;color:#719378}
.kd-ps-field input{flex:1;min-width:0;border:0!important;outline:0;background:none!important;box-shadow:none!important;height:100%;padding:0!important;font-size:20px;letter-spacing:2px;text-align:left;color:#222;font-family:inherit}
.kd-ps-field input::placeholder{color:#c4c4c4;letter-spacing:2px}
.kd-ps-err{margin:8px 0 0;font-size:13px;color:#e03232;text-align:right}
.kd-ps .kd-ps-go{display:block;width:100%;height:58px;margin-top:16px;border:0;border-radius:999px;background:#719378;color:#fff;font:700 16px/58px inherit;font-family:inherit;cursor:pointer;transition:background .15s}
.kd-ps .kd-ps-go:hover{background:#5a7760}
.kd-ps .kd-ps-go:focus-visible{outline:3px solid #222;outline-offset:3px}
.kd-ps-note{display:flex;align-items:center;justify-content:center;gap:6px;margin:14px 0 0;font-size:12.5px;color:#8a8a8a}
.kd-ps-foot{display:flex;justify-content:space-between;align-items:center;margin-top:30px;padding-top:16px;border-top:1px solid #eee;font-size:13px;color:#666}
.kd-ps-foot b{color:#222}
.kd-ps-foot a{color:#5a7760;text-decoration:underline;text-underline-offset:4px}
@media (max-width:767px){
.kd-ps-steps{margin-bottom:22px}
.kd-ps-cart{height:76px;margin-bottom:16px}
.kd-ps-cart::before{width:160px;height:72px}
.kd-ps-cart img{width:64px;height:64px;border-width:3px;margin:0 -10px}
.kd-ps-cart span{width:46px;height:46px}
.kd-ps h2{font-size:19px;margin-bottom:2px}
.kd-ps-sub{font-size:13px;margin-bottom:18px}
.kd-ps-field{height:58px}
.kd-ps .kd-ps-go{height:56px;line-height:56px;margin-top:12px}
.kd-ps-foot{margin-top:22px}
}
@media (prefers-reduced-motion:reduce){.kd-ps-field,.kd-ps .kd-ps-go{transition:none}}
</style>
<div class="kd-ps">
  <ol class="kd-ps-steps" aria-label="مراحل خرید">
    <li class="on" data-n="۱" aria-current="step">شماره موبایل</li>
    <li data-n="۲">آدرس</li>
    <li data-n="۳">پرداخت</li>
  </ol>
  <div class="kd-ps-cart" aria-hidden="true">
    <?php foreach ($thumbs as $u) : ?><img src="<?= esc_url($u) ?>" alt="" loading="eager"><?php endforeach; ?>
    <?php if ($more) : ?><span><?= esc_html(kidara_fa('+' . $more)) ?></span><?php endif; ?>
  </div>
  <form method="post" action="<?= esc_url(wc_get_checkout_url()) ?>" novalidate>
    <h2>شماره موبایلتان را وارد کنید</h2>
    <p class="kd-ps-sub">کد رهگیری سفارش به همین شماره پیامک می‌شود</p>
    <label for="kd_phone" class="screen-reader-text">شماره موبایل</label>
    <div class="kd-ps-field<?= $err !== '' ? ' err' : '' ?>">
      <input type="tel" name="kd_phone" id="kd_phone" value="<?= esc_attr($val) ?>" inputmode="numeric" autocomplete="tel" dir="ltr"
        placeholder="09123456789" maxlength="14" required autofocus<?= $err !== '' ? ' aria-invalid="true" aria-describedby="kd_phone_err"' : '' ?>>
      <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="6" y="2.75" width="12" height="18.5" rx="3" stroke="currentColor" stroke-width="1.5"/><path d="M10.5 18h3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
    </div>
    <?php if ($err !== '') : ?><p class="kd-ps-err" id="kd_phone_err" role="alert">شماره باید ۱۱ رقم باشد و با ۰۹ شروع شود.</p><?php endif; ?>
    <?php wp_nonce_field('kd_phone_step', '_kdps'); ?>
    <input type="hidden" name="kd_phone_step" value="1">
    <button type="submit" class="kd-ps-go">ادامه خرید</button>
    <p class="kd-ps-note"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4.75" y="10" width="14.5" height="10.25" rx="2.5" stroke="currentColor" stroke-width="1.6"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10" stroke="currentColor" stroke-width="1.6"/></svg>شماره شما فقط برای همین سفارش استفاده می‌شود</p>
  </form>
  <div class="kd-ps-foot">
    <span><?= esc_html(kidara_fa((string) $n)) ?> کالا، <b><?= wp_kses_post(WC()->cart->get_cart_subtotal()) ?></b></span>
    <a href="<?= esc_url(wc_get_cart_url()) ?>">بازگشت به سبد</a>
  </div>
</div>
    <?php
    WC()->session->set('kd_cr_phone_err', null);
    return ob_get_clean();
}

/* ---------- checkout form: the number is already known → hide the field, show it as one line with «تغییر» ---------- */

add_filter('woocommerce_checkout_fields', function ($f) {
    if (!isset($f['billing']['billing_phone']) || !function_exists('WC') || !WC()->session || is_admin()) return $f;
    $ph = kidara_cr_step_phone();
    if ($ph && WC()->session->get('kd_cr_phone_ok')) {
        $f['billing']['billing_phone']['class'][] = 'kd-hide-row';
        $f['billing']['billing_phone']['default'] = $ph;
        $f['billing']['billing_phone']['description'] = '';
    }
    return $f;
}, 10000);

add_action('woocommerce_before_checkout_billing_form', function () {
    if (!WC()->session || !WC()->session->get('kd_cr_phone_ok') || !($ph = kidara_cr_step_phone())) return;
    printf('<p class="kd-co-phone" style="display:flex;justify-content:space-between;align-items:center;margin:0 0 22px;padding:14px 18px;border-radius:999px;background:#f2f6f3;font-size:14px;color:#444"><span>شماره موبایل: <b dir="ltr" style="color:#222">%s</b></span><a href="%s" style="color:#5a7760;text-decoration:underline;text-underline-offset:4px">تغییر</a></p>',
        esc_html(kidara_fa($ph)), esc_url(add_query_arg('kd_phone', 'change', wc_get_checkout_url())));
});

/* ---------- checkout: phone first + live capture ---------- */

add_filter('woocommerce_billing_fields', function ($f) {
    if (isset($f['billing_phone'])) {
        $f['billing_phone']['priority'] = 1;
        $f['billing_phone']['label'] = 'شماره موبایل';
        $f['billing_phone']['class'] = ['form-row-wide'];
        $f['billing_phone']['placeholder'] = '۰۹۱۲۳۴۵۶۷۸۹';
        $f['billing_phone']['description'] = 'برای پیگیری سفارش و ارسال کد رهگیری';
    }
    return $f;
}, 30);
// WC re-sorts the billing block by its own locale priorities; pin the phone to the top of the rendered list.
add_filter('woocommerce_checkout_fields', function ($f) {
    if (isset($f['billing']['billing_phone'])) {
        $f['billing']['billing_phone']['label'] = 'شماره موبایل';
        $phone = ['billing_phone' => $f['billing']['billing_phone']];
        unset($f['billing']['billing_phone']);
        $f['billing'] = $phone + $f['billing'];
    }
    return $f;
}, 9999);

add_action('wp_footer', function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) return;
    $url = esc_url_raw(WC_AJAX::get_endpoint('kidara_cr_capture'));
    ?>
<script>
(function(){
  var url=<?php echo wp_json_encode($url); ?>, last='', t;
  function norm(v){return (v||'').replace(/[۰-۹]/g,function(d){return '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)}).replace(/[٠-٩]/g,function(d){return '٠١٢٣٤٥٦٧٨٩'.indexOf(d)}).replace(/\D/g,'').replace(/^(0098|98)(?=9\d{9}$)/,'').replace(/^9(?=\d{9}$)/,'09');}
  function send(force){
    var ph=document.getElementById('billing_phone'); if(!ph) return;
    var p=norm(ph.value); if(!/^09\d{9}$/.test(p)) return;
    var fn=document.getElementById('billing_first_name'), ln=document.getElementById('billing_last_name');
    var name=((fn&&fn.value)||'')+' '+((ln&&ln.value)||''); name=name.trim();
    var key=p+'|'+name; if(key===last&&!force) return; last=key;
    var b=new FormData(); b.append('phone',p); b.append('name',name);
    fetch(url,{method:'POST',body:b,credentials:'same-origin'}).catch(function(){});
  }
  document.addEventListener('input',function(e){ if(e.target&&e.target.id==='billing_phone'){clearTimeout(t);t=setTimeout(send,700);} });
  document.addEventListener('change',function(e){ var id=e.target&&e.target.id; if(id==='billing_phone'||id==='billing_first_name'||id==='billing_last_name') send(); });
  // WC's address-i18n.js re-sorts the billing rows after load; keep the phone on top.
  function pin(){var r=document.getElementById('billing_phone_field'),w=r&&r.parentNode;if(w&&w.firstElementChild!==r)w.insertBefore(r,w.firstElementChild);}
  pin(); if(window.jQuery) jQuery(document.body).on('country_to_state_changing country_to_state_changed updated_checkout',function(){setTimeout(pin,0);});
  window.addEventListener('load',function(){pin();setTimeout(pin,300);send();});
})();
</script>
    <?php
}, 30);

/* ---------- SMS link: refill the cart and open checkout ---------- */

add_action('wp_loaded', function () {
    $tok = isset($_GET['kdc']) ? strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $_GET['kdc'])) : '';
    if (!$tok || is_admin() || !function_exists('WC') || !WC()->cart) return;
    global $wpdb;
    $t = kidara_cr_table();
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE token=%s", $tok));
    if (!$row) { wp_safe_redirect(home_url('/')); exit; }
    if (WC()->cart->is_empty()) {
        foreach ((array) json_decode($row->items, true) as $it) {
            $p = wc_get_product($it['v'] ?: $it['p']);
            if (!$p || !$p->is_purchasable() || !$p->is_in_stock() || get_post_status($p->get_id()) === 'private') continue;
            $q = max(1, (int) $it['q']);
            $max = $p->get_max_purchase_quantity();
            if ($max > 0) $q = min($q, $max);
            WC()->cart->add_to_cart((int) $it['p'], $q, (int) $it['v'], (array) $it['a']);
        }
        wc_clear_notices();
    }
    if (WC()->customer) {
        if (!WC()->customer->get_billing_phone()) WC()->customer->set_billing_phone($row->phone);
        if ($row->name && !WC()->customer->get_billing_first_name()) WC()->customer->set_billing_first_name($row->name);
        WC()->customer->save();
    }
    if (WC()->session) { WC()->session->set('kd_cr_id', (int) $row->id); WC()->session->set('kd_cr_phone_ok', $row->phone); }
    if (!$row->clicked_at) $wpdb->update($t, ['clicked_at' => current_time('mysql', true)], ['id' => $row->id]);
    wp_safe_redirect(WC()->cart->is_empty() ? wc_get_page_permalink('shop') : wc_get_checkout_url());
    exit;
}, 30);

/* ---------- reminder cron ---------- */

function kidara_cr_sms(string $phone, string $name, string $link) {
    if (kidara_otp_is_local()) { error_log("[kidara-cr] (local) SMS to $phone: $link"); return true; }
    $key = get_option('kidara_sms_key');
    if (!$key) return false;
    $line = get_option('kidara_sms_line', '90008361');
    $pattern = (string) get_option('kidara_sms_p_cart');
    if ($pattern) {
        $ep = 'pattern';
        $body = ['code' => $pattern, 'attributes' => ['name' => $name ?: 'مشتری', 'link' => $link], 'recipient' => $phone, 'line_number' => $line, 'number_format' => 'english'];
    } else {
        $ep = 'simple';
        $text = ($name ? $name . ' عزیز، ' : '') . "سبد خرید شما در کیدارا ذخیره شده است.\nتکمیل خرید:\n$link\nپرداخت کارت به کارت هم ممکن است.\nکیدارا " . (defined('KIDARA_PHONE') ? KIDARA_PHONE : '');
        $body = ['text' => $text, 'line_number' => $line, 'recipients' => [$phone], 'number_format' => 'english'];
    }
    $r = wp_remote_post('https://api.iranpayamak.com/ws/v1/sms/' . $ep, [
        'timeout' => 15,
        'headers' => ['Api-Key' => $key, 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body'    => wp_json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $j = is_wp_error($r) ? null : json_decode(wp_remote_retrieve_body($r), true);
    if (!is_array($j) || ($j['status'] ?? '') === 'error') {
        error_log('[kidara-cr] sms failed: ' . (is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_body($r)));
        return false;
    }
    return true;
}

function kidara_cr_run(): array
{
    global $wpdb;
    $t = kidara_cr_table();
    $now = time();
    $hour = (int) wp_date('G', $now, new DateTimeZone('Asia/Tehran'));
    if ($hour < 9 || $hour >= 22) return ['quiet' => 1];
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $t WHERE status IN ('open','ordered','sent') AND sent_at IS NULL AND updated < %s AND created > %s ORDER BY id LIMIT 10",
        gmdate('Y-m-d H:i:s', $now - KIDARA_CR_DELAY), gmdate('Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS)
    ));
    $st = ['sent' => 0, 'skipped' => 0];
    foreach ($rows as $r) {
        $skip = function ($why) use ($wpdb, $t, $r, &$st) { $wpdb->update($t, ['status' => 'skipped', 'note' => $why], ['id' => $r->id]); $st['skipped']++; };
        if ($r->order_id && ($o = wc_get_order($r->order_id)) && $o->is_paid()) { $wpdb->update($t, ['status' => 'paid'], ['id' => $r->id]); continue; }
        if (kidara_cr_blocked_phone($r->phone)) { $skip('شمارهٔ فروشگاه/مدیر'); continue; }
        $recent = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE phone=%s AND sent_at > %s", $r->phone, gmdate('Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS)));
        if ($recent) { $skip('در ۷ روز اخیر پیامک گرفته'); continue; }
        $ok = 0;
        foreach ((array) json_decode($r->items, true) as $it) {
            $p = wc_get_product($it['v'] ?: $it['p']);
            if ($p && $p->is_purchasable() && $p->is_in_stock() && get_post_status($p->get_id()) !== 'private') $ok++;
        }
        if (!$ok) { $skip('کالاها ناموجود شدند'); continue; }
        $first = trim(explode(' ', (string) $r->name)[0] ?? '');
        if (kidara_cr_sms($r->phone, $first, home_url('/?kdc=' . $r->token))) {
            $wpdb->update($t, ['status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s', $now)], ['id' => $r->id]);
            $st['sent']++;
        }
    }
    return $st;
}

add_filter('cron_schedules', function ($s) {
    $s['kidara_5min'] = $s['kidara_5min'] ?? ['interval' => 300, 'display' => 'Every 5 minutes'];
    return $s;
});
add_action('init', function () {
    if (!wp_next_scheduled('kidara_cr_cron')) wp_schedule_event(time() + 120, 'kidara_5min', 'kidara_cr_cron');
});
add_action('kidara_cr_cron', 'kidara_cr_run');

/* ---------- admin list ---------- */

add_action('admin_menu', function () {
    add_submenu_page('woocommerce', 'سبدهای رهاشده', 'سبدهای رهاشده', 'manage_woocommerce', 'kidara-carts', 'kidara_cr_admin_page');
}, 60);

function kidara_cr_admin_page(): void
{
    global $wpdb;
    $t = kidara_cr_table();
    $rows = $wpdb->get_results("SELECT * FROM $t ORDER BY updated DESC LIMIT 200");
    $labels = ['open' => 'سبد رها شد', 'ordered' => 'سفارش بدون پرداخت', 'sent' => 'پیامک رفت', 'paid' => 'خرید کرد', 'skipped' => 'پیامک نرفت'];
    $ts = fn($d) => $d ? kidara_jdate(strtotime($d . ' UTC'), 'j F') . ' ' . kidara_fa(wp_date('H:i', strtotime($d . ' UTC'), new DateTimeZone('Asia/Tehran'))) : '—';
    echo '<div class="wrap"><h1>سبدهای رهاشده</h1>';
    echo '<p>شماره از صفحهٔ تسویه ذخیره می‌شود. اگر تا یک ساعت خرید کامل نشود، یک پیامک با لینک برگشت به همان سبد فرستاده می‌شود (۹ صبح تا ۱۰ شب، هر شماره حداکثر هفته‌ای یک بار).</p>';
    echo '<table class="widefat striped"><thead><tr><th>آخرین فعالیت</th><th>شماره</th><th>نام</th><th>کالاها</th><th>جمع</th><th>وضعیت</th><th>پیامک</th><th>کلیک</th><th>سفارش</th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="9">هنوز سبدی ثبت نشده است.</td></tr>';
    foreach ($rows as $r) {
        $items = array_map(fn($i) => esc_html($i['n']) . ($i['q'] > 1 ? ' ×' . kidara_fa((string) $i['q']) : ''), (array) json_decode($r->items, true)."\n", FILE_APPEND);
        $oid = $r->recovered_order ?: $r->order_id;
        $oo = $oid ? wc_get_order($oid) : null;
        $olink = $oo ? '<a href="' . esc_url($oo->get_edit_order_url()) . '">#' . kidara_fa((string) $oid) . '</a>' : '—';
        printf('<tr><td>%s</td><td dir="ltr">%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
            esc_html($ts($r->updated)), esc_html($r->phone), esc_html($r->name ?: '—'), implode('<br>', $items), esc_html(kidara_money($r->total)),
            esc_html($r->recovered_order && $r->status === 'paid' ? 'با پیامک برگشت و خرید کرد ✓' : ($r->status === 'ordered' && $r->sent_at ? 'پیامک رفت، سفارش بدون پرداخت' : ($labels[$r->status] ?? $r->status))), $r->note ? '<br><small>' . esc_html($r->note) . '</small>' : '',
            esc_html($ts($r->sent_at)), esc_html($ts($r->clicked_at)), $olink);
    }
    echo '</tbody></table></div>';
}
