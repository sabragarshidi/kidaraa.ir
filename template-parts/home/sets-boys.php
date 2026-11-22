<?php
// Boys' sets: sub-categories of «پسرانه» whose name is a two-piece set.
get_template_part('template-parts/home/cat-slider', null, [
    'title' => 'ست‌های پسرانه', 'subtitle' => 'ست‌های راحت و شیک برای پسرهای پرانرژی',
    'cat_ids' => kidara_set_cat_ids('boys'), 'url' => home_url('/product-category/boys/'),
]);
