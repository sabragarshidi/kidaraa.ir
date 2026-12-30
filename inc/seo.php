<?php
/**
 * Lightweight SEO layer (no plugin): meta description, Open Graph/Twitter,
 * JSON-LD (Organization, WebSite, Product, BreadcrumbList), robots + sitemap hygiene.
 */
if (!defined('ABSPATH')) exit;

const KIDARA_SEO_DEFAULT_DESC = 'کیدارا، فروشگاه آنلاین لباس نوزاد و کودک؛ ست نوزادی، سرهمی، لباس دخترانه و پسرانه با پارچهٔ نرم و ضدحساسیت، پرداخت امن و ارسال سریع به سراسر ایران.';

function kidara_seo_clip(string $s, int $len = 158): string
{
    $s = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($s))));
    if (mb_strlen($s) <= $len) return $s;
    $cut = mb_substr($s, 0, $len);
    $sp  = mb_strrpos($cut, ' ');
    return rtrim($sp ? mb_substr($cut, 0, $sp) : $cut, ' ،,.؛:') . '…';
}

/** Pages that must never be indexed (WooCommerce flow + wishlist). */
function kidara_seo_private_page_ids(): array
{
    $ids = [];
    foreach (['cart', 'checkout', 'myaccount'] as $p) {
        $id = function_exists('wc_get_page_id') ? (int) wc_get_page_id($p) : 0;
        if ($id > 0) $ids[] = $id;
    }
    foreach (['wishlist'] as $slug) {
        $pg = get_page_by_path($slug);
        if ($pg) $ids[] = (int) $pg->ID;
    }
    if (!kidara_seo_has_posts() && ($blog = (int) get_option('page_for_posts'))) $ids[] = $blog;
    return array_values(array_unique($ids));
}

/** product_cat ids with no products anywhere in their sub-tree. */
function kidara_seo_empty_cats(): array
{
    static $ids = null;
    if ($ids !== null) return $ids;
    $ids = [];
    $all = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
    if (!is_array($all)) return $ids;
    $total = [];
    foreach ($all as $t) $total[$t->term_id] = (int) $t->count;
    foreach ($all as $t) {           // roll each term's own count up its ancestor chain
        if ((int) $t->count === 0) continue;
        foreach (get_ancestors($t->term_id, 'product_cat') as $a) $total[$a] = ($total[$a] ?? 0) + (int) $t->count;
    }
    foreach ($total as $id => $n) if ($n === 0) $ids[] = (int) $id;
    return $ids;
}

function kidara_seo_has_posts(): bool
{
    static $has = null;
    if ($has === null) $has = (int) wp_count_posts('post')->publish > 0;
    return $has;
}

