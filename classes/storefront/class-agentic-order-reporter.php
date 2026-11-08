<?php
/**
 * Order reporter (since 2.7.0)
 *
 * Tells AgenticCart which orders the AgenticCart storefront, widget or an AI
 * assistant brought in, so the merchant sees revenue per assistant and channel.
 *
 * Only two kinds of order are ever reported:
 *   1. orders checked out from an AgenticCart cart: the one-click checkout ticket's
 *      hash is kept in the WooCommerce session when the cart is handed over and
 *      copied onto the order;
 *   2. orders that WooCommerce's own order attribution (WooCommerce 8.5+) traces to
 *      an AI assistant (chatgpt.com, perplexity.ai, ... referrer or utm_source).
 * Every other order stays in the shop.
 *
 * What is sent: order id and number, status, currency, totals, refunded amount,
 * line items (product/variation id, quantity, line total), the order date, the
 * ticket hash, and the attribution source type / utm source and medium / referrer
 * HOST. Never a name, e-mail, address, phone number or payment detail.
 *
 * Sent in the background (Action Scheduler, WP-Cron fallback), never during checkout.
 *
 * @package AgenticCart_Core
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Order_Reporter {

    public const SESSION_KEY = 'agenticcart_ticket_hash';
    public const META_TICKET = '_agenticcart_ticket_hash';
    public const META_REPORTED = '_agenticcart_reported';
    public const ACTION_HOOK = 'agenticcart_report_order';
    public const ACTION_GROUP = 'agenticcart';

    /** Hosts and utm fragments of AI assistants (kept in step with AgenticCart's Analytics\Channel). */
    private const AI_HOSTS = array('chatgpt.com', 'chat.openai.com', 'openai.com', 'claude.ai', 'anthropic.com', 'gemini.google.com',
        'perplexity.ai', 'copilot.microsoft.com', 'meta.ai', 'chat.deepseek.com', 'deepseek.com', 'chat.mistral.ai', 'grok.com', 'x.ai');
    private const AI_UTM = array('chatgpt', 'openai', 'claude', 'anthropic', 'gemini', 'perplexity', 'copilot', 'deepseek', 'mistral', 'grok');

    public function __construct() {
        add_action('woocommerce_checkout_create_order', array($this, 'tag_order'), 10, 1);
        add_action('woocommerce_store_api_checkout_update_order_meta', array($this, 'tag_order'), 10, 1);
        add_action('woocommerce_order_status_changed', array($this, 'on_status_changed'), 10, 4);
        add_action('woocommerce_order_partially_refunded', array($this, 'on_refund'), 10, 1);
        add_action(self::ACTION_HOOK, array($this, 'send'), 10, 2);
    }

    /** Checkout (classic and block): carry the ticket hash from the session onto the order. */
    public function tag_order($order) {
        if (!$order instanceof WC_Order || !function_exists('WC') || !WC()->session) {
            return;
        }
        $hash = (string) WC()->session->get(self::SESSION_KEY, '');
        if (preg_match('/^[0-9a-f]{64}$/', $hash)) {
            $order->update_meta_data(self::META_TICKET, $hash);
            WC()->session->set(self::SESSION_KEY, null);
        }
    }

    public function on_status_changed($order_id, $from, $to, $order = null) {
        if (in_array($to, array('processing', 'completed'), true)) {
            $this->queue((int) $order_id, 'paid');
        } elseif ($to === 'refunded') {
            $this->queue((int) $order_id, 'refunded');
        } elseif ($to === 'cancelled') {
            $this->queue((int) $order_id, 'cancelled');
        }
    }

    public function on_refund($order_id) {
        $this->queue((int) $order_id, 'refund');
    }

    private function queue($order_id, $event) {
        if ($order_id <= 0 || trim((string) get_option('agenticcart_integration_token', '')) === '') {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !$this->is_relevant($order)) {
            return;
        }
        // One 'paid' report per order, however often the status flips between processing and completed.
        if ($event === 'paid' && $order->get_meta(self::META_REPORTED) === 'paid') {
            return;
        }
        $args = array('order_id' => $order_id, 'event' => $event);
        if (function_exists('as_enqueue_async_action') && did_action('action_scheduler_init')) {
            as_enqueue_async_action(self::ACTION_HOOK, $args, self::ACTION_GROUP);
        } else {
            wp_schedule_single_event(time(), self::ACTION_HOOK, $args);
        }
    }

    /** Background job: build the payload and send it. */
    public function send($order_id, $event) {
        $order = wc_get_order(absint($order_id));
        if (!$order || !$this->is_relevant($order)) {
            return;
        }
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';
        $result = (new AgenticCart_API_Client())->report_order_event($this->payload($order, sanitize_key((string) $event)));
        if (!empty($result['success']) && $event === 'paid') {
            $order->update_meta_data(self::META_REPORTED, 'paid');
            $order->save_meta_data();
        }
    }

    private function is_relevant(WC_Order $order) {
        if (preg_match('/^[0-9a-f]{64}$/', (string) $order->get_meta(self::META_TICKET))) {
            return true;
        }
        $attr = $this->attribution($order);
        $host = $attr['referrer'];
        foreach (self::AI_HOSTS as $ai) {
            if ($host !== '' && ($host === $ai || substr($host, -strlen('.' . $ai)) === '.' . $ai)) {
                return true;
            }
        }
        $utm = strtolower($attr['utm_source']);
        foreach (self::AI_UTM as $fragment) {
            if ($utm !== '' && strpos($utm, $fragment) !== false) {
                return true;
            }
        }
        return false;
    }

    /** WooCommerce order attribution (8.5+), host-only referrer. */
    private function attribution(WC_Order $order) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter: read the prefix exactly as WooCommerce stores it.
        $prefix = '_' . trim((string) apply_filters('wc_order_attribution_tracking_field_prefix', 'wc_order_attribution_'), '_') . '_';
        $referrer = (string) $order->get_meta($prefix . 'referrer');
        $host = $referrer !== '' ? strtolower((string) wp_parse_url($referrer, PHP_URL_HOST)) : '';
        return array(
            'source_type' => substr(sanitize_key((string) $order->get_meta($prefix . 'source_type')), 0, 30),
            'utm_source' => substr(sanitize_text_field((string) $order->get_meta($prefix . 'utm_source')), 0, 100),
            'utm_medium' => substr(sanitize_text_field((string) $order->get_meta($prefix . 'utm_medium')), 0, 100),
            'referrer' => preg_replace('/^www\./', '', $host),
        );
    }

    private function payload(WC_Order $order, $event) {
        $items = array();
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $items[] = array(
                'product_id' => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'quantity' => (int) $item->get_quantity(),
                'total' => round((float) $item->get_total(), 2),
            );
            if (count($items) >= 100) {
                break;
            }
        }
        $created = $order->get_date_created();
        return array(
            'event' => $event,
            'order_id' => (string) $order->get_id(),
            'order_number' => (string) $order->get_order_number(),
            'status' => (string) $order->get_status(),
            'currency' => (string) $order->get_currency(),
            'total' => round((float) $order->get_total(), 2),
            'refunded_total' => round((float) $order->get_total_refunded(), 2),
            'items' => $items,
            'created_at' => $created ? $created->date('c') : gmdate('c'),
            'ticket_hash' => (string) $order->get_meta(self::META_TICKET),
            'attribution' => $this->attribution($order),
        );
    }
}
