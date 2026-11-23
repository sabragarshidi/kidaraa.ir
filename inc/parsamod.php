<?php
/**
 * Parsa Mod dropship import (parsamod.com, WooCommerce Store API — public, no auth).
 *
 * - Pulls in-stock girls'/boys' clothing, prices = supplier price + markup (default 25%), rounded up to 1,000 toman.
 * - New products are created with status kidara_pm_new_status (default draft) so they are reviewed before going live.
 * - After the first import only prices, stock and new variations are synced; title/description/categories/status
 *   edited in wp-admin are kept.
 * - Runs in short batches on WP-cron (host has no shell); a full pass restarts every 3 hours (server cron hits wp-cron every 5 min).
 *   Products that disappear from the supplier's in-stock list are marked out of stock.
 * - Manual: Tools → «پارسا مد», or `wp eval 'kidara_pm_run(300);'`.
 */
if (!defined('ABSPATH')) exit;

const KIDARA_PM_API = 'https://parsamod.com/wp-json/wc/store/v1/products';
// Supplier category ids → gender. 32/30 girls winter/summer, 1678 girls trousers; 33/29 boys winter/summer.
const KIDARA_PM_ROOTS = [32 => 'girls', 30 => 'girls', 1678 => 'girls', 33 => 'boys', 29 => 'boys'];
// Not clothing: accessories (881 + children) and bags.
const KIDARA_PM_SKIP_CATS = [881, 1649, 1663, 1672, 1718, 1656];

function kidara_pm_opt(string $k, $def = null)
{
    $o = get_option('kidara_pm', []);
    return is_array($o) && array_key_exists($k, $o) ? $o[$k] : $def;
}
function kidara_pm_set(array $kv): void
{
    $o = get_option('kidara_pm', []);
    update_option('kidara_pm', array_merge(is_array($o) ? $o : [], $kv), false);
}

function kidara_pm_get(string $url)
{
    $r = wp_remote_get($url, ['timeout' => 25, 'user-agent' => 'Mozilla/5.0 (KidaraSync; +https://kidaraa.ir)']);
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) return null;
    $d = json_decode(wp_remote_retrieve_body($r), true);
    return is_array($d) ? $d : null;
}

function kidara_pm_price($v): int
{
    $v = (int) $v;
    if ($v <= 0) return 0;
    $m = (float) kidara_pm_opt('markup', 25);
    return (int) (ceil($v * (1 + $m / 100) / 1000) * 1000);
}

/** Build the work queue: supplier product ids that are in stock in the girls/boys trees, clothes only. */
function kidara_pm_build_queue(): array
{
    $ids = [];
    foreach (array_keys(KIDARA_PM_ROOTS) as $cat) {
        for ($page = 1; $page < 50; $page++) {
            $d = kidara_pm_get(KIDARA_PM_API . "?category=$cat&stock_status=instock&per_page=100&page=$page");
            if ($d === null) return [];                     // supplier unreachable: don't treat as "all sold out"
            foreach ($d as $p) {
                $cats = array_map(fn($c) => (int) $c['id'], $p['categories'] ?? []);
                if (array_intersect($cats, KIDARA_PM_SKIP_CATS)) continue;
                $ids[(int) $p['id']] = true;
            }
            if (count($d) < 100) break;
        }
    }
    return array_keys($ids);
}

/** Find or create the Kidara sub-category «$name» under girls/boys. */
function kidara_pm_cat(string $gender, string $name): int
{
    $parent = get_term_by('slug', $gender, 'product_cat');
    if (!$parent) return 0;
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    foreach (get_terms(['taxonomy' => 'product_cat', 'parent' => $parent->term_id, 'hide_empty' => false]) as $t) {
        if (trim($t->name) === $name) return (int) $t->term_id;
    }
    $t = wp_insert_term($name, 'product_cat', ['parent' => $parent->term_id]);
    return is_wp_error($t) ? (int) ($t->get_error_data('term_exists') ?: 0) : (int) $t['term_id'];
}

