<?php
/**
 * Torob visibility allowlist.
 *
 * Torob reads products only through the Torob plugin's REST API (wcpe/v1/products).
 * While option kidara_torob_allowlist is on (default), that API returns ONLY products
 * with meta _kd_torob = '1' (variations follow their parent). The site itself is untouched.
 *
 * Admin: product side box checkbox, products list column «ترب», bulk actions.
 * Code: kidara_torob_set($product_id, true|false) — e.g. for a supplier importer.
 */
defined('ABSPATH') || exit;

const KIDARA_TOROB_META = '_kd_torob';

function kidara_torob_enabled(): bool {
    return (bool) get_option('kidara_torob_allowlist', 1);
}

function kidara_torob_allowed(int $id): bool {
    $p = wc_get_product($id);
    if (!$p) return false;
    if ($p->is_type('variation')) $id = $p->get_parent_id();
    return get_post_meta($id, KIDARA_TOROB_META, true) === '1';
}

/** Ask Torob to re-read this product page soon (via the plugin's own webhook queue). */
function kidara_torob_ping(int $id): void {
    if (!class_exists('\Torob\ProductWebhook\WebhookQueueRepository')) return;
    $url = get_permalink($id);
    if (!$url) return;
    \Torob\ProductWebhook\WebhookQueueRepository::upsert_queued_product($id, current_time('mysql', true), $url);
}

function kidara_torob_set(int $id, bool $show): void {
    $old = get_post_meta($id, KIDARA_TOROB_META, true) === '1';
    if ($show) update_post_meta($id, KIDARA_TOROB_META, '1');
    else delete_post_meta($id, KIDARA_TOROB_META);
    if ($old !== $show) {
        if ($show) delete_post_meta($id, '_kd_torob_hidden_at');
        else update_post_meta($id, '_kd_torob_hidden_at', time());
        kidara_torob_ping($id);
    }
}

/* ---------- Torob API filtering ---------- */

function kidara_torob_is_route($request): bool {
    return $request instanceof WP_REST_Request && strpos($request->get_route(), '/wcpe/v1/products') === 0;
}

add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if (kidara_torob_enabled() && kidara_torob_is_route($request)) $GLOBALS['kidara_torob_req'] = true;
    return $result;
}, 10, 3);

// Full-list requests: filter in SQL so count / max_pages stay consistent.
add_filter('posts_where', function ($where, $q) {
    if (empty($GLOBALS['kidara_torob_req'])) return $where;
    $types = (array) $q->get('post_type');
    if (!in_array('product', $types, true) && !in_array('product_variation', $types, true)) return $where;
    global $wpdb;
    $allow = $wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", KIDARA_TOROB_META);
    return $where . " AND ( ({$wpdb->posts}.post_type = 'product' AND {$wpdb->posts}.ID IN ($allow))"
        . " OR ({$wpdb->posts}.post_type = 'product_variation' AND {$wpdb->posts}.post_parent IN ($allow)) )";
}, 10, 2);

// Lookups by id / slug (and a safety net for everything else): drop non-allowed items.
add_filter('rest_request_after_callbacks', function ($response, $handler, $request) {
    if (empty($GLOBALS['kidara_torob_req']) || !kidara_torob_is_route($request)) return $response;
    unset($GLOBALS['kidara_torob_req']);
    if (!$response instanceof WP_REST_Response) return $response;
    $data = $response->get_data();
    if (!is_array($data) || !isset($data['products']) || !is_array($data['products'])) return $response;
    $data['products'] = array_values(array_filter($data['products'], function ($p) {
        $id = is_object($p) ? (int) ($p->page_unique ?? 0) : (int) ($p['page_unique'] ?? 0);
        return $id && kidara_torob_allowed($id);
    }));
    // Titles carry the buyable sizes («… سایز ۳ تا ۸ سال»), same as the product page H1.
    if (function_exists('kidara_title_sizes')) {
        foreach ($data['products'] as $i => $p) {
            $id = is_object($p) ? (int) ($p->page_unique ?? 0) : (int) ($p['page_unique'] ?? 0);
            $prod = wc_get_product($id);
            if ($prod && $prod->is_type('variation')) $prod = wc_get_product($prod->get_parent_id());
            if (!$prod) continue;
            $t = kidara_title_sizes($prod->get_name(), $prod);
            if (is_object($p)) $data['products'][$i]->title = $t; else $data['products'][$i]['title'] = $t;
        }
    }
    $response->set_data($data);
    return $response;
}, 10, 3);