/** Context for the current request: description, image, type. */
function kidara_seo_context(): array
{
    $desc = KIDARA_SEO_DEFAULT_DESC;
    $img  = get_theme_file_uri('assets/img/og-default.jpg');
    $type = 'website';

    if (is_front_page()) {
        // default
    } elseif (function_exists('is_product') && is_product()) {
        $p = wc_get_product(get_queried_object_id());
        if ($p) {
            $src  = $p->get_short_description() ?: $p->get_description();
            $kw   = kidara_seo_kw_name($p->get_name(), kidara_seo_product_genders($p->get_id()));
            $desc = kidara_seo_clip('خرید ' . $kw . ' از کیدارا. ' . wp_strip_all_tags((string) $src));
            if ($u = wp_get_attachment_image_url($p->get_image_id(), 'woocommerce_single')) $img = $u;
            $type = 'product';
        }
    } elseif (is_product_category() || is_category() || is_tag() || is_tax()) {
        $t = get_queried_object();
        if ($t instanceof WP_Term) {
            $desc = $t->description
                ? kidara_seo_clip($t->description)
                : kidara_seo_clip('خرید آنلاین ' . ($t->taxonomy === 'product_cat' ? kidara_seo_cat_heading($t) : $t->name) . ' از کیدارا؛ لباس کودک با پارچهٔ نرم و باکیفیت، تنوع سایز و رنگ، پرداخت امن و ارسال سریع.');
            $thumb = (int) get_term_meta($t->term_id, 'thumbnail_id', true);
            if ($thumb && ($u = wp_get_attachment_image_url($thumb, 'large'))) $img = $u;
        }
    } elseif (function_exists('is_shop') && is_shop()) {
        $desc = 'فروشگاه کیدارا: خرید آنلاین لباس نوزاد، دخترانه و پسرانه؛ ست، سرهمی، کاپشن و پالتو کودک با پرداخت امن و ارسال سریع.';
    } elseif (is_singular()) {
        $post = get_queried_object();
        $map = [
            'about-us' => 'دربارهٔ کیدارا؛ فروشگاه آنلاین لباس کودک با تمرکز بر پارچهٔ نرم و ایمن، طرح‌های شاد و قیمت منصفانه.',
            'contact'  => 'راه‌های تماس با فروشگاه کیدارا برای پیگیری سفارش، مشاوره سایز و پشتیبانی خرید لباس کودک.',
            'faq'      => 'پرسش‌های پرتکرار دربارهٔ خرید از کیدارا: ارسال، پرداخت، انتخاب سایز، تعویض و مرجوعی کالا.',
        ];
        if ($post instanceof WP_Post) {
            if (isset($map[$post->post_name])) {
                $desc = $map[$post->post_name];
            } elseif ($post->post_excerpt || $post->post_content) {
                $c = kidara_seo_clip($post->post_excerpt ?: $post->post_content);
                if (mb_strlen($c) > 50) $desc = $c;
            }
            if (has_post_thumbnail($post)) $img = get_the_post_thumbnail_url($post, 'large');
            if ($post->post_type === 'post') $type = 'article';
        }
    }
    return ['desc' => $desc, 'img' => $img, 'type' => $type];
}

/* ---------- keyword-rich titles («لباس کودک» / «لباس بچگانه دخترانه و پسرانه») ---------- */

/** Gender of a product category tree: girls → دخترانه, boys → پسرانه, baby → نوزادی, else ''. */
function kidara_seo_gender_of_term(WP_Term $t): string
{
    $root = $t;
    for ($i = 0; $i < 6 && $root->parent; $i++) {
        $p = get_term($root->parent, $root->taxonomy);
        if (!$p || is_wp_error($p)) break;
        $root = $p;
    }
    return ['girls' => 'دخترانه', 'boys' => 'پسرانه', 'baby' => 'نوزادی'][$root->slug] ?? '';
}

/** Genders of a product (one or several). */
function kidara_seo_product_genders(int $id): array
{
    $g = [];
    foreach (wc_get_product_terms($id, 'product_cat') as $t) if ($x = kidara_seo_gender_of_term($t)) $g[$x] = true;
    return array_keys($g);
}

/** Make sure a name carries «بچگانه» (or کودک/نوزاد) and the gender word. «بلوز شلوار دخترانه» → «بلوز شلوار بچگانه دخترانه». */
function kidara_seo_kw_name(string $name, array $genders): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    // A product title carries its sizes at the end («… سایز ۳۰ و ۳۵»): the keywords belong before that, not after it.
    $tail = '';
    if (preg_match('/^(.+?)\s(سایز\s.*[\d۰-۹].*)$/u', $name, $m)) { $name = $m[1]; $tail = ' ' . $m[2]; }
    $has_kid = preg_match('/بچگانه|بچه\s?گانه|بچه|کودک|نوزاد|نوزادی|baby|kids?/iu', $name);
    $one = count($genders) === 1 ? $genders[0] : '';
    if ($one === 'نوزادی') {
        return ($has_kid ? $name : $name . ' نوزادی') . $tail;
    }
    if (!$has_kid) {
        if ($one && mb_strpos($name, $one) !== false) $name = preg_replace('/\s*' . $one . '/u', ' بچگانه ' . $one, $name, 1);
        elseif (preg_match('/دخترانه|پسرانه/u', $name)) $name = preg_replace('/\s*(دخترانه|پسرانه)/u', ' بچگانه $1', $name, 1);
        else $name .= ' بچگانه';
        $name = trim(preg_replace('/\s+/u', ' ', $name));
    }
    if ($one && !preg_match('/دخترانه|پسرانه|دخترونه|پسرونه/u', $name)) $name .= ' ' . $one;
    return $name . $tail;
}

