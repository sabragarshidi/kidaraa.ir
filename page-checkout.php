<?php
/** WooCommerce Checkout page: demo-style banner + classic shortcode (styled by assets/css/wc.css). */
get_header();
while (have_posts()) : the_post();
    get_template_part('template-parts/page-title', null, ['title' => get_the_title()]);
    ?>
    <main class="container pb-17.5">
        <div class="woocommerce kd-wc kd-wc-checkout">
            <?php
            $kd_step = function_exists('kidara_cr_phone_step_html') ? kidara_cr_phone_step_html() : '';
            echo $kd_step !== '' ? $kd_step : do_shortcode('[woocommerce_checkout]');
            ?>
        </div>
    </main>
    <?php
endwhile;
get_footer();