/** Supplier categories → Kidara category ids (leaf name under girls/boys). */
function kidara_pm_map_cats(array $p): array
{
    // Need each supplier category's parent: cached category list.
    $all = get_transient('kidara_pm_cats');
    if (!is_array($all)) {
        $all = [];
        $d = kidara_pm_get('https://parsamod.com/wp-json/wc/store/v1/products/categories?per_page=100');
        foreach ((array) $d as $c) $all[(int) $c['id']] = ['parent' => (int) $c['parent'], 'name' => $c['name']];
        if ($all) set_transient('kidara_pm_cats', $all, DAY_IN_SECONDS);
    }
    $out = [];
    foreach ($p['categories'] ?? [] as $c) {
        $id = (int) $c['id'];
        $root = $id;
        for ($i = 0; $i < 5 && isset($all[$root]) && !isset(KIDARA_PM_ROOTS[$root]); $i++) $root = $all[$root]['parent'];
        if (!isset(KIDARA_PM_ROOTS[$root])) continue;
        $gender = KIDARA_PM_ROOTS[$root];
        $g = get_term_by('slug', $gender, 'product_cat');
        if ($id === $root) { if ($g) $out[$g->term_id] = true; continue; }   // only the gender itself
        $cid = kidara_pm_cat($gender, html_entity_decode($c['name']));
        if ($cid) $out[$cid] = true;
    }
    return array_keys($out);
}

function kidara_pm_attach(string $src, int $post_id): int
{
    global $wpdb;
    $src = esc_url_raw($src);
    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_pm_src' AND meta_value=%s LIMIT 1", $src));
    if ($id) return $id;
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $id = media_sideload_image($src, $post_id, null, 'id');
    if (is_wp_error($id)) return 0;
    update_post_meta($id, '_pm_src', $src);
    return (int) $id;
}

function kidara_pm_clean_desc(string $html): string
{
    $html = preg_replace_callback('#<pre[^>]*>(.*?)</pre>#su', fn($m) => wpautop(trim($m[1])), $html);
    return wp_kses_post(trim($html));
}

/** "سایز: 55, رنگ: کالباسی" → ['سایز' => '55', 'رنگ' => 'کالباسی'] */
function kidara_pm_parse_variation($v): array
{
    $out = [];
    if (is_array($v)) {
        foreach ($v as $a) $out[trim($a['attribute'] ?? $a['name'] ?? '')] = trim($a['value'] ?? '');
    } else {
        foreach (preg_split('/,\s*(?=[^,:]+:)/u', (string) $v) as $part) {
            [$k, $val] = array_pad(explode(':', $part, 2), 2, '');
            if (trim($k) !== '') $out[trim($k)] = trim($val);
        }
    }
    return array_filter($out, fn($x) => $x !== '');
}

