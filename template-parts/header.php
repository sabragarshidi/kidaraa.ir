<?php
defined('ABSPATH') || exit;

$kd_shop    = home_url('/shop/');
$kd_account = home_url('/my-account/');
$kd_wish    = home_url('/wishlist/');
$kd_cart    = home_url('/cart/');

$kd_cat_sub = [];
if (function_exists('kidara_shop_cats')) {
    foreach (kidara_shop_cats(true) as $kd_t) { // top level only: نوزاد / پسرانه / دخترانه
        $kd_link = get_term_link($kd_t);
        if (!is_wp_error($kd_link)) $kd_cat_sub[] = [$kd_t->name, $kd_link];
    }
}
$kd_on_shop = function_exists('is_shop') && (is_shop() || is_product_category() || is_product());
$kd_on_acc  = function_exists('is_account_page') && is_account_page();
$kd_on_cart = function_exists('is_cart') && (is_cart() || is_checkout());
$kd_on_wish = is_page('wishlist');
$kd_fx = fn(bool $on) => $on ? 'is-active rounded-2xl bg-[#e4ede6] py-1 text-accent-dark' : 'py-1 text-heading hover:text-accent';
$kd_demo_menu = [
    ['خانه', home_url('/'), []],
    ['فروشگاه', $kd_shop, $kd_cat_sub],
    ['محصولات', $kd_shop, []],
    ['وبلاگ', home_url('/blog/'), []],
    ['صفحات', '#', [['دربارهٔ ما', home_url('/about-us/')], ['تماس با ما', home_url('/contact/')], ['سؤالات متداول', home_url('/faq/')]]],
];

/** Static demo menu, same markup as wp_nav_menu output. */
$kd_fallback = function (array $args) use ($kd_demo_menu, $kd_shop) {
    $mobile = !empty($args['kd_mobile']);
    $out = '<ul class="' . esc_attr($args['menu_class']) . '">';
    foreach ($kd_demo_menu as $i => [$label, $url, $subs]) {
        // «فروشگاه»: mega panel on desktop, collapsible category rows in the off-canvas.
        if ($i === 1 && function_exists('kidara_mega_data') && kidara_mega_data()['cols']) {
            if ($mobile) { $out .= kidara_mega_mobile(); continue; }
            $out .= '<li class="menu-item menu-item-has-children kd-has-mega"><a href="' . esc_url($url) . '">' . esc_html($label) . kidara_icon('chevron-down', 'kd-mega-chev') . '</a>' . kidara_mega_desktop($kd_shop) . '</li>';
            continue;
        }
        $cls = 'menu-item' . ($subs ? ' menu-item-has-children' : '') . ($i === 0 && is_front_page() ? ' current-menu-item' : '');
        $out .= '<li class="' . $cls . '"><a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        if ($subs) {
            $out .= '<ul class="sub-menu">';
            foreach ($subs as [$sl, $su]) {
                $out .= '<li class="menu-item"><a href="' . esc_url($su) . '">' . esc_html($sl) . '</a></li>';
            }
            $out .= '</ul>';
        }
        $out .= '</li>';
    }
    echo $out . '</ul>';
};

$kd_nav_desktop = 'menu flex items-center gap-x-7.5 m-0 p-0 list-none text-sm leading-6 text-heading '
    . '[&>li]:relative [&>li>a]:relative [&>li>a]:z-10 [&>li>a]:text-heading [&>li>a:hover]:text-accent '
    . '[&>li.current-menu-item>a]:before:content-[\'\'] [&>li.current-menu-item>a]:before:absolute [&>li.current-menu-item>a]:before:z-[-1] '
    . '[&>li.current-menu-item>a]:before:start-1.25 [&>li.current-menu-item>a]:before:top-0 [&>li.current-menu-item>a]:before:w-8 [&>li.current-menu-item>a]:before:h-6 '
    . '[&>li.current-menu-item>a]:before:bg-[url(/wp-content/themes/kidara/assets/img/demo/themes/buny/images/ellipse.png)] [&>li.current-menu-item>a]:before:bg-no-repeat [&>li.current-menu-item>a]:before:bg-center [&>li.current-menu-item>a]:before:bg-contain '
    . '[&_.sub-menu]:absolute [&_.sub-menu]:start-0 [&_.sub-menu]:top-full [&_.sub-menu]:z-[9999] [&_.sub-menu]:min-w-56.25 [&_.sub-menu]:bg-white [&_.sub-menu]:border [&_.sub-menu]:border-bg-light [&_.sub-menu]:py-6.25 [&_.sub-menu]:px-5 [&_.sub-menu]:list-none [&_.sub-menu]:m-0 '
    . '[&_.sub-menu]:opacity-0 [&_.sub-menu]:invisible [&_.sub-menu]:translate-y-2.5 [&_.sub-menu]:transition-all [&_.sub-menu]:duration-300 '
    . '[&>li:hover>.sub-menu]:opacity-100 [&>li:hover>.sub-menu]:visible [&>li:hover>.sub-menu]:translate-y-0 [&>li:focus-within>.sub-menu]:opacity-100 [&>li:focus-within>.sub-menu]:visible [&>li:focus-within>.sub-menu]:translate-y-0 '
    . '[&_.sub-menu_li]:py-1.25 [&_.sub-menu_a]:text-body [&_.sub-menu_a:hover]:text-accent';