/** Visible H1 for product-category archives (top categories get the full keyword phrase). */
function kidara_seo_cat_heading(WP_Term $t): string
{
    $top = ['girls' => 'لباس بچگانه دخترانه', 'boys' => 'لباس بچگانه پسرانه', 'baby' => 'لباس نوزادی'];
    if (!$t->parent && isset($top[$t->slug])) return $top[$t->slug];
    $g = kidara_seo_gender_of_term($t);
    return $t->parent ? kidara_seo_kw_name($t->name, $g ? [$g] : []) : $t->name;
}

add_filter('pre_get_document_title', function ($title) {
    $brand = 'کیدارا';
    $page = max(1, (int) get_query_var('paged'));
    $suffix = $page > 1 ? ' – صفحه ' . $page : '';
    if (is_front_page()) return 'کیدارا | فروشگاه لباس کودک و لباس بچگانه دخترانه و پسرانه';
    if (function_exists('is_shop') && is_shop()) return 'خرید لباس کودک و لباس بچگانه' . $suffix . ' | ' . $brand;
    if (function_exists('is_product') && is_product()) {
        $id = get_queried_object_id();
        return kidara_seo_kw_name(get_the_title($id), kidara_seo_product_genders($id)) . ' | ' . $brand;
    }
    if (is_product_category()) {
        $t = get_queried_object();
        $top = ['girls' => 'لباس بچگانه دخترانه | خرید لباس کودک دخترانه', 'boys' => 'لباس بچگانه پسرانه | خرید لباس کودک پسرانه', 'baby' => 'لباس نوزادی و سرهمی نوزاد | خرید لباس کودک'];
        if ($t instanceof WP_Term) return (!$t->parent && isset($top[$t->slug]) ? $top[$t->slug] : kidara_seo_cat_heading($t)) . $suffix . ' – ' . $brand;
    }
    if (is_tax('product_tag')) {
        $t = get_queried_object();
        if ($t instanceof WP_Term && $t->slug === 'autumn-winter') return 'لباس پاییزی و زمستانی بچگانه دخترانه و پسرانه' . $suffix . ' | ' . $brand;
        if ($t instanceof WP_Term && defined('KIDARA_YALDA_TAG') && $t->slug === sanitize_title(KIDARA_YALDA_TAG)) return 'لباس یلدایی بچگانه | لباس شب یلدا دخترانه و پسرانه' . $suffix . ' | ' . $brand;
        if ($t instanceof WP_Term) return kidara_seo_kw_name($t->name, []) . $suffix . ' | ' . $brand;
    }
    return $title;
}, 20);

/* ---------- robots ---------- */
add_filter('wp_robots', function (array $r) {
    $noindex = is_author() || is_date() || is_attachment() || is_404()
        || (is_singular() && in_array((int) get_queried_object_id(), kidara_seo_private_page_ids(), true))
        || (is_home() && !kidara_seo_has_posts())
        || (is_product_category() && in_array((int) get_queried_object_id(), kidara_seo_empty_cats(), true))
        // filtered / sorted shop listings are duplicates of the base listing
        || (kidara_seo_is_listing() && preg_grep('/^(?!utm_|paged$|product-page$|gclid$|fbclid$)/', array_keys($_GET)));
    if ($noindex) {
        unset($r['max-image-preview']);
        $r['noindex'] = true;
        $r['follow']  = true;
    } else {
        $r['max-snippet']       = '-1';
        $r['max-video-preview'] = '-1';
    }
    return $r;
});

