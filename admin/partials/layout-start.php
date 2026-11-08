<?php
/**
 * Layout Start Partial
 * Modern sidebar layout wrapper
 */

if (!defined('ABSPATH')) {
    exit;
}

// Get current page for active nav state.
$agenticcart_current_page = 'agenticcart';
$current_screen = function_exists('get_current_screen') ? get_current_screen() : null;
$agenticcart_current_screen_id = ($current_screen && !empty($current_screen->id)) ? (string) $current_screen->id : '';

if (strpos($agenticcart_current_screen_id, 'agenticcart-sync') !== false) {
    $agenticcart_current_page = 'agenticcart-sync';
} elseif (strpos($agenticcart_current_screen_id, 'agenticcart-settings') !== false) {
    $agenticcart_current_page = 'agenticcart-settings';
}

// Get license status
$agenticcart_license_status = get_option('agenticcart_license_status', '');
$agenticcart_has_license = !empty(get_option('agenticcart_api_key', ''));
$agenticcart_store_connected = !empty(get_option('agenticcart_integration_token', ''));
?>

<div class="ac-wrap">
    <div class="ac-layout">
        <!-- Sidebar -->
        <aside class="ac-sidebar" id="ac-sidebar" aria-label="<?php esc_attr_e('AgenticCart administration', 'agenticcart-core'); ?>">
            <div class="ac-sidebar-header">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart' ) ); ?>" class="ac-logo">
                    <img src="<?php echo esc_url( AGENTICCART_PLUGIN_URL . 'assets/images/logo.svg' ); ?>" alt="AgenticCart" class="ac-logo-icon">
                    <span class="ac-logo-text">AgenticCart</span>
                </a>
            </div>

            <nav class="ac-sidebar-nav" aria-label="<?php esc_attr_e('AgenticCart navigation', 'agenticcart-core'); ?>">
                <div class="ac-nav-section">
                    <div class="ac-nav-label"><?php esc_html_e('Main', 'agenticcart-core'); ?></div>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart' ) ); ?>"
                       class="ac-nav-item <?php echo esc_attr( $agenticcart_current_page === 'agenticcart' ? 'active' : '' ); ?>"
                       <?php if ($agenticcart_current_page === 'agenticcart') : ?>aria-current="page"<?php endif; ?>>
                        <span class="dashicons dashicons-dashboard" aria-hidden="true"></span>
                        <?php esc_html_e('Dashboard', 'agenticcart-core'); ?>
                    </a>
                    <?php if ($agenticcart_store_connected && trim((string) get_option('agenticcart_api_key', '')) !== ''): ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-sync' ) ); ?>"
                       class="ac-nav-item <?php echo esc_attr( $agenticcart_current_page === 'agenticcart-sync' ? 'active' : '' ); ?>"
                       <?php if ($agenticcart_current_page === 'agenticcart-sync') : ?>aria-current="page"<?php endif; ?>>
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <?php esc_html_e('Product Sync', 'agenticcart-core'); ?>
                    </a>
                    <?php endif; ?>
                </div>

                <?php if ($agenticcart_store_connected): ?>
                <div class="ac-nav-section">
                    <div class="ac-nav-label"><?php esc_html_e('Configure', 'agenticcart-core'); ?></div>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-settings' ) ); ?>"
                       class="ac-nav-item <?php echo esc_attr( $agenticcart_current_page === 'agenticcart-settings' ? 'active' : '' ); ?>"
                       <?php if ($agenticcart_current_page === 'agenticcart-settings') : ?>aria-current="page"<?php endif; ?>>
                        <span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>
                        <?php esc_html_e('Settings', 'agenticcart-core'); ?>
                    </a>
                </div>

                <div class="ac-nav-section">
                    <div class="ac-nav-label"><?php esc_html_e('WooCommerce', 'agenticcart-core'); ?></div>
                    <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>" class="ac-nav-item">
                        <span class="dashicons dashicons-products" aria-hidden="true"></span>
                        <?php esc_html_e('Products', 'agenticcart-core'); ?>
                    </a>
                    <a href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' ) ); ?>" class="ac-nav-item">
                        <span class="dashicons dashicons-category" aria-hidden="true"></span>
                        <?php esc_html_e('Categories', 'agenticcart-core'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </nav>

            <div class="ac-sidebar-footer">
                <div class="ac-status-badge">
                    <?php if (!$agenticcart_store_connected): ?>
                        <span class="ac-status-dot warning"></span>
                        <span><?php esc_html_e('Pairing Required', 'agenticcart-core'); ?></span>
                    <?php elseif ($agenticcart_license_status === 'valid'): ?>
                        <span class="ac-status-dot active"></span>
                        <span><?php esc_html_e('License Active', 'agenticcart-core'); ?></span>
                    <?php elseif ($agenticcart_has_license): ?>
                        <span class="ac-status-dot warning"></span>
                        <span><?php esc_html_e('License Pending', 'agenticcart-core'); ?></span>
                    <?php else: ?>
                        <span class="ac-status-dot error"></span>
                        <span><?php esc_html_e('Not Activated', 'agenticcart-core'); ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </aside>

        <!-- Mobile sidebar overlay -->
        <div class="ac-sidebar-overlay" id="ac-sidebar-overlay" aria-hidden="true"></div>

        <!-- Main Content -->
        <main class="ac-main">
