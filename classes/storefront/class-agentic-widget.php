<?php
/**
 * The AgenticCart shopping assistant on this shop's own pages (since 2.6.0).
 *
 * One switch in the plugin settings instead of pasting a script tag: when on, the
 * widget script is printed in the footer with the store's embed token (fetched
 * from AgenticCart with the integration token, refreshed daily) and this shop's
 * checkout URL, so a cart built in the chat continues to WooCommerce's checkout.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Widget {
    public const OPTION_ENABLED = 'agenticcart_widget_enabled';
    public const OPTION_TOKEN = 'agenticcart_widget_token';
    public const OPTION_SCRIPT = 'agenticcart_widget_script_url';
    public const OPTION_ERROR = 'agenticcart_widget_error';
    private const REFRESH_TRANSIENT = 'agenticcart_widget_refreshed';

    public function __construct() {
        add_action('wp_footer', array($this, 'print_widget'), 50);
        add_action('admin_init', array($this, 'maybe_refresh'));
    }

    public static function is_enabled(): bool {
        return (bool) get_option(self::OPTION_ENABLED, false);
    }

    /** Fetch the embed token now; returns an error message or ''. */
    public static function refresh(): string {
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';
        $result = (new AgenticCart_API_Client())->get_widget_config();
        if (!($result['success'] ?? false)) {
            $error = (string) ($result['error'] ?? __('The assistant could not be loaded.', 'agenticcart-core'));
            update_option(self::OPTION_ERROR, $error, false);
            return $error;
        }
        update_option(self::OPTION_TOKEN, $result['embed_token'], false);
        update_option(self::OPTION_SCRIPT, $result['script_url'], false);
        delete_option(self::OPTION_ERROR);
        set_transient(self::REFRESH_TRANSIENT, 1, DAY_IN_SECONDS);
        return '';
    }

    /** Daily refresh, from wp-admin only - never a remote call while rendering a shop page. */
    public function maybe_refresh() {
        if (self::is_enabled() && !get_transient(self::REFRESH_TRANSIENT) && current_user_can('manage_options')) {
            self::refresh();
        }
    }

    public function print_widget() {
        // Removing the API key is the merchant's off switch, for the assistant too.
        if (is_admin() || !self::is_enabled() || trim((string) get_option('agenticcart_api_key', '')) === '') {
            return;
        }
        $token = (string) get_option(self::OPTION_TOKEN, '');
        $script = (string) get_option(self::OPTION_SCRIPT, '');
        if (!preg_match('/^embed_[0-9a-f]{32}$/', $token) || !preg_match('#^https://[^\s"<>]+/chat\.js$#', $script)) {
            return;
        }
        // Checkout and cart pages are where the shopper pays - the assistant stays out of the way there.
        if (function_exists('is_checkout') && (is_checkout() || is_cart())) {
            return;
        }
        $checkout = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '';
        printf(
            '<script src="%s" data-token="%s" data-checkout-url="%s" async></script>' . "\n", // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Third-party embed with data attributes, printed in the footer by design.
            esc_url($script),
            esc_attr($token),
            esc_url($checkout)
        );
    }
}
