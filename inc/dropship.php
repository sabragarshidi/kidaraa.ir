<?php
/**
 * Dropship import from supplier WooCommerce stores (Store API — public, no auth).
 * Suppliers: Parsa Mod (parsamod.com), Nahal (nahalbabyshop.com, autumn/winter + Yalda only), Sepin (sepinstore.com, 30%, listed on Torob), Nini Zargol (ninizargooll.ir, 30%, listed on Torob).
 *
 * - Pulls in-stock clothing, price = supplier price + markup (default 25%, at most markup_cap = 800,000 toman), rounded up to 1,000 toman.
 * - New products get the supplier's new_status (default draft) so they are reviewed before going live.
 * - After the first import only prices, stock and new variations are synced; title/description/categories/status
 *   edited in wp-admin are kept.
 * - Short WP-cron batches per supplier (own hook, lock, queue); a full pass restarts every 3 hours.
 *   Products that disappear from that supplier's in-stock list are marked out of stock.
 * - Everything is namespaced per supplier: meta {meta}_id/_vid/_hidden/_src/_url/_synced, option {opt}, {opt}_queue,
 *   transients {opt}_lock/{opt}_cats, cron {opt}_cron. Parsa Mod keeps its original _pm_* / kidara_pm keys.
 * - The source is admin-only: products list column + filter, product edit box, order line items, orders list column.
 * - Manual: Tools → «پارسا مد» / «نهال», or `wp eval 'kidara_ds_run("nh", 300);'`.
 */
if (!defined('ABSPATH')) exit;

function kidara_suppliers(): array
{
    return [
        'pm' => [
            'name'       => 'پارسا مد',
            'host'       => 'https://parsamod.com',
            'opt'        => 'kidara_pm',
            'meta'       => '_pm',
            'admin'      => 'kidara-pm',
            // Queue = in-stock products in these categories. 32/30 girls winter/summer, 1678 girls trousers; 33/29 boys.
            'queue_cats' => [32, 30, 1678, 33, 29],
            'gender'     => [32 => 'girls', 30 => 'girls', 1678 => 'girls', 33 => 'boys', 29 => 'boys'],
            'leaf_roots' => [32, 30, 1678, 33, 29],
            'deepest'    => false,
            'skip'       => [881, 1649, 1663, 1672, 1718, 1656],   // accessories, bags
            'winter_cats'=> [20, 32, 33],
            'all_winter' => false,
            'tag_cats'   => [],
            'max_images' => 8,
        ],
        'nh' => [
            'name'       => 'نهال',
            'host'       => 'https://nahalbabyshop.com',
            'opt'        => 'kidara_nh',
            'meta'       => '_nh',
            'admin'      => 'kidara-nh',
            // 287 پوشاک پاییز-زمستانه, 868/883 boys/girls autumn-winter collections, 304 لباس شب یلدا.
            'queue_cats' => [287, 868, 883, 304],
            'gender'     => [883 => 'girls', 884 => 'girls', 274 => 'girls', 868 => 'boys', 876 => 'boys', 289 => 'boys'],
            'leaf_roots' => [883, 868],
            'deepest'    => true,
            // shoes, bags, accessories, glasses, socks/underwear
            'skip'       => [453, 454, 522, 515, 676, 735, 732, 737, 745, 277, 623, 621, 512, 535, 636, 748],
            'winter_cats'=> [],
            'all_winter' => true,
            'tag_cats'   => [],                             // Yalda tag dropped 2026-12-24 (campaign over)
            'max_images' => 4,
            'size_page'  => true,                           // size chart lives on the product page (sante table), not in the API
        ],
        'sp' => [
            'name'       => 'سپین',
            'host'       => 'https://www.sepinstore.com',
            'opt'        => 'kidara_sp',
            'meta'       => '_sp',
            'admin'      => 'kidara-sp',
            // 7 boys, 8 girls, 87 baby (to 2 yrs), 89 swimwear/hats/socks. 86 = women → never.
            'queue_cats' => [7, 8, 87, 89],
            'gender'     => [7 => 'boys', 8 => 'girls', 87 => 'baby', 89 => 'accessories'],
            'leaf_roots' => [7, 8, 87, 89],
            'deepest'    => false,
            'skip'       => [86],
            'winter_cats'=> [380, 381],
            'all_winter' => false,
            'tag_cats'   => [],
            'max_images' => 4,
            'markup'     => 25,                             // defaults until saved in Tools → «سپین»
            'markup_cap' => 800000,
            'new_status' => 'publish',
            'torob'      => true,                           // new imports are listed on Torob (see inc/torob-visibility.php)
        ],
        'nz' => [
            'name'       => 'نی نی زرگل',
            'host'       => 'https://ninizargooll.ir',
            'opt'        => 'kidara_nz',
            'meta'       => '_nz',
            'admin'      => 'kidara-nz',
            // 1754 = لباس root: every clothing sub-category lives under it (mostly baby clothes; no gender split).
            'queue_cats' => [1754],
            'gender'     => [1754 => 'baby'],
            'leaf_roots' => [1754],
            'deepest'    => true,
            'skip'       => [1812],                         // کفش (shoes)
            'winter_cats'=> [934, 2004],                    // کاپشن, پافر
            'all_winter' => false,
            'tag_cats'   => [],
            'max_images' => 4,
            'markup'     => 30,                             // defaults until saved in Tools → «نی نی زرگل»
            'markup_cap' => 800000,
            'new_status' => 'publish',
            'torob'      => true,                           // new imports are listed on Torob (see inc/torob-visibility.php)
            'clean_watermark' => true,                      // templated photos carry the supplier logo (top-left) + domain (bottom): cover/crop them off
        ],
    ];
}
function kidara_supplier(string $s): array { return kidara_suppliers()[$s]; }

function kidara_ds_opt(string $s, string $k, $def = null)
{
    $o = get_option(kidara_supplier($s)['opt'], []);
    if (is_array($o) && array_key_exists($k, $o)) return $o[$k];
    return kidara_supplier($s)[$k] ?? $def;             // per-supplier default from kidara_suppliers()
}
function kidara_ds_set(string $s, array $kv): void
{
    $key = kidara_supplier($s)['opt'];
    $o = get_option($key, []);
    update_option($key, array_merge(is_array($o) ? $o : [], $kv), false);
}
function kidara_ds_api(string $s): string { return kidara_supplier($s)['host'] . '/wp-json/wc/store/v1/products'; }

function kidara_ds_get(string $url)
{
    for ($try = 0; $try < 3; $try++) {                     // supplier APIs are slow / flaky: retry before giving up
        if ($try) sleep(2 * $try);
        $r = wp_remote_get($url, ['timeout' => 40, 'user-agent' => 'Mozilla/5.0 (KidaraSync; +https://kidaraa.ir)']);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) continue;
        $d = json_decode(wp_remote_retrieve_body($r), true);
        if (is_array($d)) return $d;
    }
    return null;
}

function kidara_ds_price(string $s, $v): int
{
    $v = (int) $v;
    if ($v <= 0) return 0;
    $m = (float) kidara_ds_opt($s, 'markup', 25);
    $cap = (int) kidara_ds_opt($s, 'markup_cap', 800000);   // toman; 0 = no cap
    $add = $v * $m / 100;
    if ($cap > 0) $add = min($add, $cap);
    return (int) (ceil(($v + $add) / 1000) * 1000);
}

/** Supplier product ids that are in stock in the queue categories, clothes only. */
function kidara_ds_build_queue(string $s): array
{
    $c = kidara_supplier($s);
    $ids = [];
    foreach ($c['queue_cats'] as $cat) {
        for ($page = 1; $page < 50; $page++) {
            $d = kidara_ds_get(kidara_ds_api($s) . "?category=$cat&stock_status=instock&per_page=100&page=$page");
            if ($d === null) return [];                     // supplier unreachable: don't treat as "all sold out"
            foreach ($d as $p) {
                $cats = array_map(fn($x) => (int) $x['id'], $p['categories'] ?? []);
                if (array_intersect($cats, $c['skip'])) continue;
                $ids[(int) $p['id']] = true;
            }
            if (count($d) < 100) break;
        }
    }
    return array_keys($ids);
}