/* ---------- Page webhook: announce only marked products ----------
 * The plugin queues EVERY changed product page and tells Torob its URL, bypassing the API
 * filter above. Drop published, unmarked products from the queue right before each run.
 * Kept: marked products, removals (not published / deleted) and fresh hide pings (kidara_torob_set). */
function kidara_torob_clean_queue(): void {
    if (!kidara_torob_enabled()) return;
    global $wpdb;
    $t = $wpdb->prefix . 'torob_pending_product_page_webhook_calls';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) return;
    $wpdb->query($wpdb->prepare(
        "DELETE q FROM {$t} q JOIN {$wpdb->posts} p ON p.ID = q.product_id AND p.post_status = 'publish'
         LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1'
         LEFT JOIN {$wpdb->postmeta} h ON h.post_id = p.ID AND h.meta_key = '_kd_torob_hidden_at' AND h.meta_value > %d
         WHERE m.meta_id IS NULL AND h.meta_id IS NULL",
        KIDARA_TOROB_META, time() - HOUR_IN_SECONDS
    ));
}
add_action('torob_process_pending_product_page_webhooks', 'kidara_torob_clean_queue', 1); // WP-Cron run
add_filter('rest_pre_dispatch', function ($result, $server, $request) {                   // fallback runner
    if (strpos($request->get_route(), '/torob-api/v1/product-webhook-runner') === 0) kidara_torob_clean_queue();
    return $result;
}, 10, 3);

/* ---------- Admin ---------- */

if (is_admin()) {
    add_action('post_submitbox_misc_actions', function ($post) {
        if (!$post || $post->post_type !== 'product') return;
        $on = get_post_meta($post->ID, KIDARA_TOROB_META, true) === '1';
        wp_nonce_field('kd_torob_save', 'kd_torob_nonce');
        echo '<div class="misc-pub-section"><label><input type="checkbox" name="kd_torob" value="1"' . checked($on, true, false) . '> نمایش در ترب</label></div>';
    });

    add_action('save_post_product', function ($id) {
        if (!isset($_POST['kd_torob_nonce']) || !wp_verify_nonce($_POST['kd_torob_nonce'], 'kd_torob_save')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $id)) return;
        kidara_torob_set((int) $id, !empty($_POST['kd_torob']));
    });

    add_filter('manage_edit-product_columns', function ($cols) {
        $cols['kd_torob'] = 'ترب';
        return $cols;
    }, 20);

    add_action('manage_product_posts_custom_column', function ($col, $id) {
        if ($col !== 'kd_torob') return;
        echo get_post_meta($id, KIDARA_TOROB_META, true) === '1' ? '<span style="color:#1a7f37">✓ نمایش</span>' : '<span style="color:#999">—</span>';
    }, 10, 2);

    add_filter('bulk_actions-edit-product', function ($a) {
        $a['kd_torob_on'] = 'نمایش در ترب';
        $a['kd_torob_off'] = 'مخفی از ترب';
        return $a;
    });

    add_filter('handle_bulk_actions-edit-product', function ($redirect, $action, $ids) {
        if ($action !== 'kd_torob_on' && $action !== 'kd_torob_off') return $redirect;
        foreach ($ids as $id) kidara_torob_set((int) $id, $action === 'kd_torob_on');
        return add_query_arg('kd_torob_done', count($ids), $redirect);
    }, 10, 3);

    add_action('admin_notices', function () {
        if (empty($_GET['kd_torob_done'])) return;
        printf('<div class="notice notice-success is-dismissible"><p>وضعیت ترب برای %d محصول به‌روز شد.</p></div>', (int) $_GET['kd_torob_done']);
    });

    // Products list filter: ?kd_torob=1 (shown) / 0 (hidden)
    add_action('restrict_manage_posts', function ($type) {
        if ($type !== 'product') return;
        $v = $_GET['kd_torob'] ?? '';
        echo '<select name="kd_torob"><option value="">ترب: همه</option>'
            . '<option value="1"' . selected($v, '1', false) . '>نمایش در ترب</option>'
            . '<option value="0"' . selected($v, '0', false) . '>مخفی از ترب</option></select>';
    });

    add_action('pre_get_posts', function ($q) {
        if (!$q->is_main_query() || ($q->get('post_type') !== 'product') || !isset($_GET['kd_torob']) || $_GET['kd_torob'] === '') return;
        $mq = (array) $q->get('meta_query');
        $mq[] = $_GET['kd_torob'] === '1'
            ? ['key' => KIDARA_TOROB_META, 'value' => '1']
            : ['key' => KIDARA_TOROB_META, 'compare' => 'NOT EXISTS'];
        $q->set('meta_query', $mq);
    });
}
