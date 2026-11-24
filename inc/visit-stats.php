<?php
/**
 * Own lightweight visit statistics (no third party).
 * - Front end: tiny JS beacon (works behind page cache, skips most bots) → REST /kidara/v1/hit
 * - Visitor = first-party random cookie kd_vid (1 year). Shop managers are not counted.
 * - Admin: dashboard widget + page «پیشخوان → آمار بازدید». Raw hits kept 180 days.
 */
if (!defined('ABSPATH')) exit;

const KIDARA_VS_DB = '1';

function kidara_vs_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'kidara_visits';
}

function kidara_vs_install(): void
{
    if (get_option('kidara_vs_db') === KIDARA_VS_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = kidara_vs_table();
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts datetime NOT NULL,
  day date NOT NULL,
  vid char(16) NOT NULL,
  is_new tinyint(1) NOT NULL DEFAULT 0,
  mobile tinyint(1) NOT NULL DEFAULT 0,
  kind varchar(12) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  path varchar(255) NOT NULL DEFAULT '',
  ref varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY day_vid (day,vid),
  KEY ts (ts)
) $c;");
    update_option('kidara_vs_db', KIDARA_VS_DB, false);
}
add_action('admin_init', 'kidara_vs_install');

function kidara_vs_now(): DateTime
{
    return new DateTime('now', new DateTimeZone('Asia/Tehran'));
}

/* ---------- front-end beacon ---------- */

add_action('wp_footer', function () {
    if (is_admin() || is_preview() || is_404() || is_customize_preview()) return;
    if (current_user_can('manage_woocommerce')) return;
    $kind = 'other';
    if (is_front_page()) $kind = 'home';
    elseif (function_exists('is_product') && is_product()) $kind = 'product';
    elseif (function_exists('is_product_category') && (is_product_category() || is_product_tag())) $kind = 'category';
    elseif (function_exists('is_shop') && is_shop()) $kind = 'shop';
    elseif (function_exists('is_cart') && is_cart()) $kind = 'cart';
    elseif (function_exists('is_checkout') && is_checkout()) $kind = 'checkout';
    elseif (is_search()) $kind = 'search';
    elseif (is_singular('post') || is_home()) $kind = 'blog';
    elseif (is_page()) $kind = 'page';
    $pid = is_singular() ? (int) get_queried_object_id() : 0;
    $url = esc_url_raw(rest_url('kidara/v1/hit'));
    ?>
<script>(function(){try{if(navigator.webdriver)return;var m=document.cookie.match(/(?:^|; )kd_vid=([a-f0-9]{16})/),n=0,v;if(m){v=m[1]}else{v='';for(var i=0;i<16;i++)v+=(Math.random()*16|0).toString(16);n=1}document.cookie='kd_vid='+v+';path=/;max-age=31536000;samesite=lax';var d=new FormData();d.append('v',v);d.append('n',n);d.append('k',<?php echo wp_json_encode($kind); ?>);d.append('p',<?php echo $pid; ?>);d.append('u',location.pathname+location.search);d.append('r',document.referrer);navigator.sendBeacon?navigator.sendBeacon(<?php echo wp_json_encode($url); ?>,d):fetch(<?php echo wp_json_encode($url); ?>,{method:'POST',body:d,keepalive:true})}catch(e){}})();</script>
    <?php
}, 99);

add_action('rest_api_init', function () {
    register_rest_route('kidara/v1', '/hit', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => 'kidara_vs_hit',
    ]);
});