$kd_nav_mobile = 'menu m-0 p-0 list-none text-base text-heading '
    . '[&>li]:border-b [&>li]:border-border [&>li]:py-3 [&_a]:text-heading [&_a:hover]:text-accent '
    . '[&_.sub-menu]:list-none [&_.sub-menu]:m-0 [&_.sub-menu]:pt-2 [&_.sub-menu]:ps-4 [&_.sub-menu_li]:py-1.5 [&_.sub-menu_a]:text-body [&_.sub-menu_a]:text-sm';

$kd_badge = 'absolute -top-1.25 -end-1.25 w-3.75 h-3.75 rounded-full bg-accent text-white text-[10px] leading-3.75 text-center';
$kd_icon_btn = 'relative inline-flex items-center text-heading hover:text-accent transition-colors bg-transparent border-0 p-0 cursor-pointer';
$kd_sticky = 'group-[.is-sticky]/h:fixed group-[.is-sticky]/h:top-0 group-[.is-sticky]/h:inset-x-0 group-[.is-sticky]/h:bg-white group-[.is-sticky]/h:shadow-[1px_1px_10px_rgba(0,0,0,0.08)] group-[.is-sticky]/h:z-[10000]';
?>
<header id="bwp-header" class="bwp-header group/h absolute top-0 inset-x-0 z-50 w-full">
	<!-- Mobile / tablet -->
	<div class="header-mobile min-[1200px]:hidden py-3.75">
		<div class="hm-bar <?php echo $kd_sticky; ?> group-[.is-sticky]/h:py-3.75">
			<div class="container px-3.75 md:px-3.75">
				<div class="header-mobile-container flex items-center">
					<div class="flex-1 text-start">
						<button type="button" class="<?php echo $kd_icon_btn; ?>" data-kd-menu-open aria-label="<?php esc_attr_e('منو', 'kidara'); ?>"><?php echo kidara_icon('menu', 'text-[24px]'); ?></button>
					</div>
					<div class="flex-[3] flex justify-center"><?php kidara_logo('', 52); ?></div>
					<div class="flex-1 text-end">
						<a href="<?php echo esc_url($kd_cart); ?>" class="<?php echo $kd_icon_btn; ?>" aria-label="<?php esc_attr_e('سبد خرید', 'kidara'); ?>">
							<?php echo kidara_icon('shopping-bag', 'text-[24px]'); ?><?php echo kidara_cart_badge($kd_badge); ?>
						</a>
					</div>
				</div>
			</div>
		</div>
		<div class="header-mobile-fixed fixed bottom-0 start-0 z-[100] flex w-full items-center bg-white px-2 py-1 shadow-[0px_-1px_10px_rgba(0,0,0,0.06)] [&>*]:flex-1 [&>*]:text-center [&_span.lbl]:mt-0.5 [&_span.lbl]:block [&_span.lbl]:text-[11px] [&_span.lbl]:leading-none">
			<a href="<?php echo esc_url($kd_shop); ?>" class="<?php echo $kd_fx($kd_on_shop); ?>"><?php echo kidara_icon('store', 'text-[21px]'); ?><span class="lbl"><?php esc_html_e('فروشگاه', 'kidara'); ?></span></a>
			<button type="button" class="<?php echo $kd_fx(false); ?> cursor-pointer border-0 bg-transparent" data-kd-cats-open aria-controls="kd-cats"><?php echo kidara_icon('layout-grid', 'text-[21px]'); ?><span class="lbl"><?php esc_html_e('دسته‌ها', 'kidara'); ?></span></button>
			<button type="button" class="<?php echo $kd_fx(false); ?> cursor-pointer border-0 bg-transparent" data-kd-search-open><?php echo kidara_icon('search', 'text-[21px]'); ?><span class="lbl"><?php esc_html_e('جست‌وجو', 'kidara'); ?></span></button>
			<a href="<?php echo esc_url($kd_cart); ?>" class="<?php echo $kd_fx($kd_on_cart); ?> relative"><?php echo kidara_icon('shopping-bag', 'text-[21px]'); ?><?php echo kidara_cart_badge('absolute top-0 start-1/2 ms-1 w-3.5 h-3.5 rounded-full bg-accent text-white text-[9px] leading-3.5 text-center'); ?><span class="lbl"><?php esc_html_e('سبد', 'kidara'); ?></span></a>
			<a href="<?php echo esc_url($kd_account); ?>" class="<?php echo $kd_fx($kd_on_acc); ?>"><?php echo kidara_icon('user', 'text-[21px]'); ?><span class="lbl"><?php esc_html_e('حساب', 'kidara'); ?></span></a>
		</div>
		<div id="kd-cats" class="fixed inset-0 z-[99] invisible min-[1200px]:hidden [&.is-open]:visible" aria-hidden="true">
			<div class="absolute inset-0 bg-black/30 opacity-0 transition-opacity duration-200 [#kd-cats.is-open_&]:opacity-100" data-kd-cats-close></div>
			<div class="absolute inset-x-3 bottom-16 translate-y-3 rounded-2xl bg-white p-4 opacity-0 shadow-[0_8px_30px_rgba(0,0,0,0.12)] transition-all duration-200 [#kd-cats.is-open_&]:translate-y-0 [#kd-cats.is-open_&]:opacity-100">
				<div class="mb-3 flex items-center justify-between text-sm"><span class="text-muted">دسته‌بندی‌ها</span><a href="<?php echo esc_url($kd_shop); ?>" class="text-accent-dark">همهٔ محصولات</a></div>
				<?php $kd_mcols = function_exists('kidara_mega_data') ? kidara_mega_data()['cols'] : []; ?>
				<?php if ($kd_mcols) : ?>
					<ul class="m-0 grid list-none grid-cols-3 gap-3 p-0">
						<?php foreach ($kd_mcols as $kd_c) : ?>
							<li><a href="<?php echo esc_url($kd_c['url']); ?>" class="block text-center text-sm text-heading">
								<span class="mx-auto mb-1.5 block aspect-square w-full max-w-[84px] overflow-hidden rounded-full bg-bg-light"><?php if ($kd_c['img']) : ?><img src="<?php echo esc_url($kd_c['img']); ?>" alt="" class="block h-full w-full object-cover" loading="lazy"><?php endif; ?></span>
								<?php echo esc_html($kd_c['name']); ?>
							</a></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<ul class="m-0 flex list-none flex-wrap gap-2 p-0">
						<?php foreach ($kd_cat_sub as $kd_c) : ?>
							<li><a href="<?php echo esc_url($kd_c[1]); ?>" class="inline-block rounded-full border border-border px-4 py-1.5 text-sm text-heading"><?php echo esc_html($kd_c[0]); ?></a></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<!-- Desktop -->
	<div class="header-desktop max-[1199px]:hidden">
		<div class="header-wrapper py-7.5 group-[.is-sticky]/h:py-4 <?php echo $kd_sticky; ?>" data-sticky_header="1">
			<div class="container">
				<div class="header-container flex items-center relative min-h-14.5">
					<div class="header-menu flex-1">
						<nav id="main-navigation" class="bwp-navigation" aria-label="<?php esc_attr_e('منوی اصلی', 'kidara'); ?>">
							<?php
							wp_nav_menu([
								'theme_location' => 'primary',
								'container'      => false,
								'menu_class'     => $kd_nav_desktop,
								'fallback_cb'    => $kd_fallback,
							]);
							?>
						</nav>
					</div>
					<div class="header-logo flex justify-center"><?php kidara_logo('', 80); ?></div>
					<div class="header-icon flex-1 flex items-center justify-end gap-x-4.5">
						<button type="button" class="<?php echo $kd_icon_btn; ?>" data-kd-search-open aria-label="<?php esc_attr_e('جست‌وجو', 'kidara'); ?>"><?php echo kidara_icon('search', 'text-[26px]'); ?></button>
						<a href="<?php echo esc_url($kd_account); ?>" class="<?php echo $kd_icon_btn; ?>" aria-label="<?php esc_attr_e('حساب کاربری', 'kidara'); ?>"><?php echo kidara_icon('user', 'text-[26px]'); ?></a>
						<a href="<?php echo esc_url($kd_wish); ?>" class="<?php echo $kd_icon_btn; ?>" aria-label="<?php esc_attr_e('علاقه‌مندی‌ها', 'kidara'); ?>"><?php echo kidara_icon('heart', 'text-[26px]'); ?><span class="<?php echo $kd_badge; ?>">۰</span></a>
						<a href="<?php echo esc_url($kd_cart); ?>" class="<?php echo $kd_icon_btn; ?>" aria-label="<?php esc_attr_e('سبد خرید', 'kidara'); ?>"><?php echo kidara_icon('shopping-bag', 'text-[26px]'); ?><?php echo kidara_cart_badge($kd_badge); ?></a>
					</div>
				</div>
			</div>
		</div>
	</div>
