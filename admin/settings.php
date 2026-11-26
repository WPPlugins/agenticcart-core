<?php
/**
 * Settings: connection, license key and what AgenticCart may do in this shop.
 */

if (!defined('ABSPATH')) {
    exit;
}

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
        'message' => __('Store disconnected. Connect it again with a new code.', 'agenticcart-core'),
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
            : ($agenticcart_widget_on ? __('The shopping assistant is now in your shop.', 'agenticcart-core')
                                      : __('The shopping assistant is no longer in your shop.', 'agenticcart-core')),
    ];
}

if (isset($_POST['agenticcart_save_writeback']) && check_admin_referer('agenticcart_save_writeback')) {
    require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-writeback.php';
    update_option(AgenticCart_Writeback::OPTION_ENABLED, !empty($_POST['agenticcart_writeback_enabled']) ? 'yes' : 'no', false);
    $agenticcart_notice = [
        'type' => 'success',
        'message' => !empty($_POST['agenticcart_writeback_enabled'])
            ? __('Product data you approve in the dashboard is written into your shop.', 'agenticcart-core')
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
        'message' => __('License key removed.', 'agenticcart-core'),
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
            'message' => __('Nothing changed. Your license key is still stored.', 'agenticcart-core'),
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
                    $agenticcart_notice = ['type' => 'success', 'message' => __('Your license is active and the first sync of your products has started.', 'agenticcart-core')];
                } else {
                    $agenticcart_notice = ['type' => 'success', 'message' => __('Your license is active. The first sync could not start on its own: start it under Products.', 'agenticcart-core')];
                }
            } else {
                $agenticcart_notice = ['type' => 'success', 'message' => __('Your license is active.', 'agenticcart-core')];
            }
        } else {
            update_option('agenticcart_license_status', 'invalid');
            delete_option('agenticcart_license_data');
            $agenticcart_notice = ['type' => 'error', 'message' => !empty($agenticcart_verification['error']) ? $agenticcart_verification['error'] : __('This license key is not valid.', 'agenticcart-core')];
        }
    } else {
        // Field empty and nothing stored - there is nothing to save or remove.
        $agenticcart_notice = ['type' => 'info', 'message' => __('Enter your license key.', 'agenticcart-core')];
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

require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-widget.php';
require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-writeback.php';
$agenticcart_has_key = '' !== trim((string) $agenticcart_api_key);
$agenticcart_widget_enabled = AgenticCart_Widget::is_enabled();
$agenticcart_widget_last_error = (string) get_option(AgenticCart_Widget::OPTION_ERROR, '');
$agenticcart_writeback_on = get_option(AgenticCart_Writeback::OPTION_ENABLED, 'yes') === 'yes';
$agenticcart_writeback_last = get_option(AgenticCart_Writeback::OPTION_LAST_RUN, array());
?>

<header class="agc-ph">
    <h1><?php esc_html_e('Settings', 'agenticcart-core'); ?></h1>
    <p><?php esc_html_e('Your store\'s connection, and what AgenticCart may do in this shop.', 'agenticcart-core'); ?></p>
</header>

<?php
if ($agenticcart_notice) {
    $agenticcart_note = $agenticcart_notice;
    include plugin_dir_path(__FILE__) . 'partials/note.php';
}
?>

<div class="agc-set">

<section class="agc-card" aria-labelledby="agc-s-conn">
    <div class="agc-card-h">
        <h2 id="agc-s-conn"><?php esc_html_e('Store connection', 'agenticcart-core'); ?></h2>
        <?php if ($agenticcart_store_connected): ?>
            <span class="agc-st ok"><?php esc_html_e('Connected', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="agc-st warn"><?php esc_html_e('Not connected', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <?php if ($agenticcart_store_connected): ?>
        <dl class="agc-rows">
            <div><dt><?php esc_html_e('Store', 'agenticcart-core'); ?></dt><dd><?php echo esc_html($agenticcart_store_domain ?: '—'); ?></dd></div>
            <?php if ($agenticcart_is_license_valid && !empty($agenticcart_license_data['plan'])): ?>
            <div><dt><?php esc_html_e('Plan', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(ucfirst((string) $agenticcart_license_data['plan'])); ?></dd></div>
            <?php endif; ?>
            <?php
            if ($agenticcart_has_key) :
                require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
                $agenticcart_catalog_status = (new AgenticCart_API_Client())->get_catalog_status();
                if (!empty($agenticcart_catalog_status['active'])):
            ?>
            <div><dt><?php esc_html_e('Offered to AI assistants', 'agenticcart-core'); ?></dt><dd>
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: products offered to AI assistants, 2: products synced. */
                    __('%1$s of %2$s products', 'agenticcart-core'),
                    number_format_i18n($agenticcart_catalog_status['active'] - $agenticcart_catalog_status['over_limit']),
                    number_format_i18n($agenticcart_catalog_status['active'])
                ));
                ?>
            </dd></div>
            <?php
                endif;
            endif;
            ?>
            <div><dt><?php esc_html_e('Connection ID', 'agenticcart-core'); ?></dt><dd class="agc-mono"><?php echo esc_html($agenticcart_integration_id ?: '—'); ?></dd></div>
        </dl>
        <div class="agc-actions">
            <a class="agc-btn agc-btn-ghost" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/subscription')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Plan and billing', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <?php if (!$agenticcart_has_key): ?>
            <form method="post" action="" data-confirm="<?php esc_attr_e('Disconnect this store? You can connect it again with a new code.', 'agenticcart-core'); ?>">
                <?php wp_nonce_field('agenticcart_reset_store_connection'); ?>
                <button type="submit" name="agenticcart_reset_store_connection" class="agc-btn agc-btn-ghost"><?php esc_html_e('Disconnect', 'agenticcart-core'); ?></button>
            </form>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <p class="agc-text"><?php esc_html_e('Connect this store with a one-time code from your AgenticCart dashboard.', 'agenticcart-core'); ?></p>
        <div class="agc-actions"><a class="agc-btn agc-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=agenticcart')); ?>"><?php esc_html_e('Connect store', 'agenticcart-core'); ?></a></div>
    <?php endif; ?>
</section>

<section class="agc-card" aria-labelledby="agc-s-key">
    <div class="agc-card-h">
        <h2 id="agc-s-key"><?php esc_html_e('License key', 'agenticcart-core'); ?></h2>
        <?php if ($agenticcart_is_license_valid): ?>
            <span class="agc-st ok"><?php esc_html_e('Active', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_has_key): ?>
            <span class="agc-st warn"><?php esc_html_e('Not valid', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="agc-st"><?php esc_html_e('Not added', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>

    <?php
    if ($agenticcart_is_license_valid && 'grace_period' === $agenticcart_display_source && $agenticcart_display_warning) {
        $agenticcart_note = array('type' => 'warn', 'message' => $agenticcart_display_warning);
        include plugin_dir_path(__FILE__) . 'partials/note.php';
    } elseif ($agenticcart_has_key && !$agenticcart_is_license_valid) {
        $agenticcart_note = array('type' => 'error', 'message' => $agenticcart_license_status !== 'invalid' && $agenticcart_display_warning ? $agenticcart_display_warning : __('This license key is not valid. Add a current one from your dashboard.', 'agenticcart-core'));
        include plugin_dir_path(__FILE__) . 'partials/note.php';
    }
    ?>

    <form method="post" action="" class="agc-inline">
        <?php wp_nonce_field('agenticcart_settings'); ?>
        <label class="screen-reader-text" for="api_key"><?php esc_html_e('License key', 'agenticcart-core'); ?></label>
        <?php
        // Never rendered with a value. type="password" only masks the field
        // visually - the key itself would still sit in the page source of
        // every settings load, readable by anything that can see the DOM.
        ?>
        <input type="password" name="api_key" id="api_key" value="" autocomplete="off" class="agc-inp"
               placeholder="<?php echo esc_attr($agenticcart_has_key ? __('Stored. Paste a new key to replace it.', 'agenticcart-core') : 'agc_…'); ?>">
        <button type="submit" name="agenticcart_save_settings" class="agc-btn agc-btn-primary"><?php echo esc_html($agenticcart_has_key ? __('Save', 'agenticcart-core') : __('Activate', 'agenticcart-core')); ?></button>
    </form>
    <p class="agc-hint">
        <?php if ($agenticcart_has_key && $agenticcart_last_verified_timestamp): ?>
            <?php
            /* translators: %s: date and time. */
            echo esc_html(sprintf(__('Last checked %s.', 'agenticcart-core'), date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $agenticcart_last_verified_timestamp)));
            ?>
        <?php endif; ?>
        <?php esc_html_e('You find your key in the dashboard under Account, Plugin license.', 'agenticcart-core'); ?>
        <a href="<?php echo esc_url(AgenticCart_Core::app_url('/app/api-key')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open', 'agenticcart-core'); ?></a>
    </p>

    <?php if ($agenticcart_has_key): ?>
    <?php // Its own form and nonce: clearing a credential should be a deliberate
          // act, not what happens when someone saves with an empty field. ?>
    <form method="post" action="" class="agc-foot" data-confirm="<?php esc_attr_e('Remove the license key? Products stop syncing until you add a key again.', 'agenticcart-core'); ?>">
        <?php wp_nonce_field('agenticcart_remove_api_key'); ?>
        <p class="agc-hint"><?php esc_html_e('Without a key, products stop syncing and the assistant leaves your shop. The connection itself stays.', 'agenticcart-core'); ?></p>
        <button type="submit" name="agenticcart_remove_api_key" class="agc-btn agc-btn-ghost agc-btn-sm"><?php esc_html_e('Remove key', 'agenticcart-core'); ?></button>
    </form>
    <?php endif; ?>
</section>

<!-- No sync settings on purpose. Product changes sync automatically and always;
     "Sync all products" stays for a full re-import. -->

<!-- Shopping assistant on this shop (since 2.6.0) -->
<section class="agc-card" aria-labelledby="agc-s-wid">
    <form method="post" action="">
        <?php wp_nonce_field('agenticcart_save_widget'); ?>
        <div class="agc-switch-row">
            <div>
                <h2 id="agc-s-wid"><?php esc_html_e('Shopping assistant in your shop', 'agenticcart-core'); ?></h2>
                <p class="agc-text" id="agc-s-wid-d"><?php esc_html_e('Shows your AI Storefront as a chat button on your shop pages. Shoppers ask, fill the cart and continue to your checkout. Cart and checkout pages stay free of it.', 'agenticcart-core'); ?></p>
            </div>
            <input type="checkbox" class="agc-switch" data-autosave name="agenticcart_widget_enabled" value="1" aria-labelledby="agc-s-wid" aria-describedby="agc-s-wid-d" <?php checked($agenticcart_widget_enabled); ?>>
        </div>
        <?php
        if ($agenticcart_widget_enabled && $agenticcart_widget_last_error !== '' && !$agenticcart_notice) {
            $agenticcart_note = array('type' => 'warn', 'message' => $agenticcart_widget_last_error);
            include plugin_dir_path(__FILE__) . 'partials/note.php';
        }
        ?>
        <div class="agc-actions">
            <button type="submit" name="agenticcart_save_widget" class="agc-btn agc-btn-primary agc-nojs"><?php esc_html_e('Save', 'agenticcart-core'); ?></button>
            <a class="agc-btn agc-btn-ghost agc-btn-sm" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/agents')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Edit the AI Storefront', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
        </div>
    </form>
</section>

<!-- Product data from AgenticCart (since 2.8.0) -->
<section class="agc-card" aria-labelledby="agc-s-seo">
    <form method="post" action="">
        <?php wp_nonce_field('agenticcart_save_writeback'); ?>
        <div class="agc-switch-row">
            <div>
                <h2 id="agc-s-seo"><?php esc_html_e('AI SEO in your shop', 'agenticcart-core'); ?></h2>
                <p class="agc-text" id="agc-s-seo-d"><?php esc_html_e('Writes the product data you approve in the dashboard into this shop: attributes such as colour or material, brand, SEO meta description and short description. Only into empty fields, and you can undo every change there. Titles, descriptions, GTINs, prices and images are never changed.', 'agenticcart-core'); ?></p>
            </div>
            <input type="checkbox" class="agc-switch" data-autosave name="agenticcart_writeback_enabled" value="1" aria-labelledby="agc-s-seo" aria-describedby="agc-s-seo-d" <?php checked($agenticcart_writeback_on); ?>>
        </div>
        <?php if (!empty($agenticcart_writeback_last['time'])): ?>
            <p class="agc-hint">
                <?php
                $agenticcart_writeback_tally = (array) ($agenticcart_writeback_last['tally'] ?? array());
                echo esc_html(sprintf(
                    /* translators: 1: date and time, 2: values written, 3: values skipped, 4: values failed. */
                    __('Last run %1$s: %2$d written, %3$d already filled, %4$d failed.', 'agenticcart-core'),
                    wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $agenticcart_writeback_last['time']),
                    (int) ($agenticcart_writeback_tally['applied'] ?? 0),
                    (int) ($agenticcart_writeback_tally['skipped'] ?? 0),
                    (int) ($agenticcart_writeback_tally['failed'] ?? 0)
                ));
                ?>
            </p>
        <?php endif; ?>
        <div class="agc-actions">
            <button type="submit" name="agenticcart_save_writeback" class="agc-btn agc-btn-primary agc-nojs"><?php esc_html_e('Save', 'agenticcart-core'); ?></button>
            <a class="agc-btn agc-btn-ghost agc-btn-sm" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/ai-seo')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open AI SEO', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <?php if ($agenticcart_writeback_on): ?>
                <button type="submit" form="agc-writeback-now" class="agc-btn agc-btn-ghost agc-btn-sm"><?php esc_html_e('Apply approved data now', 'agenticcart-core'); ?></button>
            <?php endif; ?>
        </div>
    </form>
    <?php if ($agenticcart_writeback_on): ?>
    <form method="post" id="agc-writeback-now" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="agenticcart_writeback_now">
        <?php wp_nonce_field('agenticcart_writeback_now'); ?>
    </form>
    <?php endif; ?>
</section>

<section class="agc-card" aria-labelledby="agc-s-sys">
    <details class="agc-details agc-details-card">
        <summary><h2 id="agc-s-sys"><?php esc_html_e('System information', 'agenticcart-core'); ?></h2></summary>
        <dl class="agc-rows">
            <div><dt><?php esc_html_e('Plugin', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(AGENTICCART_VERSION); ?></dd></div>
            <div><dt><?php esc_html_e('Sends to', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(AgenticCart_Core::app_url()); ?></dd></div>
            <div><dt><?php esc_html_e('WordPress', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(get_bloginfo('version')); ?></dd></div>
            <div><dt><?php esc_html_e('WooCommerce', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(defined('WC_VERSION') ? WC_VERSION : __('Not installed', 'agenticcart-core')); ?></dd></div>
            <div><dt><?php esc_html_e('PHP', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(PHP_VERSION); ?></dd></div>
            <div><dt><?php esc_html_e('Memory limit', 'agenticcart-core'); ?></dt><dd><?php echo esc_html((string) ini_get('memory_limit')); ?></dd></div>
            <div><dt><?php esc_html_e('Max execution time', 'agenticcart-core'); ?></dt><dd><?php echo esc_html((string) ini_get('max_execution_time')); ?> s</dd></div>
        </dl>
    </details>
</section>

</div>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
