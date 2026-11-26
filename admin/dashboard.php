<?php
/**
 * Overview: connect the store, or see how much of the catalog arrives.
 */

if (!defined('ABSPATH')) {
    exit;
}

$agenticcart_notice = null;
$agenticcart_show_onboarding_return_prompt = (bool) get_option('agenticcart_show_onboarding_return_prompt', false);

// Handle inline license-key activation from the dashboard.
// Lets the user paste their AgenticCart API key without navigating to Settings —
// this is the most common post-pairing action and deserves top-of-dashboard real estate.
if (isset($_POST['agenticcart_activate_license']) && check_admin_referer('agenticcart_activate_license')) {
    $agenticcart_submitted_key = isset($_POST['api_key']) ? sanitize_text_field(wp_unslash($_POST['api_key'])) : '';

    if (!empty($agenticcart_submitted_key)) {
        $agenticcart_verification = AgenticCart_Core::verify_api_key($agenticcart_submitted_key);

        if (!empty($agenticcart_verification['success']) && !empty($agenticcart_verification['valid'])) {
            update_option('agenticcart_api_key', $agenticcart_submitted_key);
            update_option('agenticcart_license_status', 'valid');
            update_option('agenticcart_license_data', isset($agenticcart_verification['data']) ? $agenticcart_verification['data'] : array());
            update_option('agenticcart_last_verified', current_time('mysql'));
            delete_option('agenticcart_show_onboarding_return_prompt');
            $agenticcart_show_onboarding_return_prompt = false;

            // Auto-trigger initial full sync on first activation — same logic
            // as settings.php so the user gets the same "it just works" experience
            // regardless of where they activate from.
            $agenticcart_initial_sync_done = get_option('agenticcart_initial_sync_done', false);
            if (!$agenticcart_initial_sync_done) {
                $agenticcart_sync_file = plugin_dir_path(__DIR__) . 'classes/sync/class-agentic-background-sync.php';
                if (file_exists($agenticcart_sync_file)) {
                    require_once $agenticcart_sync_file;
                }
                AgenticCart_Background_Sync::clear_progress();
                $agenticcart_sync_result = AgenticCart_Background_Sync::start();
                if (!empty($agenticcart_sync_result['success'])) {
                    update_option('agenticcart_initial_sync_done', true, false);
                    $agenticcart_notice = [
                        'type' => 'success',
                        'message' => __('Your license is active and the first sync of your products has started.', 'agenticcart-core'),
                    ];
                } else {
                    $agenticcart_notice = [
                        'type' => 'success',
                        'message' => __('Your license is active. The first sync could not start on its own: start it under Products.', 'agenticcart-core'),
                    ];
                }
            } else {
                $agenticcart_notice = [
                    'type' => 'success',
                    'message' => __('Your license is active.', 'agenticcart-core'),
                ];
            }
        } else {
            update_option('agenticcart_license_status', 'invalid');
            delete_option('agenticcart_license_data');
            $agenticcart_notice = [
                'type' => 'error',
                'message' => !empty($agenticcart_verification['error']) ? $agenticcart_verification['error'] : __('This license key is not valid.', 'agenticcart-core'),
            ];
        }
    } else {
        $agenticcart_notice = [
            'type' => 'error',
            'message' => __('Enter your license key.', 'agenticcart-core'),
        ];
    }
}