</header>

<!-- Off-canvas menu -->
<div id="kd-offcanvas" class="fixed inset-0 z-[100000] invisible [&.is-open]:visible" aria-hidden="true">
	<div class="absolute inset-0 bg-black/50 opacity-0 transition-opacity duration-300 [#kd-offcanvas.is-open_&]:opacity-100" data-kd-menu-close></div>
	<aside class="absolute top-0 start-0 h-full w-75 max-w-[85%] bg-white p-6 overflow-y-auto -translate-x-full rtl:translate-x-full transition-transform duration-300 [#kd-offcanvas.is-open_&]:translate-x-0 rtl:[#kd-offcanvas.is-open_&]:translate-x-0">
		<div class="flex items-center justify-between mb-6">
			<?php kidara_logo(); ?>
			<button type="button" class="<?php echo $kd_icon_btn; ?>" data-kd-menu-close aria-label="<?php esc_attr_e('بستن', 'kidara'); ?>"><?php echo kidara_icon('x', 'text-[24px]'); ?></button>
		</div>
		<nav aria-label="<?php esc_attr_e('منوی موبایل', 'kidara'); ?>">
			<?php
			wp_nav_menu([
				'theme_location' => 'primary',
				'container'      => false,
				'menu_class'     => $kd_nav_mobile,
				'fallback_cb'    => $kd_fallback,
				'kd_mobile'      => true,
			]);
			?>
		</nav>
	</aside>