/** Supplier category tree id → [parent, name], all pages, cached a day. */
function kidara_ds_cat_tree(string $s): array
{
    $tk = kidara_supplier($s)['opt'] . '_cats';
    $all = get_transient($tk);
    if (is_array($all) && $all) return $all;
    $all = [];
    for ($page = 1; $page < 20; $page++) {
        $d = kidara_ds_get(kidara_supplier($s)['host'] . "/wp-json/wc/store/v1/products/categories?per_page=100&page=$page");
        if (!$d) break;
        foreach ($d as $x) $all[(int) $x['id']] = ['parent' => (int) $x['parent'], 'name' => html_entity_decode($x['name'])];
        if (count($d) < 100) break;
    }
    if ($all) set_transient($tk, $all, DAY_IN_SECONDS);
    return $all;
}

/** Find or create the Kidara sub-category «$name» under girls/boys. */
function kidara_ds_cat(string $gender, string $name): int
{
    $parent = get_term_by('slug', $gender, 'product_cat');
    if (!$parent && $gender === 'accessories') {            // top-level home for swimwear / hats / socks
        $t = wp_insert_term('مایو، کلاه و جوراب', 'product_cat', ['slug' => 'accessories']);
        $parent = is_wp_error($t) ? null : get_term((int) $t['term_id'], 'product_cat');
    }
    if (!$parent) return 0;
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    foreach (get_terms(['taxonomy' => 'product_cat', 'parent' => $parent->term_id, 'hide_empty' => false]) as $t) {
        if (trim($t->name) === $name) return (int) $t->term_id;
    }
    $t = wp_insert_term($name, 'product_cat', ['parent' => $parent->term_id]);
    return is_wp_error($t) ? (int) ($t->get_error_data('term_exists') ?: 0) : (int) $t['term_id'];
}

/** «ست راحتی و منزلی پاییزه و زمستانه دخترانه» → «ست راحتی و منزلی». */
function kidara_ds_short_cat(string $name): string
{
    $n = preg_replace('/\s*(پاییزه و زمستانه|پاییز و زمستانه|پاییزه|زمستانه)\s*/u', ' ', $name);
    $n = trim(preg_replace('/\s*(دخترانه|پسرانه)\s*$/u', '', $n));
    $n = trim(preg_replace('/\s+/u', ' ', $n));
    return $n !== '' ? $n : $name;
}

/** Walk up from $id; return the first ancestor-or-self that is in $roots, else 0. */
function kidara_ds_root(array $all, int $id, array $roots): int
{
    for ($i = 0; $i < 8 && $id; $i++) {
        if (in_array($id, $roots, true)) return $id;
        $id = $all[$id]['parent'] ?? 0;
    }
    return 0;
}

/** Supplier categories → Kidara category ids. Empty = no gender found (product is skipped). */
function kidara_ds_map_cats(string $s, array $p): array
{
    $c = kidara_supplier($s);
    $all = kidara_ds_cat_tree($s);
    $ids = array_map(fn($x) => (int) $x['id'], $p['categories'] ?? []);
    $groots = array_keys($c['gender']);

    if (!$c['deepest']) {                                   // Parsa Mod: every category under a gender root
        $out = [];
        foreach ($ids as $id) {
            $root = kidara_ds_root($all, $id, $groots);
            if (!$root) continue;
            $gender = $c['gender'][$root];
            if ($id === $root) { $g = get_term_by('slug', $gender, 'product_cat'); if ($g) $out[$g->term_id] = true; continue; }
            $cid = kidara_ds_cat($gender, $all[$id]['name'] ?? '');
            if ($cid) $out[$cid] = true;
        }
        return array_keys($out);
    }

    // Genders from any category; fallback: the product name.
    $genders = [];
    foreach ($ids as $id) { $r = kidara_ds_root($all, $id, $groots); if ($r) $genders[$c['gender'][$r]] = true; }
    if (!$genders) {
        $nm = html_entity_decode($p['name'] ?? '');
        if (preg_match('/دخترانه/u', $nm)) $genders['girls'] = true;
        if (preg_match('/پسرانه/u', $nm)) $genders['boys'] = true;
    }
    if (!$genders) return [];
    // Leaves: deepest categories inside the collection roots (not an ancestor of another of the product's categories).
    $in = array_values(array_filter($ids, fn($id) => !in_array($id, $c['leaf_roots'], true) && kidara_ds_root($all, $id, $c['leaf_roots'])));
    $leaves = array_filter($in, function ($id) use ($in, $all) {
        foreach ($in as $o) {
            if ($o === $id) continue;
            for ($x = $all[$o]['parent'] ?? 0, $i = 0; $x && $i < 8; $x = $all[$x]['parent'] ?? 0, $i++) if ($x === $id) return false;
        }
        return true;
    });
    $out = [];
    foreach ($leaves as $id) {
        $gender = $c['gender'][kidara_ds_root($all, $id, $c['leaf_roots'])] ?? '';
        if (!$gender || !isset($genders[$gender])) continue;
        $cid = kidara_ds_cat($gender, kidara_ds_short_cat($all[$id]['name'] ?? ''));
        if ($cid) $out[$cid] = true;
    }
    foreach (array_keys($genders) as $gender) {             // gender only when no leaf landed there
        $g = get_term_by('slug', $gender, 'product_cat');
        if (!$g) continue;
        $has = false;
        foreach (array_keys($out) as $cid) if ((int) wp_get_term_taxonomy_parent_id($cid, 'product_cat') === (int) $g->term_id) $has = true;
        if (!$has) $out[$g->term_id] = true;
    }
    return array_keys($out);
}

/**
 * Strip a supplier's burned-in watermark from a downloaded JPEG, in place.
 * Nini Zargol's templated photos are square and carry its logo sticker at the top-left and
 * «www.NiniZarGooll.ir» across the bottom; clean supplier photos are non-square and untouched.
 * Top-left: mirrored copy of the top-right corner (usually plain background) covers the sticker.
 * Bottom: crop the last 15%, where the domain text sits. Returns true when the file was rewritten.
 */
function kidara_ds_clean_watermark(string $path): bool
{
    if (!extension_loaded('gd') || !function_exists('imageflip')) return false;
    $info = @getimagesize($path);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) return false;
    $w = (int) $info[0];
    $h = (int) $info[1];
    if ($w < 300 || $h < 300 || abs($w / max($h, 1) - 1) > 0.03) return false;   // only the square templated photos
    if (function_exists('exif_read_data')) {
        $ex = @exif_read_data($path);
        if ($ex && !empty($ex['Orientation']) && (int) $ex['Orientation'] !== 1) return false;   // GD would drop the rotation
    }
    $im = @imagecreatefromstring((string) @file_get_contents($path));
    if (!$im) return false;
    $lw = (int) round($w * 0.23);
    $lh = (int) round($h * 0.15);
    $lx = (int) round($w * 0.01);
    $ly = (int) round($h * 0.01);
    $patch = imagecreatetruecolor($lw, $lh);
    imagecopy($patch, $im, 0, 0, $w - $lx - $lw, $ly, $lw, $lh);
    imageflip($patch, IMG_FLIP_HORIZONTAL);
    $orig = imagecreatetruecolor($w, $h);
    imagecopy($orig, $im, 0, 0, 0, 0, $w, $h);
    imagecopy($im, $patch, $lx, $ly, 0, 0, $lw, $lh);
    // Feather the patch edges back into the original so the seam disappears on flat backgrounds.
    $f = 14;
    for ($d = 0; $d < $f; $d++) {
        $pct = (int) round(100 * (1 - $d / $f));
        imagecopymerge($im, $orig, $lx + $d, $ly, $lx + $d, $ly, 1, $lh, $pct);                     // left
        imagecopymerge($im, $orig, $lx + $lw - 1 - $d, $ly, $lx + $lw - 1 - $d, $ly, 1, $lh, $pct); // right
        imagecopymerge($im, $orig, $lx, $ly + $d, $lx, $ly + $d, $lw, 1, $pct);                     // top
        imagecopymerge($im, $orig, $lx, $ly + $lh - 1 - $d, $lx, $ly + $lh - 1 - $d, $lw, 1, $pct); // bottom
    }
    $nh = (int) round($h * 0.85);
    $out = imagecreatetruecolor($w, $nh);
    imagecopy($out, $im, 0, 0, 0, 0, $w, $nh);
    return imagejpeg($out, $path, 88);
}

