<?php
// Autumn & winter: Parsa Mod's winter line (tag autumn-winter) + warm categories (کاپشن، پافر، هودی، سویشرت، …).
get_template_part('template-parts/home/cat-slider', null, [
    'title' => 'لباس پاییز و زمستان', 'subtitle' => 'کاپشن، هودی و ست‌های گرم برای روزهای سرد',
    'cat_ids' => kidara_winter_cat_ids(), 'tag' => 'autumn-winter', 'url' => home_url('/product-tag/autumn-winter/'),
]);
