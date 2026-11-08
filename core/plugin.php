<?php
/**
 * AgenticCart Core Plugin Admin
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin Menu Class
 */
class AgenticCart_Admin {

    /**
     * Constructor
     */
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('wp_ajax_agenticcart_dismiss_integration_warning', array($this, 'dismiss_integration_warning'));

        // Async sync AJAX handlers
        add_action('wp_ajax_agenticcart_start_async_sync', array($this, 'ajax_start_async_sync'));
        add_action('wp_ajax_agenticcart_poll_sync_progress', array($this, 'ajax_poll_sync_progress'));
        add_action('wp_ajax_agenticcart_clear_sync_progress', array($this, 'ajax_clear_sync_progress'));
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        // Main menu
        add_menu_page(
            __('AgenticCart', 'agenticcart-core'),           // Page title
            __('AgenticCart', 'agenticcart-core'),           // Menu title
            'manage_woocommerce',                            // Capability
            'agenticcart',                                   // Menu slug
            array($this, 'render_dashboard'),                // Callback
            'dashicons-cart',                                // Icon
            56                                               // Position (after WooCommerce)
        );

        // Dashboard submenu
        add_submenu_page(
            'agenticcart',
            __('Dashboard', 'agenticcart-core'),
            __('Dashboard', 'agenticcart-core'),
            'manage_woocommerce',
            'agenticcart',
            array($this, 'render_dashboard')
        );

        // Sync submenu (only show when connected AND API key is configured)
        if (trim((string) get_option('agenticcart_integration_token', '')) !== '' && trim((string) get_option('agenticcart_api_key', '')) !== '') {
            add_submenu_page(
                'agenticcart',
                __('Product Sync', 'agenticcart-core'),
                __('Product Sync', 'agenticcart-core'),
                'manage_woocommerce',
                'agenticcart-sync',
                array($this, 'render_sync')
            );
        }