/** Sideload a supplier image once (deduped by source URL), saved under a neutral file name. */
function kidara_ds_attach(string $s, string $src, int $post_id): int
{
    global $wpdb;
    $mk = kidara_supplier($s)['meta'] . '_src';
    $src = esc_url_raw($src);
    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value=%s LIMIT 1", $mk, $src));
    if ($id) return $id;
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $tmp = download_url($src, 30);
    if (is_wp_error($tmp)) return 0;
    $clean = !empty(kidara_supplier($s)['clean_watermark']);
    if ($clean) kidara_ds_clean_watermark($tmp);
    $ext = strtolower(pathinfo(parse_url($src, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) ?: 'jpg';
    $file = ['name' => 'kidara-' . $post_id . '-' . substr(md5($src), 0, 8) . '.' . $ext, 'tmp_name' => $tmp];
    $id = media_handle_sideload($file, $post_id);
    if (is_wp_error($id)) { @unlink($tmp); return 0; }
    update_post_meta($id, $mk, $src);
    if ($clean) update_post_meta($id, kidara_supplier($s)['meta'] . '_clean', 1);
    return (int) $id;
}

/** kidara_ds_attach, but at most 30 new downloads per request (backfills must not stall a sync run); 0 = try next run. */
function kidara_ds_attach_capped(string $s, string $src, int $post_id): int
{
    static $downloads = 0;
    global $wpdb;
    $have = (int) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value=%s LIMIT 1", kidara_supplier($s)['meta'] . '_src', esc_url_raw($src)));
    if ($have) return $have;
    if ($downloads >= 30) return 0;
    $downloads++;
    return kidara_ds_attach($s, $src, $post_id);
}

/** Supplier text: Sepin writes it in short_description only, others in description; both → joined. */
function kidara_ds_raw_desc(array $p): string
{
    $d = trim((string) ($p['description'] ?? ''));
    $s = trim((string) ($p['short_description'] ?? ''));
    if ($s === '' || $s === $d) return $d;
    return $d === '' ? $s : $s . "\n" . $d;
}

function kidara_ds_clean_desc(string $html): string
{
    $html = preg_replace_callback('#<pre[^>]*>(.*?)</pre>#su', fn($m) => wpautop(trim($m[1])), $html);
    $html = preg_replace('#<a\b[^>]*>(.*?)</a>#su', '$1', $html);          // no links back to the supplier
    $html = kidara_ds_strip_supplier($html);
    return wp_kses_post(kidara_ds_md_to_html(trim($html)));
}

/** Drop the supplier's own branding from a description: lines naming Sepin / Nini Zargol / Instagram, its logo images, Nini Zargol's shipping lines, empty paragraphs. */
function kidara_ds_strip_supplier(string $html): string
{
    $brand = '(سپین|sepin|نی\s*نی زرگل|نینی زرگل|ninizargooll|اینستاگرام|اینستگرام|instagram)';
    $html = preg_replace('#<img\b[^>]*' . $brand . '[^>]*>#iu', '', $html);
    $html = preg_replace('#<(p|li|h[1-6])\b[^>]*>(?:(?!</\1>).)*' . $brand . '(?:(?!</\1>).)*</\1>#isu', '', $html);
    // plain-text lines only — never across tags (single-line HTML would otherwise lose the whole description)
    $html = preg_replace('#(^|>|<br\s*/?>)[^<>\n]*' . $brand . '[^<>\n]*(?=<|$)#imu', '$1', $html);
    // Nini Zargol's two stock shipping sentences (its origin + its shipping fee are not ours) — exact sentences only.
    $html = preg_replace('/📦?\s*ارسال تمام بسته ها از اصفهان با پست پیشتاز انجام می شود/u', '', $html);
    $html = preg_replace('/🚀?\s*ارسال به سراسر کشور\s*\(هزینه ارسال فقط [^)]*\)/u', '', $html);
    $html = preg_replace('#<p\b[^>]*>(?:\s|&nbsp;|\x{00a0}|<br\s*/?>)*</p>#iu', '', $html);
    return trim(preg_replace("#\n{3,}#", "\n\n", $html));
}

/**
 * Nahal pastes AI-written Markdown into its descriptions («### **عنوان:**», «* **x:** y», «| a | b |», «---»), which shows
 * as raw symbols. Turn it into real HTML: h3 / ul / ol / table / p + strong. Drops the «عنوان سئو» section and the
 * «مقدمه …» heading (its text stays as the intro). Descriptions without Markdown are returned untouched.
 */
function kidara_ds_md_to_html(string $html): string
{
    if (!preg_match('/(^|>|\n)\s*(#{2,6}\s|\*\s|\|.+\|)|\*\*[^*\n]+\*\*/u', $html)) return $html;
    $t = preg_replace(['#<br\s*/?>\s*#i', '#</p>|</div>|</h\d>|</li>#i'], ["\n", "\n\n"], $html);
    $t = html_entity_decode(wp_strip_all_tags($t, false), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $inline = function (string $x): string {
        $x = esc_html(trim($x));
        $x = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $x);
        return trim(str_replace('**', '', $x));
    };
    $out = []; $para = []; $list = null; $items = []; $rows = []; $skip = false;
    $flush = function () use (&$out, &$para, &$list, &$items, &$rows, $inline) {
        if ($para) { $out[] = '<p>' . implode('<br>', array_map($inline, $para)) . '</p>'; $para = []; }
        if ($items) { $out[] = "<$list>" . implode('', array_map(fn($i) => '<li>' . $inline($i) . '</li>', $items)) . "</$list>"; $items = []; $list = null; }
        if ($rows) {
            $h = array_shift($rows);
            $tb = '<table><thead><tr>' . implode('', array_map(fn($c) => '<th>' . $inline($c) . '</th>', $h)) . '</tr></thead><tbody>';
            foreach ($rows as $r) $tb .= '<tr>' . implode('', array_map(fn($c) => '<td>' . $inline($c) . '</td>', $r)) . '</tr>';
            $out[] = $tb . '</tbody></table>'; $rows = [];
        }
    };
    foreach (preg_split('/\R/u', $t) as $ln) {
        $ln = trim($ln);
        if ($ln === '' || preg_match('/^(?:[-—–_=\s]+|\*{3,})$/u', $ln)) { $flush(); continue; }
        if (preg_match('/^#{1,6}\s*(.+)$/u', $ln, $m)) {
            $flush();
            $h = trim(preg_replace(['/\*\*/u', '/\s*\([A-Za-z][^)]*\)/u', '/[:：]\s*$/u'], '', $m[1]));
            $skip = (bool) preg_match('/سئو|SEO/iu', $h);
            if (!$skip && $h !== '' && !preg_match('/^مقدمه/u', $h)) $out[] = '<h3>' . $inline($h) . '</h3>';
            continue;
        }
        if ($skip) continue;
        if (preg_match('/^\|(.+)\|$/u', $ln, $m)) {
            if ($para || $items) $flush();
            $cells = array_map('trim', explode('|', $m[1]));
            if (!preg_match('/^[\s:\-—–|]+$/u', $m[1])) $rows[] = $cells;
            continue;
        }
        if ($rows) $flush();
        if (preg_match('/^[*•\-]\s+(.+)$/u', $ln, $m) || preg_match('/^[0-9۰-۹]+[.)]\s*(.+)$/u', $ln, $m)) {
            $kind = preg_match('/^[*•\-]/u', $ln) ? 'ul' : 'ol';
            if ($para || ($list && $list !== $kind)) $flush();
            $list = $kind; $items[] = $m[1];
            continue;
        }
        if ($items) $flush();
        $para[] = $ln;
    }
    $flush();
    return implode("\n", $out);
}

/** Supplier stock count from the Store API («add_to_cart.maximum»; 9999 = not tracked) → null when unknown/unlimited. */
function kidara_ds_stock_qty(array $item): ?int
{
    $max = (int) ($item['add_to_cart']['maximum'] ?? 0);
    if ($max <= 0 || $max >= 9999) return null;
    return $max;
}

/** Sold out regardless of a tracked count (set_stock_status alone is ignored while manage_stock is on). */
function kidara_ds_soldout(WC_Product $p): void
{
    $p->set_manage_stock(false);
    $p->set_stock_status('outofstock');
}

/** Mirror the supplier's stock: a real count when the supplier tracks one (so nobody can buy 3 of the last 1), else unlimited. */
function kidara_ds_apply_stock(WC_Product $p, array $item, bool $in): void
{
    $qty = $in ? kidara_ds_stock_qty($item) : null;
    if ($qty) {
        $p->set_manage_stock(true);
        $p->set_stock_quantity($qty);
        $p->set_backorders('no');
    } else {
        $p->set_manage_stock(false);
        $p->set_stock_status($in ? 'instock' : 'outofstock');
    }
}

/** «طرح 2» / «طرح دو سایز1» → «طرح2» / «طرحدو»; '' when the variation has no design. */
function kidara_ds_design_key(array $attrs): string
{
    foreach ($attrs as $val) {
        if (preg_match('/طرح\s*[^\s,]+/u', (string) $val, $m)) return preg_replace('/\s+/u', '', $m[0]);
    }
    return '';
}

/**
 * Designs whose supplier photo is missing or shared with another design → the buyer can't see what they'd get.
 * Only when the product has 2+ designs. Returns [designKey => true].
 */
function kidara_ds_ambiguous_designs(array $vars, array $parsed): array
{
    $srcs = [];
    foreach ($vars as $v) {
        $d = kidara_ds_design_key($parsed[(int) $v['id']] ?? []);
        if ($d === '') continue;
        $src = (string) ($v['images'][0]['src'] ?? '');
        $srcs[$d][$src] = true;
    }
    if (count($srcs) < 2) return [];
    $users = [];
    foreach ($srcs as $d => $set) foreach ($set as $src => $_) $users[$src][$d] = true;
    $amb = [];
    foreach ($srcs as $d => $set) {
        foreach ($set as $src => $_) {
            if ($src === '' || count($users[$src]) > 1) { $amb[$d] = true; break; }
        }
    }
    return $amb;
}

/** "سایز: 55, رنگ: کالباسی" → ['سایز' => '55', 'رنگ' => 'کالباسی'] */
function kidara_ds_parse_variation($v): array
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
    $out = array_filter($out, fn($x) => $x !== '');
    foreach ($out as $k => $val) $out[$k] = kidara_ds_norm_val((string) $k, $val);
    return $out;
}

/** Size labels: «45{3-5 سال}», «50 {5-7سال}» → «45 (3 تا 5 سال)» (braces garble in RTL, spacing varies by supplier). */
function kidara_ds_norm_val(string $k, string $v): string
{
    if (!preg_match('/سایز|size/iu', $k)) return $v;
    $v = trim(preg_replace('/\s+/u', ' ', strtr($v, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9'])));
    if (preg_match('/^(.*?)\s*[{(\[]\s*([\d.\/]+)\s*[-–]\s*([\d.\/]+)\s*(سال|ماه)\s*[})\]]$/u', $v, $m)) {
        return trim($m[1]) . ' (' . $m[2] . ' تا ' . $m[3] . ' ' . $m[4] . ')';
    }
    return trim(strtr($v, ['{' => ' (', '}' => ')']));
}

/** Size chart table from a supplier product page («sante-styled-table»: سایز | قد | پهنا | …). */
function kidara_ds_size_table(string $html): ?array
{
    $i = strpos($html, 'sante-styled-table');
    if ($i === false) return null;
    $j = strpos($html, '</table>', $i);
    $blk = substr($html, $i, $j === false ? 20000 : $j - $i);
    $grid = [];
    foreach (preg_split('#<tr[^>]*>#i', $blk) as $tr) {
        if (!preg_match_all('#<t[dh][^>]*>(.*?)(?=<t[dh]|</tr|</table|$)#si', $tr, $m)) continue;
        $cells = array_map(fn($c) => trim(html_entity_decode(wp_strip_all_tags($c), ENT_QUOTES, 'UTF-8')), $m[1]);
        if (array_filter($cells, 'strlen')) $grid[] = $cells;
    }
    $head = null; $rows = [];
    foreach ($grid as $cells) {
        if ($head === null) {
            if (!preg_match('/سایز/u', $cells[0])) continue;
            // Sets repeat columns per garment («قدکت پهنا آستین قدبلوز پهنا آستین»): name each by its part.
            $cols = array_slice($cells, 1);
            $dup = count(array_filter($cols, 'strlen')) !== count(array_unique(array_filter($cols, 'strlen')));
            $part = '';
            foreach ($cols as $k => $col) {
                if (preg_match('/^قد\s*(\S.*)$/u', $col, $pm)) { $part = trim($pm[1]); $cols[$k] = 'قد ' . $part; }
                elseif ($dup && $part !== '' && $col !== '') $cols[$k] = $col . ' ' . $part;
            }
            $head = array_merge([$cells[0]], $cols);
            continue;
        }
        if (count($cells) < 2 || $cells[0] === '') continue;
        $vals = [];
        foreach (array_slice($head, 1) as $k => $col) if ($col !== '' && ($cells[$k + 1] ?? '') !== '') $vals[$col] = $cells[$k + 1];
        if ($vals) $rows[$cells[0]] = $vals;
    }
    if (!$head || !$rows) return null;
    return ['cols' => array_values(array_filter(array_slice($head, 1), 'strlen')), 'rows' => $rows];
}

/** Leading number of a size value for sorting («قد42» → 42, «45 (3 تا 5 سال)» → 45); non-numeric last. */
function kidara_ds_size_num(string $v): float
{
    return preg_match('/(\d+(?:\.\d+)?)/u', $v, $m) ? (float) $m[1] : 9999;
}

/**
 * Supplier products the owner trashed/deleted are blocked from re-import (option kidara_ds_blocked = [s => [sid => 1]]).
 * Restoring from trash unblocks.
 */
function kidara_ds_blocked(string $s, int $sid): bool
{
    $b = get_option('kidara_ds_blocked', []);
    return !empty($b[$s][$sid]);
}

function kidara_ds_block_post(int $post_id, bool $block): void
{
    if (get_post_type($post_id) !== 'product') return;
    $b = get_option('kidara_ds_blocked', []);
    $changed = false;
    foreach (kidara_suppliers() as $s => $c) {
        $sid = (int) get_post_meta($post_id, $c['meta'] . '_id', true);
        if (!$sid) continue;
        if ($block) $b[$s][$sid] = 1; else unset($b[$s][$sid]);
        $changed = true;
    }
    if ($changed) update_option('kidara_ds_blocked', $b, false);
}
add_action('wp_trash_post', fn($id) => kidara_ds_block_post((int) $id, true));
add_action('before_delete_post', fn($id) => kidara_ds_block_post((int) $id, true));
add_action('untrashed_post', fn($id) => kidara_ds_block_post((int) $id, false));

/** Import or update one supplier product. Returns 'new'|'updated'|'skip'|'error'. */
function kidara_ds_sync_product(string $s, int $sid): string
{
    global $wpdb;
    $c = kidara_supplier($s);
    $M = $c['meta'];
    if (kidara_ds_blocked($s, $sid)) return 'skip';   // deleted by the shop owner → never re-import
    $p = kidara_ds_get(kidara_ds_api($s) . '/' . $sid);
    if (!$p || empty($p['id'])) return 'error';
    $cats = array_map(fn($x) => (int) $x['id'], $p['categories'] ?? []);
    if (array_intersect($cats, $c['skip'])) return 'skip';

    $vars = [];
    if (($p['type'] ?? '') === 'variable') {
        $vars = kidara_ds_get(kidara_ds_api($s) . "?type=variation&parent=$sid&per_page=100");
        if (!is_array($vars)) return 'error';               // fetch failed: never read that as «sold out»
    }

    $local = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'product' AND p.post_status <> 'trash' LIMIT 1", $M . '_id', (string) $sid));
    $is_new = !$local;

    if ($vars) {
        $product = $is_new ? new WC_Product_Variable() : wc_get_product($local);
        if (!$product || !$product->is_type('variable')) return 'error';
    } else {
        $product = $is_new ? new WC_Product_Simple() : wc_get_product($local);
        if (!$product) return 'error';
    }

    // Designs («طرح 1/2/3») are told apart only by labels written on the supplier's photos → keep every photo.
    $all_imgs = (bool) array_filter($vars, fn($v) => preg_match('/طرح/u', is_string($v['variation'] ?? '') ? $v['variation'] : wp_json_encode($v['variation'] ?? '', JSON_UNESCAPED_UNICODE)));

    if ($is_new) {
        $cat_ids = kidara_ds_map_cats($s, $p);
        if (!$cat_ids) return 'skip';                       // no girls/boys home for it
        if ($vars && !array_filter($vars, fn($v) => !empty($v['is_in_stock']) && (int) ($v['prices']['price'] ?? 0) > 0)) return 'skip';
        if (!$vars && (($p['type'] ?? '') === 'variable' || (int) ($p['prices']['price'] ?? 0) <= 0)) return 'skip';   // no price → not sold
        $product->set_name(html_entity_decode($p['name']));
        $product->set_status(kidara_ds_opt($s, 'new_status', 'draft'));
        $product->set_description(kidara_ds_clean_desc(kidara_ds_raw_desc($p)));
        $product->set_short_description('');
        $product->set_category_ids($cat_ids);
        $product->update_meta_data($M . '_id', (string) $sid);
        $product->update_meta_data($M . '_url', esc_url_raw($p['permalink'] ?? ''));
        if (!empty($c['torob'])) $product->update_meta_data('_kd_torob', '1');
        $product->save();
        $img = [];
        foreach (array_slice($p['images'] ?? [], 0, $all_imgs ? 12 : $c['max_images']) as $im) {
            $aid = kidara_ds_attach($s, $im['src'], $product->get_id());
            if ($aid) $img[] = $aid;
        }
        if ($img) {
            $product->set_image_id(array_shift($img));
            $product->set_gallery_image_ids($img);
        }
    }
    if (!$is_new && $all_imgs && !$product->get_meta($M . '_imgs_all') && count($p['images'] ?? []) > 1) {   // backfill older imports
        $ids = [];
        foreach (array_slice($p['images'], 0, 12) as $im) {
            $aid = kidara_ds_attach($s, $im['src'], $product->get_id());
            if ($aid && !in_array($aid, $ids, true)) $ids[] = $aid;
        }
        if ($ids) {
            $main = (int) $product->get_image_id() ?: array_shift($ids);
            $product->set_image_id($main);
            $product->set_gallery_image_ids(array_values(array_diff($ids, [$main])));
            $product->update_meta_data($M . '_imgs_all', 1);
        }
    }
    if ($is_new && $all_imgs) $product->update_meta_data($M . '_imgs_all', 1);
    $product->update_meta_data($M . '_synced', time());
    // Size chart from the supplier page: once, then weekly (pages are heavy).
    if (!empty($c['size_page']) && !empty($p['permalink']) && time() - (int) $product->get_meta($M . '_size_at') > WEEK_IN_SECONDS) {
        $r = wp_remote_get($p['permalink'], ['timeout' => 40, 'user-agent' => 'Mozilla/5.0 (KidaraSync; +https://kidaraa.ir)']);
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
            $t = kidara_ds_size_table(wp_remote_retrieve_body($r));
            if ($t) $product->update_meta_data('_kd_size_table', $t); else $product->delete_meta_data('_kd_size_table');
            $product->update_meta_data($M . '_size_at', time());
        }
    }
    // Home «پاییز و زمستان» section reads the autumn-winter tag.
    if ($c['all_winter'] || array_intersect($cats, $c['winter_cats'])) {
        if (!term_exists('autumn-winter', 'product_tag')) wp_insert_term('پاییز و زمستان', 'product_tag', ['slug' => 'autumn-winter']);
        wp_set_object_terms($product->get_id(), 'autumn-winter', 'product_tag', true);
    }
    foreach ($c['tag_cats'] as $tc => [$slug, $label]) {
        if (!in_array($tc, $cats, true)) continue;
        if (!term_exists($slug, 'product_tag')) wp_insert_term($label, 'product_tag', ['slug' => $slug]);
        wp_set_object_terms($product->get_id(), $slug, 'product_tag', true);
    }

    if (!$vars && !$is_new && $product->is_type('variable')) {   // supplier dropped every variation → sold out
        foreach ($product->get_children() as $cid) {
            $v = wc_get_product($cid);
            if ($v && $v->get_status() !== 'private') { kidara_ds_soldout($v); $v->set_status('private'); $v->save(); }
        }
        kidara_ds_soldout($product);
        $product->save();
        kidara_ds_visibility($s, $product);
        return 'updated';
    }
    if (!$vars) {
        $reg = kidara_ds_price($s, $p['prices']['regular_price'] ?? 0);
        $sale = kidara_ds_price($s, $p['prices']['sale_price'] ?? 0);
        $product->set_regular_price((string) $reg);
        $product->set_sale_price($sale && $sale < $reg ? (string) $sale : '');
        kidara_ds_apply_stock($product, $p, !empty($p['is_in_stock']) && $reg);
        $product->save();
        kidara_ds_visibility($s, $product);
        return $is_new ? 'new' : 'updated';
    }

    // Attributes (local, non-taxonomy) from all variations, keeping the supplier's order.
    $parsed = [];
    $opts = [];
    foreach ($vars as $v) $parsed[(int) $v['id']] = kidara_ds_parse_variation($v['variation'] ?? '');
    // Designs the customer can't tell apart (no own photo) are not offered; if none can be told apart the product goes draft.
    $amb = kidara_ds_ambiguous_designs($vars, $parsed);
    if ($amb) $product->update_meta_data('_kd_design_amb', implode('، ', array_keys($amb))); else $product->delete_meta_data('_kd_design_amb');
    foreach ($vars as $v) {
        $a = $parsed[(int) $v['id']];
        if (empty($v['is_in_stock'])) continue;             // sold-out sizes/colours are not offered
        if (isset($amb[kidara_ds_design_key($a)])) continue;
        foreach ($a as $k => $val) $opts[$k][$val] = true;
    }
    if (!$opts) {                                           // nothing left to sell
        if (!$is_new) {
            foreach ($product->get_children() as $cid) {
                $cv = wc_get_product($cid);
                if ($cv && $cv->get_status() !== 'private') { kidara_ds_soldout($cv); $cv->set_status('private'); $cv->save(); }
            }
            kidara_ds_soldout($product); $product->save(); kidara_ds_visibility($s, $product);
        }
        else wp_delete_post($product->get_id(), true);
        return $is_new ? 'skip' : 'updated';
    }
    $order = array_map(fn($a) => $a['name'], $p['attributes'] ?? []);
    uksort($opts, fn($a, $b) => (array_search($a, $order) === false ? 99 : array_search($a, $order)) <=> (array_search($b, $order) === false ? 99 : array_search($b, $order)));
    $attrs = [];
    $pos = 0;
    foreach ($opts as $name => $set) {
        $vals = array_map('strval', array_keys($set));
        if (preg_match('/سایز|size/iu', $name)) usort($vals, fn($a, $b) => kidara_ds_size_num($a) <=> kidara_ds_size_num($b) ?: strcmp($a, $b));
        $at = new WC_Product_Attribute();
        $at->set_name($name);
        $at->set_options($vals);
        $at->set_position($pos++);
        $at->set_visible(true);
        $at->set_variation(true);
        $attrs[] = $at;
    }
    foreach ($product->get_attributes() as $old) {          // keep non-variation attributes an admin added
        if (!$old->get_variation()) $attrs[] = $old;
    }
    $product->set_attributes($attrs);
    $product->save();

    $have = [];
    foreach ($product->get_children() as $cid) {
        $sv = (int) get_post_meta($cid, $M . '_vid', true);
        if ($sv) $have[$sv] = $cid;
    }
    $seen = []; $var_imgs = [];
    foreach ($vars as $v) {
        $vid = (int) $v['id'];
        $seen[$vid] = true;
        $var = isset($have[$vid]) ? wc_get_product($have[$vid]) : new WC_Product_Variation();
        if (!$var) continue;
        $reg = kidara_ds_price($s, $v['prices']['regular_price'] ?? 0);
        $sale = kidara_ds_price($s, $v['prices']['sale_price'] ?? 0);
        $in = !empty($v['is_in_stock']) && $reg && !isset($amb[kidara_ds_design_key($parsed[$vid])]);
        if (!$in && !isset($have[$vid])) continue;          // never create sold-out options
        $a = [];
        foreach ($parsed[$vid] as $k => $val) $a[sanitize_title($k)] = $val;
        $var->set_attributes($a);                           // also on updates, so label fixes reach old imports
        if (!isset($have[$vid])) {
            $var->set_parent_id($product->get_id());
            $var->update_meta_data($M . '_vid', (string) $vid);
        }
        // Each colour/design shows its own supplier photo; older imports never got one → backfill (downloads capped per run).
        $src = $v['images'][0]['src'] ?? '';
        if ($src && $in && !$var->get_image_id('edit') && !$var->get_meta($M . '_img_src')) {
            $aid = kidara_ds_attach_capped($s, $src, $product->get_id());
            if ($aid) {
                if ($aid !== (int) $product->get_image_id()) $var->set_image_id($aid);
                $var->update_meta_data($M . '_img_src', 1);     // done (also when it is the main photo)
                $var_imgs[] = $aid;
            }
        }
        $var->set_regular_price((string) $reg);
        $var->set_sale_price($sale && $sale < $reg ? (string) $sale : '');
        kidara_ds_apply_stock($var, $v, (bool) $in);
        $var->set_status($in ? 'publish' : 'private');      // private = disabled, hidden from the size/colour picker
        $var->save();
    }
    foreach ($have as $sv => $cid) {                        // variations the supplier removed → disabled
        if (isset($seen[$sv])) continue;
        $var = wc_get_product($cid);
        if ($var && $var->get_status() !== 'private') { kidara_ds_soldout($var); $var->set_status('private'); $var->save(); }
    }
    if ($var_imgs) {                                         // colour photos also in the gallery, so every colour can be browsed
        $main = (int) $product->get_image_id();
        $gal = array_map('intval', $product->get_gallery_image_ids());
        $add = array_values(array_diff(array_unique($var_imgs), $gal, [$main]));
        if ($add) { $product->set_gallery_image_ids(array_merge($gal, $add)); $product->save(); }
    }
    WC_Product_Variable::sync($product->get_id());
    wc_delete_product_transients($product->get_id());
    kidara_ds_visibility($s, $product);                     // after the transients are cleared: new products have a stale (empty) children cache
    return $is_new ? 'new' : 'updated';
}

/**
 * Sold out → hide (draft, remembered in {meta}_hidden); back in stock → publish again, but only if we hid it.
 * Products an admin keeps as draft for review are never published by this.
 */
function kidara_ds_visibility(string $s, WC_Product $p): void
{
    $hk = kidara_supplier($s)['meta'] . '_hidden';
    $id = $p->get_id();
    $in = $p->is_type('variable')
        ? (bool) array_filter(get_posts(['post_type' => 'product_variation', 'post_parent' => $id, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1]), fn($c) => get_post_meta($c, '_stock_status', true) === 'instock')
        : $p->get_stock_status() === 'instock';
    $status = get_post_status($id);
    if (!$in && $status === 'publish') {
        update_post_meta($id, $hk, 1);
        wp_update_post(['ID' => $id, 'post_status' => 'draft']);
    } elseif ($in && $status === 'draft' && get_post_meta($id, $hk, true)) {
        delete_post_meta($id, $hk);
        wp_update_post(['ID' => $id, 'post_status' => 'publish']);
    }
}

/** This supplier's local products that left its in-stock list → out of stock. */
function kidara_ds_mark_gone(string $s, array $live): int
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", kidara_supplier($s)['meta'] . '_id'));
    $live = array_flip($live);
    $n = 0;
    foreach ($rows as $r) {
        if (isset($live[(int) $r->meta_value])) continue;
        $p = wc_get_product((int) $r->post_id);
        if (!$p || $p->get_stock_status() === 'outofstock') continue;
        foreach ($p->get_children() as $cid) {
            $v = wc_get_product($cid);
            if ($v) { kidara_ds_soldout($v); $v->set_status('private'); $v->save(); }
        }
        kidara_ds_soldout($p);
        $p->save();
        kidara_ds_visibility($s, $p);
        $n++;
    }
    return $n;
}

/** Any watermarked attachment still waiting for kidara_ds_clean_backfill? */
function kidara_ds_backfill_pending(string $s): bool
{
    global $wpdb;
    $c = kidara_supplier($s);
    return (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s
           AND post_id NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s) LIMIT 1",
        $c['meta'] . '_src', $c['meta'] . '_clean'));
}

