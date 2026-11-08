<?php
/**
 * Public storefront actions triggered from hosted chat.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Storefront_Actions {
    private const INPUT_ACTION = 'agenticcart_action';
    private const INPUT_STREAM_KEY = 'ac_stream_key';
    private const INPUT_ORIGIN = 'ac_origin';
    private const INPUT_EXTERNAL_PRODUCT_ID = 'ac_external_product_id';
    private const INPUT_QUANTITY = 'ac_quantity';
    private const INPUT_SESSION_ID = 'ac_session_id';
    private const INPUT_ACTION_SOURCE = 'ac_action_source';
    private const MAX_QUANTITY = 10;
    private const RATE_LIMIT_WINDOW = 60;
    private const RATE_LIMIT_PER_IP = 12;
    private const RATE_LIMIT_PER_STREAM = 8;

    public function __construct() {
        add_action('template_redirect', array($this, 'maybe_handle_action'));
    }

    public function maybe_handle_action() {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        $request_method = isset($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])))
            : 'GET';
        if ($request_method !== 'POST') {
            return;
        }

        // No nonce here, by necessity rather than oversight. This POST arrives from
        // the hosted AgenticCart storefront, which runs on a different origin and is
        // not a WordPress-rendered page - it can never hold a WordPress nonce.
        //
        // The request is authorised instead by authorize_chat_action() below, which
        // asks AgenticCart server-to-server whether this stream key and origin are a
        // live storefront session for this store, before anything touches the cart.
        // Every value read here is sanitized at the point of use (sanitize_key,
        // sanitize_text_field, esc_url_raw, absint) and the product id is checked
        // against a published, purchasable product.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Cross-origin storefront POST; authorised via authorize_chat_action(), see above.
        if (!isset($_POST[self::INPUT_ACTION])) {
            return;
        }

        $action = sanitize_key($this->get_post_value(self::INPUT_ACTION));
        if (!in_array($action, array('cart_add', 'checkout_prepare', 'wishlist_add'), true)) {
            return;
        }

        $stream_key = sanitize_text_field($this->get_post_value(self::INPUT_STREAM_KEY));
        $origin = esc_url_raw($this->get_post_value(self::INPUT_ORIGIN));
        $product_id = absint($this->get_post_value(self::INPUT_EXTERNAL_PRODUCT_ID));
        $quantity = min(self::MAX_QUANTITY, max(1, absint($this->get_post_value(self::INPUT_QUANTITY))));
        $session_id = sanitize_text_field($this->get_post_value(self::INPUT_SESSION_ID));
        $action_source = sanitize_key($this->get_post_value(self::INPUT_ACTION_SOURCE));

        $fallback_url = home_url('/');
        if ($product_id > 0) {
            $product_permalink = get_permalink($product_id);
            if (is_string($product_permalink) && $product_permalink !== '') {
                $fallback_url = $product_permalink;
            }
        }

        if (!$this->is_valid_stream_key_format($stream_key) || $product_id <= 0) {
            $this->redirect_with_status($fallback_url, 'invalid_request');
        }

        // Removing the API key is the merchant's off switch. The integration
        // token is deliberately retained so the store can be paired again, but
        // no shopper action or event may run while the service is inactive.
        if (trim((string) get_option('agenticcart_api_key', '')) === ''
            || trim((string) get_option('agenticcart_integration_token', '')) === '') {
            $this->redirect_with_status($fallback_url, 'disconnected');
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            $this->redirect_with_status(home_url('/'), 'product_not_found');
        }

        // Published only. The catalog sync reads WHERE post_status = 'publish'
        // (class-agentic-bulk-processor.php), so the storefront can never
        // legitimately reference a private product - but this endpoint took an
        // arbitrary product id, which made a private product's name and price
        // reachable by adding it to the cart and following the redirect.
        if (get_post_status($product_id) !== 'publish') {
            $this->redirect_with_status(home_url('/'), 'product_not_found');
        }

        if (in_array($action, array('cart_add', 'checkout_prepare'), true) && !$product->is_purchasable()) {
            $this->redirect_with_status(get_permalink($product_id), 'not_purchasable');
        }

        // Reject repeated public POSTs locally before they can tie up PHP
        // workers with remote authorization requests. Only HMAC fingerprints
        // are stored, never the source address or stream key itself.
        if ($this->is_rate_limited($stream_key)) {
            $this->redirect_with_status($fallback_url, 'rate_limited');
        }

        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';

        $api_client = new AgenticCart_API_Client();
        $authorization = $api_client->authorize_chat_action($stream_key, $origin);
        if (!($authorization['success'] ?? false)) {
            $this->redirect_with_status($fallback_url, 'forbidden');
        }

        if (in_array($action, array('cart_add', 'checkout_prepare'), true) && function_exists('wc_load_cart')) {
            wc_load_cart();
        }

        switch ($action) {
            case 'cart_add':
                $added = WC()->cart ? WC()->cart->add_to_cart($product_id, $quantity) : false;
                if (!$added) {
                    $this->redirect_with_status(get_permalink($product_id), 'cart_add_failed');
                }
                if (function_exists('wc_add_notice')) {
                    wc_add_notice(sprintf(
                        /* translators: %s: product name added to the cart. */
                        __('Added %s to your cart.', 'agenticcart-core'),
                        $product->get_name()
                    ), 'success');
                }
                $this->track_action($api_client, 'cart_add', $product, $quantity, $session_id, $action_source);
                $this->redirect_with_status(wc_get_cart_url(), 'cart_added');
                break;

            case 'checkout_prepare':
                $added = WC()->cart ? WC()->cart->add_to_cart($product_id, $quantity) : false;
                if (!$added) {
                    $this->redirect_with_status(get_permalink($product_id), 'checkout_prepare_failed');
                }
                if (function_exists('wc_add_notice')) {
                    wc_add_notice(sprintf(
                        /* translators: %s: product name prepared for checkout. */
                        __('Prepared %s for checkout.', 'agenticcart-core'),
                        $product->get_name()
                    ), 'success');
                }
                $this->track_action($api_client, 'checkout_prepare', $product, $quantity, $session_id, $action_source);
                $this->redirect_with_status(wc_get_checkout_url(), 'checkout_ready');
                break;

            case 'wishlist_add':
                $this->add_to_wishlist($product_id);
                $this->track_action($api_client, 'wishlist_add', $product, 1, $session_id, $action_source);
                $this->redirect_with_status(get_permalink($product_id), 'wishlist_added');
                break;
        }
    }

    private function add_to_wishlist(int $product_id): void {
        $wishlist = $this->get_wishlist();
        if (!in_array($product_id, $wishlist, true)) {
            $wishlist[] = $product_id;
        }

        if (is_user_logged_in()) {
            update_user_meta(get_current_user_id(), 'agenticcart_wishlist', array_values($wishlist));
            return;
        }

        if (function_exists('WC') && WC()->session) {
            WC()->session->set('agenticcart_wishlist', array_values($wishlist));
        }
    }

    private function get_wishlist(): array {
        if (is_user_logged_in()) {
            $wishlist = get_user_meta(get_current_user_id(), 'agenticcart_wishlist', true);
            return is_array($wishlist) ? array_map('absint', $wishlist) : array();
        }

        if (function_exists('WC') && WC()->session) {
            $wishlist = WC()->session->get('agenticcart_wishlist', array());
            return is_array($wishlist) ? array_map('absint', $wishlist) : array();
        }

        return array();
    }

    /**
     * Validate the signed stream-key envelope before making an external request.
     */
    private function is_valid_stream_key_format(string $stream_key): bool {
        return strlen($stream_key) <= 2048
            && preg_match('/^sk_[A-Za-z0-9_-]+\.[a-f0-9]{64}$/', $stream_key) === 1;
    }

    /**
     * Apply per-source and per-stream fixed-window limits.
     */
    private function is_rate_limited(string $stream_key): bool {
        $secret = wp_salt('nonce');
        $buckets = array(
            array(
                'key' => 'agenticcart_action_rl_s_' . substr(hash_hmac('sha256', $stream_key, $secret), 0, 32),
                'limit' => self::RATE_LIMIT_PER_STREAM,
            ),
        );

        $remote_address = isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']))
            : '';
        if (filter_var($remote_address, FILTER_VALIDATE_IP)) {
            $buckets[] = array(
                'key' => 'agenticcart_action_rl_i_' . substr(hash_hmac('sha256', $remote_address, $secret), 0, 32),
                'limit' => self::RATE_LIMIT_PER_IP,
            );
        }

        foreach ($buckets as $bucket) {
            if ($this->increment_rate_limit($bucket['key'], $bucket['limit'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Increment a short-lived fixed-window bucket.
     */
    private function increment_rate_limit(string $key, int $limit): bool {
        $now = time();
        $bucket = get_transient($key);

        if (!is_array($bucket)
            || !isset($bucket['started'], $bucket['count'])
            || ($now - (int) $bucket['started']) >= self::RATE_LIMIT_WINDOW) {
            $bucket = array('started' => $now, 'count' => 0);
        }

        if ((int) $bucket['count'] >= $limit) {
            return true;
        }

        $bucket['count'] = (int) $bucket['count'] + 1;
        set_transient($key, $bucket, self::RATE_LIMIT_WINDOW * 2);

        return false;
    }

    /**
     * Read one raw POST value as a string.
     *
     * Returns it UNSANITIZED on purpose: the callers each apply the sanitizer that
     * fits the field (sanitize_key for the action, esc_url_raw for the origin,
     * absint for ids and quantity, sanitize_text_field for the rest). Sanitizing
     * generically here would mangle the origin URL while adding nothing.
     *
     * Nonce verification is covered in maybe_handle_action() - see the note there
     * on why a cross-origin storefront POST cannot carry a WordPress nonce.
     */
    private function get_post_value(string $key): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- See maybe_handle_action(); request is authorised via authorize_chat_action().
        if (!isset($_POST[$key]) || is_array($_POST[$key])) {
            // is_array guard: casting an array to string yields "Array" plus a PHP
            // warning, so ac_stream_key[]=x was enough to write a notice into the
            // store's error log on every request.
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per-field by every caller, see the docblock.
        return (string) wp_unslash($_POST[$key]);
    }

    private function track_action(AgenticCart_API_Client $api_client, string $event_type, WC_Product $product, int $quantity, string $session_id, string $action_source): void {
        $payload = array(
            'session_id' => $session_id,
            'product_external_id' => (string) $product->get_id(),
            'product_title' => $product->get_name(),
            'metadata' => array(
                'quantity' => max(1, $quantity),
                'action_source' => $action_source,
                'store_url' => get_site_url(),
            ),
        );

        $result = $api_client->track_storefront_action($event_type, $payload);
        if (!($result['success'] ?? false) && defined('WP_DEBUG') && WP_DEBUG) {
            AgenticCart_Core::debug_log(sprintf(
                '[AgenticCart Storefront] Failed to track %s for product %d: %s',
                $event_type,
                $product->get_id(),
                isset($result['error']) ? (string) $result['error'] : 'unknown error'
            ));
        }
    }

    private function redirect_with_status(string $url, string $status): void {
        $url = $url !== '' ? $url : home_url('/');
        $target = add_query_arg('agenticcart_storefront', sanitize_key($status), $url);
        wp_safe_redirect($target);
        exit;
    }
}