/** Import or update one supplier product. Returns 'new'|'updated'|'skip'|'error'. */
function kidara_pm_sync_product(int $pm_id): string
{
    global $wpdb;
    $p = kidara_pm_get(KIDARA_PM_API . '/' . $pm_id);
    if (!$p || empty($p['id'])) return 'error';
    $cats = array_map(fn($c) => (int) $c['id'], $p['categories'] ?? []);
    if (array_intersect($cats, KIDARA_PM_SKIP_CATS)) return 'skip';

    $vars = [];
    if (($p['type'] ?? '') === 'variable') {
        $vars = kidara_pm_get(KIDARA_PM_API . "?type=variation&parent=$pm_id&per_page=100") ?: [];
    }

    $local = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = '_pm_id' AND pm.meta_value = %s AND p.post_type = 'product' AND p.post_status <> 'trash' LIMIT 1", (string) $pm_id));
    $is_new = !$local;

    if ($vars) {
        $product = $is_new ? new WC_Product_Variable() : wc_get_product($local);
        if (!$product || !$product->is_type('variable')) return 'error';
    } else {
        $product = $is_new ? new WC_Product_Simple() : wc_get_product($local);
        if (!$product) return 'error';
    }

    if ($is_new) {
        $product->set_name(html_entity_decode($p['name']));
        $product->set_status(kidara_pm_opt('new_status', 'draft'));
        $product->set_description(kidara_pm_clean_desc((string) ($p['description'] ?? '')));
        $product->set_short_description('');
        $product->set_category_ids(kidara_pm_map_cats($p));
        $product->update_meta_data('_pm_id', (string) $pm_id);
        $product->update_meta_data('_pm_url', esc_url_raw($p['permalink'] ?? ''));
        $product->save();
        $img = [];
        foreach (array_slice($p['images'] ?? [], 0, 8) as $im) {
            $aid = kidara_pm_attach($im['src'], $product->get_id());
            if ($aid) $img[] = $aid;
        }
        if ($img) {
            $product->set_image_id(array_shift($img));
            $product->set_gallery_image_ids($img);
        }
    }
    $product->update_meta_data('_pm_synced', time());
    // Supplier's winter line (girls 32 / boys 33 sit under «پاییزی-زمستانی») → tag for the home «پاییز و زمستان» section.
    if (array_intersect($cats, [20, 32, 33])) {
        if (!term_exists('autumn-winter', 'product_tag')) wp_insert_term('پاییز و زمستان', 'product_tag', ['slug' => 'autumn-winter']);
        wp_set_object_terms($product->get_id(), 'autumn-winter', 'product_tag', true);
    }

    if (!$vars) {
        $reg = kidara_pm_price($p['prices']['regular_price'] ?? 0);
        $sale = kidara_pm_price($p['prices']['sale_price'] ?? 0);
        $product->set_regular_price((string) $reg);
        $product->set_sale_price($sale && $sale < $reg ? (string) $sale : '');
        $product->set_stock_status(!empty($p['is_in_stock']) && $reg ? 'instock' : 'outofstock');
        $product->save();
        kidara_pm_visibility($product);
        return $is_new ? 'new' : 'updated';
    }

    // Attributes (local, non-taxonomy) from all variations, keeping the supplier's order.
    $parsed = [];
    $opts = [];
    foreach ($vars as $v) {
        $a = kidara_pm_parse_variation($v['variation'] ?? '');
        $parsed[(int) $v['id']] = $a;
        if (empty($v['is_in_stock'])) continue;             // sold-out sizes/colours are not offered
        foreach ($a as $k => $val) $opts[$k][$val] = true;
    }
    if (!$opts) {                                           // nothing left to sell
        if (!$is_new) { $product->set_stock_status('outofstock'); $product->save(); kidara_pm_visibility($product); }
        else wp_delete_post($product->get_id(), true);
        return $is_new ? 'skip' : 'updated';
    }
    $order = array_map(fn($a) => $a['name'], $p['attributes'] ?? []);
    uksort($opts, fn($a, $b) => (array_search($a, $order) === false ? 99 : array_search($a, $order)) <=> (array_search($b, $order) === false ? 99 : array_search($b, $order)));
    $attrs = [];
    $pos = 0;
    foreach ($opts as $name => $set) {
        // Keep values an admin added before; merge new ones.
        $values = array_keys($set);
        $at = new WC_Product_Attribute();
        $at->set_name($name);
        $at->set_options($values);
        $at->set_position($pos++);
        $at->set_visible(true);
        $at->set_variation(true);
        $attrs[] = $at;
    }
    // Keep any non-variation attributes already on the product.
    foreach ($product->get_attributes() as $key => $old) {
        if (!$old->get_variation()) $attrs[] = $old;
    }
    $product->set_attributes($attrs);
    $product->save();

    // Existing local variations by supplier variation id.
    $have = [];
    foreach ($product->get_children() as $cid) {
        $sv = (int) get_post_meta($cid, '_pm_vid', true);
        if ($sv) $have[$sv] = $cid;
    }
    $seen = [];
    foreach ($vars as $v) {
        $vid = (int) $v['id'];
        $seen[$vid] = true;
        $var = isset($have[$vid]) ? wc_get_product($have[$vid]) : new WC_Product_Variation();
        if (!$var) continue;
        if (!isset($have[$vid])) {
            $var->set_parent_id($product->get_id());
            $a = [];
            foreach ($parsed[$vid] as $k => $val) $a[sanitize_title($k)] = $val;
            $var->set_attributes($a);
            $var->update_meta_data('_pm_vid', (string) $vid);
            $src = $v['images'][0]['src'] ?? '';
            if ($src) {
                $aid = kidara_pm_attach($src, $product->get_id());
                if ($aid && $aid !== (int) $product->get_image_id()) $var->set_image_id($aid);
            }
        }
        $reg = kidara_pm_price($v['prices']['regular_price'] ?? 0);
        $sale = kidara_pm_price($v['prices']['sale_price'] ?? 0);
        $var->set_regular_price((string) $reg);
        $var->set_sale_price($sale && $sale < $reg ? (string) $sale : '');
        $in = !empty($v['is_in_stock']) && $reg;
        if (!$in && !isset($have[$vid])) continue;          // never create sold-out options
        $var->set_manage_stock(false);
        $var->set_stock_status($in ? 'instock' : 'outofstock');
        $var->set_status($in ? 'publish' : 'private');      // private = disabled, hidden from the size/colour picker
        $var->save();
    }
    // Variations the supplier removed → disabled.
    foreach ($have as $sv => $cid) {
        if (isset($seen[$sv])) continue;
        $var = wc_get_product($cid);
        if ($var && $var->get_status() !== 'private') { $var->set_stock_status('outofstock'); $var->set_status('private'); $var->save(); }
    }
    kidara_pm_visibility($product);
    WC_Product_Variable::sync($product->get_id());
    wc_delete_product_transients($product->get_id());
    return $is_new ? 'new' : 'updated';
}