/**
 * Watermark backfill for suppliers with clean_watermark (Nini Zargol): already-imported
 * attachments get their file replaced with the cleaned re-download ({s}_{meta}_clean marks them done),
 * and already-imported product descriptions get the supplier branding/shipping lines stripped once
 * ({meta}_desc_clean). Bounded per run so the sync slot is not stalled.
 */
function kidara_ds_clean_backfill(string $s, int $deadline): void
{
    $c = kidara_supplier($s);
    if (empty($c['clean_watermark'])) return;
    global $wpdb;
    $src_mk = $c['meta'] . '_src';
    $clean_mk = $c['meta'] . '_clean';
    // Newest first: the most recently imported products are the ones shoppers see first.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT post_id, meta_value AS src FROM {$wpdb->postmeta}
         WHERE meta_key = %s AND post_id NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s)
         ORDER BY post_id DESC LIMIT 500", $src_mk, $clean_mk));   // the deadline below is the real cap
    foreach ($rows ?: [] as $r) {
        if (time() > $deadline) return;
        $id = (int) $r->post_id;
        $dest = get_attached_file($id);
        if (!$dest || !file_exists($dest)) { update_post_meta($id, $clean_mk, 1); continue; }
        $tmp = download_url((string) $r->src, 30);
        if (is_wp_error($tmp)) continue;                    // source down: retry next run
        if (kidara_ds_clean_watermark($tmp)) {
            @copy($tmp, $dest);
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $meta = wp_generate_attachment_metadata($id, $dest);
            if (is_array($meta) && $meta) wp_update_attachment_metadata($id, $meta);
        }
        @unlink($tmp);
        update_post_meta($id, $clean_mk, 1);
    }
    // Descriptions of products imported before the strip rules: clean once.
    $desc_mk = $c['meta'] . '_desc_clean';
    $pids = $wpdb->get_col($wpdb->prepare(
        "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = %s AND p.post_type = 'product' AND p.post_status <> 'trash'
           AND pm.post_id NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s)
         ORDER BY pm.post_id DESC LIMIT 500", $c['meta'] . '_id', $desc_mk));   // the deadline below is the real cap
    foreach ($pids ?: [] as $pid) {
        if (time() > $deadline) return;
        $raw = (string) get_post_field('post_content', (int) $pid);
        $cleaned = kidara_ds_strip_supplier($raw);
        if ($cleaned !== trim($raw)) wp_update_post(['ID' => (int) $pid, 'post_content' => $cleaned]);
        update_post_meta((int) $pid, $desc_mk, 1);
    }
}