function kidara_vs_hit(WP_REST_Request $r)
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|facebookexternalhit|curl|wget|python|java\/|phantom|selenium|puppeteer/i', $ua)) {
        return new WP_REST_Response(null, 204);
    }
    $vid = (string) $r->get_param('v');
    if (!preg_match('/^[a-f0-9]{16}$/', $vid)) return new WP_REST_Response(null, 204);

    global $wpdb;
    if (get_option('kidara_vs_db') !== KIDARA_VS_DB) kidara_vs_install();
    $t = kidara_vs_table();
    $now = kidara_vs_now();
    $day = $now->format('Y-m-d');

    // flood guard: max 300 hits per visitor per day
    $cnt = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE day=%s AND vid=%s", $day, $vid));
    if ($cnt >= 300) return new WP_REST_Response(null, 204);

    $ref = '';
    $rh = strtolower((string) wp_parse_url((string) $r->get_param('r'), PHP_URL_HOST));
    $own = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    $rh = preg_replace('/^(www\.|m\.|l\.|lm\.)/', '', $rh);
    if ($rh && $rh !== preg_replace('/^www\./', '', $own)) $ref = substr($rh, 0, 100);

    $kinds = ['home', 'product', 'category', 'shop', 'cart', 'checkout', 'search', 'blog', 'page', 'other'];
    $kind = in_array($r->get_param('k'), $kinds, true) ? $r->get_param('k') : 'other';

    $wpdb->insert($t, [
        'ts' => $now->format('Y-m-d H:i:s'),
        'day' => $day,
        'vid' => $vid,
        'is_new' => $r->get_param('n') === '1' ? 1 : 0,
        'mobile' => preg_match('/Mobi|Android|iPhone|iPad/i', $ua) ? 1 : 0,
        'kind' => $kind,
        'post_id' => absint($r->get_param('p')),
        'path' => substr(sanitize_text_field(rawurldecode((string) $r->get_param('u'))), 0, 255),
        'ref' => $ref,
    ]);
    return new WP_REST_Response(null, 204);
}

// prune old rows daily
add_action('init', function () {
    if (!wp_next_scheduled('kidara_vs_prune')) wp_schedule_event(time() + 3600, 'daily', 'kidara_vs_prune');
});
add_action('kidara_vs_prune', function () {
    global $wpdb;
    if (get_option('kidara_vs_db') !== KIDARA_VS_DB) return;
    $t = kidara_vs_table();
    $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE day < %s", kidara_vs_now()->modify('-180 days')->format('Y-m-d')));
});

/* ---------- queries ---------- */

function kidara_vs_range(int $days): array
{
    $to = kidara_vs_now();
    $from = (clone $to)->modify('-' . ($days - 1) . ' days');
    return [$from->format('Y-m-d'), $to->format('Y-m-d')];
}

/** visitors / views / new / mobile between two days (inclusive). */
function kidara_vs_totals(string $from, string $to): array
{
    global $wpdb;
    $t = kidara_vs_table();
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT COUNT(*) views, COUNT(DISTINCT vid) visitors,
                COUNT(DISTINCT CASE WHEN is_new=1 THEN vid END) new_v,
                COUNT(DISTINCT CASE WHEN mobile=1 THEN vid END) mobile_v
         FROM $t WHERE day BETWEEN %s AND %s", $from, $to), ARRAY_A) ?: [];
    return array_map('intval', $row + ['views' => 0, 'visitors' => 0, 'new_v' => 0, 'mobile_v' => 0]);
}

function kidara_vs_online(): int
{
    global $wpdb;
    $t = kidara_vs_table();
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT vid) FROM $t WHERE ts >= %s", kidara_vs_now()->modify('-5 minutes')->format('Y-m-d H:i:s')));
}

function kidara_vs_orders(string $from, string $to): int
{
    if (!function_exists('wc_get_orders')) return 0;
    $tz = new DateTimeZone('Asia/Tehran');
    $a = (new DateTime($from . ' 00:00:00', $tz))->getTimestamp();
    $b = (new DateTime($to . ' 23:59:59', $tz))->getTimestamp();
    return count(wc_get_orders([
        'limit' => -1, 'return' => 'ids', 'type' => 'shop_order',
        'status' => ['wc-processing', 'wc-completed', 'wc-on-hold'],
        'date_created' => $a . '...' . $b,
    ]));
}

function kidara_vs_ready(): bool
{
    global $wpdb;
    return get_option('kidara_vs_db') === KIDARA_VS_DB;
}

/* ---------- admin UI ---------- */

function kidara_vs_n($n): string
{
    return kidara_fa(number_format((float) $n), true);
}

function kidara_vs_day_label(string $ymd, string $fmt = 'j F'): string
{
    return kidara_jdate((new DateTime($ymd . ' 12:00:00', new DateTimeZone('Asia/Tehran')))->getTimestamp(), $fmt);
}