/**
 * Sold out → hide (draft, remembered in _pm_hidden); back in stock → publish again, but only if we hid it.
 * Products an admin keeps as draft for review are never published by this.
 */
function kidara_pm_visibility(WC_Product $p): void
{
    $id = $p->get_id();
    $in = $p->is_type('variable')
        ? (bool) array_filter($p->get_children(), fn($c) => get_post_status($c) === 'publish' && get_post_meta($c, '_stock_status', true) === 'instock')
        : $p->get_stock_status() === 'instock';
    $status = get_post_status($id);
    if (!$in && $status === 'publish') {
        update_post_meta($id, '_pm_hidden', 1);
        wp_update_post(['ID' => $id, 'post_status' => 'draft']);
    } elseif ($in && $status === 'draft' && get_post_meta($id, '_pm_hidden', true)) {
        delete_post_meta($id, '_pm_hidden');
        wp_update_post(['ID' => $id, 'post_status' => 'publish']);
    }
}

/** Mark local Parsa Mod products that are no longer in the supplier's in-stock list as out of stock. */
function kidara_pm_mark_gone(array $live): int
{
    global $wpdb;
    $rows = $wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_pm_id'");
    $live = array_flip($live);
    $n = 0;
    foreach ($rows as $r) {
        if (isset($live[(int) $r->meta_value])) continue;
        $p = wc_get_product((int) $r->post_id);
        if (!$p || $p->get_stock_status() === 'outofstock') continue;
        foreach ($p->get_children() as $cid) {
            $v = wc_get_product($cid);
            if ($v) { $v->set_stock_status('outofstock'); $v->set_status('private'); $v->save(); }
        }
        $p->set_stock_status('outofstock');
        $p->save();
        kidara_pm_visibility($p);
        $n++;
    }
    return $n;
}

/** Run for up to $seconds. Returns stats. */
function kidara_pm_run(int $seconds = 20): array
{
    if (get_transient('kidara_pm_lock')) return ['locked' => true];
    set_transient('kidara_pm_lock', 1, $seconds + 120);
    @set_time_limit($seconds + 120);
    $start = time();
    $queue = get_option('kidara_pm_queue', []);
    $stats = ['new' => 0, 'updated' => 0, 'skip' => 0, 'error' => 0];

    if (!is_array($queue) || !$queue) {
        if (time() - (int) kidara_pm_opt('last_full', 0) < 3 * HOUR_IN_SECONDS && !kidara_pm_opt('force', false)) {
            delete_transient('kidara_pm_lock');
            return ['idle' => true];
        }
        $live = kidara_pm_build_queue();
        if (!$live) { delete_transient('kidara_pm_lock'); return ['error' => 'supplier unreachable']; }
        $stats['gone'] = kidara_pm_mark_gone($live);
        $queue = $live;
        kidara_pm_set(['last_full' => time(), 'force' => false, 'queued' => count($live)]);
    }

    while ($queue && time() - $start < $seconds) {
        $id = (int) array_shift($queue);
        try {
            $r = kidara_pm_sync_product($id);
        } catch (Throwable $e) {
            $r = 'error';
            error_log("kidara_pm $id: " . $e->getMessage());
        }
        $stats[$r]++;
        update_option('kidara_pm_queue', $queue, false);
    }
    update_option('kidara_pm_queue', $queue, false);
    kidara_pm_set(['last_run' => time(), 'last_stats' => $stats, 'left' => count($queue)]);
    delete_transient('kidara_pm_lock');
    return $stats + ['left' => count($queue)];
}