/** Run one supplier for up to $seconds. Returns stats. */
function kidara_ds_run(string $s, int $seconds = 20): array
{
    $o = kidara_supplier($s)['opt'];
    if (get_transient($o . '_lock')) return ['locked' => true];
    set_transient($o . '_lock', 1, $seconds + 120);
    @set_time_limit($seconds + 120);
    $start = time();
    $queue = get_option($o . '_queue', []);
    $stats = ['new' => 0, 'updated' => 0, 'skip' => 0, 'error' => 0];

    if (!is_array($queue) || !$queue) {
        if (time() - (int) kidara_ds_opt($s, 'last_full', 0) < 3 * HOUR_IN_SECONDS && !kidara_ds_opt($s, 'force', false)) {
            kidara_ds_clean_backfill($s, time() + max(120, $seconds));
            delete_transient($o . '_lock');
            return ['idle' => true];
        }
        $live = kidara_ds_build_queue($s);
        if (!$live) { delete_transient($o . '_lock'); return ['error' => 'supplier unreachable']; }
        $stats['gone'] = kidara_ds_mark_gone($s, $live);
        $queue = $live;
        kidara_ds_set($s, ['last_full' => time(), 'force' => false, 'queued' => count($live)]);
    }

    while ($queue && time() - $start < $seconds) {
        $id = (int) array_shift($queue);
        try {
            $r = kidara_ds_sync_product($s, $id);
        } catch (Throwable $e) {
            $r = 'error';
            error_log("kidara_ds $s $id: " . $e->getMessage());
        }
        $stats[$r]++;
        update_option($o . '_queue', $queue, false);
    }
    update_option($o . '_queue', $queue, false);
    kidara_ds_clean_backfill($s, $start + $seconds + 60);
    kidara_ds_set($s, ['last_run' => time(), 'last_stats' => $stats, 'left' => count($queue)]);
    delete_transient($o . '_lock');
    return $stats + ['left' => count($queue)];
}
/** Back-compat (older notes / wp eval). */
function kidara_pm_run(int $seconds = 20): array { return kidara_ds_run('pm', $seconds); }

