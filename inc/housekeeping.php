<?php
/**
 * Disk housekeeping — the cPanel plan is 2 GB.
 * Tamineto's product.updated webhook fires on every supplier sync (~850 products, many times a day) and WooCommerce logged
 * each successful delivery as INFO in uploads/wc-logs/webhooks-delivery-*.log: ~50 MB/day. Keep only failed deliveries.
 */
defined('ABSPATH') || exit;

add_filter('woocommerce_logger_log_message', function ($message, $level, $context = []) {
    if (($context['source'] ?? '') !== 'webhooks-delivery' || !in_array($level, ['info', 'debug', 'notice'], true)) return $message;
    $text = is_string($message) ? $message : print_r($message, true);
    return preg_match('/\[Code\]\s*=>\s*2\d\d\b/', $text) ? null : $message;   // 2xx = delivered fine → not logged
}, 10, 3);
