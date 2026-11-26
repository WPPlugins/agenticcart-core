<?php
/**
 * Products: run a full sync and follow it.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Load required classes
require_once plugin_dir_path(dirname(__FILE__)) . 'classes/sync/class-agentic-background-sync.php';
require_once plugin_dir_path(dirname(__FILE__)) . 'classes/sync/class-agentic-api-client.php';

$agenticcart_api_client = new AgenticCart_API_Client();

// Handle clear progress action
if (isset($_POST['agenticcart_clear_progress']) && check_admin_referer('agenticcart_sync_action', 'agenticcart_sync_nonce')) {
    AgenticCart_Background_Sync::clear_progress();
    wp_safe_redirect(admin_url('admin.php?page=agenticcart-sync&cleared=1'));
    exit;
}

// Get current progress
$agenticcart_progress = AgenticCart_Background_Sync::get_progress();
$agenticcart_show_cleared_notice = isset($_GET['cleared']) && '1' === sanitize_text_field(wp_unslash($_GET['cleared'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message; nothing is changed.

// Get product count
$agenticcart_product_counts = wp_count_posts('product');
$agenticcart_total_products = isset($agenticcart_product_counts->publish) ? (int) $agenticcart_product_counts->publish : 0;

// The AJAX nonce now travels with the enqueued script (wp_localize_script in
// core/plugin.php), so this page no longer mints one of its own.

// Include layout start
include plugin_dir_path(__FILE__) . 'partials/layout-start.php';
?>

<header class="agc-ph">
    <h1><?php esc_html_e('Products', 'agenticcart-core'); ?></h1>
    <p><?php esc_html_e('Changes sync when you save a product. Run a full sync after a bulk import, or when something looks out of date.', 'agenticcart-core'); ?></p>
</header>

<?php
include plugin_dir_path(__FILE__) . 'partials/plan-limit-notice.php';
if ($agenticcart_show_cleared_notice) {
    $agenticcart_note = array('type' => 'success', 'message' => __('The last result is cleared.', 'agenticcart-core'));
    include plugin_dir_path(__FILE__) . 'partials/note.php';
}
?>

<section class="agc-card agc-sync" aria-labelledby="sync-status-text">
    <div class="agc-card-h">
        <div class="agc-sync-state" role="status" aria-live="polite" aria-atomic="true">
            <span class="ac-sync-indicator" id="sync-indicator" aria-hidden="true"></span>
            <h2 id="sync-status-text"><?php esc_html_e('Checking…', 'agenticcart-core'); ?></h2>
        </div>
        <div class="agc-actions">
            <?php if (!$agenticcart_api_client->has_license_key()): ?>
                <a class="agc-btn agc-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=agenticcart-settings')); ?>"><?php esc_html_e('Add license key', 'agenticcart-core'); ?></a>
            <?php else: ?>
                <button type="button" id="btn-clear-status" class="agc-btn agc-btn-ghost" style="display:none;"><?php esc_html_e('Clear result', 'agenticcart-core'); ?></button>
                <button type="button" id="btn-start-sync" class="agc-btn agc-btn-primary" disabled><?php AgenticCart_Admin::icon('refresh'); ?><span class="agc-btn-l"><?php esc_html_e('Sync all products', 'agenticcart-core'); ?></span></button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Running -->
    <div id="progress-section" style="display:none;">
        <div class="agc-prog-h">
            <span id="progress-label">
                <?php
                /* translators: 1: processed products, 2: all products. */
                echo wp_kses(sprintf(__('%1$s of %2$s products', 'agenticcart-core'), '<b id="stat-processed">0</b>', '<span id="stat-total">' . number_format_i18n($agenticcart_total_products) . '</span>'), array('b' => array('id' => true), 'span' => array('id' => true)));
                ?>
            </span>
            <b id="progress-percent">0%</b>
        </div>
        <div class="agc-meter ac-progress" role="progressbar" aria-labelledby="progress-label" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><i id="progress-bar" style="width:0%"></i></div>
        <dl class="agc-facts">
            <div><dt><?php esc_html_e('Synced', 'agenticcart-core'); ?></dt><dd id="stat-synced">0</dd></div>
            <div><dt><?php esc_html_e('Skipped', 'agenticcart-core'); ?></dt><dd id="stat-skipped">0</dd></div>
            <div><dt><?php esc_html_e('Errors', 'agenticcart-core'); ?></dt><dd id="stat-errors">0</dd></div>
            <div><dt><?php esc_html_e('Time left', 'agenticcart-core'); ?></dt><dd id="stat-eta">--</dd></div>
        </dl>
        <p class="agc-hint"><?php esc_html_e('The sync runs on your server. You can leave this page.', 'agenticcart-core'); ?></p>
        <details class="agc-details">
            <summary><?php esc_html_e('Technical details', 'agenticcart-core'); ?></summary>
            <dl class="agc-rows">
                <div><dt><?php esc_html_e('Running for', 'agenticcart-core'); ?></dt><dd id="stat-elapsed">--</dd></div>
                <div><dt><?php esc_html_e('Products per second', 'agenticcart-core'); ?></dt><dd id="stat-speed">--</dd></div>
                <div><dt><?php esc_html_e('Batch', 'agenticcart-core'); ?></dt><dd><span id="stat-batch">0</span> / <span id="stat-batches">0</span></dd></div>
                <div><dt><?php esc_html_e('Memory', 'agenticcart-core'); ?></dt><dd id="stat-memory">--</dd></div>
                <div><dt><?php esc_html_e('Peak memory', 'agenticcart-core'); ?></dt><dd id="stat-peak">--</dd></div>
            </dl>
        </details>
    </div>

    <!-- Not run yet -->
    <div id="idle-section">
        <p class="agc-big"><?php echo esc_html(number_format_i18n($agenticcart_total_products)); ?></p>
        <p class="agc-text"><?php echo esc_html(_n('published product will be sent to AgenticCart, with its variations, prices, stock, images and attributes.', 'published products will be sent to AgenticCart, with their variations, prices, stock, images and attributes.', $agenticcart_total_products, 'agenticcart-core')); ?></p>
    </div>

    <!-- Finished -->
    <div id="completed-section" style="display:none;">
        <div id="plan-limit-banner" class="agc-note warn" style="display:none;">
            <?php AgenticCart_Admin::icon('alert'); ?>
            <p><b><?php esc_html_e('The sync stopped at your plan limit.', 'agenticcart-core'); ?></b> <span id="plan-limit-message"><?php esc_html_e('Some products are over your plan limit. Upgrade to sync the rest, or remove products.', 'agenticcart-core'); ?></span></p>
            <a class="agc-btn agc-btn-ghost agc-btn-sm" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/subscription')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Upgrade plan', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
        </div>
        <dl class="agc-facts">
            <div><dt><?php esc_html_e('Synced', 'agenticcart-core'); ?></dt><dd id="completed-synced">0</dd></div>
            <div><dt><?php esc_html_e('Skipped', 'agenticcart-core'); ?></dt><dd id="completed-skipped">0</dd></div>
            <div><dt><?php esc_html_e('Errors', 'agenticcart-core'); ?></dt><dd id="completed-errors">0</dd></div>
            <div><dt><?php esc_html_e('Duration', 'agenticcart-core'); ?></dt><dd id="completed-duration">--</dd></div>
        </dl>
        <div id="error-details" class="agc-errors" style="display:none;">
            <b><?php esc_html_e('What went wrong', 'agenticcart-core'); ?></b>
            <div id="error-list"></div>
        </div>
    </div>
</section>

<?php // The sync UI lives in assets/admin/sync.js, enqueued in core/plugin.php. ?>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
