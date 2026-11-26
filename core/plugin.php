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

    /** Line icons of the AgenticCart dashboard (24x24, stroke). */
    private const ICONS = array(
        'home' => 'M3.5 10.5 12 4l8.5 6.5M5.5 9v10a1 1 0 0 0 1 1H10v-5.5a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1V20h3.5a1 1 0 0 0 1-1V9',
        'box' => 'M12 3.2 20 7.5v9L12 20.8 4 16.5v-9zM4.3 7.6 12 12l7.7-4.4M12 12v8.6M8 5.4l7.8 4.4',
        'gear' => 'M4 7h9M17 7h3M4 17h3M11 17h9M12.8 7a2.2 2.2 0 1 0 4.4 0a2.2 2.2 0 1 0 -4.4 0zM6.8 17a2.2 2.2 0 1 0 4.4 0a2.2 2.2 0 1 0 -4.4 0z',
        'spark' => 'M12 3.5c.6 3.8 2.7 5.9 6.5 6.5-3.8.6-5.9 2.7-6.5 6.5-.6-3.8-2.7-5.9-6.5-6.5 3.8-.6 5.9-2.7 6.5-6.5zM18.5 15.5c.3 1.6 1.1 2.4 2.7 2.7-1.6.3-2.4 1.1-2.7 2.7-.3-1.6-1.1-2.4-2.7-2.7 1.6-.3 2.4-1.1 2.7-2.7z',
        'store' => 'M4.5 9.5V19a1 1 0 0 0 1 1h13a1 1 0 0 0 1-1V9.5M3.5 6.8 5 4h14l1.5 2.8a2.7 2.7 0 0 1-4.9 1.8 2.7 2.7 0 0 1-3.6 1 2.7 2.7 0 0 1-3.6-1 2.7 2.7 0 0 1-4.9-1.8zM10 20v-5h4v5',
        'feed' => 'M5 4.5a14.5 14.5 0 0 1 14.5 14.5M5 10.5a8.5 8.5 0 0 1 8.5 8.5M4.6 18a1.4 1.4 0 1 0 2.8 0a1.4 1.4 0 1 0 -2.8 0z',
        'wand' => 'm4 20 11-11M13 7l4 4M17 3v3M15.5 4.5h3M20 9v2M19 10h2M9 3v2M8 4h2',
        'chev' => 'm9 6 6 6-6 6',
        'ext' => 'M14 4.5h5.5V10M19.5 4.5 11 13M17.5 13.5V18a1.5 1.5 0 0 1-1.5 1.5H6A1.5 1.5 0 0 1 4.5 18V8A1.5 1.5 0 0 1 6 6.5h4.5',
        'check' => 'M5 12.5l4.5 4.5L19 7.5',
        'refresh' => 'M19.5 12a7.5 7.5 0 0 1-13.1 5M4.5 12a7.5 7.5 0 0 1 13.1-5M17.8 3.5v3.8H14M6.2 20.5v-3.8H10',
        'alert' => 'M10.3 4.3 3 17.2A2 2 0 0 0 4.7 20h14.6a2 2 0 0 0 1.7-2.8L13.7 4.3a2 2 0 0 0-3.4 0zM12 9.5v4.5M12 17v.1',
        'info' => 'M3.5 12a8.5 8.5 0 1 0 17 0a8.5 8.5 0 1 0 -17 0zM12 11v5M12 8v.1',
    );

    /** The shopping bag of our logo, as a menu icon. WordPress recolours the fill. */
    private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20"><path fill="#a7aaad" fill-rule="evenodd" d="M5.6 7V5.9a4.4 4.4 0 0 1 8.8 0V7h1.9c.8 0 1.4.7 1.3 1.5l-.9 7.5c-.1 1.1-1.1 2-2.3 2H5.6c-1.2 0-2.2-.9-2.3-2l-.9-7.5C2.3 7.7 2.9 7 3.7 7h1.9zm1.6 0h5.6V5.9a2.8 2.8 0 0 0-5.6 0V7zM4.1 8.6l.8 7.2c0 .4.3.6.7.6h8.8c.4 0 .7-.2.7-.6l.8-7.2H4.1z"/></svg>';

    /**
     * Print one of the line icons. Decorative: the label beside it carries the meaning.
     *
     * @param string $name Key of self::ICONS.
     */
    public static function icon($name) {
        if (!isset(self::ICONS[$name])) {
            return;
        }
        printf('<svg class="agc-i" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="%s"></path></svg>', esc_attr(self::ICONS[$name]));
    }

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
            'data:image/svg+xml;base64,' . base64_encode(self::MENU_ICON), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The form add_menu_page() documents for SVG icons.
            56                                               // Position (after WooCommerce)
        );

        // Overview submenu
        add_submenu_page(
            'agenticcart',
            __('AgenticCart', 'agenticcart-core'),
            __('Overview', 'agenticcart-core'),
            'manage_woocommerce',
            'agenticcart',
            array($this, 'render_dashboard')
        );

        // Products submenu (only when connected AND a license key is stored)
        if (trim((string) get_option('agenticcart_integration_token', '')) !== '' && trim((string) get_option('agenticcart_api_key', '')) !== '') {
            add_submenu_page(
                'agenticcart',
                __('AgenticCart products', 'agenticcart-core'),
                __('Products', 'agenticcart-core'),
                'manage_woocommerce',
                'agenticcart-sync',
                array($this, 'render_sync')
            );
        }

        // Settings submenu
        add_submenu_page(
            'agenticcart',
            __('AgenticCart settings', 'agenticcart-core'),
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
            wp_send_json_error(['error' => __('Add your license key first', 'agenticcart-core')]);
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
                    'starting'           => __('Starting…', 'agenticcart-core'),
                    'syncing'            => __('Syncing…', 'agenticcart-core'),
                    'syncingStatus'      => __('Syncing your products', 'agenticcart-core'),
                    'startSync'          => __('Sync all products', 'agenticcart-core'),
                    'readyToSync'        => __('Ready', 'agenticcart-core'),
                    'syncCompleted'      => __('Sync finished', 'agenticcart-core'),
                    'syncWithErrors'     => __('Sync finished with errors', 'agenticcart-core'),
                    'planLimitStopped'   => __('Stopped at your plan limit', 'agenticcart-core'),
                    'errorPrefix'        => __('Error: ', 'agenticcart-core'),
                    'unknownError'       => __('Unknown error', 'agenticcart-core'),
                    'requestFailed'      => __('The request failed. Try again.', 'agenticcart-core'),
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