function kidara_seo_is_listing(): bool
{
    return function_exists('is_shop') && (is_shop() || is_product_taxonomy());
}

/* Author archives expose the admin login name and carry no content → home. */
add_action('template_redirect', function () {
    if (is_author()) { wp_safe_redirect(home_url('/'), 301); exit; }
});
add_filter('rest_endpoints', function ($e) {
    if (!is_user_logged_in()) {
        unset($e['/wp/v2/users'], $e['/wp/v2/users/(?P<id>[\d]+)']);
    }
    return $e;
});

/* ---------- sitemap ---------- */
add_filter('wp_sitemaps_add_provider', fn($p, $name) => $name === 'users' ? false : $p, 10, 2);
add_filter('wp_sitemaps_post_types', function ($t) {
    if (!kidara_seo_has_posts()) unset($t['post']);
    return $t;
});
add_filter('wp_sitemaps_posts_query_args', function ($args, $type) {
    if ($type === 'page') $args['post__not_in'] = array_merge($args['post__not_in'] ?? [], kidara_seo_private_page_ids());
    return $args;
}, 10, 2);
add_filter('wp_sitemaps_taxonomies', function ($t) {
    return array_intersect_key($t, array_flip(['product_cat', 'product_tag']));
});
// Tags are thin listings → only campaign tags with their own landing text (Yalda) go into the sitemap.
add_filter('wp_sitemaps_taxonomies_query_args', function ($args, $tax) {
    if ($tax !== 'product_tag') return $args;
    $keep = [];
    if (defined('KIDARA_YALDA_TAG') && function_exists('kidara_yalda_active') && kidara_yalda_active()) {
        $t = get_term_by('slug', KIDARA_YALDA_TAG, 'product_tag');
        if ($t) $keep[] = (int) $t->term_id;
    }
    $args['include'] = $keep ?: [0];
    return $args;
}, 10, 2);
// Parent categories hold no products directly but list their children's — keep them.
add_filter('wp_sitemaps_taxonomies_query_args', function ($args, $tax) {
    if ($tax === 'product_cat') {
        // keep parents whose sub-tree has products; drop truly empty categories
        $args['hide_empty'] = false;
        $args['exclude'] = array_values(array_unique(array_filter(array_merge(kidara_seo_empty_cats(), [(int) get_option('default_product_cat')]))));
    }
    return $args;
}, 10, 2);