// Cron: every 5 minutes, one hook per supplier so a slow first import never stalls the other's price/stock pass.
add_filter('cron_schedules', function ($s) {
    $s['kidara_5min'] = ['interval' => 300, 'display' => 'Every 5 minutes'];
    return $s;
});
add_action('init', function () {
    foreach (kidara_suppliers() as $s => $c) {
        $hook = $c['opt'] . '_cron';
        $on = kidara_ds_opt($s, 'enabled', true);
        if (!$on) { wp_clear_scheduled_hook($hook); continue; }
        if (!wp_next_scheduled($hook)) wp_schedule_event(time() + 60, 'kidara_5min', $hook);
    }
});
foreach (array_keys(kidara_suppliers()) as $kd_s) {
    add_action(kidara_supplier($kd_s)['opt'] . '_cron', function () use ($kd_s) {
        if (!function_exists('wc_get_product')) return;
        // While a pass is still creating products (first import), use most of the 5-minute slot; price/stock passes stay short.
        // Same while a watermark backfill is pending, so already-imported photos get cleaned promptly.
        $st = kidara_ds_opt($kd_s, 'last_stats', []);
        $secs = !empty($st['new']) ? 200 : 40;
        if ($secs < 200 && !empty(kidara_supplier($kd_s)['clean_watermark']) && kidara_ds_backfill_pending($kd_s)) $secs = 200;
        kidara_ds_run($kd_s, $secs);
    });
}
unset($kd_s);

