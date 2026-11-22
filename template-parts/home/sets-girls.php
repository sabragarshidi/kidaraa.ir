<?php
// Girls' sets (بلوز شلوار، هودی شلوار، تیشرت شلوارک، …): sub-categories of «دخترانه» whose name is a two-piece set.
get_template_part('template-parts/home/cat-slider', null, [
    'title' => 'ست‌های دخترانه', 'subtitle' => 'بلوز شلوار، هودی و تیشرت ست، آماده برای هر روز',
    'cat_ids' => kidara_set_cat_ids('girls'), 'url' => home_url('/product-category/girls/'),
]);
