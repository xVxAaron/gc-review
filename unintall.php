<?php
/**
 * Uninstall RX Gift Card Review Hold
 *
 * Migrates orders from custom status back to native 'on-hold'
 * and wipes the evaluation meta data.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) exit;

global $wpdb;

// Table column values
$legacy_custom_status = 'wc-giftcard-review';
$legacy_native_status = 'wc-on-hold';
$hpos_custom_status   = 'giftcard-review';
$hpos_native_status   = 'on-hold';

$meta_key = '_rx_gc_review_evaluated';

/**
 * 1) MIGRATE ORDERS
 */

// Handle Legacy: wp_posts
$wpdb->update(
    $wpdb->posts,
    ['post_status' => $legacy_native_status],
    ['post_status' => $legacy_custom_status],
    ['%s'],
    ['%s']
);

// Handle HPOS: wc_orders (if present)
$orders_table = $wpdb->prefix . 'wc_orders';
if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $orders_table)) === $orders_table) {
    $wpdb->update(
        $orders_table,
        ['status' => $hpos_native_status],
        ['status' => $hpos_custom_status],
        ['%s'],
        ['%s']
    );
}

/**
 * 2) DELETE METADATA
 */

// Legacy postmeta
$wpdb->delete($wpdb->postmeta, ['meta_key' => $meta_key], ['%s']);

// HPOS meta table (if present)
$hpos_meta_table = $wpdb->prefix . 'wc_order_meta';
if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $hpos_meta_table)) === $hpos_meta_table) {
    $wpdb->delete($hpos_meta_table, ['meta_key' => $meta_key], ['%s']);
}

// Clear caches to ensure the UI reflects the status change immediately
wp_cache_flush();