/* ======================= Source of a product (admin only) ======================= */

/** ['key','name','id','vid','url'] for a product/variation id, or null for own products. */
function kidara_product_source(int $product_id, int $variation_id = 0): ?array
{
    $pid = $product_id;
    if ($pid && get_post_type($pid) === 'product_variation') { $variation_id = $variation_id ?: $pid; $pid = (int) wp_get_post_parent_id($pid); }
    if (!$pid) return null;
    foreach (kidara_suppliers() as $s => $c) {
        $sid = get_post_meta($pid, $c['meta'] . '_id', true);
        if (!$sid) continue;
        return [
            'key'  => $s,
            'name' => $c['name'],
            'id'   => (string) $sid,
            'vid'  => $variation_id ? (string) get_post_meta($variation_id, $c['meta'] . '_vid', true) : '',
            'url'  => (string) get_post_meta($pid, $c['meta'] . '_url', true),
        ];
    }
    return null;
}

function kidara_source_html(?array $src, bool $long = false): string
{
    if (!$src) return '<span style="color:#888">کیدارا</span>';
    $name = esc_html($src['name']);
    $link = $src['url'] ? '<a href="' . esc_url($src['url']) . '" target="_blank" rel="noreferrer noopener">' . $name . '</a>' : $name;
    if (!$long) return $link;
    $ids = 'کد محصول ' . esc_html($src['id']) . ($src['vid'] ? ' · کد تنوع ' . esc_html($src['vid']) : '');
    return 'تأمین‌کننده: <b>' . $link . '</b> <span style="color:#777">(' . $ids . ')</span>';
}

/**
 * Live supplier stock for one product/variation (Store API, 2-min cache). null = supplier unreachable → don't block the sale.
 */
function kidara_ds_live(string $s, int $sid): ?array
{
    $key = "kd_live_{$s}_{$sid}";
    $c = get_transient($key);
    if (is_array($c)) return $c ?: null;
    $r = wp_remote_get(kidara_ds_api($s) . '/' . $sid, ['timeout' => 12, 'user-agent' => 'Mozilla/5.0 (KidaraSync; +https://kidaraa.ir)']);
    $d = !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200 ? json_decode(wp_remote_retrieve_body($r), true) : null;
    $ok = is_array($d) && !empty($d['id']);
    set_transient($key, $ok ? $d : [], $ok ? 120 : 30);
    return $ok ? $d : null;
}

// Placing an order: re-check every dropship line against the supplier right now (synced stock can be hours old).
add_action('woocommerce_after_checkout_validation', function ($data, $errors) {
    if (!WC()->cart) return;
    foreach (WC()->cart->get_cart() as $line) {
        $pid = (int) $line['product_id'];
        $vid = (int) ($line['variation_id'] ?? 0);
        foreach (kidara_suppliers() as $s => $c) {
            $sid = (int) get_post_meta($vid ?: $pid, $c['meta'] . ($vid ? '_vid' : '_id'), true);
            if (!$sid) continue;
            $live = kidara_ds_live($s, $sid);
            if (!$live) break;
            $local = wc_get_product($vid ?: $pid);
            $name = $local ? wp_strip_all_tags($local->get_name()) : '';
            $max = kidara_ds_stock_qty($live);
            if (empty($live['is_in_stock'])) {
                if ($local) { kidara_ds_soldout($local); $local->save(); }
                $errors->add('kd_stock', sprintf('«%s» همین الان ناموجود شد. لطفاً آن را از سبد خرید حذف کنید.', $name));
            } elseif ($max !== null && (int) $line['quantity'] > $max) {
                if ($local) { $local->set_manage_stock(true); $local->set_stock_quantity($max); $local->set_backorders('no'); $local->save(); }
                $errors->add('kd_stock', sprintf('از «%s» فقط %s عدد موجود است. لطفاً تعداد را در سبد خرید کم کنید.', $name, number_format_i18n($max)));
            }
            break;
        }
    }
}, 20, 2);

// Snapshot on every new order line (hidden meta, «_» prefix → never shown to the customer or in emails).
add_action('woocommerce_new_order_item', function ($item_id, $item) {
    if (!$item instanceof WC_Order_Item_Product) return;
    $src = kidara_product_source((int) $item->get_product_id(), (int) $item->get_variation_id());
    if (!$src) return;
    wc_update_order_item_meta($item_id, '_kd_src', $src['key']);
    wc_update_order_item_meta($item_id, '_kd_src_id', $src['id']);
    if ($src['vid']) wc_update_order_item_meta($item_id, '_kd_src_vid', $src['vid']);
    if ($src['url']) wc_update_order_item_meta($item_id, '_kd_src_url', $src['url']);
}, 10, 2);

/** Source of an order line: snapshot first, else the live product meta (older orders). */
function kidara_item_source(WC_Order_Item_Product $item): ?array
{
    $k = $item->get_meta('_kd_src');
    if ($k && isset(kidara_suppliers()[$k])) {
        return ['key' => $k, 'name' => kidara_supplier($k)['name'], 'id' => (string) $item->get_meta('_kd_src_id'),
                'vid' => (string) $item->get_meta('_kd_src_vid'), 'url' => (string) $item->get_meta('_kd_src_url')];
    }
    return kidara_product_source((int) $item->get_product_id(), (int) $item->get_variation_id());
}

// Keep the snapshot out of the editable item-meta table too (it is shown by the line below instead).
add_filter('woocommerce_hidden_order_itemmeta', fn($k) => array_merge($k, ['_kd_src', '_kd_src_id', '_kd_src_vid', '_kd_src_url']));

