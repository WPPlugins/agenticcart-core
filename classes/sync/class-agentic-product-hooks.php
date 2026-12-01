<?php
/**
 * Real-Time Product Sync Hooks
 *
 * Listens to WooCommerce product changes and pushes them to AgenticCart as they
 * happen, so the storefront agent quotes the current price and stops offering
 * products the merchant removed.
 *
 * History worth knowing before editing this file: these hooks existed, were
 * removed in favour of a bulk-sync-only model when the server's incremental
 * endpoint was retired, and are back because the server side came back better.
 * Delta payloads are now consumed by CollectionManager::refreshCurated(), which
 * re-runs the mapper, refreshes the search row and hands the change to the
 * catalog index the chat searches. Nothing here needs to know any
 * of that — it just has to send the change.
 *
 * Hooks:
 * - Product save/update      -> queue the product
 * - Variation save/stock     -> queue the PARENT (raw_products is keyed by parent)
 * - Trash / delete / unpublish -> queue a deletion marker (soft-delete server side)
 * - Untrash / re-publish     -> queue the product again, which reactivates it
 *
 * Everything is debounced onto 'shutdown': a bulk edit of 500 products produces
 * a handful of batched requests, not 500. Nothing is dropped — the queue is
 * chunked, not truncated.
 *
 * IMPORTANT: deltas are sent with sync_mode='realtime' and NO sync job id. The
 * server only runs FeedDeactivator (which deactivates everything missing from a
 * sync) for a completed, job-tracked full sync. A delta that carried a job id
 * would look like "the catalog now contains one product".
 *
 * @package AgenticCart
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Product_Hooks {

    /**
     * Singleton instance
     */
    private static $instance = null;

    /**
     * API client instance
     */
    private $api_client = null;

    /**
     * Bulk processor instance (for payload building)
     */
    private $bulk_processor = null;

    /**
     * Queue of product IDs to sync (for debouncing)
     */
    private $pending_syncs = [];

    /**
     * Queue of product deletions to sync (for debouncing)
     */
    private $pending_deletions = [];

    /**
     * Flag to prevent recursive hooks
     */
    private $is_syncing = false;

    /**
     * Max products per batch to prevent timeout
     * Note: All queued products are processed in chunks, none are dropped
     */
    const MAX_BATCH_SIZE = 50;

    /**
     * Retry queue for deltas that failed to reach AgenticCart.
     *
     * Why this exists: the API client retries a few times on TIMEOUTS, and that
     * was the whole story. Any other failure - a 500, DNS trouble, connection
     * refused, the server briefly down for a deploy - was logged and dropped.
     * And unlike Shopify, WooCommerce has no counterpart that redelivers: if the
     * push is lost, the price change is lost with it until a human presses
     * "Sync now". So the storefront could quote an old price indefinitely, with
     * nothing anywhere reporting a problem.
     *
     * The queue holds product IDs, never payloads. On retry the payload is
     * rebuilt from the live product, so a product edited twice while offline
     * syncs its CURRENT state rather than a stale snapshot.
     */
    const RETRY_OPTION   = 'agenticcart_retry_queue';
    const RETRY_HOOK     = 'agenticcart_retry_sync';
    /** Give up after this many rounds so a permanently broken store stops trying forever. */
    const MAX_RETRY_ROUNDS = 5;
    /** Backoff per round, in seconds: 1min, 5min, 15min, 1h, 3h. */
    const RETRY_BACKOFF  = [60, 300, 900, 3600, 10800];
    /** Hard cap so a catastrophic outage cannot grow an unbounded wp_options row. */
    const MAX_RETRY_ITEMS = 500;

    /**
     * Get singleton instance
     */
    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor - register hooks
     */
    private function __construct() {
        // Only register hooks if license is valid and integration exists
        if (!$this->should_enable_hooks()) {
            return;
        }

        // Product create/update hooks
        add_action('woocommerce_update_product', [$this, 'on_product_save'], 10, 2);
        add_action('woocommerce_new_product', [$this, 'on_product_save'], 10, 2);
        // SEO, translation and import plugins often save through WordPress directly.
        add_action('save_post_product', [$this, 'on_product_save'], 10, 1);

        // Variation hooks - sync parent when variation changes
        add_action('woocommerce_update_product_variation', [$this, 'on_variation_save'], 10, 2);
        add_action('woocommerce_new_product_variation', [$this, 'on_variation_save'], 10, 2);
        add_action('woocommerce_save_product_variation', [$this, 'on_variation_save'], 10, 2); // Safety net for some WC flows

        // Product delete/trash hooks
        add_action('wp_trash_post', [$this, 'on_product_trash'], 10, 1);
        add_action('before_delete_post', [$this, 'on_product_delete'], 10, 1);

        // Untrash (restore) hook
        add_action('untrash_post', [$this, 'on_product_untrash'], 10, 1);

        // Stock changes (can happen without product save)
        add_action('woocommerce_product_set_stock', [$this, 'on_stock_change'], 10, 1);
        add_action('woocommerce_variation_set_stock', [$this, 'on_variation_stock_change'], 10, 1);

        // Status transitions (publish → draft/private = unpublish)
        add_action('transition_post_status', [$this, 'on_status_transition'], 10, 3);

        // Shutdown hook to process debounced syncs
        add_action('shutdown', [$this, 'process_pending_syncs'], 10);

        // Shipping zones (TODO.md §134): a change is sent right away, so the merchant's Google Merchant Center
        // shipping can follow. A zone, its regions and its methods are saved through different paths; the method's
        // costs live in an option per method instance.
        add_action('woocommerce_after_shipping_zone_object_save', [$this, 'on_shipping_change'], 10, 0);
        add_action('woocommerce_delete_shipping_zone', [$this, 'on_shipping_change'], 10, 0);
        add_action('woocommerce_shipping_zone_method_added', [$this, 'on_shipping_change'], 10, 0);
        add_action('woocommerce_shipping_zone_method_deleted', [$this, 'on_shipping_change'], 10, 0);
        add_action('woocommerce_shipping_zone_method_status_toggled', [$this, 'on_shipping_change'], 10, 0);
        add_action('updated_option', [$this, 'on_shipping_option'], 10, 1);
        add_action('added_option', [$this, 'on_shipping_option'], 10, 1);
        add_action('shutdown', [$this, 'push_shipping_change'], 20);

        // Retry queue handler. Registered here rather than unconditionally,
        // because a store that is no longer connected or licensed has nothing
        // to retry against - should_enable_hooks() has already gated that.
        add_action(self::RETRY_HOOK, [$this, 'process_retry_queue']);

        // Log that hooks are active
        AgenticCart_Core::debug_log('[AgenticCart] Real-time product sync hooks registered');
    }

    /**
     * Check if hooks should be enabled
     */
    private function should_enable_hooks() {
        // No merchant-facing on/off switch. The old "Enable Live Updates"
        // toggle is deliberately not coming back: a merchant who turns it off
        // gets a silently stale catalog and a storefront quoting old prices,
        // and blames the product rather than the setting. The developer
        // override below stays as an escape hatch for a pathological store.

        // Check for integration ID (means first sync completed)
        $integration_id = get_option('agenticcart_integration_id', '');
        if (empty($integration_id)) {
            return false;
        }

        // Check license is valid
        $license_check = AgenticCart_Core::is_license_valid();
        if (!$license_check['valid']) {
            return false;
        }

        // Allow disabling via config (developer override)
        $config = AgenticCart_Core::get_config();
        if (isset($config['sync']['realtime_enabled']) && !$config['sync']['realtime_enabled']) {
            return false;
        }

        return true;
    }

    /**
     * Get API client (lazy load)
     */
    private function get_api_client() {
        if ($this->api_client === null) {
            $file = __DIR__ . '/class-agentic-api-client.php';
            if (file_exists($file)) {
                require_once $file;
            }
            $this->api_client = new AgenticCart_API_Client();
        }
        return $this->api_client;
    }

    /**
     * Get bulk processor (lazy load)
     * Used for building product payloads with identical structure to bulk sync
     */
    private function get_bulk_processor() {
        if ($this->bulk_processor === null) {
            $file = __DIR__ . '/class-agentic-bulk-processor.php';
            if (file_exists($file)) {
                require_once $file;
            }
            $this->bulk_processor = new AgenticCart_Bulk_Processor();
        }
        return $this->bulk_processor;
    }

    /**
     * Handle product save/update
     *
     * @param int $product_id
     * @param WC_Product $product
     */
    public function on_product_save($product_id, $product = null) {
        if ($this->is_syncing) {
            return;
        }

        // Skip auto-drafts and revisions
        if (wp_is_post_autosave($product_id) || wp_is_post_revision($product_id)) {
            return;
        }

        // Only sync published products
        $post_status = get_post_status($product_id);
        if ($post_status !== 'publish') {
            return;
        }

        // Queue for sync
        $this->queue_product_sync($product_id);
    }

    /**
     * Handle variation save - sync parent product
     *
     * @param int $variation_id
     * @param WC_Product_Variation $variation
     */
    public function on_variation_save($variation_id, $variation = null) {
        if ($this->is_syncing) {
            return;
        }

        // Get parent product ID
        $parent_id = wp_get_post_parent_id($variation_id);
        if ($parent_id) {
            $this->queue_product_sync($parent_id);
        }
    }

    /**
     * Handle product trash
     *
     * Also handles variation trash - syncs parent to trigger orphan detection
     *
     * @param int $post_id
     */
    public function on_product_trash($post_id) {
        $post_type = get_post_type($post_id);

        // Handle variation trash: sync parent so server detects orphan
        if ($post_type === 'product_variation') {
            $parent_id = wp_get_post_parent_id($post_id);
            if ($parent_id) {
                $this->queue_product_sync($parent_id);
            }
            return;
        }

        if ($post_type !== 'product') {
            return;
        }

        $this->queue_product_deletion($post_id, 'trashed');
    }

    /**
     * Handle product permanent delete
     *
     * Also handles variation delete - syncs parent to trigger orphan detection
     *
     * @param int $post_id
     */
    public function on_product_delete($post_id) {
        $post_type = get_post_type($post_id);

        // Handle variation delete: sync parent so server detects orphan
        if ($post_type === 'product_variation') {
            $parent_id = wp_get_post_parent_id($post_id);
            if ($parent_id) {
                $this->queue_product_sync($parent_id);
            }
            return;
        }

        if ($post_type !== 'product') {
            return;
        }

        $this->queue_product_deletion($post_id, 'deleted');
    }

    /**
     * Handle product untrash (restore)
     *
     * Also handles variation untrash - syncs parent
     *
     * @param int $post_id
     */
    public function on_product_untrash($post_id) {
        $post_type = get_post_type($post_id);

        // Handle variation untrash: sync parent
        if ($post_type === 'product_variation') {
            $parent_id = wp_get_post_parent_id($post_id);
            if ($parent_id) {
                $this->queue_product_sync($parent_id);
            }
            return;
        }

        if ($post_type !== 'product') {
            return;
        }

        // Re-sync the product
        $this->queue_product_sync($post_id);
    }

    /**
     * Handle post status transitions (publish → draft/private = unpublish)
     *
     * IMPORTANT: Catches the case where a product is unpublished but not trashed.
     * Without this, unpublished products would remain active server-side.
     *
     * Also handles variation status changes - syncs parent to detect orphans.
     *
     * @param string $new_status
     * @param string $old_status
     * @param WP_Post $post
     */
    public function on_status_transition($new_status, $old_status, $post) {
        if ($this->is_syncing) {
            return;
        }

        // Guard against unexpected $post types
        if (!$post instanceof WP_Post) {
            return;
        }

        // Handle variation status changes - sync parent
        // Catches bulk-edits and plugin changes that bypass save hooks
        if ($post->post_type === 'product_variation') {
            // Trash already handled by wp_trash_post
            if ($new_status === 'trash') {
                return;
            }
            $parent_id = wp_get_post_parent_id($post->ID);
            if ($parent_id) {
                $this->queue_product_sync($parent_id);
            }
            return;
        }

        if ($post->post_type !== 'product') {
            return;
        }

        // IMPORTANT: Trash is already handled by wp_trash_post hook
        // Skip here to avoid duplicate API calls
        if ($new_status === 'trash') {
            return;
        }

        // Product was published, now is draft/private/pending/future → treat as unpublish (soft-delete)
        // 'future' included so scheduled products don't appear until actually published
        $unpublish_statuses = ['draft', 'private', 'pending', 'future'];
        if ($old_status === 'publish' && in_array($new_status, $unpublish_statuses, true)) {
            $this->queue_product_deletion($post->ID, 'unpublished');
            return;
        }

        // Product was not published, now is → sync it
        if ($old_status !== 'publish' && $new_status === 'publish') {
            $this->queue_product_sync($post->ID);
        }
    }

    /**
     * Handle stock change without full product save
     *
     * @param WC_Product $product
     */
    public function on_stock_change($product) {
        if ($this->is_syncing) {
            return;
        }

        // Defensive check - stock hooks can fire before WC is fully loaded
        if (!$product || !is_object($product) || !method_exists($product, 'get_id')) {
            return;
        }

        $product_id = $product->get_id();
        if ($product_id) {
            $this->queue_product_sync($product_id);
        }
    }

    /**
     * Handle variation stock change - sync parent
     *
     * @param WC_Product_Variation $variation
     */
    public function on_variation_stock_change($variation) {
        if ($this->is_syncing) {
            return;
        }

        // Defensive check - stock hooks can fire before WC is fully loaded
        if (!$variation || !is_object($variation) || !method_exists($variation, 'get_parent_id')) {
            return;
        }

        $parent_id = $variation->get_parent_id();
        if ($parent_id) {
            $this->queue_product_sync($parent_id);
        }
    }

    /**
     * Queue a product for sync (debounced)
     *
     * @param int $product_id
     */
    private function queue_product_sync($product_id) {
        $product_id = (int) $product_id;

        // AgenticCart's own write-back (since 2.8.0) is not a merchant change: the
        // server already knows these values, re-sending them would be pure traffic.
        if (class_exists('AgenticCart_Writeback') && AgenticCart_Writeback::$applying) {
            return;
        }

        // Add to pending queue if not already there
        if (!in_array($product_id, $this->pending_syncs, true)) {
            $this->pending_syncs[] = $product_id;
        }
    }

    /** @var bool a shipping zone or one of its methods changed in this request */
    private $shipping_changed = false;

    public function on_shipping_change() {
        $this->shipping_changed = true;
    }

    /** A shipping method's own settings (cost, minimum amount) are an option named after the method and its instance. */
    public function on_shipping_option($option) {
        if (is_string($option) && preg_match('/^woocommerce_(flat_rate|free_shipping|local_pickup)_\d+_settings$/', $option)) {
            $this->shipping_changed = true;
        }
    }

    /** Once per request, after everything is saved: the shop's settings with the zones as they are now. */
    public function push_shipping_change() {
        if (!$this->shipping_changed) {
            return;
        }
        $this->shipping_changed = false;
        $result = $this->get_api_client()->push_settings();   // loads the client's file on first use
        if (empty($result['success'])) {
            // Not lost: the zones also travel with every product sync.
            AgenticCart_Core::debug_log('[AgenticCart] Shipping zones not sent right away: ' . (string) ($result['error'] ?? 'unknown'));
        }
    }

    /**
     * Process pending syncs on shutdown (debounced)
     *
     * IMPORTANT: All queued products are processed in chunks.
     * No products are dropped - this prevents data loss during bulk actions.
     */
    public function process_pending_syncs() {
        if ((empty($this->pending_syncs) && empty($this->pending_deletions)) || $this->is_syncing) {
            return;
        }

        $this->is_syncing = true;

        try {
            // Deduplicate and convert to array values
            $product_ids = array_values(array_unique($this->pending_syncs));

            // Process ALL products in chunks (no dropping!)
            // This ensures bulk edits don't lose any updates
            $chunks = array_chunk($product_ids, self::MAX_BATCH_SIZE);

            foreach ($chunks as $chunk) {
                $this->sync_products($chunk);
            }

            if (count($chunks) > 1) {
                AgenticCart_Core::debug_log('[AgenticCart] Processed ' . count($product_ids) . ' products in ' . count($chunks) . ' batches');
            }

            if (!empty($this->pending_deletions)) {
                $deletions = array_values($this->pending_deletions);
                $deletion_chunks = array_chunk($deletions, self::MAX_BATCH_SIZE);

                foreach ($deletion_chunks as $chunk) {
                    $this->sync_product_deletions($chunk);
                }
            }

        } catch (Throwable $e) {
            AgenticCart_Core::debug_log('[AgenticCart] Real-time sync error: ' . $e->getMessage());
        } finally {
            $this->is_syncing = false;
            $this->pending_syncs = [];
            $this->pending_deletions = [];
        }
    }

    /**
     * Sync multiple products to API
     *
     * @param array $product_ids
     */
    private function sync_products($product_ids) {
        if (empty($product_ids)) {
            return;
        }

        $api_client = $this->get_api_client();

        if (!$api_client->has_license_key()) {
            return;
        }

        // Build payloads using bulk processor's method
        $products = [];
        foreach ($product_ids as $product_id) {
            $payload = $this->build_single_product_payload($product_id);
            if ($payload) {
                $products[] = [
                    'external_product_id' => (string) $product_id,
                    'raw_product' => $payload,
                    'product_type' => sanitize_key((string) ($payload['type'] ?? 'simple'))
                ];
            }
        }

        if (empty($products)) {
            return;
        }

        // sync_complete=false, total=0, no session token, mode='realtime'.
        // The zero/false arguments are what keep this a DELTA: the server
        // creates no sync job for it, so the full-sync deactivation sweep
        // cannot fire and take the rest of the catalog with it.
        $result = $api_client->sync_raw_products($products, false, 0, self::MAX_BATCH_SIZE, null, 'realtime');

        $count = count($products);
        $ok = !empty($result['success']);

        // A timeout is unconfirmed, not successful. Upserts are idempotent, so
        // queueing the IDs is safe and prevents a real failed write from leaving
        // the hosted catalog stale indefinitely.
        $unconfirmed = !empty($result['timeout_unconfirmed']);

        // A copy of the shop will get the same answer every time: nothing to retry.
        if (!$ok && ($result['code'] ?? '') !== 'other_install') {
            // Remember the IDS, not the payloads: on retry we rebuild from the
            // live product, so a product edited again in the meantime syncs its
            // current state instead of the snapshot that failed.
            $this->remember_failed('products', array_column($products, 'external_product_id'));
        }

        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart] Real-time sync: %d products - %s',
            $count,
            $ok ? 'success' : ($unconfirmed ? 'timeout, queued for retry' : 'failed, queued for retry')
        ));
    }

    /**
     * Build payload for a single product
     *
     * Reuses AgenticCart_Bulk_Processor to ensure identical payload structure
     * between initial bulk sync and real-time updates.
     *
     * @param int $product_id
     * @return array|null
     */
    private function build_single_product_payload($product_id) {
        // Quick check if product is published before loading bulk processor
        $post_status = get_post_status($product_id);
        if ($post_status !== 'publish') {
            return null;
        }

        // Use bulk processor for consistent payload structure
        $processor = $this->get_bulk_processor();

        // Load data for this single product (works with array of one)
        $processor->bulk_load_chunk_data([$product_id]);

        // Build and return payload using same method as bulk sync
        return $processor->build_product_payload($product_id);
    }

    /**
     * Put failed ids into the retry queue and make sure a retry is scheduled.
     *
     * @param string $kind  'products' (ids) or 'deletions' (id => reason)
     * @param array  $items products: list of ids. deletions: id => reason map.
     */
    private function remember_failed($kind, $items) {
        if (empty($items)) {
            return;
        }

        $queue = get_option(self::RETRY_OPTION, []);
        if (!is_array($queue)) {
            $queue = [];
        }
        if (!isset($queue[$kind]) || !is_array($queue[$kind])) {
            $queue[$kind] = [];
        }

        foreach ($items as $key => $value) {
            // products: value is the id. deletions: key is the id, value the reason.
            $id = ($kind === 'deletions') ? (string) $key : (string) $value;
            if ($id === '') {
                continue;
            }
            if (isset($queue[$kind][$id])) {
                continue; // already waiting; attempts are counted per round, not per enqueue
            }
            if (count($queue[$kind]) >= self::MAX_RETRY_ITEMS) {
                AgenticCart_Core::debug_log(
                    '[AgenticCart] Retry queue full (' . self::MAX_RETRY_ITEMS . ') - dropping further ' . $kind
                    . '. Run a full sync once the connection is healthy.'
                );
                break;
            }
            $queue[$kind][$id] = [
                'attempts' => 0,
                'reason'   => ($kind === 'deletions') ? (string) $value : '',
            ];
        }

        // autoload=no: this is only read by the retry run, never on normal
        // page loads, and it can hold a few hundred entries during an outage.
        update_option(self::RETRY_OPTION, $queue, false);
        $this->schedule_retry(0);
    }

    /**
     * Schedule the next retry round.
     *
     * WP-Cron is traffic-driven, so on a quiet store the run happens at the next
     * visit rather than exactly on time. That is acceptable here - late is
     * enormously better than never, which is what happened before - but it is
     * why the backoff starts at a minute rather than seconds.
     */
    private function schedule_retry($round) {
        if (wp_next_scheduled(self::RETRY_HOOK)) {
            return; // one pending run is enough; it drains the whole queue
        }
        $backoff = self::RETRY_BACKOFF;
        $delay = $backoff[min($round, count($backoff) - 1)];
        wp_schedule_single_event(time() + $delay, self::RETRY_HOOK);
    }

    /**
     * Drop any pending retry run. Called once the queue is empty, so a drained
     * store does not keep a scheduled event around with nothing to do.
     */
    private function unschedule_retry() {
        $next = wp_next_scheduled(self::RETRY_HOOK);
        while ($next) {
            wp_unschedule_event($next, self::RETRY_HOOK);
            $next = wp_next_scheduled(self::RETRY_HOOK);
        }
    }

    /**
     * Re-send everything sitting in the retry queue.
     *
     * Runs from WP-Cron. Entries are removed on success, counted up on failure,
     * and dropped once MAX_RETRY_ROUNDS is reached so a permanently broken store
     * stops trying forever - with a log line saying a full sync is needed.
     */
    public function process_retry_queue() {
        $queue = get_option(self::RETRY_OPTION, []);
        if (!is_array($queue) || (empty($queue['products']) && empty($queue['deletions']))) {
            delete_option(self::RETRY_OPTION);
            $this->unschedule_retry();
            return;
        }

        // Guard against the retry firing while a bulk sync is mid-flight.
        if ($this->is_syncing) {
            $this->schedule_retry(0);
            return;
        }

        $api_client = $this->get_api_client();
        if (!$api_client->has_license_key()) {
            return; // keep the queue; the store may be reconnected later
        }

        $highest_round = 0;
        $still_failing = ['products' => [], 'deletions' => []];

        // ── Products: rebuild payloads from the LIVE product ──
        if (!empty($queue['products'])) {
            $ids = array_keys($queue['products']);
            foreach (array_chunk($ids, self::MAX_BATCH_SIZE) as $chunk) {
                $batch = [];
                foreach ($chunk as $id) {
                    $payload = $this->build_single_product_payload($id);
                    if ($payload) {
                        $batch[] = [
                            'external_product_id' => (string) $id,
                            'raw_product' => $payload,
                            'product_type' => sanitize_key((string) ($payload['type'] ?? 'simple')),
                        ];
                    }
                    // No payload means the product is gone or unpublished. The
                    // trash/unpublish hook already queued a deletion for that,
                    // so dropping it here is correct rather than a silent loss.
                }
                if (empty($batch)) {
                    continue;
                }
                $result = $api_client->sync_raw_products($batch, false, 0, self::MAX_BATCH_SIZE, null, 'realtime');
                if (empty($result['success'])) {
                    foreach ($batch as $item) {
                        $id = $item['external_product_id'];
                        $entry = $queue['products'][$id];
                        $entry['attempts'] = (int) $entry['attempts'] + 1;
                        if ($entry['attempts'] < self::MAX_RETRY_ROUNDS) {
                            $still_failing['products'][$id] = $entry;
                            $highest_round = max($highest_round, $entry['attempts']);
                        } else {
                            AgenticCart_Core::debug_log(
                                '[AgenticCart] Giving up on product ' . $id . ' after ' . $entry['attempts']
                                . ' retries. Run a full sync to catch up.'
                            );
                        }
                    }
                }
            }
        }

        // ── Deletions: rebuild the same marker payload ──
        if (!empty($queue['deletions'])) {
            $ids = array_keys($queue['deletions']);
            foreach (array_chunk($ids, self::MAX_BATCH_SIZE) as $chunk) {
                $batch = [];
                foreach ($chunk as $id) {
                    $batch[] = [
                        'external_product_id' => (string) $id,
                        'raw_product' => [
                            'id' => (int) $id,
                            'type' => 'simple',
                            'name' => '',
                            'status' => sanitize_key((string) ($queue['deletions'][$id]['reason'] ?: 'deleted')),
                            '_deleted' => true,
                            '_deleted_at' => current_time('c'),
                        ],
                        'product_type' => 'deleted',
                    ];
                }
                $result = $api_client->sync_raw_products($batch, false, 0, self::MAX_BATCH_SIZE, null, 'realtime');
                if (empty($result['success'])) {
                    foreach ($chunk as $id) {
                        $entry = $queue['deletions'][$id];
                        $entry['attempts'] = (int) $entry['attempts'] + 1;
                        if ($entry['attempts'] < self::MAX_RETRY_ROUNDS) {
                            $still_failing['deletions'][$id] = $entry;
                            $highest_round = max($highest_round, $entry['attempts']);
                        } else {
                            AgenticCart_Core::debug_log(
                                '[AgenticCart] Giving up on deletion ' . $id . ' after ' . $entry['attempts']
                                . ' retries. Run a full sync to catch up.'
                            );
                        }
                    }
                }
            }
        }

        if (empty($still_failing['products']) && empty($still_failing['deletions'])) {
            delete_option(self::RETRY_OPTION);
            $this->unschedule_retry();
            AgenticCart_Core::debug_log('[AgenticCart] Retry queue drained.');
            return;
        }

        update_option(self::RETRY_OPTION, $still_failing, false);
        $this->schedule_retry($highest_round);
        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart] Retry round done: %d products + %d deletions still pending (round %d).',
            count($still_failing['products']),
            count($still_failing['deletions']),
            $highest_round
        ));
    }

    /**
     * Queue a product deletion for debounced syncing.
     *
     * @param int $product_id
     * @param string $reason
     * @return void
     */
    private function queue_product_deletion($product_id, $reason) {
        $product_id = (int) $product_id;
        if ($product_id <= 0) {
            return;
        }

        $this->pending_deletions[$product_id] = [
            'product_id' => $product_id,
            'reason' => (string) $reason,
        ];
    }

    /**
     * Sync queued product deletions to the API in batches.
     *
     * @param array $deletions
     * @return void
     */
    private function sync_product_deletions($deletions) {
        if (empty($deletions)) {
            return;
        }

        $api_client = $this->get_api_client();

        if (!$api_client->has_license_key()) {
            return;
        }

        $products = [];
        foreach ($deletions as $deletion) {
            if (!is_array($deletion) || empty($deletion['product_id'])) {
                continue;
            }

            $product_id = (int) $deletion['product_id'];
            $reason = isset($deletion['reason']) ? sanitize_key((string) $deletion['reason']) : 'deleted';

            // Send a minimal payload that marks the product as deleted
            // The server-side will set enable_search=false, enable_checkout=false
            $products[] = [
                'external_product_id' => (string) $product_id,
                'raw_product' => [
                    'id' => $product_id,
                    'type' => 'simple', // Doesn't matter for deletion
                    'name' => '', // Empty name signals deletion
                    'status' => $reason, // 'trashed', 'deleted', or 'unpublished'
                    '_deleted' => true,
                    '_deleted_at' => current_time('c'),
                ],
                'product_type' => 'deleted'
            ];
        }

        if (empty($products)) {
            return;
        }

        $result = $api_client->sync_raw_products($products, false, 0, self::MAX_BATCH_SIZE, null, 'realtime');

        $ok = !empty($result['success']);
        $unconfirmed = !empty($result['timeout_unconfirmed']);

        if (!$ok) {
            // Deletions matter more than edits: a lost one leaves a product the
            // merchant removed still being recommended to shoppers. The reason
            // travels with the id so the retry sends the same marker.
            $failed = [];
            foreach ($deletions as $d) {
                if (!empty($d['product_id'])) {
                    $failed[(string) $d['product_id']] = (string) ($d['reason'] ?? 'deleted');
                }
            }
            $this->remember_failed('deletions', $failed);
        }

        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart] Product deletion sync: %d products - %s',
            count($products),
            $ok ? 'success' : ($unconfirmed ? 'timeout, queued for retry' : 'failed, queued for retry')
        ));
    }
}

/**
 * Initialize product hooks
 * Hooked to 'init' with priority 20 to ensure WooCommerce is fully loaded
 */
function agenticcart_init_product_hooks() {
    if (class_exists('WooCommerce')) {
        AgenticCart_Product_Hooks::instance();
    }
}
add_action('init', 'agenticcart_init_product_hooks', 20);