</div>

<!-- Search overlay -->
<div id="kd-search" class="fixed inset-0 z-[100001] invisible opacity-0 transition-opacity duration-300 [&.is-open]:visible [&.is-open]:opacity-100" aria-hidden="true">
	<div class="absolute inset-0 bg-black/30" data-kd-search-close></div>
	<div class="relative w-full bg-white py-4 shadow-[0_6px_24px_rgba(0,0,0,0.08)]">
		<div class="container">
			<form role="search" method="get" action="<?php echo esc_url(home_url('/')); ?>" class="mx-auto flex max-w-[640px] items-center gap-2 border-b border-border">
				<span class="text-[19px] text-muted"><?php echo kidara_icon('search', 'text-[19px]'); ?></span>
				<input type="search" name="s" value="<?php echo esc_attr(get_search_query()); ?>" placeholder="<?php esc_attr_e('جست‌وجوی محصولات', 'kidara'); ?>" class="kd-search-input flex-1 border-0 bg-transparent py-3 text-[15px] text-heading outline-0 placeholder:text-muted" data-kd-search-input>
				<input type="hidden" name="post_type" value="product">
				<button type="button" class="inline-flex size-8 cursor-pointer items-center justify-center border-0 bg-transparent p-0 text-muted hover:text-heading" data-kd-search-close aria-label="<?php esc_attr_e('بستن', 'kidara'); ?>"><?php echo kidara_icon('x', 'text-[18px]'); ?></button>
			</form>
		</div>
	</div>
</div>