function kidara_vs_css(): void
{
    static $done = false;
    if ($done) return;
    $done = true; ?>
<style>
.kvs-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;margin:12px 0}
.kvs-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 14px}
.kvs-card b{display:block;font-size:24px;line-height:1.3;color:#1d2327;font-weight:600}
.kvs-card span{color:#646970;font-size:12px}
.kvs-card small{display:block;color:#646970;font-size:12px;margin-top:2px}
.kvs-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#00a32a;margin-inline-end:6px;vertical-align:middle}
.kvs-chart{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin:12px 0}
.kvs-chart h3,.kvs-box h3{margin:0 0 12px;font-size:14px}
.kvs-bars{display:flex;align-items:flex-end;gap:2px;height:180px;border-bottom:1px solid #dcdcde;direction:ltr}
.kvs-bar{flex:1;position:relative;height:100%;display:flex;align-items:flex-end;cursor:default}
.kvs-bar i{display:block;width:100%;background:#2271b1;border-radius:4px 4px 0 0;min-height:1px}
.kvs-bar:hover i{background:#135e96}
.kvs-bar em{display:none;position:absolute;bottom:calc(100% + 6px);left:50%;transform:translateX(-50%);background:#1d2327;color:#fff;font-style:normal;font-size:12px;padding:6px 8px;border-radius:4px;white-space:nowrap;z-index:2;direction:rtl;text-align:right;line-height:1.6}
.kvs-bar:hover em{display:block}
.kvs-axis{display:flex;justify-content:space-between;color:#646970;font-size:11px;margin-top:6px;direction:ltr}
.kvs-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px}
.kvs-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px}
.kvs-box table{width:100%;border-collapse:collapse}
.kvs-box td{padding:6px 0;border-bottom:1px solid #f0f0f1;font-size:13px}
.kvs-box td:last-child{text-align:left;color:#1d2327;font-weight:600;white-space:nowrap;padding-inline-start:12px}
.kvs-box td a{text-decoration:none}
.kvs-empty{color:#646970}
.kvs-tabs{margin:8px 0}
.kvs-tabs a{margin-inline-end:6px}
</style>
<?php }

function kidara_vs_card(string $label, $value, string $sub = ''): string
{
    return '<div class="kvs-card"><span>' . esc_html($label) . '</span><b>' . $value . '</b>' . ($sub !== '' ? '<small>' . $sub . '</small>' : '') . '</div>';
}

add_action('wp_dashboard_setup', function () {
    if (!current_user_can('manage_woocommerce')) return;
    wp_add_dashboard_widget('kidara_visits', 'آمار بازدید', 'kidara_vs_widget');
    // move to top
    global $wp_meta_boxes;
    $w = $wp_meta_boxes['dashboard']['normal']['core']['kidara_visits'] ?? null;
    if ($w) {
        unset($wp_meta_boxes['dashboard']['normal']['core']['kidara_visits']);
        $wp_meta_boxes['dashboard']['normal']['high']['kidara_visits'] = $w;
    }
});

function kidara_vs_widget(): void
{
    if (!kidara_vs_ready()) { echo '<p class="kvs-empty">هنوز بازدیدی ثبت نشده.</p>'; return; }
    kidara_vs_css();
    $today = kidara_vs_now()->format('Y-m-d');
    $yest = kidara_vs_now()->modify('-1 day')->format('Y-m-d');
    [$f7] = kidara_vs_range(7);
    [$f30] = kidara_vs_range(30);
    $a = kidara_vs_totals($today, $today);
    $b = kidara_vs_totals($yest, $yest);
    $c = kidara_vs_totals($f7, $today);
    $d = kidara_vs_totals($f30, $today);
    echo '<div class="kvs-cards" style="grid-template-columns:repeat(2,1fr)">';
    echo kidara_vs_card('بازدیدکنندهٔ امروز', kidara_vs_n($a['visitors']), kidara_vs_n($a['views']) . ' بازدید صفحه');
    echo kidara_vs_card('دیروز', kidara_vs_n($b['visitors']), kidara_vs_n($b['views']) . ' بازدید صفحه');
    echo kidara_vs_card('۷ روز اخیر', kidara_vs_n($c['visitors']), kidara_vs_n($c['views']) . ' بازدید صفحه');
    echo kidara_vs_card('۳۰ روز اخیر', kidara_vs_n($d['visitors']), kidara_vs_n($d['views']) . ' بازدید صفحه');
    echo '</div>';
    echo '<p><span class="kvs-dot"></span>آنلاین در ۵ دقیقهٔ اخیر: <b>' . kidara_vs_n(kidara_vs_online()) . '</b>';
    echo ' &nbsp;·&nbsp; <a href="' . esc_url(admin_url('index.php?page=kidara-visits')) . '">گزارش کامل</a></p>';
}

add_action('admin_menu', function () {
    add_dashboard_page('آمار بازدید', 'آمار بازدید', 'manage_woocommerce', 'kidara-visits', 'kidara_vs_page');
});

function kidara_vs_page(): void
{
    $days = (int) ($_GET['d'] ?? 30);
    if (!in_array($days, [1, 7, 30, 90], true)) $days = 30;
    echo '<div class="wrap"><h1>آمار بازدید</h1>';
    kidara_vs_css();
    echo '<div class="kvs-tabs">';
    foreach ([1 => 'امروز', 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز'] as $k => $l) {
        $cls = $k === $days ? 'button button-primary' : 'button';
        echo '<a class="' . $cls . '" href="' . esc_url(admin_url('index.php?page=kidara-visits&d=' . $k)) . '">' . esc_html($l) . '</a>';
    }
    echo '</div>';
    if (!kidara_vs_ready()) { echo '<p class="kvs-empty">هنوز بازدیدی ثبت نشده.</p></div>'; return; }

    global $wpdb;
    $t = kidara_vs_table();
    [$from, $to] = kidara_vs_range($days);
    $tot = kidara_vs_totals($from, $to);
    $orders = kidara_vs_orders($from, $to);
    $pct = fn($a, $b) => $b ? kidara_fa((string) round($a * 100 / $b, 1)) . '٪' : '—';

    echo '<div class="kvs-cards">';
    echo kidara_vs_card('بازدیدکننده', kidara_vs_n($tot['visitors']), 'جدید: ' . $pct($tot['new_v'], $tot['visitors']));
    echo kidara_vs_card('بازدید صفحه', kidara_vs_n($tot['views']), $tot['visitors'] ? kidara_fa((string) round($tot['views'] / $tot['visitors'], 1)) . ' صفحه برای هر نفر' : '');
    echo kidara_vs_card('موبایل', $pct($tot['mobile_v'], $tot['visitors']), 'از بازدیدکنندگان');
    echo kidara_vs_card('سفارش', kidara_vs_n($orders), 'نرخ تبدیل: ' . $pct($orders, $tot['visitors']));
    echo kidara_vs_card('آنلاین', '<span class="kvs-dot"></span>' . kidara_vs_n(kidara_vs_online()), '۵ دقیقهٔ اخیر');
    echo '</div>';

    // daily chart (or hourly for today)
    if ($days === 1) {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT HOUR(ts) k, COUNT(DISTINCT vid) v, COUNT(*) p FROM $t WHERE day=%s GROUP BY k", $to), OBJECT_K);
        $keys = range(0, 23);
        $label = fn($k) => kidara_fa(sprintf('%02d:00', $k));
        $title = 'بازدیدکنندگان امروز، ساعت به ساعت';
    } else {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT day k, COUNT(DISTINCT vid) v, COUNT(*) p FROM $t WHERE day BETWEEN %s AND %s GROUP BY day", $from, $to), OBJECT_K);
        $keys = [];
        $dt = new DateTime($from, new DateTimeZone('Asia/Tehran'));
        for ($i = 0; $i < $days; $i++) { $keys[] = $dt->format('Y-m-d'); $dt->modify('+1 day'); }
        $label = fn($k) => kidara_vs_day_label($k);
        $title = 'بازدیدکنندگان روزانه';
    }
    $max = 1;
    foreach ($rows as $r) $max = max($max, (int) $r->v);
    echo '<div class="kvs-chart"><h3>' . esc_html($title) . '</h3><div class="kvs-bars" role="img" aria-label="' . esc_attr($title) . '">';
    foreach ($keys as $k) {
        $v = isset($rows[$k]) ? (int) $rows[$k]->v : 0;
        $p = isset($rows[$k]) ? (int) $rows[$k]->p : 0;
        $h = $v ? max(1, round($v * 100 / $max)) : 0;
        echo '<div class="kvs-bar"><i style="height:' . $h . '%"></i><em>' . esc_html($label($k)) . '<br>' . kidara_vs_n($v) . ' بازدیدکننده · ' . kidara_vs_n($p) . ' صفحه</em></div>';
    }
    echo '</div><div class="kvs-axis"><span>' . esc_html($label($keys[0])) . '</span><span>بیشینه: ' . kidara_vs_n($max) . '</span><span>' . esc_html($label(end($keys))) . '</span></div></div>';

    echo '<div class="kvs-grid">';

    // top products
    $prod = $wpdb->get_results($wpdb->prepare("SELECT post_id, COUNT(*) p, COUNT(DISTINCT vid) v FROM $t WHERE day BETWEEN %s AND %s AND kind='product' AND post_id>0 GROUP BY post_id ORDER BY v DESC LIMIT 15", $from, $to));
    $html = '';
    foreach ($prod as $r) {
        $name = get_the_title((int) $r->post_id) ?: '#' . $r->post_id;
        $html .= '<tr><td><a href="' . esc_url(get_permalink((int) $r->post_id)) . '" target="_blank">' . esc_html($name) . '</a></td><td>' . kidara_vs_n($r->v) . '</td></tr>';
    }
    kidara_vs_box('پربازدیدترین محصولات', $html, 'نفر');

    // top pages
    $pages = $wpdb->get_results($wpdb->prepare("SELECT path, COUNT(*) p FROM $t WHERE day BETWEEN %s AND %s GROUP BY path ORDER BY p DESC LIMIT 15", $from, $to));
    $html = '';
    foreach ($pages as $r) {
        $html .= '<tr><td><a href="' . esc_url(home_url($r->path)) . '" target="_blank" dir="ltr">' . esc_html(mb_strimwidth($r->path, 0, 60, '…')) . '</a></td><td>' . kidara_vs_n($r->p) . '</td></tr>';
    }
    kidara_vs_box('پربازدیدترین صفحات', $html, 'بازدید');

    // referrer hosts
    $refs = $wpdb->get_results($wpdb->prepare("SELECT ref, COUNT(DISTINCT vid) v FROM $t WHERE day BETWEEN %s AND %s AND ref<>'' GROUP BY ref ORDER BY v DESC LIMIT 15", $from, $to));
    $html = '';
    foreach ($refs as $r) {
        $html .= '<tr><td dir="ltr" style="text-align:right">' . esc_html($r->ref) . '</td><td>' . kidara_vs_n($r->v) . '</td></tr>';
    }
    kidara_vs_box('ورودی از سایت‌های دیگر', $html, 'نفر');

    // sections
    $names = ['home' => 'صفحهٔ اصلی', 'product' => 'صفحهٔ محصول', 'category' => 'دسته‌ها', 'shop' => 'فروشگاه', 'cart' => 'سبد خرید', 'checkout' => 'تسویه حساب', 'search' => 'جستجو', 'blog' => 'وبلاگ', 'page' => 'برگه‌ها', 'other' => 'سایر'];
    $kinds = $wpdb->get_results($wpdb->prepare("SELECT kind, COUNT(DISTINCT vid) v FROM $t WHERE day BETWEEN %s AND %s GROUP BY kind ORDER BY v DESC", $from, $to));
    $html = '';
    foreach ($kinds as $r) {
        $html .= '<tr><td>' . esc_html($names[$r->kind] ?? $r->kind) . '</td><td>' . kidara_vs_n($r->v) . '</td></tr>';
    }
    kidara_vs_box('بخش‌های سایت', $html, 'نفر');

    echo '</div><p class="description" style="margin-top:16px">مدیران فروشگاه و ربات‌ها شمرده نمی‌شوند. هر بازدیدکننده با یک کوکی ناشناس شناخته می‌شود؛ داده‌ها ۱۸۰ روز نگه داشته می‌شوند.</p></div>';
}

function kidara_vs_box(string $title, string $rows, string $unit): void
{
    echo '<div class="kvs-box"><h3>' . esc_html($title) . ' <span style="color:#646970;font-weight:400">(' . esc_html($unit) . ')</span></h3>';
    echo $rows !== '' ? '<table>' . $rows . '</table>' : '<p class="kvs-empty">هنوز داده‌ای نیست.</p>';
    echo '</div>';
}
