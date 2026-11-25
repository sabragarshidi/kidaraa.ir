<?php
/**
 * Header mega menu data: نوزاد / پسرانه / دخترانه with their sub-categories,
 * plus the newest in-stock product as a picture tile. Cached, flushed on product/term changes.
 */
defined('ABSPATH') || exit;

const KIDARA_MEGA_KEY = 'kidara_mega_v1';

function kidara_mega_data(): array
{
    $cached = get_transient(KIDARA_MEGA_KEY);
    if (is_array($cached)) return $cached;

    $art = ['baby' => 'cat-baby.webp', 'boys' => 'cat-boys.webp', 'girls' => 'cat-girls.webp'];
    $cols = [];
    $by_id = [];
    foreach (function_exists('kidara_shop_cats') ? kidara_shop_cats() : [] as $t) {
        $link = get_term_link($t);
        if (is_wp_error($link)) continue;
        if ($t->kd_depth === 0) {
            $by_id[$t->term_id] = count($cols);
            $cols[] = [
                'name' => $t->name,
                'url'  => $link,
                'img'  => isset($art[$t->slug]) ? get_theme_file_uri('assets/img/' . $art[$t->slug]) : '',
                'subs' => [],
            ];
        } elseif (isset($by_id[$t->parent])) {
            // «بلوز شلوار دخترانه» under «دخترانه» reads as «بلوز شلوار».
            $short = trim(preg_replace('/\s*(دخترانه|پسرانه)$/u', '', $t->name));
            $cols[$by_id[$t->parent]]['subs'][] = [$short !== '' ? $short : $t->name, $link];
        }
    }

    $tile = null;
    if (function_exists('wc_get_products')) {
        foreach (wc_get_products(['status' => 'publish', 'visibility' => 'catalog', 'stock_status' => 'instock', 'limit' => 6, 'orderby' => 'date', 'order' => 'DESC']) as $p) {
            $img = $p->get_image_id() ? wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_single') : '';
            if (!$img) continue;
            $tile = ['img' => $img, 'name' => $p->get_name(), 'url' => $p->get_permalink()];
            break;
        }
    }

    $data = ['cols' => $cols, 'tile' => $tile];
    set_transient(KIDARA_MEGA_KEY, $data, 30 * MINUTE_IN_SECONDS);
    return $data;
}

foreach (['save_post_product', 'created_product_cat', 'edited_product_cat', 'delete_product_cat', 'woocommerce_product_set_stock_status'] as $kd_hook) {
    add_action($kd_hook, fn() => delete_transient(KIDARA_MEGA_KEY));
}
unset($kd_hook);

/** Desktop panel (inside the «فروشگاه» menu item). */
function kidara_mega_desktop(string $shop_url): string
{
    $d = kidara_mega_data();
    if (!$d['cols']) return '';
    ob_start(); ?>
<div class="kd-mega" role="region" aria-label="دسته‌بندی محصولات">
	<div class="kd-mega__inner">
		<?php foreach ($d['cols'] as $c) : ?>
			<div class="kd-mega__col">
				<a href="<?= esc_url($c['url']) ?>" class="kd-mega__head">
					<?php if ($c['img']) : ?><img src="<?= esc_url($c['img']) ?>" alt="" width="44" height="44" loading="lazy" decoding="async"><?php endif; ?>
					<span><?= esc_html($c['name']) ?></span>
				</a>
				<ul class="kd-mega__list">
					<?php foreach (array_slice($c['subs'], 0, 8) as [$sl, $su]) : ?>
						<li><a href="<?= esc_url($su) ?>"><?= esc_html($sl) ?></a></li>
					<?php endforeach; ?>
				</ul>
				<a href="<?= esc_url($c['url']) ?>" class="kd-mega__all">همهٔ <?= esc_html($c['name']) ?></a>
			</div>
		<?php endforeach; ?>
		<?php if ($d['tile']) : ?>
			<a href="<?= esc_url($shop_url) ?>" class="kd-mega__tile">
				<img src="<?= esc_url($d['tile']['img']) ?>" alt="<?= esc_attr($d['tile']['name']) ?>" loading="lazy" decoding="async">
				<span class="kd-mega__tile-cap">تازه‌های کیدارا<small>مشاهدهٔ همهٔ محصولات</small></span>
			</a>
		<?php endif; ?>
	</div>
</div>
<?php
    return (string) ob_get_clean();
}

/** Off-canvas: one collapsible row per top category. */
function kidara_mega_mobile(): string
{
    $out = '';
    foreach (kidara_mega_data()['cols'] as $c) {
        $out .= '<li class="menu-item kd-macc"><details><summary>'
            . ($c['img'] ? '<img src="' . esc_url($c['img']) . '" alt="" width="34" height="34" loading="lazy">' : '')
            . '<span>' . esc_html($c['name']) . '</span>' . kidara_icon('chevron-down', 'kd-macc__chev') . '</summary><ul class="kd-macc__list">';
        foreach ($c['subs'] as [$sl, $su]) {
            $out .= '<li><a href="' . esc_url($su) . '">' . esc_html($sl) . '</a></li>';
        }
        $out .= '<li class="kd-macc__all"><a href="' . esc_url($c['url']) . '">همهٔ ' . esc_html($c['name']) . '</a></li></ul></details></li>';
    }
    return $out;
}
