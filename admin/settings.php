<?php
/**
 * AgenticCart Settings Page
 * Modern SaaS-style design
 */

if (!defined('ABSPATH')) {
    exit;
}

$agenticcart_notice_icon = '';

// Handle form submission
$agenticcart_notice = null;
if (isset($_POST['agenticcart_reset_store_connection']) && check_admin_referer('agenticcart_reset_store_connection')) {
    delete_option('agenticcart_integration_token');
    delete_option('agenticcart_integration_id');
    delete_option('agenticcart_initial_sync_done');
    delete_option('agenticcart_show_onboarding_return_prompt');
    delete_option('agenticcart_retry_queue');
    while (($agenticcart_retry_timestamp = wp_next_scheduled('agenticcart_retry_sync')) !== false) {
        wp_unschedule_event($agenticcart_retry_timestamp, 'agenticcart_retry_sync');
    }

    $agenticcart_notice = [
        'type' => 'info',
        'message' => __('Store connection reset. Enter a new connect code to pair this plugin again.', 'agenticcart-core'),
    ];
}

if (isset($_POST['agenticcart_save_widget']) && check_admin_referer('agenticcart_save_widget')) {
    require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-widget.php';
    $agenticcart_widget_on = !empty($_POST['agenticcart_widget_enabled']);
    update_option(AgenticCart_Widget::OPTION_ENABLED, $agenticcart_widget_on, false);
    $agenticcart_widget_error = $agenticcart_widget_on ? AgenticCart_Widget::refresh() : '';
    $agenticcart_notice = [
        'type' => $agenticcart_widget_error === '' ? 'success' : 'error',
        'message' => $agenticcart_widget_error !== '' ? $agenticcart_widget_error
            : ($agenticcart_widget_on ? __('The shopping assistant is now shown on your shop.', 'agenticcart-core')
                                      : __('The shopping assistant is hidden from your shop.', 'agenticcart-core')),
    ];
}

if (isset($_POST['agenticcart_save_writeback']) && check_admin_referer('agenticcart_save_writeback')) {
    require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-writeback.php';
    update_option(AgenticCart_Writeback::OPTION_ENABLED, !empty($_POST['agenticcart_writeback_enabled']) ? 'yes' : 'no', false);
    $agenticcart_notice = [
        'type' => 'success',
        'message' => !empty($_POST['agenticcart_writeback_enabled'])
            ? __('Approved product data from AgenticCart is applied to your products.', 'agenticcart-core')
            : __('AgenticCart no longer writes product data into your shop.', 'agenticcart-core'),
    ];
}

if (isset($_POST['agenticcart_remove_api_key']) && check_admin_referer('agenticcart_remove_api_key')) {
    delete_option('agenticcart_api_key');
    delete_option('agenticcart_license_status');
    delete_option('agenticcart_license_data');
    delete_option('agenticcart_last_verified');
    delete_option('agenticcart_last_verification_error');
    delete_option('agenticcart_show_onboarding_return_prompt');
    delete_option('agenticcart_retry_queue');
    delete_option('agenticcart_sync_progress_detailed');
    delete_option('agenticcart_initial_sync_done');
    while (($agenticcart_retry_timestamp = wp_next_scheduled('agenticcart_retry_sync')) !== false) {
        wp_unschedule_event($agenticcart_retry_timestamp, 'agenticcart_retry_sync');
    }

    $agenticcart_notice = [
        'type' => 'info',
        'message' => __('API key removed.', 'agenticcart-core'),
    ];
}