// Cron: every 5 minutes, ~20 s of work.
add_filter('cron_schedules', function ($s) {
    $s['kidara_5min'] = ['interval' => 300, 'display' => 'Every 5 minutes'];
    return $s;
});
add_action('init', function () {
    if (!kidara_pm_opt('enabled', true)) { wp_clear_scheduled_hook('kidara_pm_cron'); return; }
    if (!wp_next_scheduled('kidara_pm_cron')) wp_schedule_event(time() + 60, 'kidara_5min', 'kidara_pm_cron');
});
add_action('kidara_pm_cron', function () {
    if (function_exists('wc_get_product')) kidara_pm_run(40);
});

// Admin: Tools → پارسا مد (status, markup, run now).
add_action('admin_menu', function () {
    add_management_page('پارسا مد', 'پارسا مد', 'manage_woocommerce', 'kidara-pm', 'kidara_pm_admin');
});
function kidara_pm_admin(): void
{
    if (!current_user_can('manage_woocommerce')) return;
    $msg = '';
    if (isset($_POST['kidara_pm_nonce']) && wp_verify_nonce($_POST['kidara_pm_nonce'], 'kidara_pm')) {
        if (isset($_POST['save'])) {
            kidara_pm_set([
                'markup'     => max(0, (float) ($_POST['markup'] ?? 25)),
                'new_status' => ($_POST['new_status'] ?? '') === 'publish' ? 'publish' : 'draft',
                'enabled'    => !empty($_POST['enabled']),
            ]);
            $msg = 'ذخیره شد. قیمت‌ها در دور بعدی همگام‌سازی به‌روز می‌شوند.';
        }
        if (isset($_POST['full'])) {
            delete_option('kidara_pm_queue');
            kidara_pm_set(['force' => true]);
            $r = kidara_pm_run(25);
            $msg = 'همگام‌سازی شروع شد: ' . wp_json_encode($r, JSON_UNESCAPED_UNICODE);
        }
    }
    global $wpdb;
    $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_pm_id'");
    $drafts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE m.meta_key='_pm_id' AND p.post_status='draft'");
    $fmt = fn($t) => $t ? wp_date('Y/m/d H:i', (int) $t) : '—';
    ?>
    <div class="wrap">
        <h1>محصولات پارسا مد</h1>
        <?php if ($msg) echo '<div class="notice notice-success"><p>' . esc_html($msg) . '</p></div>'; ?>
        <p>محصولات وارد شده: <b><?= $count ?></b> (پیش‌نویس: <?= $drafts ?>) · در صف: <b><?= (int) kidara_pm_opt('left', 0) ?></b> ·
            آخرین دور کامل: <?= $fmt(kidara_pm_opt('last_full')) ?> · آخرین اجرا: <?= $fmt(kidara_pm_opt('last_run')) ?></p>
        <form method="post">
            <?php wp_nonce_field('kidara_pm', 'kidara_pm_nonce'); ?>
            <table class="form-table">
                <tr><th>درصد سود</th><td><input type="number" step="0.5" min="0" name="markup" value="<?= esc_attr(kidara_pm_opt('markup', 25)) ?>"> ٪ روی قیمت پارسا مد</td></tr>
                <tr><th>وضعیت محصول جدید</th><td><select name="new_status">
                    <option value="draft" <?php selected(kidara_pm_opt('new_status', 'draft'), 'draft'); ?>>پیش‌نویس (اول بررسی کنم)</option>
                    <option value="publish" <?php selected(kidara_pm_opt('new_status', 'draft'), 'publish'); ?>>منتشر شود</option>
                </select></td></tr>
                <tr><th>همگام‌سازی خودکار</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked(kidara_pm_opt('enabled', true)); ?>> فعال (هر ۳ ساعت قیمت و موجودی)</label></td></tr>
            </table>
            <p><button class="button button-primary" name="save" value="1">ذخیره</button>
               <button class="button" name="full" value="1">همگام‌سازی همین حالا</button></p>
        </form>
    </div>
    <?php
}
