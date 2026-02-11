<?php
/**
 * Plugin Name: RX Gift Card Review Hold
 * Description: Routes orders containing PW Gift Cards Pro redemptions into a dedicated review status. Customers see "Processing". HPOS & Legacy safe. Native Woo admin tooltip + bulk actions.
 * Version: 1.0.0
 * Author: Phillips Safety Products
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) exit;

final class RX_Giftcard_Review_Hold {

    const STATUS_LABEL = 'On Hold – Gift Card Review';
    const STATUS_SLUG  = 'giftcard-review';     // Slug used by WC_Order (no wc-)
    const STATUS_KEY   = 'wc-giftcard-review';  // Key used by WP (with wc-)

    const EVAL_META    = '_rx_gc_review_evaluated';
    const NOTE_TEXT    = 'Auto-hold: Gift card used. Requires manual fraud review before production.';

    const BULK_SET     = 'rx_set_giftcard_review';
    const BULK_CLEAR   = 'rx_clear_giftcard_review';

    public static function init() {
        // Status Registration
        add_action('init', [__CLASS__, 'register_status']);
        add_filter('wc_order_statuses', [__CLASS__, 'inject_status']);

        // Order Evaluation Logic
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'evaluate_order_from_checkout'], 20, 2);
        add_action('woocommerce_payment_complete', [__CLASS__, 'evaluate_order'], 20, 1);
        add_action('woocommerce_thankyou', [__CLASS__, 'evaluate_order'], 20, 1);

        // Customer-Facing Masking
        add_filter('woocommerce_order_get_status', [__CLASS__, 'mask_for_customer'], 20, 2);

        // Admin Tooltip (The "Better Way")
        add_filter('woocommerce_admin_order_status', [__CLASS__, 'inject_tooltip_into_badge'], 999, 2);
        add_action('admin_head', [__CLASS__, 'admin_styles']);

        // Bulk Actions (Legacy + HPOS)
        add_filter('bulk_actions-edit-shop_order', [__CLASS__, 'bulk_actions']);
        add_filter('handle_bulk_actions-edit-shop_order', [__CLASS__, 'handle_bulk_actions'], 10, 3);
        add_filter('bulk_actions-woocommerce_page_wc-orders', [__CLASS__, 'bulk_actions']);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', [__CLASS__, 'handle_bulk_actions'], 10, 3);
        add_action('admin_notices', [__CLASS__, 'admin_bulk_notices']);

        // HPOS Compatibility
        add_action('before_woocommerce_init', [__CLASS__, 'declare_hpos_compatibility']);
    }

    public static function declare_hpos_compatibility() {
        if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        }
    }

    public static function register_status() {
        register_post_status(self::STATUS_KEY, [
            'label'                     => self::STATUS_LABEL,
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            'label_count'               => _n_noop(
                self::STATUS_LABEL . ' <span class="count">(%s)</span>',
                self::STATUS_LABEL . ' <span class="count">(%s)</span>'
            ),
        ]);
    }

    public static function inject_status($statuses) {
        $new = [];
        foreach ($statuses as $key => $label) {
            $new[$key] = $label;
            if ($key === 'wc-on-hold') {
                $new[self::STATUS_KEY] = self::STATUS_LABEL;
            }
        }
        return $new;
    }

    public static function evaluate_order_from_checkout($order, $data) {
        if ($order instanceof WC_Order) {
            self::evaluate_order($order->get_id());
        }
    }

    public static function evaluate_order($order_id) {
        if (!$order_id) return;
        $order = wc_get_order($order_id);
        if (!$order || $order->get_meta(self::EVAL_META, true) !== '') return;

        $status = $order->get_status();
        if (in_array($status, ['cancelled','failed','refunded','completed'], true)) return;

        $used_gc = self::used_giftcard($order);
        $order->update_meta_data(self::EVAL_META, $used_gc ? 'yes' : 'no');

        if ($used_gc) {
            $order->update_status(self::STATUS_SLUG, self::NOTE_TEXT);
        }
        $order->save();
    }

    private static function used_giftcard(WC_Order $order) {
        if (!empty($order->get_items('pw_gift_card'))) return true;

        $codes = $order->get_coupon_codes();
        foreach ($codes as $code) {
            try {
                $coupon = new WC_Coupon($code);
                if ($coupon->get_id() > 0) {
                    $type = strtolower((string)$coupon->get_discount_type());
                    if (strpos($type, 'gift') !== false) return true;
                }
            } catch (\Exception $e) {}
            if (preg_match('/^(pwgc|gc|gift)/i', $code)) return true;
        }
        return false;
    }

    public static function mask_for_customer($status, $order) {
        if ($status !== self::STATUS_SLUG || is_admin()) return $status;

        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('WC_DOING_REST_API') && WC_DOING_REST_API)) {
            return $status;
        }

        $is_account = function_exists('is_account_page') && is_account_page();
        $is_received = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received');

        return ($is_account || $is_received) ? 'processing' : $status;
    }

    /**
     * Better Tooltip Injection: 
     * Injects the 'tips' class and 'data-tip' attribute into the WooCommerce badge.
     */
    public static function inject_tooltip_into_badge($status_html, $order) {
        if (!is_admin() || !$order instanceof WC_Order) return $status_html;
        if ($order->get_status() !== self::STATUS_SLUG) return $status_html;

        $tip = esc_attr(self::NOTE_TEXT);

        // Standard WooCommerce badges use <mark class="order-status ...">
        return str_replace(
            'class="order-status', 
            'data-tip="' . $tip . '" class="tips order-status', 
            $status_html
        );
    }

    public static function admin_styles() {
        echo '<style>
            .order-status.status-giftcard-review,
            mark.status-giftcard-review {
                background: #d1ecf1 !important;
                color: #0c5460 !important;
            }
        </style>';
    }

    public static function bulk_actions($actions) {
        $actions[self::BULK_SET]   = 'Mark Gift Card Review';
        $actions[self::BULK_CLEAR] = 'Clear Gift Card Review (Processing)';
        return $actions;
    }

    public static function handle_bulk_actions($redirect_url, $action, $ids) {
        if (!in_array($action, [self::BULK_SET, self::BULK_CLEAR], true)) return $redirect_url;

        $count = 0;
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order) continue;

            if ($action === self::BULK_SET && $order->get_status() !== self::STATUS_SLUG) {
                $order->update_status(self::STATUS_SLUG, 'Bulk action: Review hold.');
                $count++;
            } elseif ($action === self::BULK_CLEAR && $order->get_status() === self::STATUS_SLUG) {
                $order->update_status('processing', 'Bulk action: Review cleared.');
                $count++;
            }
        }
        return add_query_arg(['rx_gc_bulk' => $action, 'rx_gc_cnt' => $count], $redirect_url);
    }

    public static function admin_bulk_notices() {
        if (empty($_GET['rx_gc_bulk'])) return;
        $count = isset($_GET['rx_gc_cnt']) ? intval($_GET['rx_gc_cnt']) : 0;
        $msg = ($_GET['rx_gc_bulk'] === self::BULK_SET) 
               ? "Applied review status to $count orders." 
               : "Moved $count orders back to Processing.";

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }
}

RX_Giftcard_Review_Hold::init();