if (isset($_POST['agenticcart_save_settings']) && check_admin_referer('agenticcart_settings')) {
    $agenticcart_api_key = isset($_POST['api_key']) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

    // An empty field means "leave the stored key alone", not "delete it". The
    // field is never pre-filled with the real key (it used to be, which put the
    // credential in the page source on every load), so a blank submit is what
    // you get from anyone who edited something else on this screen. Removing the
    // key is its own button with its own nonce.
    if ('' === $agenticcart_api_key && '' !== (string) get_option('agenticcart_api_key', '')) {
        $agenticcart_notice = [
            'type' => 'info',
            'message' => __('No changes made. Your stored API key is unchanged.', 'agenticcart-core'),
        ];
    } elseif (!empty($agenticcart_api_key)) {
        $agenticcart_verification = AgenticCart_Core::verify_api_key($agenticcart_api_key);

        if (!empty($agenticcart_verification['success']) && !empty($agenticcart_verification['valid'])) {
            update_option('agenticcart_api_key', $agenticcart_api_key);
            update_option('agenticcart_license_status', 'valid');
            update_option('agenticcart_license_data', isset($agenticcart_verification['data']) ? $agenticcart_verification['data'] : array());
            update_option('agenticcart_last_verified', current_time('mysql'));
            delete_option('agenticcart_show_onboarding_return_prompt');

            // Auto-trigger initial full sync on first API key activation
            $agenticcart_initial_sync_done = get_option('agenticcart_initial_sync_done', false);
            if (!$agenticcart_initial_sync_done) {
                $agenticcart_sync_file = plugin_dir_path(__DIR__) . 'classes/sync/class-agentic-background-sync.php';
                if (file_exists($agenticcart_sync_file)) {
                    require_once $agenticcart_sync_file;
                }
                // Clear any stale/stuck sync progress before starting fresh
                AgenticCart_Background_Sync::clear_progress();
                $agenticcart_sync_result = AgenticCart_Background_Sync::start();
                if (!empty($agenticcart_sync_result['success'])) {
                    update_option('agenticcart_initial_sync_done', true, false);
                    $agenticcart_notice = ['type' => 'success', 'message' => __('API key activated. Full product sync started automatically.', 'agenticcart-core')];
                } else {
                    $agenticcart_notice = ['type' => 'success', 'message' => __('API key verified. Product sync could not start automatically - you can trigger it manually from the Sync page.', 'agenticcart-core')];
                }
            } else {
                $agenticcart_notice = ['type' => 'success', 'message' => __('API key verified and activated successfully.', 'agenticcart-core')];
            }
        } else {
            update_option('agenticcart_license_status', 'invalid');
            delete_option('agenticcart_license_data');
            $agenticcart_notice = ['type' => 'error', 'message' => $agenticcart_verification['error'] ?? __('Verification failed', 'agenticcart-core')];
        }
    } else {
        // Field empty and nothing stored - there is nothing to save or remove.
        $agenticcart_notice = ['type' => 'info', 'message' => __('Please enter your API key.', 'agenticcart-core')];
    }
}

// (There is no "live updates" setting. Realtime sync is always on — see
// classes/sync/class-agentic-product-hooks.php — because a merchant who
// switches it off gets a silently stale catalog. The legacy
// agenticcart_live_updates_enabled option is no longer read; uninstall.php
// still cleans it up for stores upgrading from a version that stored it.)

// Get current settings
$agenticcart_api_key = get_option('agenticcart_api_key', '');
$agenticcart_license_status = get_option('agenticcart_license_status', '');
$agenticcart_license_data = get_option('agenticcart_license_data', array());
require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-background-sync.php';
$agenticcart_account_sync = AgenticCart_Background_Sync::get_progress();
$agenticcart_last_verified = get_option('agenticcart_last_verified', '');
$agenticcart_display_status = AgenticCart_Core::get_license_display_status();
$agenticcart_integration_token = get_option('agenticcart_integration_token', '');
$agenticcart_integration_id = get_option('agenticcart_integration_id', '');
$agenticcart_store_connected = !empty($agenticcart_integration_token);
$agenticcart_store_domain = wp_parse_url(home_url(), PHP_URL_HOST);
$agenticcart_last_verified_timestamp = $agenticcart_last_verified ? strtotime($agenticcart_last_verified) : false;
$agenticcart_is_license_valid = !empty($agenticcart_display_status['is_valid']);
$agenticcart_display_source = isset($agenticcart_display_status['source']) ? $agenticcart_display_status['source'] : '';
$agenticcart_display_warning = isset($agenticcart_display_status['warning']) ? $agenticcart_display_status['warning'] : '';

