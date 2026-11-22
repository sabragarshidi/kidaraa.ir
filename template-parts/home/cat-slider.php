<?php
/**
 * Home product slider for a group of categories/tags. Args: title, subtitle, cat_ids, tag, url, limit.
 * Hidden when fewer than 4 products are published (e.g. imports still in draft).
 */
$a = wp_parse_args($args ?? [], ['title' => '', 'subtitle' => '', 'cat_ids' => [], 'tag' => '', 'url' => '', 'limit' => 12]);
$tax = [];
if ($a['cat_ids']) $tax[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => array_map('intval', $a['cat_ids'])];
if ($a['tag']) $tax[] = ['taxonomy' => 'product_tag', 'field' => 'slug', 'terms' => [$a['tag']]];
if (!$tax) return;
$q = new WP_Query([
    'post_type'      => 'product',
    'post_status'    => 'publish',
    'posts_per_page' => (int) $a['limit'],
    'fields'         => 'ids',
    'no_found_rows'  => true,
    'post__not_in'   => array_map('intval', $GLOBALS['kidara_home_shown'] ?? []),
    'orderby'        => 'date',
    'order'          => 'DESC',
    'tax_query'      => [
        'relation' => 'AND',
        ['taxonomy' => 'product_visibility', 'field' => 'name', 'terms' => ['exclude-from-catalog', 'outofstock'], 'operator' => 'NOT IN'],
        array_merge(['relation' => 'OR'], $tax),
    ],
]);
if (count($q->posts) < 4) return;
$GLOBALS['kidara_home_shown'] = array_merge($GLOBALS['kidara_home_shown'] ?? [], $q->posts);
$products = array_filter(array_map('kidara_card_args', $q->posts));
?>
<section class="container mt-25">
    <?php get_template_part('template-parts/section-title', null, ['title' => $a['title'], 'subtitle' => $a['subtitle']]); ?>
</section>
<section class="container mt-10 mb-16.25">
    <div class="group/slider relative -mx-3.75" data-product-slider>
        <div class="swiper" dir="rtl">
            <div class="swiper-wrapper">
                <?php foreach ($products as $p) {
                    get_template_part('template-parts/product-card', null, $p + ['slide' => true]);
                } ?>
            </div>
        </div>
        <button type="button" class="js-prev absolute start-3.75 top-[35%] z-[1] text-[30px] text-heading opacity-0 invisible transition-all duration-300 hover:text-accent-dark group-hover/slider:opacity-100 group-hover/slider:visible max-[1199px]:opacity-100 max-[1199px]:visible max-[480px]:hidden cursor-pointer" aria-label="قبلی"><?= kidara_icon('chevron-left', 'kd-dir') ?></button>
        <button type="button" class="js-next absolute end-3.75 top-[35%] z-[1] text-[30px] text-heading opacity-0 invisible transition-all duration-300 hover:text-accent-dark group-hover/slider:opacity-100 group-hover/slider:visible max-[1199px]:opacity-100 max-[1199px]:visible max-[480px]:hidden cursor-pointer" aria-label="بعدی"><?= kidara_icon('chevron-right', 'kd-dir') ?></button>
    </div>
    <?php if ($a['url']) : ?>
        <div class="mt-8 text-center">
            <a href="<?= esc_url($a['url']) ?>" class="inline-flex h-11.5 items-center gap-2.5 rounded-full border-2 border-accent px-8 text-[15px] font-bold text-accent-dark transition-colors hover:bg-accent hover:text-white">مشاهده همه <?php kidara_icon_e('arrow-right', 'kd-dir'); ?></a>
        </div>
    <?php endif; ?>
</section>