if (is_admin()) {
    // Order edit screen: under each line item.
    add_action('woocommerce_after_order_itemmeta', function ($item_id, $item) {
        if (!$item instanceof WC_Order_Item_Product) return;
        echo '<div class="kd-src" style="margin-top:6px;font-size:12px">' . kidara_source_html(kidara_item_source($item), true) . '</div>';
    }, 10, 2);

    // Orders list (legacy + HPOS): «تأمین‌کننده» column.
    $kd_cols = function ($cols) {
        $out = [];
        foreach ($cols as $k => $v) { $out[$k] = $v; if ($k === 'order_status') $out['kd_src'] = 'تأمین‌کننده'; }
        if (!isset($out['kd_src'])) $out['kd_src'] = 'تأمین‌کننده';
        return $out;
    };
    $kd_cell = function ($col, $order) {
        if ($col !== 'kd_src') return;
        $order = $order instanceof WC_Order ? $order : wc_get_order($order);
        if (!$order) return;
        $names = [];
        foreach ($order->get_items() as $it) { $s = kidara_item_source($it); $names[$s ? $s['name'] : 'کیدارا'] = true; }
        echo esc_html(implode('، ', array_keys($names)));
    };
    add_filter('manage_edit-shop_order_columns', $kd_cols);
    add_filter('manage_woocommerce_page_wc-orders_columns', $kd_cols);
    add_action('manage_shop_order_posts_custom_column', fn($col, $id) => $kd_cell($col, $id), 10, 2);
    add_action('manage_woocommerce_page_wc-orders_custom_column', $kd_cell, 10, 2);

    // Products list: «منبع» column + filter.
    add_filter('manage_edit-product_columns', function ($cols) {
        $out = [];
        foreach ($cols as $k => $v) { $out[$k] = $v; if ($k === 'name') $out['kd_src'] = 'منبع'; }
        return $out;
    }, 20);
    add_action('manage_product_posts_custom_column', function ($col, $id) {
        if ($col === 'kd_src') echo kidara_source_html(kidara_product_source((int) $id));
    }, 10, 2);
    add_action('restrict_manage_posts', function ($type) {
        if ($type !== 'product') return;
        $cur = sanitize_key($_GET['kd_src'] ?? '');
        echo '<select name="kd_src"><option value="">همهٔ منابع</option><option value="own"' . selected($cur, 'own', false) . '>کیدارا</option>';
        foreach (kidara_suppliers() as $s => $c) echo '<option value="' . esc_attr($s) . '"' . selected($cur, $s, false) . '>' . esc_html($c['name']) . '</option>';
        echo '</select>';
    });
    add_action('pre_get_posts', function ($q) {
        if (!$q->is_main_query() || ($q->get('post_type') !== 'product') || empty($_GET['kd_src'])) return;
        $want = sanitize_key($_GET['kd_src']);
        $mq = (array) $q->get('meta_query');
        if ($want === 'own') {
            foreach (kidara_suppliers() as $c) $mq[] = ['key' => $c['meta'] . '_id', 'compare' => 'NOT EXISTS'];
        } elseif (isset(kidara_suppliers()[$want])) {
            $mq[] = ['key' => kidara_supplier($want)['meta'] . '_id', 'compare' => 'EXISTS'];
        }
        $q->set('meta_query', $mq);
    });

    // Product edit screen: small side box.
    add_action('add_meta_boxes_product', function ($post) {
        $src = kidara_product_source((int) $post->ID);
        if (!$src) return;
        add_meta_box('kd-src', 'منبع محصول', function () use ($src, $post) {
            echo '<p style="margin:0">' . kidara_source_html($src, true) . '</p>';
            $amb = get_post_meta($post->ID, '_kd_design_amb', true);
            if ($amb) echo '<p style="color:#b32d2e">عرضه نمی‌شود (تأمین‌کننده برای این طرح‌ها عکس جدا ندارد): ' . esc_html($amb) . '</p>';
        }, 'product', 'side', 'high');
    });

    // Tools → one page per supplier.
    add_action('admin_menu', function () {
        foreach (kidara_suppliers() as $s => $c) {
            add_management_page($c['name'], $c['name'], 'manage_woocommerce', $c['admin'], fn() => kidara_ds_admin($s));
        }
    });
}

function kidara_ds_admin(string $s): void
{
    if (!current_user_can('manage_woocommerce')) return;
    $c = kidara_supplier($s);
    $nk = $c['opt'] . '_nonce';
    $msg = '';
    if (isset($_POST[$nk]) && wp_verify_nonce($_POST[$nk], $c['opt'])) {
        if (isset($_POST['save'])) {
            kidara_ds_set($s, [
                'markup'     => max(0, (float) ($_POST['markup'] ?? 25)),
                'markup_cap' => max(0, (int) ($_POST['markup_cap'] ?? 800000)),
                'new_status' => ($_POST['new_status'] ?? '') === 'publish' ? 'publish' : 'draft',
                'enabled'    => !empty($_POST['enabled']),
            ]);
            $msg = 'ذخیره شد. قیمت‌ها در دور بعدی همگام‌سازی به‌روز می‌شوند.';
        }
        if (isset($_POST['full'])) {
            delete_option($c['opt'] . '_queue');
            kidara_ds_set($s, ['force' => true]);
            $r = kidara_ds_run($s, 25);
            $msg = 'همگام‌سازی شروع شد: ' . wp_json_encode($r, JSON_UNESCAPED_UNICODE);
        }
    }
    global $wpdb;
    $mk = $c['meta'] . '_id';
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $mk));
    $drafts = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE m.meta_key=%s AND p.post_status='draft'", $mk));
    $fmt = fn($t) => $t ? wp_date('Y/m/d H:i', (int) $t) : '—';
    $list = admin_url('edit.php?post_type=product&kd_src=' . $s);
    ?>
    <div class="wrap">
        <h1>محصولات <?= esc_html($c['name']) ?></h1>
        <?php if ($msg) echo '<div class="notice notice-success"><p>' . esc_html($msg) . '</p></div>'; ?>
        <p>محصولات وارد شده: <b><a href="<?= esc_url($list) ?>"><?= $count ?></a></b> (پیش‌نویس: <a href="<?= esc_url($list . '&post_status=draft') ?>"><?= $drafts ?></a>) · در صف: <b><?= (int) kidara_ds_opt($s, 'left', 0) ?></b> ·
            آخرین دور کامل: <?= $fmt(kidara_ds_opt($s, 'last_full')) ?> · آخرین اجرا: <?= $fmt(kidara_ds_opt($s, 'last_run')) ?></p>
        <form method="post">
            <?php wp_nonce_field($c['opt'], $nk); ?>
            <table class="form-table">
                <tr><th>درصد سود</th><td><input type="number" step="0.5" min="0" name="markup" value="<?= esc_attr(kidara_ds_opt($s, 'markup', 25)) ?>"> ٪ روی قیمت <?= esc_html($c['name']) ?></td></tr>
                <tr><th>سقف سود هر محصول</th><td><input type="number" step="1000" min="0" name="markup_cap" value="<?= esc_attr(kidara_ds_opt($s, 'markup_cap', 800000)) ?>"> تومان (۰ = بدون سقف)</td></tr>
                <tr><th>وضعیت محصول جدید</th><td><select name="new_status">
                    <option value="draft" <?php selected(kidara_ds_opt($s, 'new_status', 'draft'), 'draft'); ?>>پیش‌نویس (اول بررسی کنم)</option>
                    <option value="publish" <?php selected(kidara_ds_opt($s, 'new_status', 'draft'), 'publish'); ?>>منتشر شود</option>
                </select></td></tr>
                <tr><th>همگام‌سازی خودکار</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked(kidara_ds_opt($s, 'enabled', true)); ?>> فعال (هر ۳ ساعت قیمت و موجودی)</label></td></tr>
            </table>
            <p><button class="button button-primary" name="save" value="1">ذخیره</button>
               <button class="button" name="full" value="1">همگام‌سازی همین حالا</button></p>
        </form>
    </div>
    <?php
}