// Include layout start
include plugin_dir_path(__FILE__) . 'partials/layout-start.php';
?>

<!-- Page Header -->
<div class="ac-page-header">
    <h1 class="ac-page-title"><?php esc_html_e('Settings', 'agenticcart-core'); ?></h1>
    <p class="ac-page-description"><?php esc_html_e('Configure your AgenticCart integration', 'agenticcart-core'); ?></p>
</div>

<?php if ($agenticcart_notice): ?>
<div class="ac-alert ac-alert-<?php echo esc_attr($agenticcart_notice['type']); ?>">
    <?php $agenticcart_notice_icon = $agenticcart_notice['type'] === 'success' ? 'yes-alt' : ($agenticcart_notice['type'] === 'error' ? 'warning' : 'info'); ?>
    <span class="dashicons dashicons-<?php echo esc_attr( $agenticcart_notice_icon ); ?> ac-alert-icon"></span>
    <div class="ac-alert-content">
        <div class="ac-alert-message"><?php echo esc_html($agenticcart_notice['message']); ?></div>
    </div>
</div>
<?php endif; ?>

<!-- Store Connection Card -->
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <div>
            <h3 class="ac-card-title"><?php esc_html_e('Store Connection', 'agenticcart-core'); ?></h3>
            <p class="ac-text-muted ac-mt-1 ac-mb-0"><?php esc_html_e('Paste the one-time connect code from onboarding to pair this plugin with your store.', 'agenticcart-core'); ?></p>
        </div>
        <?php if ($agenticcart_store_connected): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Connected', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="ac-badge ac-badge-warning"><?php esc_html_e('Needs pairing', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <?php if ($agenticcart_store_connected): ?>
            <div class="ac-account-grid">
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Store Domain', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value ac-font-mono"><?php echo esc_html($agenticcart_store_domain ?: '—'); ?></span>
                </div>
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Integration ID', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value ac-font-mono"><?php echo esc_html($agenticcart_integration_id ?: '—'); ?></span>
                </div>
            </div>
            <p class="ac-form-hint ac-mt-4"><?php esc_html_e('The connect code is only needed once.', 'agenticcart-core'); ?></p>
            <?php if (empty($agenticcart_api_key)): ?>
            <form method="post" action="" class="ac-mt-4">
                <?php wp_nonce_field('agenticcart_reset_store_connection'); ?>
                <button type="submit" name="agenticcart_reset_store_connection" class="ac-btn ac-btn-secondary">
                    <span class="dashicons dashicons-update-alt"></span>
                    <?php esc_html_e('Connect a Different Store', 'agenticcart-core'); ?>
                </button>
            </form>
            <?php endif; ?>
        <?php else: ?>
            <div class="ac-empty-state" style="padding: 32px 24px;">
                <div class="ac-empty-icon">
                    <span class="dashicons dashicons-admin-links"></span>
                </div>
                <h4 class="ac-empty-title"><?php esc_html_e('Store not paired yet', 'agenticcart-core'); ?></h4>
                <p class="ac-empty-description"><?php esc_html_e('Open the Dashboard to enter your one-time connect code and pair this plugin with AgenticCart onboarding.', 'agenticcart-core'); ?></p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=agenticcart')); ?>" class="ac-btn ac-btn-primary">
                    <?php esc_html_e('Go to Dashboard', 'agenticcart-core'); ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- API Key Settings Card -->
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('API Key', 'agenticcart-core'); ?></h3>
        <?php if ($agenticcart_is_license_valid): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Active', 'agenticcart-core'); ?></span>
        <?php elseif (!empty($agenticcart_api_key)): ?>
            <span class="ac-badge ac-badge-warning"><?php esc_html_e('Invalid', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="ac-badge ac-badge-neutral"><?php esc_html_e('Not configured', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_settings'); ?>

            <div class="ac-form-group">
                <label for="api_key" class="ac-form-label"><?php esc_html_e('API Key', 'agenticcart-core'); ?></label>
                <?php
                // Never rendered with a value. type="password" only masks the field
                // visually - the key itself would still sit in the page source of
                // every settings load, readable by anything that can see the DOM.
                $agenticcart_has_key = '' !== trim((string) $agenticcart_api_key);
                ?>
                <input type="password"
                       name="api_key"
                       id="api_key"
                       value=""
                       autocomplete="off"
                       class="ac-input"
                       placeholder="<?php echo esc_attr( $agenticcart_has_key
                            ? __( 'Stored - leave blank to keep it', 'agenticcart-core' )
                            : __( 'Enter your API key', 'agenticcart-core' ) ); ?>"
                       style="max-width: 500px;">
                <p class="ac-form-hint">
                    <?php if ($agenticcart_has_key): ?>
                        <?php esc_html_e('An API key is stored. Leave this field blank to keep it, or paste a new one to replace it.', 'agenticcart-core'); ?>
                    <?php else: ?>
                        <?php esc_html_e('Enter your AgenticCart API key to enable product sync.', 'agenticcart-core'); ?>
                    <?php endif; ?>
                </p>
            </div>

            <?php if ($agenticcart_is_license_valid && 'cache' === $agenticcart_display_source): ?>
            <div class="ac-alert ac-alert-success ac-mb-4" style="margin-top: -8px;">
                <span class="dashicons dashicons-yes-alt ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('API Key Active', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message">
                        <?php if (isset($agenticcart_license_data['status'])): ?>
                            <?php esc_html_e('Status:', 'agenticcart-core'); ?> <strong><?php echo esc_html( ucfirst( $agenticcart_license_data['status'] ) ); ?></strong>
                        <?php endif; ?>
                        <?php if ($agenticcart_last_verified_timestamp): ?>
                            <br><?php esc_html_e('Last verified:', 'agenticcart-core'); ?> <?php echo esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $agenticcart_last_verified_timestamp ) ); ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php elseif ($agenticcart_is_license_valid && 'grace_period' === $agenticcart_display_source): ?>
            <div class="ac-alert ac-alert-warning ac-mb-4" style="margin-top: -8px;">
                <span class="dashicons dashicons-warning ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('API Key Active (Grace Period)', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message"><?php echo esc_html($agenticcart_display_warning); ?></div>
                </div>
            </div>
            <?php elseif ($agenticcart_license_status === 'invalid'): ?>
            <div class="ac-alert ac-alert-error ac-mb-4" style="margin-top: -8px;">
                <span class="dashicons dashicons-dismiss ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('API Key Invalid', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message"><?php esc_html_e('Please enter a valid API key.', 'agenticcart-core'); ?></div>
                </div>
            </div>
            <?php endif; ?>

            <button type="submit" name="agenticcart_save_settings" class="ac-btn ac-btn-primary">
                <span class="dashicons dashicons-saved"></span>
                <?php esc_html_e('Save Settings', 'agenticcart-core'); ?>
            </button>
        </form>

        <?php if ($agenticcart_has_key): ?>
        <?php // Its own form and nonce: clearing a credential should be a deliberate
              // act, not what happens when someone saves with an empty field. ?>
        <form method="post" action="" class="ac-mt-4">
            <?php wp_nonce_field('agenticcart_remove_api_key'); ?>
            <button type="submit" name="agenticcart_remove_api_key" class="ac-btn ac-btn-secondary">
                <span class="dashicons dashicons-trash"></span>
                <?php esc_html_e('Remove API Key', 'agenticcart-core'); ?>
            </button>
            <p class="ac-form-hint"><?php esc_html_e('Stops catalog syncing and storefront actions. The saved store pairing remains so you can activate a new API key or reset the connection separately.', 'agenticcart-core'); ?></p>
        </form>
        <?php endif; ?>
    </div>
