<?php
/**
 * Head of every AgenticCart screen: brand, tabs, connection state.
 *
 * The tabs replace the second sidebar the plugin had beside WordPress' own menu.
 */

if (!defined('ABSPATH')) {
    exit;
}

$current_screen = function_exists('get_current_screen') ? get_current_screen() : null;
$agenticcart_current_page = 'agenticcart';
$agenticcart_current_screen_id = ($current_screen && !empty($current_screen->id)) ? (string) $current_screen->id : '';

if (strpos($agenticcart_current_screen_id, 'agenticcart-sync') !== false) {
    $agenticcart_current_page = 'agenticcart-sync';
} elseif (strpos($agenticcart_current_screen_id, 'agenticcart-settings') !== false) {
    $agenticcart_current_page = 'agenticcart-settings';
}

$agenticcart_head_connected = !empty(get_option('agenticcart_integration_token', ''));
$agenticcart_head_has_key = trim((string) get_option('agenticcart_api_key', '')) !== '';
$agenticcart_head_status = (string) get_option('agenticcart_license_status', '');

if (!$agenticcart_head_connected) {
    $agenticcart_head_chip = array('warn', __('Not connected', 'agenticcart-core'));
} elseif (!$agenticcart_head_has_key) {
    $agenticcart_head_chip = array('warn', __('License key missing', 'agenticcart-core'));
} elseif ($agenticcart_head_status === 'valid') {
    $agenticcart_head_chip = array('live', __('Connected', 'agenticcart-core'));
} else {
    $agenticcart_head_chip = array('warn', __('License needs attention', 'agenticcart-core'));
}

$agenticcart_tabs = array('agenticcart' => array('home', __('Overview', 'agenticcart-core')));
if ($agenticcart_head_connected && $agenticcart_head_has_key) {
    $agenticcart_tabs['agenticcart-sync'] = array('box', __('Products', 'agenticcart-core'));
}
$agenticcart_tabs['agenticcart-settings'] = array('gear', __('Settings', 'agenticcart-core'));
?>

<div class="agc">
    <header class="agc-top">
        <a class="agc-brand" href="<?php echo esc_url(admin_url('admin.php?page=agenticcart')); ?>">
            <img src="<?php echo esc_url(AGENTICCART_PLUGIN_URL . 'assets/images/logo.svg'); ?>" alt="" width="34" height="34">
            <span>AgenticCart</span>
        </a>

        <nav class="agc-tabs" aria-label="<?php esc_attr_e('AgenticCart', 'agenticcart-core'); ?>">
            <?php foreach ($agenticcart_tabs as $agenticcart_tab_slug => $agenticcart_tab) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=' . $agenticcart_tab_slug)); ?>"
                   class="<?php echo esc_attr($agenticcart_current_page === $agenticcart_tab_slug ? 'on' : ''); ?>"
                   <?php if ($agenticcart_current_page === $agenticcart_tab_slug) : ?>aria-current="page"<?php endif; ?>>
                    <?php AgenticCart_Admin::icon($agenticcart_tab[0]); ?>
                    <?php echo esc_html($agenticcart_tab[1]); ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="agc-top-end">
            <span class="agc-st <?php echo esc_attr($agenticcart_head_chip[0]); ?>"><?php echo esc_html($agenticcart_head_chip[1]); ?></span>
            <?php if ($agenticcart_head_connected) : ?>
            <a class="agc-btn agc-btn-ghost agc-btn-sm" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/dashboard')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open dashboard', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <?php endif; ?>
        </div>
    </header>

    <main class="agc-main">
