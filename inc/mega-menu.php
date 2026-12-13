<?php
/**
 * Header mega menu data: نوزاد / پسرانه / دخترانه with their sub-categories,
 * plus the newest in-stock product as a picture tile. Cached, flushed on product/term changes.
 */
defined('ABSPATH') || exit;

const KIDARA_MEGA_KEY = 'kidara_mega_v3';

function kidara_mega_data(): array
{
    $cached = get_transient(KIDARA_MEGA_KEY);
    if (is_array($cached)) return $cached;

    $art = ['baby' => 'cat-baby.webp', 'boys' => 'cat-boys.webp', 'girls' => 'cat-girls.webp'];
    $cols = [];
    $by_id = [];
    $cats = function_exists('kidara_shop_cats') ? kidara_shop_cats() : [];
    $kids = [];
    foreach ($cats as $t) if ($t->kd_depth === 1) $kids[$t->parent] = ($kids[$t->parent] ?? 0) + 1;
    foreach ($cats as $t) {
        $link = get_term_link($t);
        if (is_wp_error($link)) continue;
        if ($t->kd_depth === 0) {
            // A stray root category (import artifact with no parent and no children) would add a fourth column
            // and push the picture tile out of the grid → only the three header roots and roots that have children.
            if (!isset($art[$t->slug]) && empty($kids[$t->term_id])) continue;
            $by_id[$t->term_id] = count($cols);
            $cols[] = [
                'id'   => $t->term_id,
                'count'=> (int) $t->count,
                'name' => $t->name,
                'url'  => $link,
                'img'  => isset($art[$t->slug]) ? get_theme_file_uri('assets/img/' . $art[$t->slug]) : '',
                'subs' => [],
            ];
        } elseif (isset($by_id[$t->parent])) {
            // «بلوز شلوار دخترانه» under «دخترانه» reads as «بلوز شلوار».
            $short = trim(preg_replace('/\s*(دخترانه|پسرانه)$/u', '', $t->name));
            // [label, url, count, thumb] — desktop/off-canvas read the first two only.
            $cols[$by_id[$t->parent]]['subs'][] = [$short !== '' ? $short : $t->name, $link, (int) $t->count, kidara_cat_thumb($t)];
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

/** Category picture: its own thumbnail, else the newest in-stock product photo in it. */
function kidara_cat_thumb(WP_Term $t): string
{
    $id = (int) get_term_meta($t->term_id, 'thumbnail_id', true);
    if ($id && ($u = wp_get_attachment_image_url($id, 'woocommerce_thumbnail'))) return $u;
    if (!function_exists('wc_get_products')) return '';
    foreach (wc_get_products(['status' => 'publish', 'visibility' => 'catalog', 'stock_status' => 'instock', 'category' => [$t->slug], 'limit' => 3, 'orderby' => 'date', 'order' => 'DESC']) as $p) {
        if ($p->get_image_id() && ($u = wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_thumbnail'))) return $u;
    }
    return '';
}

/** Mobile category sheet (bottom-bar «دسته‌ها»): top categories rail on the right, sub-category cards on the left. */
function kidara_cats_sheet(string $shop_url): string
{
    $cols = kidara_mega_data()['cols'];
    if (!$cols) return '';
    // Open on the root of the category being browsed, else the first one.
    $cur = 0;
    $q = get_queried_object();
    if ($q instanceof WP_Term && $q->taxonomy === 'product_cat') {
        $root = $q->parent ? (int) (get_ancestors($q->term_id, 'product_cat')[count(get_ancestors($q->term_id, 'product_cat')) - 1] ?? 0) : $q->term_id;
        foreach ($cols as $i => $c) if ($c['id'] === $root) $cur = $i;
    }
    $fa = fn($n) => function_exists('kidara_fa') ? kidara_fa((string) $n) : (string) $n;
    ob_start(); ?>
<div class="kd-cs__rail" role="tablist" aria-orientation="vertical">
	<?php foreach ($cols as $i => $c) : ?>
		<button type="button" role="tab" class="kd-cs__tab<?= $i === $cur ? ' is-on' : '' ?>" aria-selected="<?= $i === $cur ? 'true' : 'false' ?>" aria-controls="kd-cs-p<?= $i ?>" data-kd-cs-tab="<?= $i ?>">
			<span class="kd-cs__art"><?php if ($c['img']) : ?><img src="<?= esc_url($c['img']) ?>" alt="" loading="lazy"><?php endif; ?></span>
			<?= esc_html($c['name']) ?>
		</button>
	<?php endforeach; ?>
	<a href="<?= esc_url($shop_url) ?>" class="kd-cs__tab kd-cs__tab--all"><span class="kd-cs__art kd-cs__art--all"><?= kidara_icon('store', 'text-[22px]') ?></span>همهٔ محصولات</a>
</div>
<div class="kd-cs__panes">
	<?php foreach ($cols as $i => $c) : ?>
		<section id="kd-cs-p<?= $i ?>" role="tabpanel" class="kd-cs__pane"<?= $i === $cur ? '' : ' hidden' ?>>
			<a href="<?= esc_url($c['url']) ?>" class="kd-cs__allrow">
				<span>همهٔ <?= esc_html($c['name']) ?><small><?= esc_html($fa($c['count'])) ?> محصول</small></span>
				<?= kidara_icon('chevron-left', 'text-[18px]') ?>
			</a>
			<?php if ($c['subs']) : ?>
				<ul class="kd-cs__grid">
					<?php foreach ($c['subs'] as $sub) : [$sl, $su] = $sub; $cnt = $sub[2] ?? 0; $im = $sub[3] ?? ''; ?>
						<li><a href="<?= esc_url($su) ?>">
							<span class="kd-cs__thumb"><?php if ($im) : ?><img src="<?= esc_url($im) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?></span>
							<span class="kd-cs__name"><?= esc_html($sl) ?></span>
							<?php if ($cnt) : ?><span class="kd-cs__cnt"><?= esc_html($fa($cnt)) ?> محصول</span><?php endif; ?>
						</a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>
<?php
    return (string) ob_get_clean();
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
	<div class="kd-mega__inner" style="--kd-mega-cols:<?= count($d['cols']) ?>">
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