if (isset($_POST['agenticcart_connect_store']) && check_admin_referer('agenticcart_connect_store')) {
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-preview-sync.php';

    $agenticcart_connect_code = isset($_POST['connect_code']) ? sanitize_text_field(wp_unslash($_POST['connect_code'])) : '';
    $agenticcart_api_client = new AgenticCart_API_Client();
    $agenticcart_was_connected = !empty(get_option('agenticcart_integration_token', ''));
    $agenticcart_was_refused = (string) get_option('agenticcart_other_install', '') !== '';
    $agenticcart_connect_result = $agenticcart_api_client->connect_with_code($agenticcart_connect_code);

    if (!empty($agenticcart_connect_result['success'])) {
        // The last sync's result is the refusal: it would still say this site can't sync.
        if ($agenticcart_was_refused) {
            require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-background-sync.php';
            AgenticCart_Background_Sync::clear_progress();
        }

        $agenticcart_connect_source = (string) ($agenticcart_connect_result['connect_source'] ?? 'dashboard');
        $agenticcart_is_onboarding_connect = $agenticcart_connect_source === 'onboarding';

        if ($agenticcart_is_onboarding_connect && !trim((string) get_option('agenticcart_api_key', ''))) {
            update_option('agenticcart_show_onboarding_return_prompt', 1, false);
            $agenticcart_show_onboarding_return_prompt = true;
        } else {
            delete_option('agenticcart_show_onboarding_return_prompt');
            $agenticcart_show_onboarding_return_prompt = false;
        }

        // Only send the preview sample for onboarding-origin connections when the
        // server confirms this store does not already have preview state attached.
        // Dashboard re-pair should never try to create another preview sample.
        $agenticcart_preview_sync_preexisting = !empty($agenticcart_connect_result['preview_sync_preexisting']);

        if ($agenticcart_is_onboarding_connect && !$agenticcart_preview_sync_preexisting) {
            $agenticcart_preview_sync = new AgenticCart_Preview_Sync();
            $agenticcart_preview_result = $agenticcart_preview_sync->send_preview_sample();

            if (!empty($agenticcart_preview_result['success'])) {
                $agenticcart_preview_sample_count = max(
                    0,
                    (int) ($agenticcart_preview_result['synced'] ?? 0) + (int) ($agenticcart_preview_result['skipped'] ?? 0)
                );
                $agenticcart_notice = [
                    'type' => 'success',
                    'message' => sprintf(
                        /* translators: %s: number of preview products sent. */
                        __('Store connected. %s products went to your AgenticCart preview.', 'agenticcart-core'),
                        number_format($agenticcart_preview_sample_count)
                    ),
                ];
            } else {
                $agenticcart_api_client->mark_preview_sync_failed($agenticcart_preview_result['error'] ?? __('Preview sync failed', 'agenticcart-core'));
                $agenticcart_notice = [
                    'type' => 'error',
                    'message' => $agenticcart_preview_result['error'] ?? __('Store connected, but the products for your preview could not be sent.', 'agenticcart-core'),
                ];
            }
        } else {
            $agenticcart_notice = [
                'type' => 'success',
                'message' => $agenticcart_was_connected
                    ? __('Store connected again.', 'agenticcart-core')
                    : __('Store connected.', 'agenticcart-core'),
            ];
        }
    } else {
        $agenticcart_notice = [
            'type' => 'error',
            'message' => $agenticcart_connect_result['error'] ?? __('The store could not be connected.', 'agenticcart-core'),
        ];
    }
}

// Get stats
$agenticcart_product_count = wp_count_posts('product')->publish;

// Check for integration_id change warning
$agenticcart_integration_changed = get_option('agenticcart_integration_id_changed', false);
$agenticcart_store_connected = !empty(get_option('agenticcart_integration_token', ''));

// Get sync progress for quick status
require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-background-sync.php';
$agenticcart_sync_progress = AgenticCart_Background_Sync::get_progress();
$agenticcart_last_sync = $agenticcart_sync_progress && isset($agenticcart_sync_progress['completed_at']) ? $agenticcart_sync_progress['completed_at'] : null;
$agenticcart_sync_status = $agenticcart_sync_progress['status'] ?? '';
$agenticcart_sync_finished = in_array($agenticcart_sync_status, ['completed', 'partial'], true);
$agenticcart_sync_capped = $agenticcart_sync_status === 'partial' && !empty($agenticcart_sync_progress['plan_limit_reached']);
$agenticcart_sync_errors = (int) ($agenticcart_sync_progress['errors'] ?? 0);
$agenticcart_sync_error_detail = (string) ($agenticcart_sync_progress['errors_detail'][0]['error'] ?? '');
$agenticcart_sync_cap_message = $agenticcart_sync_capped ? (string) ($agenticcart_sync_progress['plan_limit_error'] ?? '') : '';

