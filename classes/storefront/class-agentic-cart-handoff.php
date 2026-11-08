<?php
/**
 * One-click checkout from the AgenticCart storefront (since 2.6.0).
 *
 * The shopper builds a cart in the AgenticCart chat. At checkout they are sent
 * here with a single-use ticket: https://<this-shop>/?agenticcart_checkout=<ticket>.
 * This class redeems the ticket with AgenticCart server-to-server (integration
 * token), adds the lines to the WooCommerce cart - WooCommerce computes price,
 * tax, shipping and stock as for any other cart - and redirects to the checkout.
 *
 * Replaces the per-item form POST (class-agentic-storefront-actions.php), which
 * could only carry one product per browser tab.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Cart_Handoff {
    private const PARAM = 'agenticcart_checkout';
    private const MAX_QUANTITY = 99;
    private const MAX_LINES = 50;
    private const SESSION_ITEMS = 'agenticcart_handoff_items';

    public function __construct() {
        add_action('template_redirect', array($this, 'maybe_redeem'), 5);
    }

    public function maybe_redeem() {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        // No nonce by necessity: the shopper arrives from the AgenticCart storefront
        // on another origin. The ticket itself is the credential - random, single-use,
        // short-lived, and only redeemable by AgenticCart for THIS store's integration
        // token (redeem_cart_handoff below), so a forged or reused value adds nothing.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cross-origin hand-off; authorised server-side, see above.
        if (!isset($_GET[self::PARAM])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
        $ticket = is_string($_GET[self::PARAM]) ? sanitize_key(wp_unslash($_GET[self::PARAM])) : '';

        if (!preg_match('/^[0-9a-f]{64}$/', $ticket)
            || trim((string) get_option('agenticcart_api_key', '')) === ''
            || trim((string) get_option('agenticcart_integration_token', '')) === '') {
            $this->leave(wc_get_cart_url());
        }

        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';
        $api_client = new AgenticCart_API_Client();
        $redeemed = $api_client->redeem_cart_handoff($ticket);

        if (function_exists('wc_load_cart')) {
            wc_load_cart();
        }
        if (!WC()->cart) {
            $this->leave(home_url('/'));
        }
        if (WC()->session && !WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }

        if (!($redeemed['success'] ?? false)) {
            wc_add_notice(__('This checkout link is no longer valid. Please start the checkout again from the chat.', 'agenticcart-core'), 'error');
            $this->leave(wc_get_cart_url());
        }

        // Back from the checkout and "Checkout" again must not double everything: what the
        // last hand-off added goes first. What the shopper added in the shop itself stays.
        foreach ((array) WC()->session->get(self::SESSION_ITEMS, array()) as $previous_key) {
            WC()->cart->remove_cart_item((string) $previous_key);
        }

        $added = 0;
        $item_keys = array();
        $unavailable = array();
        $limited = array();
        $own_page = null;
        $lines = array_slice((array) ($redeemed['lines'] ?? array()), 0, self::MAX_LINES);
        foreach ($lines as $line) {
            $product_id = absint($line['product_id'] ?? 0);
            $variation_id = absint($line['variation_id'] ?? 0);
            // A product with a single variation arrives under that variation's id.
            if ($variation_id === 0 && $product_id > 0 && get_post_type($product_id) === 'product_variation') {
                $variation_id = $product_id;
                $product_id = (int) wp_get_post_parent_id($variation_id);
            }
            $quantity = min(self::MAX_QUANTITY, max(1, absint($line['quantity'] ?? 1)));
            $product = $product_id > 0 ? wc_get_product($variation_id > 0 ? $variation_id : $product_id) : null;

            // External and grouped products, and a variation that leaves an option open ("any
            // size"), can only be bought on their own page: the shopper has to choose there.
            $parent = $product_id > 0 ? wc_get_product($product_id) : null;
            $open_option = $variation_id > 0 && in_array('', wc_get_product_variation_attributes($variation_id), true);
            if ($parent && get_post_status($product_id) === 'publish' && ($open_option || $parent->is_type(array('external', 'grouped')))) {
                $own_page = $own_page ?? $parent;
                continue;
            }

            // Same rules as a shopper on the shop itself: published, purchasable, in stock.
            if (!$product || get_post_status($product_id) !== 'publish' || !$product->is_purchasable() || !$product->is_in_stock()) {
                $unavailable[] = $product ? $product->get_name() : sanitize_text_field((string) ($line['title'] ?? ''));
                continue;
            }
            $attributes = $variation_id > 0 ? wc_get_product_variation_attributes($variation_id) : array();
            $available = $product->get_max_purchase_quantity();
            if ($available > 0 && $quantity > $available) {
                $quantity = $available;
                $limited[] = $product->get_name();
            }
            $item_key = WC()->cart->add_to_cart($product_id, $quantity, $variation_id, $attributes);
            if ($item_key) {
                $item_keys[] = $item_key;
                $added++;
            } else {
                $unavailable[] = $product->get_name();
            }
        }

        if (WC()->session) {
            WC()->session->set(self::SESSION_ITEMS, $item_keys);
        }

        // The order this checkout becomes is attributed to AgenticCart (since 2.7.0):
        // only the ticket's hash is kept, in the shopper's own WooCommerce session.
        if ($added > 0 && WC()->session && class_exists('AgenticCart_Order_Reporter')) {
            WC()->session->set(AgenticCart_Order_Reporter::SESSION_KEY, hash('sha256', $ticket));
        }

        $unavailable = array_filter($unavailable);
        if ($unavailable) {
            wc_add_notice(sprintf(
                /* translators: %s: comma-separated product names that could not be added to the cart. */
                __('These items are no longer available and were not added: %s', 'agenticcart-core'),
                implode(', ', $unavailable)
            ), 'notice');
        }

        if ($limited) {
            wc_add_notice(sprintf(
                /* translators: %s: comma-separated product names. */
                __('Fewer than you chose are in stock, so the available quantity was added: %s', 'agenticcart-core'),
                implode(', ', array_unique($limited))
            ), 'notice');
        }

        if ($own_page) {
            wc_add_notice(sprintf(
                /* translators: %s: product name. */
                __('Please choose the options for %s on its page.', 'agenticcart-core'),
                $own_page->get_name()
            ), 'notice');
            $this->leave($own_page->get_permalink());
        }

        $this->leave($added > 0 ? wc_get_checkout_url() : wc_get_cart_url());
    }

    private function leave(string $url): void {
        wp_safe_redirect($url);
        exit;
    }
}
