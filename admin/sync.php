<?php
/**
 * Product Sync Admin Page
 * Modern SaaS-style design with live stats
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
$agenticcart_is_running = !empty($agenticcart_progress) && isset($agenticcart_progress['status']) && 'running' === $agenticcart_progress['status'];
$agenticcart_show_cleared_notice = isset($_GET['cleared']) && '1' === sanitize_text_field(wp_unslash($_GET['cleared']));

// Get product count
$agenticcart_product_counts = wp_count_posts('product');
$agenticcart_total_products = isset($agenticcart_product_counts->publish) ? (int) $agenticcart_product_counts->publish : 0;

// The AJAX nonce now travels with the enqueued script (wp_localize_script in
// core/plugin.php), so this page no longer mints one of its own.

// Include layout start
include plugin_dir_path(__FILE__) . 'partials/layout-start.php';
?>

<!-- Page Header -->
<div class="ac-page-header">
    <h1 class="ac-page-title"><?php esc_html_e('Product Sync', 'agenticcart-core'); ?></h1>
    <p class="ac-page-description"><?php esc_html_e('Sync your WooCommerce products to AgenticCart', 'agenticcart-core'); ?></p>
</div>

<?php include plugin_dir_path(__FILE__) . 'partials/plan-limit-notice.php'; ?>

<?php if ($agenticcart_show_cleared_notice): ?>
<div class="ac-alert ac-alert-success">
    <span class="dashicons dashicons-yes-alt ac-alert-icon"></span>
    <div class="ac-alert-content">
        <div class="ac-alert-message"><?php esc_html_e('Sync status cleared.', 'agenticcart-core'); ?></div>
    </div>
</div>
<?php endif; ?>

<!-- Main Sync Card -->
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <div>
            <div class="ac-sync-status" role="status" aria-live="polite" aria-atomic="true">
                <span class="ac-sync-indicator" id="sync-indicator" aria-hidden="true"></span>
                <span id="sync-status-text" style="font-weight: 500;"><?php esc_html_e('Checking...', 'agenticcart-core'); ?></span>
            </div>
        </div>
        <div style="display: flex; gap: 12px;">
            <?php if (!$agenticcart_api_client->has_license_key()): ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-settings' ) ); ?>" class="ac-btn ac-btn-secondary">
                    <?php esc_html_e('Configure API Key', 'agenticcart-core'); ?>
                </a>
            <?php else: ?>
                <button type="button" id="btn-start-sync" class="ac-btn ac-btn-primary ac-btn-lg" disabled>
                    <span class="dashicons dashicons-update"></span>
                    <?php esc_html_e('Start Sync', 'agenticcart-core'); ?>
                </button>
                <button type="button" id="btn-clear-status" class="ac-btn ac-btn-ghost" style="display:none;">
                    <?php esc_html_e('Clear', 'agenticcart-core'); ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="ac-card-body">
        <!-- Progress Section (hidden by default) -->
        <div id="progress-section" style="display:none;">
            <!-- Progress Bar -->
            <div style="margin-bottom: 24px;">
                <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                    <span class="ac-text-sm ac-text-muted" id="progress-label"><?php esc_html_e('Progress', 'agenticcart-core'); ?></span>
                    <span class="ac-text-sm" id="progress-percent" style="font-weight: 600;">0%</span>
                </div>
                <div class="ac-progress ac-progress-lg"
                     role="progressbar"
                     aria-labelledby="progress-label"
                     aria-valuemin="0"
                     aria-valuemax="100"
                     aria-valuenow="0">
                    <div class="ac-progress-bar" id="progress-bar" style="width: 0%"></div>
                </div>
            </div>

            <!-- Stats Grid -->
            <div class="ac-sync-stats">
                <div class="ac-sync-stat">
                    <div class="ac-sync-stat-icon">
                        <span class="dashicons dashicons-clock"></span>
                    </div>
                    <div>
                        <div class="ac-sync-stat-value" id="stat-elapsed">--</div>
                        <div class="ac-sync-stat-label"><?php esc_html_e('Elapsed', 'agenticcart-core'); ?></div>
                    </div>
                </div>
                <div class="ac-sync-stat">
                    <div class="ac-sync-stat-icon">
                        <span class="dashicons dashicons-backup"></span>
                    </div>
                    <div>
                        <div class="ac-sync-stat-value" id="stat-eta">--</div>
                        <div class="ac-sync-stat-label"><?php esc_html_e('ETA', 'agenticcart-core'); ?></div>
                    </div>
                </div>
                <div class="ac-sync-stat">
                    <div class="ac-sync-stat-icon">
                        <span class="dashicons dashicons-performance"></span>
                    </div>
                    <div>
                        <div class="ac-sync-stat-value" id="stat-speed">--</div>
                        <div class="ac-sync-stat-label"><?php esc_html_e('Products/sec', 'agenticcart-core'); ?></div>
                    </div>
                </div>
                <div class="ac-sync-stat">
                    <div class="ac-sync-stat-icon">
                        <span class="dashicons dashicons-database"></span>
                    </div>
                    <div>
                        <div class="ac-sync-stat-value" id="stat-memory">--</div>
                        <div class="ac-sync-stat-label"><?php esc_html_e('Memory', 'agenticcart-core'); ?></div>
                    </div>
                </div>
            </div>

            <!-- Detail Stats -->
            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; padding: 16px; background: var(--ac-gray-50); border-radius: var(--ac-border-radius);">
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Processed', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600;"><span id="stat-processed">0</span> / <span id="stat-total"><?php echo esc_html( $agenticcart_total_products ); ?></span></span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Synced', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600; color: var(--ac-success);" id="stat-synced">0</span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Skipped', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600; color: var(--ac-warning);" id="stat-skipped">0</span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Errors', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600; color: var(--ac-error);" id="stat-errors">0</span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Batch', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600;"><span id="stat-batch">0</span> / <span id="stat-batches">0</span></span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span class="ac-text-muted"><?php esc_html_e('Peak Memory', 'agenticcart-core'); ?></span>
                    <span style="font-weight: 600;" id="stat-peak">--</span>
                </div>
            </div>
        </div>

        <!-- Idle Section -->
        <div id="idle-section">
            <div class="ac-empty-state">
                <div class="ac-empty-icon">
                    <span class="dashicons dashicons-products"></span>
                </div>
                <h4 class="ac-empty-title"><?php esc_html_e('Ready to Sync', 'agenticcart-core'); ?></h4>
                <p class="ac-empty-description">
                    <?php
                    /* translators: %s: number of products ready to sync. */
                    echo wp_kses_post( sprintf( __( '%s products ready to sync', 'agenticcart-core' ), '<strong>' . number_format( $agenticcart_total_products ) . '</strong>' ) );
                    ?>
                </p>
            </div>
        </div>

        <!-- Completed Section -->
        <div id="completed-section" style="display:none;">
            <div id="plan-limit-banner" class="ac-alert ac-alert-warning" style="display:none; margin-bottom: 24px;">
                <span class="dashicons dashicons-warning ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('Sync stopped early - plan limit reached', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message">
                        <span id="plan-limit-message"><?php esc_html_e('Some products are over your plan limit - upgrade to keep syncing the rest, or remove products to continue.', 'agenticcart-core'); ?></span>
                        <br>
                        <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/settings/subscription' ) ); ?>" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('Upgrade your plan on AgenticCart', 'agenticcart-core'); ?>
                            <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;"></span>
                        </a>
                    </div>
                </div>
            </div>
            <div style="text-align: center; padding: 32px 0;">
                <div id="completed-icon-wrap" style="width: 64px; height: 64px; margin: 0 auto 16px; background: var(--ac-success-light); border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                    <span id="completed-icon" class="dashicons dashicons-yes-alt" style="font-size: 32px; width: 32px; height: 32px; color: var(--ac-success);"></span>
                </div>
                <h3 id="completed-title" style="margin: 0 0 24px; font-size: 20px;"><?php esc_html_e('Sync Completed!', 'agenticcart-core'); ?></h3>
                <div style="display: flex; justify-content: center; gap: 48px; flex-wrap: wrap;">
                    <div>
                        <div style="font-size: 28px; font-weight: 600; color: var(--ac-success);" id="completed-synced">0</div>
                        <div class="ac-text-sm ac-text-muted"><?php esc_html_e('Synced', 'agenticcart-core'); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 28px; font-weight: 600; color: var(--ac-warning);" id="completed-skipped">0</div>
                        <div class="ac-text-sm ac-text-muted"><?php esc_html_e('Skipped', 'agenticcart-core'); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 28px; font-weight: 600; color: var(--ac-error);" id="completed-errors">0</div>
                        <div class="ac-text-sm ac-text-muted"><?php esc_html_e('Errors', 'agenticcart-core'); ?></div>
                    </div>
                    <div>
                        <div style="font-size: 28px; font-weight: 600;" id="completed-duration">--</div>
                        <div class="ac-text-sm ac-text-muted"><?php esc_html_e('Duration', 'agenticcart-core'); ?></div>
                    </div>
                </div>
            </div>

            <!-- Error Details -->
            <div id="error-details" style="display:none; margin-top: 24px;">
                <div class="ac-alert ac-alert-error">
                    <span class="dashicons dashicons-warning ac-alert-icon"></span>
                    <div class="ac-alert-content">
                        <div class="ac-alert-title"><?php esc_html_e('Error Details', 'agenticcart-core'); ?></div>
                        <div id="error-list" style="font-size: 13px; max-height: 150px; overflow-y: auto;"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Connection Info Card -->
<div class="ac-card">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Connection Info', 'agenticcart-core'); ?></h3>
    </div>
    <div class="ac-card-body" style="padding: 0;">
        <table class="ac-table">
            <tbody>
                <tr>
                    <td style="width: 150px;"><strong><?php esc_html_e('API URL', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html($agenticcart_api_client->get_api_url()); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Domain', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html($agenticcart_api_client->get_domain()); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('License', 'agenticcart-core'); ?></strong></td>
                    <td>
                        <?php if ($agenticcart_api_client->has_license_key()): ?>
                            <span class="ac-badge ac-badge-success"><?php esc_html_e('Configured', 'agenticcart-core'); ?></span>
                        <?php else: ?>
                            <span class="ac-badge ac-badge-error"><?php esc_html_e('Not Configured', 'agenticcart-core'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Products', 'agenticcart-core'); ?></strong></td>
                    <td><?php echo esc_html( number_format( $agenticcart_total_products ) ); ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<?php // The sync UI lives in assets/admin/sync.js, enqueued in core/plugin.php. ?>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
?>