        // Settings submenu
        add_submenu_page(
            'agenticcart',
            __('Settings', 'agenticcart-core'),
            __('Settings', 'agenticcart-core'),
            'manage_woocommerce',
            'agenticcart-settings',
            array($this, 'render_settings')
        );
    }

    /**
     * Render dashboard page
     */
    public function render_dashboard() {
        include AGENTICCART_PLUGIN_DIR . 'admin/dashboard.php';
    }

    /**
     * Render sync page
     */
    public function render_sync() {
        include AGENTICCART_PLUGIN_DIR . 'admin/sync.php';
    }

    /**
     * Render settings page
     */
    public function render_settings() {
        include AGENTICCART_PLUGIN_DIR . 'admin/settings.php';
    }

    /**
     * CSS that quietens third-party promo notices on AgenticCart screens.
     *
     * Returned rather than printed: it goes out through wp_add_inline_style() on
     * our own enqueued stylesheet. It used to be echoed as a <style> block on
     * admin_head, which the plugin guidelines call out - inline CSS belongs in
     * wp_add_inline_style(), the same way inline JS belongs in
     * wp_add_inline_script().
     *
     * Deliberately narrow. An earlier version hid every notice under
     * #wpbody-content, including .update-nag and .notice-error, so on our own
     * screens a merchant could not see "WordPress 7.0.3 is available" or a
     * WooCommerce error, and had no way to tell that anything was wrong.
     *
     * What stays hidden: success/info chatter, which is what actually clutters a
     * setup screen. What is never hidden: errors, warnings, and core update nags.
     *
     * @return string
     */
    private function notice_hiding_css() {
        return '#wpbody-content > .notice.notice-info:not(.agenticcart-notice),'
            . '#wpbody-content > .notice.notice-success:not(.agenticcart-notice),'
            . '#wpbody-content > .updated:not(.agenticcart-notice)'
            . '{display:none !important;}';
    }

    /**
     * Dismiss integration ID change warning
     */
    public function dismiss_integration_warning() {
        check_ajax_referer('agenticcart_dismiss_integration_warning', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['error' => __('Permission denied', 'agenticcart-core')]);
        }

        delete_option('agenticcart_integration_id_changed');
        wp_send_json_success();
    }

    /**
     * AJAX: Start async sync
     */
    public function ajax_start_async_sync() {
        check_ajax_referer('agenticcart_sync_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['error' => __('Permission denied', 'agenticcart-core')]);
        }

        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-background-sync.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';

        $api_client = new AgenticCart_API_Client();
        if (!$api_client->has_license_key()) {
            wp_send_json_error(['error' => __('Please configure your API key first', 'agenticcart-core')]);
        }

        $result = AgenticCart_Background_Sync::start();

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }

    /**
     * AJAX: Poll sync progress
     */
    public function ajax_poll_sync_progress() {
        check_ajax_referer('agenticcart_sync_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['error' => __('Permission denied', 'agenticcart-core')]);
        }

        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-background-sync.php';

        $progress = AgenticCart_Background_Sync::get_progress();

        if (!$progress) {
            wp_send_json_success([
                'status' => 'idle',
                'is_running' => false
            ]);
            return;
        }

        $status = isset($progress['status']) ? sanitize_key((string) $progress['status']) : 'idle';
        $total = isset($progress['total']) ? max(0, absint($progress['total'])) : 0;
        $processed = isset($progress['processed']) ? max(0, absint($progress['processed'])) : 0;
        $synced = isset($progress['synced']) ? max(0, absint($progress['synced'])) : 0;
        $skipped = isset($progress['skipped']) ? max(0, absint($progress['skipped'])) : 0;
        $errors = isset($progress['errors']) ? max(0, absint($progress['errors'])) : 0;
        $started_at = isset($progress['started_at']) ? absint($progress['started_at']) : time();
        $elapsed_seconds = isset($progress['elapsed_seconds']) ? max(0, absint($progress['elapsed_seconds'])) : max(0, time() - $started_at);
        $eta_seconds = isset($progress['eta_seconds']) ? max(0, absint($progress['eta_seconds'])) : null;
        $memory_current = isset($progress['memory_current']) ? max(0, absint($progress['memory_current'])) : 0;
        $memory_peak = isset($progress['memory_peak']) ? max(0, absint($progress['memory_peak'])) : 0;
        $current_batch = isset($progress['current_batch']) ? max(0, absint($progress['current_batch'])) : 0;
        $total_batches = isset($progress['total_batches']) ? max(0, absint($progress['total_batches'])) : 0;
        $last_product_id = isset($progress['last_product_id']) ? absint($progress['last_product_id']) : null;
        $products_per_second = isset($progress['products_per_second']) ? (float) $progress['products_per_second'] : 0.0;
        $errors_detail = isset($progress['errors_detail']) && is_array($progress['errors_detail']) ? $progress['errors_detail'] : [];
        $percentage = $total > 0 ? round(($processed / $total) * 100, 1) : 0;

        $plan_limit_reached = !empty($progress['plan_limit_reached']);
        $plan_limit_error = $plan_limit_reached && isset($progress['plan_limit_error'])
            ? sanitize_text_field((string) $progress['plan_limit_error'])
            : '';

        // Format for display
        $response = [
            'status' => $status,
            'is_running' => 'running' === $status,
            'total' => $total,
            'processed' => $processed,
            'synced' => $synced,
            'skipped' => $skipped,
            'errors' => $errors,
            'errors_detail' => $errors_detail,
            'percentage' => $percentage,
            'products_per_second' => $products_per_second,
            'elapsed_seconds' => $elapsed_seconds,
            'eta_seconds' => $eta_seconds,
            'memory_current' => $memory_current,
            'memory_peak' => $memory_peak,
            'memory_current_formatted' => AgenticCart_Background_Sync::format_bytes($memory_current),
            'memory_peak_formatted' => AgenticCart_Background_Sync::format_bytes($memory_peak),
            'elapsed_formatted' => AgenticCart_Background_Sync::format_duration($elapsed_seconds),
            'eta_formatted' => null !== $eta_seconds ? AgenticCart_Background_Sync::format_duration($eta_seconds) : '--',
            'current_batch' => $current_batch,
            'total_batches' => $total_batches,
            'last_product_id' => $last_product_id,
            'plan_limit_reached' => $plan_limit_reached,
            'plan_limit_error' => $plan_limit_error,
        ];

        wp_send_json_success($response);
    }

    /**
     * AJAX: Clear sync progress
     */
    public function ajax_clear_sync_progress() {
        check_ajax_referer('agenticcart_sync_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['error' => __('Permission denied', 'agenticcart-core')]);
        }

        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-background-sync.php';
        AgenticCart_Background_Sync::clear_progress();

        wp_send_json_success(['message' => __('Progress cleared', 'agenticcart-core')]);
    }

    /**
     * Enqueue admin assets
     */
    public function enqueue_admin_assets($hook) {
        // Check if we're on an AgenticCart page
        $screen = get_current_screen();
        $is_agenticcart_page = (
            strpos($hook, 'agenticcart') !== false ||
            ($screen && !empty($screen->id) && strpos((string) $screen->id, 'agenticcart') !== false)
        );

        if (!$is_agenticcart_page) {
            return;
        }

        // Enqueue CSS with cache busting
        wp_enqueue_style(
            'agenticcart-admin',
            AGENTICCART_PLUGIN_URL . 'assets/admin/admin.css',
            array(),
            AGENTICCART_VERSION . '.' . filemtime(AGENTICCART_PLUGIN_DIR . 'assets/admin/admin.css')
        );

        // Screen-specific CSS rides along with the stylesheet we just enqueued,
        // instead of being echoed into admin_head as a <style> block.
        wp_add_inline_style('agenticcart-admin', $this->notice_hiding_css());

        // Enqueue JS
        wp_enqueue_script(
            'agenticcart-admin',
            AGENTICCART_PLUGIN_URL . 'assets/admin/admin.js',
            array('jquery'),
            AGENTICCART_VERSION,
            true
        );

        wp_localize_script('agenticcart-admin', 'agenticcartAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'dismissWarningNonce' => wp_create_nonce('agenticcart_dismiss_integration_warning'),
        ));

        // The Product Sync screen only. Its script used to be an inline <script>
        // block inside admin/sync.php with PHP-interpolated values, which the
        // review checklist calls out ("use wp_enqueue commands") - and which left
        // several of its strings untranslatable.
        $is_sync_screen = (
            strpos((string) $hook, 'agenticcart-sync') !== false ||
            ($screen && !empty($screen->id) && strpos((string) $screen->id, 'agenticcart-sync') !== false)
        );

        if ($is_sync_screen) {
            wp_enqueue_script(
                'agenticcart-sync',
                AGENTICCART_PLUGIN_URL . 'assets/admin/sync.js',
                array('jquery', 'agenticcart-admin'),
                AGENTICCART_VERSION,
                true
            );

            wp_localize_script('agenticcart-sync', 'agenticcartSync', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('agenticcart_sync_nonce'),
                'i18n'    => array(
                    'starting'           => __('Starting...', 'agenticcart-core'),
                    'syncing'            => __('Syncing...', 'agenticcart-core'),
                    'syncingStatus'      => __('Syncing in progress...', 'agenticcart-core'),
                    'startSync'          => __('Start Sync', 'agenticcart-core'),
                    'readyToSync'        => __('Ready to sync', 'agenticcart-core'),
                    'syncCompleted'      => __('Sync completed', 'agenticcart-core'),
                    'syncCompletedTitle' => __('Sync Completed!', 'agenticcart-core'),
                    'planLimitStopped'   => __('Sync stopped - plan limit reached', 'agenticcart-core'),
                    'errorPrefix'        => __('Error: ', 'agenticcart-core'),
                    'unknownError'       => __('Unknown error', 'agenticcart-core'),
                    'requestFailed'      => __('Request failed', 'agenticcart-core'),
                    /* translators: %s: WooCommerce product ID that failed to sync. */
                    'productLabel'       => __('Product #%s: ', 'agenticcart-core'),
                ),
            ));
        }
    }
}

// Initialize admin
new AgenticCart_Admin();

// Note: Real-time product sync hooks are loaded in agenticcart-core.php init()
// to ensure they work in both admin and frontend contexts