/* ---------- head tags ---------- */
add_action('wp_head', function () {
    if (is_admin()) return;
    $c     = kidara_seo_context();
    $title = wp_get_document_title();
    $url   = wp_get_canonical_url() ?: home_url(user_trailingslashit($GLOBALS['wp']->request ?? ''));
    if (is_front_page()) $url = home_url('/');
    elseif (is_tax() || is_category() || is_tag()) $url = get_term_link(get_queried_object());
    elseif (function_exists('is_shop') && is_shop()) $url = get_permalink(wc_get_page_id('shop'));
    // Page 2+ of a listing is canonical to itself, not to page 1.
    if (!is_singular() && !is_front_page() && is_paged() && !is_wp_error($url)) $url = get_pagenum_link((int) get_query_var('paged'), false);
    if (!is_wp_error($url)) $url = strtok($url, '?') ?: $url;

    $tags = [
        ['name', 'description', $c['desc']],
        ['property', 'og:locale', 'fa_IR'],
        ['property', 'og:type', $c['type'] === 'article' ? 'article' : ($c['type'] === 'product' ? 'product' : 'website')],
        ['property', 'og:site_name', get_bloginfo('name')],
        ['property', 'og:title', $title],
        ['property', 'og:description', $c['desc']],
        ['property', 'og:url', is_wp_error($url) ? home_url('/') : $url],
        ['property', 'og:image', $c['img']],
        ['name', 'twitter:card', 'summary_large_image'],
        ['name', 'twitter:title', $title],
        ['name', 'twitter:description', $c['desc']],
        ['name', 'twitter:image', $c['img']],
    ];
    foreach ($tags as [$attr, $key, $val]) {
        if ($val === '' || $val === null) continue;
        printf('<meta %s="%s" content="%s">' . "\n", $attr, esc_attr($key), esc_attr($val));
    }
    // Category / shop canonical (WP core only emits canonical for singular views)
    if (!is_singular() && !is_wp_error($url) && (is_front_page() || is_tax() || is_category() || is_tag() || (function_exists('is_shop') && is_shop()))) {
        if (!is_front_page()) printf('<link rel="canonical" href="%s">' . "\n", esc_url($url));
    }

    foreach (kidara_seo_schema() as $node) {
        echo '<script type="application/ld+json">' . wp_json_encode($node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "</script>\n";
    }
}, 2);

/* ---------- JSON-LD ---------- */
/** Cost of the first enabled flat-rate method (the shop ships at one price country-wide), null if unknown. */
function kidara_seo_flat_shipping(): ?float
{
    static $cost = false;
    if ($cost !== false) return $cost;
    $cost = null;
    if (!class_exists('WC_Shipping_Zones')) return $cost;
    $zones = array_column(WC_Shipping_Zones::get_zones(), 'shipping_methods');
    $zones[] = (new WC_Shipping_Zone(0))->get_shipping_methods(true);
    foreach ($zones as $methods) {
        foreach ($methods as $m) {
            if ($m->id === 'flat_rate' && $m->enabled === 'yes' && is_numeric($m->cost ?? null)) return $cost = (float) $m->cost;
        }
    }
    return $cost;
}

function kidara_seo_schema(): array
{
    $home  = home_url('/');
    $logo  = get_theme_file_uri('assets/img/logo.png');
    $out   = [];

    if (is_front_page()) {
        $out[] = [
            '@context' => 'https://schema.org',
            '@type'    => 'OnlineStore',
            '@id'      => $home . '#org',
            'name'     => get_bloginfo('name'),
            'url'      => $home,
            'logo'     => $logo,
            'image'    => get_theme_file_uri('assets/img/og-default.jpg'),
            'description' => KIDARA_SEO_DEFAULT_DESC,
            'telephone'   => '+989337456906',
            'areaServed'  => 'IR',
        ];
        $out[] = [
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            '@id'      => $home . '#website',
            'name'     => get_bloginfo('name'),
            'url'      => $home,
            'inLanguage' => 'fa-IR',
            'publisher'  => ['@id' => $home . '#org'],
            'potentialAction' => [
                '@type'  => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $home . '?s={search_term_string}&post_type=product'],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    if (function_exists('is_product') && is_product() && ($p = wc_get_product(get_queried_object_id()))) {
        $imgs = [];
        foreach (array_merge([$p->get_image_id()], $p->get_gallery_image_ids()) as $iid) {
            if ($iid && ($u = wp_get_attachment_image_url($iid, 'full'))) $imgs[] = $u;
        }
        // Store currency is Toman (IRT, not ISO 4217) → express in Rial for schema.org.
        $mult  = get_woocommerce_currency() === 'IRT' ? 10 : 1;
        $cur   = in_array(get_woocommerce_currency(), ['IRT', 'IRR'], true) ? 'IRR' : get_woocommerce_currency();
        $avail = $p->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
        $offer = ['@type' => 'Offer', 'url' => get_permalink($p->get_id()), 'priceCurrency' => $cur, 'availability' => $avail,
                  'itemCondition' => 'https://schema.org/NewCondition', 'seller' => ['@type' => 'Organization', 'name' => get_bloginfo('name')]];
        if ($p->is_type('variable') && (float) $p->get_variation_price('min') !== (float) $p->get_variation_price('max')) {
            $offer['@type']     = 'AggregateOffer';
            $offer['lowPrice']  = (string) round((float) $p->get_variation_price('min') * $mult);
            $offer['highPrice'] = (string) round((float) $p->get_variation_price('max') * $mult);
            $offer['offerCount'] = count($p->get_children());
        } else {
            $offer['price'] = (string) round((float) $p->get_price() * $mult);
        }
        if (($ship = kidara_seo_flat_shipping()) !== null) {
            $offer['shippingDetails'] = [
                '@type'               => 'OfferShippingDetails',
                'shippingRate'        => ['@type' => 'MonetaryAmount', 'value' => (string) round($ship * $mult), 'currency' => $cur],
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'IR'],
            ];
        }
        // Same terms as the FAQ and About pages: exchange or return within 7 days.
        $offer['hasMerchantReturnPolicy'] = [
            '@type'                => 'MerchantReturnPolicy',
            'applicableCountry'    => 'IR',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays'   => 7,
        ];
        $node = [
            '@context' => 'https://schema.org',
            '@type'    => 'Product',
            'name'     => function_exists('kidara_title_sizes') ? kidara_title_sizes($p->get_name(), $p) : $p->get_name(),
            'url'      => get_permalink($p->get_id()),
            'image'    => $imgs,
            'description' => kidara_seo_clip($p->get_short_description() ?: $p->get_description(), 500),
            'sku'      => $p->get_sku() ?: (string) $p->get_id(),
            'offers'   => $offer,
        ];
        if ($p->get_review_count() > 0) {
            $node['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $p->get_average_rating(), 'reviewCount' => $p->get_review_count()];
        }
        $out[] = $node;
    }

    // Breadcrumbs: product → its primary category chain; category → ancestors.
    $crumbs = [];
    if (function_exists('is_product') && is_product()) {
        $terms = get_the_terms(get_queried_object_id(), 'product_cat');
        if ($terms && !is_wp_error($terms)) {
            usort($terms, fn($a, $b) => count(get_ancestors($b->term_id, 'product_cat')) <=> count(get_ancestors($a->term_id, 'product_cat')));
            $crumbs = kidara_seo_term_chain($terms[0]);
        }
        $crumbs[] = [get_the_title(get_queried_object_id()), get_permalink(get_queried_object_id())];
    } elseif (function_exists('is_product_category') && is_product_category()) {
        $crumbs = kidara_seo_term_chain(get_queried_object());
    }
    if ($crumbs) {
        array_unshift($crumbs, ['خانه', $home]);
        $items = [];
        foreach ($crumbs as $i => [$name, $link]) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => html_entity_decode($name), 'item' => $link];
        }
        $out[] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
    return $out;
}

function kidara_seo_term_chain(WP_Term $t): array
{
    $chain = [];
    foreach (array_reverse(get_ancestors($t->term_id, $t->taxonomy)) as $aid) {
        $a = get_term($aid, $t->taxonomy);
        if ($a && !is_wp_error($a)) $chain[] = [$a->name, get_term_link($a)];
    }
    $chain[] = [$t->name, get_term_link($t)];
    return $chain;
}

/* ---------- removed products ---------- */
// A product URL that no longer exists (e.g. the 2026-12-16 purge): answer 410 Gone so Google drops it fast,
// but show similar products on that page (404.php reads $GLOBALS['kd_gone_q']) instead of a dead end.
add_action('template_redirect', function () {
    if (!is_404()) return;
    $path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    if (!preg_match('#^/shop/([^/]+)/?$#u', $path, $m)) return;
    $words = array_slice(array_filter(explode('-', $m[1]), fn($w) => mb_strlen($w) > 1 && !is_numeric($w)), 0, 3);
    $GLOBALS['kd_gone_q'] = implode(' ', $words);
    status_header(410);
}, 1);