</div>

<!-- No Sync Settings card on purpose. Product changes sync automatically and
     always; the "Sync now" button on the main admin page stays for a full
     re-import (first setup, or after an import plugin bypassed the hooks). -->

<!-- Shopping assistant on this shop (since 2.6.0) -->
<?php
require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-widget.php';
$agenticcart_widget_enabled = AgenticCart_Widget::is_enabled();
$agenticcart_widget_last_error = (string) get_option(AgenticCart_Widget::OPTION_ERROR, '');
?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Shopping assistant on your shop', 'agenticcart-core'); ?></h3>
        <?php if ($agenticcart_widget_enabled && $agenticcart_widget_last_error === ''): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Live', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_save_widget'); ?>
            <label class="ac-form-label">
                <input type="checkbox" name="agenticcart_widget_enabled" value="1" <?php checked($agenticcart_widget_enabled); ?>>
                <?php esc_html_e('Show the AgenticCart shopping assistant on my shop pages', 'agenticcart-core'); ?>
            </label>
            <p class="ac-form-hint"><?php esc_html_e('Shoppers can ask questions, add products to the cart in the chat and continue to your checkout. Not shown on the cart and checkout pages. Appearance and answers are set up in your AgenticCart dashboard.', 'agenticcart-core'); ?></p>
            <?php if ($agenticcart_widget_enabled && $agenticcart_widget_last_error !== ''): ?>
                <p class="ac-form-hint"><?php echo esc_html($agenticcart_widget_last_error); ?></p>
            <?php endif; ?>
            <button type="submit" name="agenticcart_save_widget" class="ac-btn ac-btn-primary ac-mt-4">
                <?php esc_html_e('Save', 'agenticcart-core'); ?>
            </button>
        </form>
    </div>