// What the catalog looks like on both sides. The status comes from AgenticCart (5 minutes cached).
require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
$agenticcart_has_license = trim((string) get_option('agenticcart_api_key', '')) !== '';
$agenticcart_license = AgenticCart_Core::get_license_display_status();
$agenticcart_catalog = $agenticcart_store_connected && $agenticcart_has_license ? (new AgenticCart_API_Client())->get_catalog_status() : array();
$agenticcart_published = (int) $agenticcart_product_count;
$agenticcart_synced = isset($agenticcart_catalog['active']) ? (int) $agenticcart_catalog['active'] : null;
$agenticcart_offered = $agenticcart_synced !== null ? max(0, $agenticcart_synced - (int) ($agenticcart_catalog['over_limit'] ?? 0)) : null;
$agenticcart_other_install = (string) get_option('agenticcart_other_install', '');
$agenticcart_store_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);

// Include layout start
include plugin_dir_path(__FILE__) . 'partials/layout-start.php';

// Not connected: the message stands beside the connect form, further down.
if ($agenticcart_notice && $agenticcart_store_connected) {
    $agenticcart_note = $agenticcart_notice;
    include plugin_dir_path(__FILE__) . 'partials/note.php';
}
?>

<?php if ($agenticcart_integration_changed): ?>
<div class="agc-note warn" role="status">
    <?php AgenticCart_Admin::icon('alert'); ?>
    <p><b><?php esc_html_e('The connection of this store has changed.', 'agenticcart-core'); ?></b> <?php esc_html_e('If you did not connect it again yourself, get a new connect code in your dashboard.', 'agenticcart-core'); ?></p>
    <button type="button" class="agc-btn agc-btn-ghost agc-btn-sm ac-dismiss-integration-warning"><?php esc_html_e('Dismiss', 'agenticcart-core'); ?></button>
</div>
<?php endif; ?>

<?php if ($agenticcart_other_install !== ''): ?>
<section class="agc-card agc-warn-card">
    <div class="agc-card-h">
        <h2><?php esc_html_e('This site is not the connected store', 'agenticcart-core'); ?></h2>
        <span class="agc-st warn"><?php esc_html_e('Sync paused', 'agenticcart-core'); ?></span>
    </div>
    <p class="agc-text">
        <?php
        echo esc_html(sprintf(
            /* translators: 1: address of the connected WordPress installation, 2: address of this site. */
            __('AgenticCart keeps one store per domain, and this domain is connected from %1$s. This site at %2$s, for example a staging copy, can\'t sync, so it can\'t overwrite that store\'s products.', 'agenticcart-core'),
            $agenticcart_other_install,
            AgenticCart_API_Client::install_url()
        ));
        ?>
    </p>
    <p class="agc-text"><?php esc_html_e('If this site is your store now, connect it with a new code. The other installation then stops syncing.', 'agenticcart-core'); ?></p>
    <form method="post" action="" class="agc-inline">
        <?php wp_nonce_field('agenticcart_connect_store'); ?>
        <label class="screen-reader-text" for="connect_code_other_install"><?php esc_html_e('Connect code', 'agenticcart-core'); ?></label>
        <input type="text" name="connect_code" id="connect_code_other_install" value="" class="agc-inp agc-code" placeholder="ABCD-EFGH" autocomplete="off" spellcheck="false" maxlength="9">
        <button type="submit" name="agenticcart_connect_store" class="agc-btn agc-btn-primary"><?php esc_html_e('Make this site the store', 'agenticcart-core'); ?></button>
        <a class="agc-btn agc-btn-ghost" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/domains')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get a code', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
    </form>
</section>
<?php endif; ?>

<?php if (!$agenticcart_store_connected): ?>
<?php include plugin_dir_path(__FILE__) . 'partials/store-preview.php'; ?>

