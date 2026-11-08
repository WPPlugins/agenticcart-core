<?php
/**
 * Background Sync Runner
 *
 * Handles asynchronous background processing of product sync through the
 * WooCommerce Action Scheduler, with WP-Cron as a compatibility fallback.
 *
 * @package AgenticCart
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Background_Sync {

    /**
     * Internal hook consumed by Action Scheduler or WP-Cron.
     */
    const ACTION_HOOK = 'agenticcart_run_background_sync';

    /**
     * Action Scheduler group used by this plugin.
     */
    const ACTION_GROUP = 'agenticcart';

    /**
     * Option key for detailed sync progress
     */
    const PROGRESS_OPTION = 'agenticcart_sync_progress_detailed';

    /**
     * How long a 'running' sync may go without writing progress before it is
     * treated as dead. Progress is written at least every 100 products, so this
     * is generous even for a slow host on a large catalog.
     */
    const STALE_AFTER = 900; // 15 minutes

    /**
     * Start background sync process
     *
     * @return array Result with success status
     */
    public static function start() {
        // Check if already running
        $progress = self::get_progress();
        if (!empty($progress) && isset($progress['status']) && 'running' === $progress['status']) {
            return [
                'success' => false,
                'error' => __('Sync is already running', 'agenticcart-core')
            ];
        }

        // Get total products
        $product_counts = wp_count_posts('product');
        $total_products = isset($product_counts->publish) ? (int) $product_counts->publish : 0;

        if ($total_products === 0) {
            return [
                'success' => false,
                'error' => __('No products found to sync', 'agenticcart-core')
            ];
        }

        // Initialize progress with detailed stats
        self::init_progress($total_products);

        // Queue the work without copying the administrator's authentication
        // cookies into a separate HTTP request.
        $dispatch_result = self::dispatch_background_process();
        if (is_wp_error($dispatch_result)) {
            self::clear_progress();

            return [
                'success' => false,
                /* translators: %s: background-job scheduling error message. */
                'error' => sprintf(__('Failed to start background sync: %s', 'agenticcart-core'), $dispatch_result->get_error_message())
            ];
        }

        return [
            'success' => true,
            'message' => __('Background sync started', 'agenticcart-core'),
            'total' => $total_products
        ];
    }

    /**
     * Initialize progress with detailed stats
     *
     * @param int $total Total products to sync
     */
    private static function init_progress($total) {
        $config = AgenticCart_Core::get_config();
        $batch_size = isset($config['sync']['batch_size']) ? max(1, absint($config['sync']['batch_size'])) : 200;

        $progress = [
            'status' => 'running',
            'total' => $total,
            'processed' => 0,
            'synced' => 0,
            'skipped' => 0,
            'errors' => 0,
            'errors_detail' => [],
            'started_at' => time(),
            'updated_at' => time(),
            'completed_at' => null,
            'memory_start' => memory_get_usage(true),
            'memory_current' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'products_per_second' => 0,
            'current_batch' => 0,
            'total_batches' => (int) ceil($total / $batch_size),
            'last_product_id' => null,
        ];

        update_option(self::PROGRESS_OPTION, $progress, false);
    }

    /**
     * Queue the background process without handling authentication material.
     *
     * WooCommerce ships Action Scheduler, which is the preferred queue for a
     * long-running task. WP-Cron remains as a defensive fallback for unusual
     * installations where the Action Scheduler API is unavailable.
     *
     * @return array|WP_Error Scheduling result.
     */
    private static function dispatch_background_process() {
        if (function_exists('as_enqueue_async_action') && did_action('action_scheduler_init')) {
            $action_id = as_enqueue_async_action(
                self::ACTION_HOOK,
                array(),
                self::ACTION_GROUP,
                true
            );

            if ($action_id) {
                return array(
                    'queue' => 'action_scheduler',
                    'id' => (int) $action_id,
                );
            }

            return new WP_Error(
                'agenticcart_background_schedule_failed',
                __('Action Scheduler could not queue the background sync.', 'agenticcart-core')
            );
        }

        $scheduled = wp_schedule_single_event(
            time() + 1,
            self::ACTION_HOOK,
            array(),
            true
        );

        if (is_wp_error($scheduled)) {
            return $scheduled;
        }

        if (!$scheduled && !wp_next_scheduled(self::ACTION_HOOK)) {
            return new WP_Error(
                'agenticcart_background_schedule_failed',
                __('WordPress could not schedule the background sync.', 'agenticcart-core')
            );
        }

        return array('queue' => 'wp_cron');
    }

    /**
     * Execute the actual sync from the internal scheduled action.
     */
    public static function execute_sync() {
        // Prevent timeout
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Required for long-running background sync jobs.
        set_time_limit(0);
        ignore_user_abort(true);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        // Load required classes
        $plugin_sync_dir = plugin_dir_path(__FILE__);
        if (file_exists($plugin_sync_dir . 'class-agentic-api-client.php')) {
            require_once $plugin_sync_dir . 'class-agentic-api-client.php';
        }
        if (file_exists($plugin_sync_dir . 'class-agentic-bulk-processor.php')) {
            require_once $plugin_sync_dir . 'class-agentic-bulk-processor.php';
        }

        $api_client = new AgenticCart_API_Client();
        $bulk_processor = new AgenticCart_Bulk_Processor();

        // Progress callback
        $progress_callback = function($data) {
            self::update_progress($data);
        };

        // Get total products count for verification
        $progress = self::get_progress();
        $total_products = !empty($progress) && isset($progress['total']) ? max(0, absint($progress['total'])) : 0;
        $db_chunk_size = $bulk_processor->get_db_chunk_size();

        // Session token for auth caching (populated after first batch)
        $sync_session_token = null;

        // Batch sender callback - receives products and is_final flag
        $batch_sender = function($products, $is_final = false) use ($api_client, $total_products, $db_chunk_size, &$sync_session_token) {
            return self::send_batch($api_client, $products, $is_final, $total_products, $db_chunk_size, $sync_session_token);
        };

        // Run optimized bulk processing
        $result = $bulk_processor->process_all($progress_callback, $batch_sender);

        // Mark as complete
        self::complete_progress(
            $result['synced'],
            $result['skipped'],
            $result['errors'],
            $result['errors_detail'] ?? [],
            !empty($result['plan_limit_reached']),
            isset($result['plan_limit_error']) ? (string) $result['plan_limit_error'] : '',
            isset($result['processed']) ? (int) $result['processed'] : null
        );
    }

    /**
     * Send a batch of products (waits for confirmation)
     *
     * @param AgenticCart_API_Client $api_client
     * @param array $products
     * @param bool $is_final Whether this is the final batch (triggers feed generation)
     * @param int $total_products Total expected products (sent on every batch for progress tracking)
     * @param int $chunk_size Hint for server-side database chunking (default 50)
     * @param string|null &$sync_session_token Reference to session token (populated after first batch)
     * @return array
     */
    private static function send_batch($api_client, $products, $is_final = false, $total_products = 0, $chunk_size = 50, &$sync_session_token = null) {
        // Use synchronous call - wait for batch to be saved before continuing
        // Pass sync_complete flag on final batch to trigger feed generation
        // Always send total_products so server can track progress from the first batch
        // Pass session token to skip auth on subsequent batches
        $result = $api_client->sync_raw_products($products, $is_final, $total_products, $chunk_size, $sync_session_token);

        if (!$result['success']) {
            $status_code = isset($result['status_code']) ? (int) $result['status_code'] : 0;
            $error_code = isset($result['code']) ? (string) $result['code'] : '';
            $error_message = isset($result['error']) ? (string) $result['error'] : __('Unknown error', 'agenticcart-core');

            // Plan-limit rejection: not a real "error", just a stop signal.
            // The caller (bulk processor) uses this flag to halt further
            // batches and trigger feed generation for what has already synced.
            if ($status_code === 402 && $error_code === 'sku_limit_exceeded') {
                return [
                    'synced' => 0,
                    'skipped' => 0,
                    'errors' => 0,
                    'errors_detail' => [],
                    'plan_limit_reached' => true,
                    'plan_limit_error' => $error_message,
                ];
            }

            return [
                'synced' => 0,
                'skipped' => 0,
                'errors' => count($products),
                // Every further batch would get the same answer.
                'stop_sync' => $error_code === 'other_install',
                'errors_detail' => [[
                    'batch' => true,
                    'error' => sprintf(
                        /* translators: 1: API error message, 2: HTTP status code or fallback label. */
                        __('%1$s (HTTP %2$s)', 'agenticcart-core'),
                        $error_message,
                        $status_code > 0 ? $status_code : __('N/A', 'agenticcart-core')
                    )
                ]]
            ];
        }

        // Save integration_id if present
        if (!empty($result['integration_id'])) {
            update_option('agenticcart_integration_id', $result['integration_id']);
        }

        // Store session token for subsequent batches (skip auth on server)
        if (!empty($result['sync_session_token'])) {
            $sync_session_token = $result['sync_session_token'];
        }

        return [
            'synced' => $result['synced'] ?? 0,
            'skipped' => $result['skipped'] ?? 0,
            'errors' => $result['errors'] ?? 0,
            'errors_detail' => $result['errors_detail'] ?? []
        ];
    }

    /**
     * Update progress with stats
     *
     * @param array $data Progress data to update
     */
    private static function update_progress($data) {
        $progress = get_option(self::PROGRESS_OPTION);

        if (!$progress) {
            return;
        }

        $data = is_array($data) ? $data : [];

        $now = time();
        $started_at = isset($progress['started_at']) ? absint($progress['started_at']) : $now;
        $total = isset($progress['total']) ? max(0, absint($progress['total'])) : 0;
        $elapsed = max(1, $now - $started_at);
        $processed = isset($data['processed']) ? max(0, absint($data['processed'])) : 0;

        // Calculate products per second
        $products_per_second = $processed / $elapsed;

        // Calculate ETA
        $remaining = max(0, $total - $processed);
        $eta_seconds = $products_per_second > 0 ? round($remaining / $products_per_second) : null;

        $sanitized_data = [
            'processed' => $processed,
        ];

        if (isset($data['synced'])) {
            $sanitized_data['synced'] = max(0, absint($data['synced']));
        }
        if (isset($data['skipped'])) {
            $sanitized_data['skipped'] = max(0, absint($data['skipped']));
        }
        if (isset($data['errors'])) {
            $sanitized_data['errors'] = max(0, absint($data['errors']));
        }
        if (isset($data['current_batch'])) {
            $sanitized_data['current_batch'] = max(0, absint($data['current_batch']));
        }
        if (isset($data['total_batches'])) {
            $sanitized_data['total_batches'] = max(0, absint($data['total_batches']));
        }
        if (isset($data['last_product_id'])) {
            $sanitized_data['last_product_id'] = max(0, absint($data['last_product_id']));
        }
        if (isset($data['errors_detail']) && is_array($data['errors_detail'])) {
            $sanitized_data['errors_detail'] = self::sanitize_errors_detail($data['errors_detail']);
        }

        $progress = array_merge($progress, $sanitized_data, [
            'updated_at' => $now,
            'memory_current' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'products_per_second' => round($products_per_second, 2),
            'elapsed_seconds' => $elapsed,
            'eta_seconds' => $eta_seconds,
        ]);

        update_option(self::PROGRESS_OPTION, $progress, false);
    }

    /**
     * Mark sync as complete
     */
    private static function complete_progress($synced, $skipped, $errors, $errors_detail, $plan_limit_reached = false, $plan_limit_error = '', $processed = null) {
        $progress = get_option(self::PROGRESS_OPTION);

        if (!$progress) {
            return;
        }

        $now = time();
        $started_at = isset($progress['started_at']) ? absint($progress['started_at']) : $now;
        $total = isset($progress['total']) ? max(0, absint($progress['total'])) : 0;
        $elapsed = max(0, $now - $started_at);

        // When the plan cap was hit mid-sync we mark the run as "partial":
        // the progress bar can then display a distinct state ("capped") with
        // an upgrade CTA rather than a generic success/failure.
        $progress['status'] = $plan_limit_reached ? 'partial' : 'completed';

        // The finished run has to leave an accurate 'processed' behind. This used
        // not to be written at all, so the completion screen kept whatever the
        // periodic callback had last managed to store - 0 for any catalog that
        // never reached the reporting interval.
        if (null !== $processed) {
            $progress['processed'] = max(0, absint($processed));
        }

        $progress['synced'] = max(0, absint($synced));
        $progress['skipped'] = max(0, absint($skipped));
        $progress['errors'] = max(0, absint($errors));
        $progress['errors_detail'] = self::sanitize_errors_detail($errors_detail);
        $progress['completed_at'] = $now;
        $progress['updated_at'] = $now;
        $progress['elapsed_seconds'] = $elapsed;
        $progress['memory_peak'] = memory_get_peak_usage(true);
        $progress['products_per_second'] = $total > 0 ? round($total / max(1, $elapsed), 2) : 0;
        $progress['eta_seconds'] = 0;
        $progress['plan_limit_reached'] = (bool) $plan_limit_reached;
        $progress['plan_limit_error'] = $plan_limit_reached ? sanitize_text_field((string) $plan_limit_error) : '';

        update_option(self::PROGRESS_OPTION, $progress, false);

    }

    /**
     * Sanitize stored batch/product error details to an allowlisted structure.
     *
     * @param mixed $errors_detail Raw error details.
     * @return array
     */
    private static function sanitize_errors_detail($errors_detail) {
        if (!is_array($errors_detail)) {
            return [];
        }

        $sanitized = [];

        foreach ($errors_detail as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sanitized_item = [];

            if (isset($item['product_id'])) {
                $sanitized_item['product_id'] = max(0, absint($item['product_id']));
            }
            if (isset($item['batch'])) {
                $sanitized_item['batch'] = (bool) $item['batch'];
            }
            if (isset($item['error'])) {
                $sanitized_item['error'] = sanitize_text_field((string) $item['error']);
            }

            if (!empty($sanitized_item)) {
                $sanitized[] = $sanitized_item;
            }
        }

        return $sanitized;
    }

    /**
     * Get current progress
     *
     * @return array|false
     */
    public static function get_progress() {
        $progress = get_option(self::PROGRESS_OPTION, false);

        if (!is_array($progress) || ($progress['status'] ?? '') !== 'running') {
            return $progress;
        }

        // A run that stopped without ever finishing - the queued job never ran,
        // the process was killed, PHP hit a fatal - leaves 'running' in the option
        // forever. The sync screen then disables Start and hides Clear (Clear is
        // only offered for a finished run), so the merchant has no way back and
        // syncing is dead until someone clears the option by hand.
        //
        // Found on the staging store on 2026-08-10: stuck since 2026-07-27, two
        // weeks, 0 of 15 products processed.
        //
        // Progress is now written at least every 100 products, so a live run keeps
        // updated_at fresh. Silence for STALE_AFTER means it is not coming back.
        $last_seen = isset($progress['updated_at']) ? absint($progress['updated_at']) : 0;
        if ($last_seen > 0 && (time() - $last_seen) > self::STALE_AFTER) {
            $progress['status'] = 'failed';
            $progress['stale'] = true;
        }

        return $progress;
    }

    /**
     * Clear progress
     */
    public static function clear_progress() {
        delete_option(self::PROGRESS_OPTION);
    }

    /**
     * Format bytes to human readable
     *
     * @param int $bytes
     * @return string
     */
    public static function format_bytes($bytes) {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, 2) . ' ' . $units[$pow];
    }

    /**
     * Format seconds to human readable duration
     *
     * @param int $seconds
     * @return string
     */
    public static function format_duration($seconds) {
        if ($seconds < 60) {
            return $seconds . 's';
        }

        $minutes = floor($seconds / 60);
        $secs = $seconds % 60;

        if ($minutes < 60) {
            return $minutes . 'm ' . $secs . 's';
        }

        $hours = floor($minutes / 60);
        $mins = $minutes % 60;

        return $hours . 'h ' . $mins . 'm ' . $secs . 's';
    }
}