</div>

<!-- Product data from AgenticCart (since 2.8.0) -->
<?php
require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-writeback.php';
$agenticcart_writeback_on = get_option(AgenticCart_Writeback::OPTION_ENABLED, 'yes') === 'yes';
$agenticcart_writeback_last = get_option(AgenticCart_Writeback::OPTION_LAST_RUN, array());
?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Product data from AgenticCart', 'agenticcart-core'); ?></h3>
    </div>
    <div class="ac-card-body">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_save_writeback'); ?>
            <label class="ac-form-label">
                <input type="checkbox" name="agenticcart_writeback_enabled" value="1" <?php checked($agenticcart_writeback_on); ?>>
                <?php esc_html_e('Apply product data I approve in my AgenticCart dashboard', 'agenticcart-core'); ?>
            </label>
            <p class="ac-form-hint"><?php esc_html_e('Only what you switch on and approve in the dashboard is written, only into fields that are still empty (attributes such as colour or material, brand, SEO meta description, short description), and every change can be undone there. Titles, descriptions, GTINs, prices and images are never changed.', 'agenticcart-core'); ?></p>
            <?php if (!empty($agenticcart_writeback_last['time'])): ?>
                <p class="ac-form-hint">
                    <?php
                    $agenticcart_writeback_tally = (array) ($agenticcart_writeback_last['tally'] ?? array());
                    /* translators: 1: date and time, 2: values written, 3: values skipped, 4: values failed. */
                    echo esc_html(sprintf(__('Last run: %1$s - written %2$d, skipped (already filled) %3$d, failed %4$d.', 'agenticcart-core'),
                        date_i18n(get_option('date_format') . ' ' . get_option('time_format'), (int) $agenticcart_writeback_last['time']),
                        (int) ($agenticcart_writeback_tally['applied'] ?? 0), (int) ($agenticcart_writeback_tally['skipped'] ?? 0), (int) ($agenticcart_writeback_tally['failed'] ?? 0)));
                    ?>
                </p>
            <?php endif; ?>
            <button type="submit" name="agenticcart_save_writeback" class="ac-btn ac-btn-primary ac-mt-4">
                <?php esc_html_e('Save', 'agenticcart-core'); ?>
            </button>
        </form>
        <?php if ($agenticcart_writeback_on): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ac-mt-4">
                <input type="hidden" name="action" value="agenticcart_writeback_now">
                <?php wp_nonce_field('agenticcart_writeback_now'); ?>
                <button type="submit" class="ac-btn ac-btn-secondary"><?php esc_html_e('Apply now', 'agenticcart-core'); ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<!-- Account Overview Card -->
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Your Account', 'agenticcart-core'); ?></h3>
        <?php if ($agenticcart_is_license_valid): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Connected', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="ac-badge ac-badge-neutral"><?php esc_html_e('Not connected', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <?php if ($agenticcart_is_license_valid): ?>
            <div class="ac-account-grid">
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Integration ID', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value ac-font-mono"><?php echo esc_html($agenticcart_integration_id ?: '—'); ?></span>
                </div>
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Products Synced', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value"><?php echo isset($agenticcart_account_sync['synced']) ? esc_html(number_format_i18n((int) $agenticcart_account_sync['synced'])) : esc_html__('Not synced yet', 'agenticcart-core'); ?></span>
                </div>
                <?php
                require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
                $agenticcart_catalog_status = (new AgenticCart_API_Client())->get_catalog_status();
                if (!empty($agenticcart_catalog_status['active'])):
                ?>
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Offered to AI Assistants', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value">
                        <?php
                        echo esc_html(sprintf(
                            /* translators: 1: products offered to AI assistants, 2: products synced. */
                            __('%1$s of %2$s', 'agenticcart-core'),
                            number_format_i18n($agenticcart_catalog_status['active'] - $agenticcart_catalog_status['over_limit']),
                            number_format_i18n($agenticcart_catalog_status['active'])
                        ));
                        ?>
                    </span>
                </div>
                <?php endif; ?>
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Plan', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value"><?php echo esc_html((string) ($agenticcart_license_data['plan'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="ac-account-item">
                    <span class="ac-account-label"><?php esc_html_e('Domain', 'agenticcart-core'); ?></span>
                    <span class="ac-account-value ac-font-mono"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span>
                </div>
            </div>
            <div class="ac-mt-4">
                <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/dashboard' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-secondary">
                    <?php esc_html_e('Manage Account', 'agenticcart-core'); ?>
                    <span class="dashicons dashicons-external"></span>
                </a>
            </div>
        <?php else: ?>
            <div class="ac-empty-state" style="padding: 32px 24px;">
                <div class="ac-empty-icon">
                    <span class="dashicons dashicons-admin-users"></span>
                </div>
                <h4 class="ac-empty-title"><?php esc_html_e('Not connected', 'agenticcart-core'); ?></h4>
                <p class="ac-empty-description"><?php esc_html_e('Enter your API key above to connect your account.', 'agenticcart-core'); ?></p>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- System Info Card -->
<div class="ac-card">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('System Information', 'agenticcart-core'); ?></h3>
    </div>
    <div class="ac-card-body" style="padding: 0;">
        <table class="ac-table">
            <tbody>
                <tr>
                    <td style="width: 200px;"><strong><?php esc_html_e('Plugin Version', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html( AGENTICCART_VERSION ); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('WordPress Version', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html( get_bloginfo( 'version' ) ); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('WooCommerce Version', 'agenticcart-core'); ?></strong></td>
                    <td>
                        <?php if (defined('WC_VERSION')): ?>
                            <code class="ac-font-mono"><?php echo esc_html( WC_VERSION ); ?></code>
                        <?php else: ?>
                            <span class="ac-badge ac-badge-error"><?php esc_html_e('Not installed', 'agenticcart-core'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('PHP Version', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html( PHP_VERSION ); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Memory Limit', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html( ini_get( 'memory_limit' ) ); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Max Execution Time', 'agenticcart-core'); ?></strong></td>
                    <td><code class="ac-font-mono"><?php echo esc_html( ini_get( 'max_execution_time' ) ); ?>s</code></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
?>