<?php elseif (!$agenticcart_has_license): ?>
<section class="agc-hero agc-setup" aria-labelledby="agc-setup-h">
    <div class="agc-hero-t">
        <h1 id="agc-setup-h"><?php esc_html_e('Add your license key', 'agenticcart-core'); ?></h1>
        <p><?php
            /* translators: %s: the shop's domain. */
            echo esc_html(sprintf(__('%s is connected. The license key starts the first sync of your products.', 'agenticcart-core'), $agenticcart_store_host));
        ?></p>
        <ol class="agc-steps">
            <li class="done"><b><?php esc_html_e('Get your connect code', 'agenticcart-core'); ?></b></li>
            <li class="done"><b><?php esc_html_e('Paste it here', 'agenticcart-core'); ?></b></li>
            <li class="on"><b><?php esc_html_e('Add your license key', 'agenticcart-core'); ?></b><span><?php esc_html_e('Your products start syncing right after.', 'agenticcart-core'); ?></span></li>
        </ol>
    </div>
    <div class="agc-hero-form">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_activate_license'); ?>
            <label for="agenticcart_inline_api_key"><?php esc_html_e('License key', 'agenticcart-core'); ?></label>
            <input type="password" name="api_key" id="agenticcart_inline_api_key" class="agc-inp" placeholder="agc_…" autocomplete="off" spellcheck="false" required>
            <button type="submit" name="agenticcart_activate_license" class="agc-btn agc-btn-primary agc-btn-wide"><?php esc_html_e('Activate', 'agenticcart-core'); ?></button>
            <a class="agc-btn agc-btn-ghost agc-btn-wide" href="<?php echo esc_url(AgenticCart_Core::app_url('/app/api-key')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get license key', 'agenticcart-core'); ?><?php AgenticCart_Admin::icon('ext'); ?></a>
            <?php if ($agenticcart_show_onboarding_return_prompt): ?>
                <p class="agc-hint"><?php esc_html_e('Came here from the AgenticCart setup?', 'agenticcart-core'); ?> <a href="<?php echo esc_url(AgenticCart_Core::app_url('/onboarding?step=preview')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Continue there', 'agenticcart-core'); ?></a></p>
            <?php endif; ?>
        </form>
    </div>
</section>

<?php else: ?>

<?php
// Live: how much of the catalog arrives, as shares of what the shop has published.
$agenticcart_flow = array(array(__('Published in WooCommerce', 'agenticcart-core'), $agenticcart_published));
if ($agenticcart_synced !== null) {
    $agenticcart_flow[] = array(__('Synced to AgenticCart', 'agenticcart-core'), $agenticcart_synced);
    $agenticcart_flow[] = array(__('Offered to AI assistants', 'agenticcart-core'), $agenticcart_offered);
}
$agenticcart_flow_max = max(1, (int) max(array_column($agenticcart_flow, 1)));
$agenticcart_headline = $agenticcart_offered !== null && $agenticcart_offered > 0
    /* translators: %s: number of products. */
    ? sprintf(_n('%s product ready for AI assistants', '%s products ready for AI assistants', $agenticcart_offered, 'agenticcart-core'), number_format_i18n($agenticcart_offered))
    : ($agenticcart_sync_status === 'running' ? __('Your products are on their way', 'agenticcart-core') : __('Your store is connected', 'agenticcart-core'));
?>
<section class="agc-hero" aria-labelledby="agc-live-h">
    <div class="agc-hero-t">
        <?php if ($agenticcart_other_install !== ''): ?>
            <span class="agc-st warn"><?php esc_html_e('Sync paused', 'agenticcart-core'); ?></span>
        <?php elseif (empty($agenticcart_license['is_valid'])): ?>
            <span class="agc-st warn"><?php esc_html_e('License needs attention', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'running'): ?>
            <span class="agc-st live"><?php esc_html_e('Syncing', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="agc-st live"><?php esc_html_e('Live updates on', 'agenticcart-core'); ?></span>
        <?php endif; ?>
        <h1 id="agc-live-h"><?php echo esc_html($agenticcart_headline); ?></h1>
        <?php if ($agenticcart_other_install !== ''): ?>
            <p><?php esc_html_e('This site is not the connected store, so its changes are not sent.', 'agenticcart-core'); ?></p>
        <?php elseif (empty($agenticcart_license['is_valid'])): ?>
            <p><?php esc_html_e('Check your license key so your products keep syncing.', 'agenticcart-core'); ?></p>
        <?php else: ?>
            <p><?php esc_html_e('Changes to price, stock and product data reach AgenticCart when you save them.', 'agenticcart-core'); ?></p>
        <?php endif; ?>
        <div class="agc-actions">
            <a class="agc-btn agc-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=agenticcart-sync')); ?>"><?php esc_html_e('Sync all products', 'agenticcart-core'); ?></a>
        </div>
    </div>
    <dl class="agc-flow">
        <?php foreach ($agenticcart_flow as $agenticcart_flow_row): ?>
        <div>
            <dt><?php echo esc_html($agenticcart_flow_row[0]); ?></dt>
            <dd><?php echo esc_html(number_format_i18n($agenticcart_flow_row[1])); ?></dd>
            <i style="width:<?php echo esc_attr((string) max(1.5, round(100 * $agenticcart_flow_row[1] / $agenticcart_flow_max, 1))); ?>%" aria-hidden="true"></i>
        </div>
        <?php endforeach; ?>
    </dl>
</section>

<?php
if (empty($agenticcart_license['is_valid']) || !empty($agenticcart_license['warning'])) {
    $agenticcart_note = array(
        'type' => 'warn',
        'message' => !empty($agenticcart_license['warning']) && get_option('agenticcart_license_status', '') !== 'invalid'
            ? (string) $agenticcart_license['warning']
            : __('Your license key is not valid. Add a current one under Settings.', 'agenticcart-core'),
        'link' => array(AgenticCart_Core::app_url('/app/api-key'), __('Get license key', 'agenticcart-core')),
    );
    include plugin_dir_path(__FILE__) . 'partials/note.php';
}
include plugin_dir_path(__FILE__) . 'partials/plan-limit-notice.php';
?>

<section class="agc-sec" aria-labelledby="agc-ch-h">
    <h2 id="agc-ch-h"><?php esc_html_e('Set up your channels in the dashboard', 'agenticcart-core'); ?></h2>
    <div class="agc-tools">
        <?php
        $agenticcart_tools = array(
            array('spark', __('ChatGPT & Claude', 'agenticcart-core'), __('Your store as its own app, under your name. Assistants search your catalog and hand shoppers a cart for your checkout.', 'agenticcart-core'), '/app/ai-apps'),
            array('store', __('AI Storefront', 'agenticcart-core'), __('A shopping assistant on your own domain, and in your shop if you want it there.', 'agenticcart-core'), '/app/agents'),
            array('feed', __('Product feeds', 'agenticcart-core'), __('Your catalog as a feed for Google and ChatGPT. Turn on a channel and it stays up to date on its own.', 'agenticcart-core'), '/app/feeds'),
            array('wand', __('AI SEO', 'agenticcart-core'), __('Optimizes your product data for AI assistants: attributes, category, use cases and search phrases.', 'agenticcart-core'), '/app/ai-seo'),
        );
        foreach ($agenticcart_tools as $agenticcart_tool) :
        ?>
        <a class="agc-tool" href="<?php echo esc_url(AgenticCart_Core::app_url($agenticcart_tool[3])); ?>" target="_blank" rel="noopener noreferrer">
            <span class="agc-tile"><?php AgenticCart_Admin::icon($agenticcart_tool[0]); ?></span>
            <b><?php echo esc_html($agenticcart_tool[1]); ?><?php AgenticCart_Admin::icon('ext'); ?></b>
            <span><?php echo esc_html($agenticcart_tool[2]); ?></span>
        </a>
        <?php endforeach; ?>
    </div>
</section>

<section class="agc-card" aria-labelledby="agc-sync-h">
    <div class="agc-card-h">
        <h2 id="agc-sync-h"><?php esc_html_e('Last full sync', 'agenticcart-core'); ?></h2>
        <?php if ($agenticcart_sync_capped): ?>
            <span class="agc-st warn"><?php esc_html_e('Plan limit reached', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'completed' && $agenticcart_sync_errors > 0): ?>
            <span class="agc-st warn"><?php esc_html_e('Finished with errors', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'completed'): ?>
            <span class="agc-st ok"><?php esc_html_e('Finished', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'running'): ?>
            <span class="agc-st live"><?php esc_html_e('Running', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="agc-st"><?php esc_html_e('Not run yet', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>

    <?php
    if ($agenticcart_sync_finished && $agenticcart_sync_errors > 0 && !$agenticcart_sync_capped) {
        $agenticcart_note = array(
            'type' => 'warn',
            /* translators: %s: number of products. */
            'title' => sprintf(_n('%s product could not be synced.', '%s products could not be synced.', $agenticcart_sync_errors, 'agenticcart-core'), number_format_i18n($agenticcart_sync_errors)),
            'message' => $agenticcart_sync_error_detail,
        );
        include plugin_dir_path(__FILE__) . 'partials/note.php';
    }
    if ($agenticcart_sync_capped) {
        $agenticcart_note = array(
            'type' => 'warn',
            'title' => __('The sync stopped at your plan limit.', 'agenticcart-core'),
            'message' => $agenticcart_sync_cap_message !== '' ? $agenticcart_sync_cap_message : __('Some products are over your plan limit. Upgrade to sync the rest, or remove products.', 'agenticcart-core'),
            'link' => array(AgenticCart_Core::app_url('/app/subscription'), __('Upgrade plan', 'agenticcart-core')),
        );
        include plugin_dir_path(__FILE__) . 'partials/note.php';
    }
    ?>

    <?php if ($agenticcart_sync_finished): ?>
        <?php
        $agenticcart_synced_display = number_format_i18n((int) ($agenticcart_sync_progress['synced'] ?? 0));
        $agenticcart_total_display = (int) ($agenticcart_sync_progress['total'] ?? 0);
        if ($agenticcart_sync_capped && $agenticcart_total_display > 0) {
            $agenticcart_synced_display .= ' / ' . number_format_i18n($agenticcart_total_display);
        }
        ?>
        <dl class="agc-facts">
            <div><dt><?php esc_html_e('Synced', 'agenticcart-core'); ?></dt><dd><?php echo esc_html($agenticcart_synced_display); ?></dd></div>
            <div><dt><?php esc_html_e('Skipped', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(number_format_i18n((int) ($agenticcart_sync_progress['skipped'] ?? 0))); ?></dd></div>
            <div><dt><?php esc_html_e('Errors', 'agenticcart-core'); ?></dt><dd><?php echo esc_html(number_format_i18n($agenticcart_sync_errors)); ?></dd></div>
            <?php if ($agenticcart_last_sync): ?>
            <div><dt><?php esc_html_e('Date', 'agenticcart-core'); ?></dt><dd class="agc-date"><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $agenticcart_last_sync)); ?></dd></div>
            <?php endif; ?>
        </dl>
    <?php elseif ($agenticcart_sync_status === 'running'): ?>
        <p class="agc-text"><?php esc_html_e('Your products are being sent in the background. You can leave this page.', 'agenticcart-core'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=agenticcart-sync')); ?>"><?php esc_html_e('Show progress', 'agenticcart-core'); ?></a></p>
    <?php else: ?>
        <p class="agc-text"><?php esc_html_e('The first full sync sends your whole catalog to AgenticCart. After that, changes follow on their own.', 'agenticcart-core'); ?></p>
        <p><a class="agc-btn agc-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=agenticcart-sync')); ?>"><?php esc_html_e('Sync all products', 'agenticcart-core'); ?></a></p>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
