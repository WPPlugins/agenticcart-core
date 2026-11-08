<?php
/**
 * AgenticCart Dashboard Page
 * Modern SaaS-style design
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
                        'message' => __('API key activated. Full product sync started automatically.', 'agenticcart-core'),
                    ];
                } else {
                    $agenticcart_notice = [
                        'type' => 'success',
                        'message' => __('API key verified. Product sync could not start automatically - trigger it manually from the Sync page.', 'agenticcart-core'),
                    ];
                }
            } else {
                $agenticcart_notice = [
                    'type' => 'success',
                    'message' => __('API key activated successfully.', 'agenticcart-core'),
                ];
            }
        } else {
            update_option('agenticcart_license_status', 'invalid');
            delete_option('agenticcart_license_data');
            $agenticcart_notice = [
                'type' => 'error',
                'message' => isset($agenticcart_verification['error']) ? $agenticcart_verification['error'] : __('Invalid API key.', 'agenticcart-core'),
            ];
        }
    } else {
        $agenticcart_notice = [
            'type' => 'error',
            'message' => __('API key is required.', 'agenticcart-core'),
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
                        __('Store connected. Sent %s products for your storefront preview.', 'agenticcart-core'),
                        number_format($agenticcart_preview_sample_count)
                    ),
                ];
            } else {
                $agenticcart_api_client->mark_preview_sync_failed($agenticcart_preview_result['error'] ?? __('Preview sync failed', 'agenticcart-core'));
                $agenticcart_notice = [
                    'type' => 'error',
                    'message' => $agenticcart_preview_result['error'] ?? __('Store connected, but the preview sample could not be sent.', 'agenticcart-core'),
                ];
            }
        } else {
            $agenticcart_notice = [
                'type' => 'success',
                'message' => $agenticcart_was_connected
                    ? __('Store re-connected successfully.', 'agenticcart-core')
                    : __('Store connected successfully.', 'agenticcart-core'),
            ];
        }
    } else {
        $agenticcart_notice = [
            'type' => 'error',
            'message' => $agenticcart_connect_result['error'] ?? __('Store connection failed.', 'agenticcart-core'),
        ];
    }
}

// Get stats
$agenticcart_product_count = wp_count_posts('product')->publish;
$agenticcart_category_count = wp_count_terms('product_cat');
$agenticcart_brand_count = wp_count_terms('product_brand');
$agenticcart_review_count = get_comments(array('type' => 'review', 'count' => true));

// Check for integration_id change warning
$agenticcart_integration_changed = get_option('agenticcart_integration_id_changed', false);
$agenticcart_store_connected = !empty(get_option('agenticcart_integration_token', ''));
$agenticcart_preview_status = 'not_started';
$agenticcart_preview_sample_count = 0;
$agenticcart_preview_categories_count = 0;
$agenticcart_preview_last_error = '';
$agenticcart_preview_last_synced_at = '';
$agenticcart_preview_last_requested_at = '';

if ($agenticcart_store_connected) {
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
    $agenticcart_preview_status_result = (new AgenticCart_API_Client())->get_preview_sync_status();
    if (!empty($agenticcart_preview_status_result['success']) && !empty($agenticcart_preview_status_result['data']) && is_array($agenticcart_preview_status_result['data'])) {
        $agenticcart_preview_status_data = $agenticcart_preview_status_result['data'];
        $agenticcart_preview_status = (string) ($agenticcart_preview_status_data['status'] ?? 'not_started');
        $agenticcart_preview_sample_count = max(0, (int) ($agenticcart_preview_status_data['sample_size'] ?? 0));
        $agenticcart_preview_categories_count = max(0, (int) ($agenticcart_preview_status_data['categories_count'] ?? 0));
        $agenticcart_preview_last_error = (string) ($agenticcart_preview_status_data['last_error'] ?? '');
        $agenticcart_preview_last_synced_at = (string) ($agenticcart_preview_status_data['last_synced_at'] ?? '');
        $agenticcart_preview_last_requested_at = (string) ($agenticcart_preview_status_data['last_requested_at'] ?? '');
    }
}

if (isset($_POST['agenticcart_retry_preview_sync']) && check_admin_referer('agenticcart_retry_preview_sync')) {
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-preview-sync.php';

    $agenticcart_retry_api_client = new AgenticCart_API_Client();
    $agenticcart_retry_api_client->mark_preview_sync_pending();

    $agenticcart_preview_sync = new AgenticCart_Preview_Sync();
    $agenticcart_preview_result = $agenticcart_preview_sync->send_preview_sample();

    if (!empty($agenticcart_preview_result['success'])) {
        if (!trim((string) get_option('agenticcart_api_key', ''))) {
            update_option('agenticcart_show_onboarding_return_prompt', 1, false);
            $agenticcart_show_onboarding_return_prompt = true;
        }
        $agenticcart_preview_sample_count = max(
            0,
            (int) ($agenticcart_preview_result['synced'] ?? 0) + (int) ($agenticcart_preview_result['skipped'] ?? 0)
        );
        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart Preview] Retry success in dashboard | integration_id=%s | synced=%d | skipped=%d | errors=%d',
            (string) get_option('agenticcart_integration_id', ''),
            (int) ($agenticcart_preview_result['synced'] ?? 0),
            (int) ($agenticcart_preview_result['skipped'] ?? 0),
            (int) ($agenticcart_preview_result['errors'] ?? 0)
        ));
        $agenticcart_preview_status = 'sample_synced';
        $agenticcart_preview_last_error = '';
        $agenticcart_notice = [
            'type' => 'success',
            'message' => sprintf(
                /* translators: %s: number of preview products sent. */
                __('Preview sample sent again. %s products are ready for your storefront preview.', 'agenticcart-core'),
                number_format($agenticcart_preview_sample_count)
            ),
        ];
    } else {
        delete_option('agenticcart_show_onboarding_return_prompt');
        $agenticcart_show_onboarding_return_prompt = false;
        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart Preview] Retry failed in dashboard | integration_id=%s | error=%s | status_code=%s',
            (string) get_option('agenticcart_integration_id', ''),
            (string) ($agenticcart_preview_result['error'] ?? 'unknown error'),
            isset($agenticcart_preview_result['status_code']) ? (string) $agenticcart_preview_result['status_code'] : 'n/a'
        ));
        $agenticcart_retry_api_client->mark_preview_sync_failed($agenticcart_preview_result['error'] ?? __('Preview sync failed', 'agenticcart-core'));
        $agenticcart_preview_status = 'failed';
        $agenticcart_preview_last_error = (string) ($agenticcart_preview_result['error'] ?? '');
        $agenticcart_notice = [
            'type' => 'error',
            'message' => $agenticcart_preview_result['error'] ?? __('Preview sample retry failed.', 'agenticcart-core'),
        ];
    }
}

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

// Include layout start
include plugin_dir_path(__FILE__) . 'partials/layout-start.php';
?>

<!-- Page Header -->
<div class="ac-page-header">
    <h1 class="ac-page-title"><?php esc_html_e('Dashboard', 'agenticcart-core'); ?></h1>
    <p class="ac-page-description"><?php esc_html_e('Overview of your store and AgenticCart status', 'agenticcart-core'); ?></p>
</div>

<?php if ($agenticcart_notice): ?>
<div class="ac-alert ac-alert-<?php echo esc_attr($agenticcart_notice['type']); ?>">
    <span class="dashicons <?php echo esc_attr('success' === $agenticcart_notice['type'] ? 'dashicons-yes-alt' : 'dashicons-warning'); ?> ac-alert-icon"></span>
    <div class="ac-alert-content">
        <div class="ac-alert-message"><?php echo esc_html($agenticcart_notice['message']); ?></div>
    </div>
</div>
<?php endif; ?>

<?php if ($agenticcart_integration_changed): ?>
<div class="ac-alert ac-alert-warning">
    <span class="dashicons dashicons-warning ac-alert-icon"></span>
    <div class="ac-alert-content">
        <div class="ac-alert-title"><?php esc_html_e('Integration ID Changed', 'agenticcart-core'); ?></div>
        <div class="ac-alert-message">
            <?php esc_html_e('Your integration ID has changed unexpectedly. This may indicate a configuration issue.', 'agenticcart-core'); ?>
            <button type="button" class="button-link ac-dismiss-integration-warning">
                <?php esc_html_e('Dismiss', 'agenticcart-core'); ?>
            </button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
$agenticcart_other_install = (string) get_option('agenticcart_other_install', '');
if ($agenticcart_other_install !== ''):
    require_once plugin_dir_path(__FILE__) . '../classes/sync/class-agentic-api-client.php';
?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('This site is not the connected store', 'agenticcart-core'); ?></h3>
        <span class="ac-badge ac-badge-warning"><?php esc_html_e('Sync paused', 'agenticcart-core'); ?></span>
    </div>
    <div class="ac-card-body">
        <p>
            <?php
            echo esc_html(sprintf(
                /* translators: 1: address of the connected WordPress installation, 2: address of this site. */
                __('AgenticCart keeps one store per domain, and this domain is connected from %1$s. This site at %2$s, for example a staging copy, can\'t sync, so it can\'t overwrite that store\'s products.', 'agenticcart-core'),
                $agenticcart_other_install,
                AgenticCart_API_Client::install_url()
            ));
            ?>
        </p>
        <p><?php esc_html_e('If this site is your store now, connect it with a new code. The other installation then stops syncing.', 'agenticcart-core'); ?></p>
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_connect_store'); ?>
            <div class="ac-form-group">
                <label for="connect_code_other_install" class="ac-form-label"><?php esc_html_e('Connect Code', 'agenticcart-core'); ?></label>
                <input type="text" name="connect_code" id="connect_code_other_install" value="" class="ac-input ac-code-input" placeholder="<?php echo esc_attr__('ABCD-EFGH', 'agenticcart-core'); ?>" autocomplete="off" spellcheck="false" maxlength="9">
            </div>
            <div class="ac-actions-row">
                <button type="submit" name="agenticcart_connect_store" class="ac-btn ac-btn-primary"><?php esc_html_e('Make This Site the Store', 'agenticcart-core'); ?></button>
                <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/stores' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-secondary">
                    <?php esc_html_e('Get a Code in AgenticCart', 'agenticcart-core'); ?>
                    <span class="dashicons dashicons-external"></span>
                </a>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$agenticcart_store_connected): ?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Connect Your Store', 'agenticcart-core'); ?></h3>
        <span class="ac-badge ac-badge-warning"><?php esc_html_e('Required', 'agenticcart-core'); ?></span>
    </div>
    <div class="ac-card-body">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_connect_store'); ?>
            <div class="ac-connect-hero">
                <div class="ac-connect-hero-copy">
                    <span class="ac-connect-kicker"><?php esc_html_e('Store Pairing', 'agenticcart-core'); ?></span>
                    <h4 class="ac-connect-title"><?php esc_html_e('Pair your code and start with your AgenticCart storefront.', 'agenticcart-core'); ?></h4>
                    <p class="ac-connect-description"><?php esc_html_e('This plugin is not paired yet. Start in AgenticCart onboarding, copy the one-time code, and finish the connection right here.', 'agenticcart-core'); ?></p>
                    <ol class="ac-connect-steps">
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">1</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Register at agenticcart.ai', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('Create your account and open onboarding.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">2</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Connect your store with the one-time code', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('Paste the code below to pair this plugin instantly.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">3</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Generate your AI storefront', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('Start with a preview sample and continue setup in AgenticCart.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                    </ol>
                </div>
                <div class="ac-connect-panel">
                    <div class="ac-connect-panel-header">
                        <span class="dashicons dashicons-admin-links"></span>
                        <div>
                            <h5 class="ac-connect-panel-title"><?php esc_html_e('Enter One-Time Code', 'agenticcart-core'); ?></h5>
                            <p class="ac-connect-panel-text"><?php esc_html_e('Paste the onboarding code to pair this plugin and unlock the preview flow.', 'agenticcart-core'); ?></p>
                        </div>
                    </div>
                    <div class="ac-form-group ac-mb-0">
                        <label for="connect_code" class="ac-form-label"><?php esc_html_e('Connect Code', 'agenticcart-core'); ?></label>
                        <input type="text"
                               name="connect_code"
                               id="connect_code"
                               value=""
                               class="ac-input ac-code-input"
                               placeholder="<?php echo esc_attr__('ABCD-EFGH', 'agenticcart-core'); ?>"
                               autocomplete="off"
                               spellcheck="false"
                               inputmode="text"
                               maxlength="9"
                               aria-describedby="connect_code_hint">
                        <p id="connect_code_hint" class="ac-form-hint"><?php esc_html_e('Use the 8-character code from onboarding. Once connected, this field disappears and the plugin stores the pairing token locally.', 'agenticcart-core'); ?></p>
                    </div>
                    <div class="ac-actions-row ac-mt-4">
                        <button type="submit" name="agenticcart_connect_store" class="ac-btn ac-btn-primary">
                            <span class="dashicons dashicons-admin-links"></span>
                            <?php esc_html_e('Connect Store', 'agenticcart-core'); ?>
                        </button>
                        <a href="<?php echo esc_url( AgenticCart_Core::app_url() ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-secondary">
                            <?php esc_html_e('Open AgenticCart', 'agenticcart-core'); ?>
                            <span class="dashicons dashicons-external"></span>
                        </a>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
// Inline API-key activation card — shown when the store is paired but no
// license key has been entered yet. Before this existed, users had to
// navigate to Settings to paste their key; the dashboard is the first page
// they see after pairing, so this is the natural place for that action.
$agenticcart_needs_license_inline = $agenticcart_store_connected
    && trim((string) get_option('agenticcart_api_key', '')) === '';
?>

<?php if ($agenticcart_store_connected): ?>
<!-- Stats Grid -->
<div class="ac-stats-grid ac-stats-grid-premium">
    <div class="ac-stat-card ac-stat-card-premium is-products">
        <div class="ac-stat-card-head">
            <span class="ac-stat-card-kicker"><?php esc_html_e('Catalog', 'agenticcart-core'); ?></span>
            <div class="ac-stat-card-icon">
                <span class="dashicons dashicons-products"></span>
            </div>
        </div>
        <div class="ac-stat-card-value"><?php echo esc_html( number_format( $agenticcart_product_count ) ); ?></div>
        <div class="ac-stat-card-label"><?php esc_html_e('Products', 'agenticcart-core'); ?></div>
        <p class="ac-stat-card-meta"><?php esc_html_e('Available for search, recommendations, and AI answers.', 'agenticcart-core'); ?></p>
    </div>

    <div class="ac-stat-card ac-stat-card-premium is-categories">
        <div class="ac-stat-card-head">
            <span class="ac-stat-card-kicker"><?php esc_html_e('Navigation', 'agenticcart-core'); ?></span>
            <div class="ac-stat-card-icon">
                <span class="dashicons dashicons-category"></span>
            </div>
        </div>
        <div class="ac-stat-card-value"><?php echo esc_html( number_format( $agenticcart_category_count ) ); ?></div>
        <div class="ac-stat-card-label"><?php esc_html_e('Categories', 'agenticcart-core'); ?></div>
        <p class="ac-stat-card-meta"><?php esc_html_e('Structured paths the assistant can use to narrow discovery.', 'agenticcart-core'); ?></p>
    </div>

    <div class="ac-stat-card ac-stat-card-premium is-brands">
        <div class="ac-stat-card-head">
            <span class="ac-stat-card-kicker"><?php esc_html_e('Merchandising', 'agenticcart-core'); ?></span>
            <div class="ac-stat-card-icon">
                <span class="dashicons dashicons-tag"></span>
            </div>
        </div>
        <div class="ac-stat-card-value"><?php echo esc_html( number_format( $agenticcart_brand_count ) ); ?></div>
        <div class="ac-stat-card-label"><?php esc_html_e('Brands', 'agenticcart-core'); ?></div>
        <p class="ac-stat-card-meta"><?php esc_html_e('Brand signals available to shape recommendations and filtering.', 'agenticcart-core'); ?></p>
    </div>

    <div class="ac-stat-card ac-stat-card-premium is-reviews">
        <div class="ac-stat-card-head">
            <span class="ac-stat-card-kicker"><?php esc_html_e('Trust', 'agenticcart-core'); ?></span>
            <div class="ac-stat-card-icon">
                <span class="dashicons dashicons-star-filled"></span>
            </div>
        </div>
        <div class="ac-stat-card-value"><?php echo esc_html( number_format( $agenticcart_review_count ) ); ?></div>
        <div class="ac-stat-card-label"><?php esc_html_e('Reviews', 'agenticcart-core'); ?></div>
        <p class="ac-stat-card-meta"><?php esc_html_e('Customer proof points the agent can reference in conversations.', 'agenticcart-core'); ?></p>
    </div>
</div>

<?php if ($agenticcart_needs_license_inline): ?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Activate Plugin', 'agenticcart-core'); ?></h3>
        <span class="ac-badge ac-badge-warning"><?php esc_html_e('Required', 'agenticcart-core'); ?></span>
    </div>
    <div class="ac-card-body">
        <form method="post" action="">
            <?php wp_nonce_field('agenticcart_activate_license'); ?>
            <div class="ac-connect-hero">
                <div class="ac-connect-hero-copy">
                    <span class="ac-connect-kicker"><?php esc_html_e('License Activation', 'agenticcart-core'); ?></span>
                    <h4 class="ac-connect-title"><?php esc_html_e('Activate your license to start syncing your catalog.', 'agenticcart-core'); ?></h4>
                    <p class="ac-connect-description"><?php esc_html_e('Your store is paired. One more step: paste your AgenticCart API key to activate the plugin and kick off the first full product sync.', 'agenticcart-core'); ?></p>
                    <ol class="ac-connect-steps">
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">1</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Open your AgenticCart dashboard', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('Sign in at agenticcart.ai to reach your account.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">2</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Copy your API key', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('Grab it from the API Key page in your dashboard.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                        <li class="ac-connect-step">
                            <span class="ac-connect-step-number">3</span>
                            <div class="ac-connect-step-copy">
                                <strong><?php esc_html_e('Paste it here to activate', 'agenticcart-core'); ?></strong>
                                <span><?php esc_html_e('The first full product sync starts automatically.', 'agenticcart-core'); ?></span>
                            </div>
                        </li>
                    </ol>
                </div>
                <div class="ac-connect-panel">
                    <div class="ac-connect-panel-header">
                        <span class="dashicons dashicons-admin-network"></span>
                        <div>
                            <h5 class="ac-connect-panel-title"><?php esc_html_e('Enter API Key', 'agenticcart-core'); ?></h5>
                            <p class="ac-connect-panel-text"><?php esc_html_e('Paste your AgenticCart API key to activate this plugin and unlock product syncing.', 'agenticcart-core'); ?></p>
                        </div>
                    </div>
                    <div class="ac-form-group ac-mb-0">
                        <label for="agenticcart_inline_api_key" class="ac-form-label"><?php esc_html_e('API Key', 'agenticcart-core'); ?></label>
                        <input type="password"
                               name="api_key"
                               id="agenticcart_inline_api_key"
                               class="ac-input ac-code-input"
                               placeholder="agc_XXXXXXXXXXXXXXXXXXXX"
                               autocomplete="off"
                               spellcheck="false"
                               required
                               aria-describedby="agenticcart_inline_api_key_hint">
                        <p id="agenticcart_inline_api_key_hint" class="ac-form-hint"><?php esc_html_e('Find your API key at agenticcart.ai/app/api-key. Once activated, the first full product sync starts automatically.', 'agenticcart-core'); ?></p>
                    </div>
                    <div class="ac-actions-row ac-mt-4">
                        <button type="submit" name="agenticcart_activate_license" class="ac-btn ac-btn-primary">
                            <span class="dashicons dashicons-admin-network"></span>
                            <?php esc_html_e('Activate Plugin', 'agenticcart-core'); ?>
                        </button>
                        <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/api-key' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-secondary">
                            <?php esc_html_e('Open AgenticCart', 'agenticcart-core'); ?>
                            <span class="dashicons dashicons-external"></span>
                        </a>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$agenticcart_store_connected): ?>
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <div>
            <h3 class="ac-card-title"><?php esc_html_e('Preview Sync', 'agenticcart-core'); ?></h3>
            <p class="ac-text-muted ac-mt-1 ac-mb-0"><?php esc_html_e('This sample powers the first storefront preview during onboarding.', 'agenticcart-core'); ?></p>
        </div>
        <?php if ($agenticcart_preview_status === 'sample_synced'): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Ready', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_preview_status === 'pending'): ?>
            <span class="ac-badge ac-badge-info"><?php esc_html_e('Pending', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_preview_status === 'failed'): ?>
            <span class="ac-badge ac-badge-warning"><?php esc_html_e('Failed', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="ac-badge ac-badge-neutral"><?php esc_html_e('Not started', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <div class="ac-account-grid">
            <div class="ac-account-item">
                <span class="ac-account-label"><?php esc_html_e('Preview Products', 'agenticcart-core'); ?></span>
                <span class="ac-account-value"><?php echo esc_html(number_format($agenticcart_preview_sample_count)); ?></span>
            </div>
            <div class="ac-account-item">
                <span class="ac-account-label"><?php esc_html_e('Preview Categories', 'agenticcart-core'); ?></span>
                <span class="ac-account-value"><?php echo esc_html(number_format($agenticcart_preview_categories_count)); ?></span>
            </div>
            <div class="ac-account-item">
                <span class="ac-account-label"><?php esc_html_e('Last Update', 'agenticcart-core'); ?></span>
                <span class="ac-account-value">
                    <?php
                    $agenticcart_preview_timestamp = $agenticcart_preview_last_synced_at ?: $agenticcart_preview_last_requested_at;
                    if ($agenticcart_preview_timestamp !== '') {
                        $agenticcart_preview_time = strtotime($agenticcart_preview_timestamp);
                        echo esc_html($agenticcart_preview_time ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $agenticcart_preview_time) : '—');
                    } else {
                        echo esc_html('—');
                    }
                    ?>
                </span>
            </div>
        </div>

        <?php if ($agenticcart_preview_status === 'sample_synced'): ?>
            <p class="ac-form-hint ac-mt-4"><?php esc_html_e('Your storefront preview sample is ready. Continue in AgenticCart to review the assistant experience.', 'agenticcart-core'); ?></p>
        <?php elseif ($agenticcart_preview_status === 'pending'): ?>
            <div class="ac-alert ac-alert-info ac-mt-4 ac-mb-0">
                <span class="dashicons dashicons-update ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-message"><?php esc_html_e('AgenticCart is currently waiting for the preview sample to finish syncing.', 'agenticcart-core'); ?></div>
                </div>
            </div>
        <?php elseif ($agenticcart_preview_status === 'failed'): ?>
            <div class="ac-alert ac-alert-error ac-mt-4 ac-mb-0">
                <span class="dashicons dashicons-warning ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('Preview sync failed', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message"><?php echo esc_html($agenticcart_preview_last_error !== '' ? $agenticcart_preview_last_error : __('The preview sample could not be prepared.', 'agenticcart-core')); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (in_array($agenticcart_preview_status, ['failed', 'not_started'], true)): ?>
            <form method="post" action="" class="ac-mt-4">
                <?php wp_nonce_field('agenticcart_retry_preview_sync'); ?>
                <button type="submit" name="agenticcart_retry_preview_sync" class="ac-btn ac-btn-primary">
                    <span class="dashicons dashicons-update"></span>
                    <?php esc_html_e('Retry Preview Sample', 'agenticcart-core'); ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php elseif (!trim((string) get_option('agenticcart_api_key', '')) && $agenticcart_show_onboarding_return_prompt): ?>
<!-- Onboarding-only return prompt -->
<div class="ac-card ac-launch-state ac-mb-6">
    <div class="ac-card-body ac-launch-state-body">
        <div class="ac-launch-hero">
            <div class="ac-launch-hero-copy">
                <span class="ac-launch-kicker">
                    <span class="dashicons dashicons-yes-alt"></span>
                    <?php esc_html_e('Return to onboarding', 'agenticcart-core'); ?>
                </span>

                <h2 class="ac-launch-title"><?php esc_html_e('Finish setup in AgenticCart onboarding', 'agenticcart-core'); ?></h2>
                <p class="ac-launch-description">
                    <?php esc_html_e('Your store is connected, but setup is not finished yet. Go back to onboarding now to preview the assistant, add your API key, and finalize the storefront.', 'agenticcart-core'); ?>
                </p>

                <div class="ac-launch-actions">
                    <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/onboarding?step=preview' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-lg ac-launch-action">
                        <?php esc_html_e('Return to onboarding', 'agenticcart-core'); ?>
                        <span class="dashicons dashicons-external"></span>
                    </a>
                    <p class="ac-launch-caption">
                        <?php esc_html_e('This step is completed in AgenticCart, not in the WordPress dashboard.', 'agenticcart-core'); ?>
                    </p>
                </div>
            </div>

            <aside class="ac-launch-overview" aria-label="<?php esc_attr_e('Launch checklist overview', 'agenticcart-core'); ?>">
                <div class="ac-launch-overview-label"><?php esc_html_e('Complete in onboarding', 'agenticcart-core'); ?></div>
                <div class="ac-launch-overview-title"><?php esc_html_e('3 steps left', 'agenticcart-core'); ?></div>
                <ul class="ac-launch-overview-list">
                    <li class="is-active">
                        <span class="ac-launch-overview-number">1</span>
                        <div>
                            <strong><?php esc_html_e('Preview onboarding', 'agenticcart-core'); ?></strong>
                            <span><?php esc_html_e('Review the live assistant flow in AgenticCart.', 'agenticcart-core'); ?></span>
                        </div>
                    </li>
                    <li>
                        <span class="ac-launch-overview-number">2</span>
                        <div>
                            <strong><?php esc_html_e('Activate with API key', 'agenticcart-core'); ?></strong>
                            <span><?php esc_html_e('Paste your key in plugin settings after starting your trial.', 'agenticcart-core'); ?></span>
                        </div>
                    </li>
                    <li>
                        <span class="ac-launch-overview-number">3</span>
                        <div>
                            <strong><?php esc_html_e('Finish the storefront', 'agenticcart-core'); ?></strong>
                            <span><?php esc_html_e('Set tone, policies, and deploy your live shopping assistant.', 'agenticcart-core'); ?></span>
                        </div>
                    </li>
                </ul>
            </aside>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
// Only show Getting Started + Sync Status when user has a license key (paid subscription)
$agenticcart_has_license = trim((string) get_option('agenticcart_api_key', '')) !== '';
if ($agenticcart_has_license):
?>
<!-- Getting Started Guide -->
<div class="ac-card ac-mb-6">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Getting Started', 'agenticcart-core'); ?></h3>
    </div>
    <div class="ac-card-body">
        <div class="ac-getting-started">
            <!-- Step 1: Connect or Sync -->
            <div class="ac-step <?php echo esc_attr( (!$agenticcart_store_connected || $agenticcart_sync_finished) ? 'completed' : '' ); ?>">
                <div class="ac-step-number">1</div>
                <div class="ac-step-content">
                    <div class="ac-step-icon">
                        <span class="dashicons <?php echo esc_attr($agenticcart_store_connected ? 'dashicons-update' : 'dashicons-admin-links'); ?>"></span>
                    </div>
                    <?php if ($agenticcart_store_connected): ?>
                        <h4 class="ac-step-title"><?php esc_html_e('Sync Your Products', 'agenticcart-core'); ?></h4>
                        <p class="ac-step-description"><?php esc_html_e('Push your WooCommerce catalog to AgenticCart', 'agenticcart-core'); ?></p>
                    <?php else: ?>
                        <h4 class="ac-step-title"><?php esc_html_e('Connect Your Store', 'agenticcart-core'); ?></h4>
                        <p class="ac-step-description"><?php esc_html_e('Pair the plugin with the one-time code from onboarding before you sync products.', 'agenticcart-core'); ?></p>
                    <?php endif; ?>
                    <?php if ($agenticcart_store_connected && $agenticcart_sync_finished): ?>
                        <span class="ac-step-status <?php echo esc_attr($agenticcart_sync_capped ? 'warning' : 'success'); ?>">
                            <span class="dashicons <?php echo esc_attr($agenticcart_sync_capped ? 'dashicons-warning' : 'dashicons-yes-alt'); ?>"></span>
                            <?php
                            /* translators: %s: number of synced products. */
                            echo esc_html( sprintf( __( '%s products synced', 'agenticcart-core' ), number_format( $agenticcart_sync_progress['synced'] ?? 0 ) ) );
                            ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($agenticcart_store_connected): ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-sync' ) ); ?>" class="ac-btn ac-btn-sm ac-btn-primary">
                            <?php esc_html_e('Go to Sync', 'agenticcart-core'); ?>
                        </a>
                    <?php else: ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-settings' ) ); ?>" class="ac-btn ac-btn-sm ac-btn-primary">
                            <?php esc_html_e('Enter Connect Code', 'agenticcart-core'); ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ac-step-connector"></div>

            <!-- Step 2: View Products in Dashboard -->
            <div class="ac-step">
                <div class="ac-step-number">2</div>
                <div class="ac-step-content">
                    <div class="ac-step-icon">
                        <span class="dashicons dashicons-products"></span>
                    </div>
                    <h4 class="ac-step-title"><?php esc_html_e('View in Dashboard', 'agenticcart-core'); ?></h4>
                    <p class="ac-step-description"><?php esc_html_e('Manage your synced products on AgenticCart', 'agenticcart-core'); ?></p>
                    <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/dashboard' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-sm ac-btn-secondary">
                        <?php esc_html_e('Open Dashboard', 'agenticcart-core'); ?>
                        <span class="dashicons dashicons-external"></span>
                    </a>
                </div>
            </div>

            <div class="ac-step-connector"></div>

            <!-- Step 3: Generate Product Feed -->
            <div class="ac-step">
                <div class="ac-step-number">3</div>
                <div class="ac-step-content">
                    <div class="ac-step-icon">
                        <span class="dashicons dashicons-rss"></span>
                    </div>
                    <h4 class="ac-step-title"><?php esc_html_e('Generate Product Feed', 'agenticcart-core'); ?></h4>
                    <p class="ac-step-description"><?php esc_html_e('Create feeds for ChatGPT and other AI platforms', 'agenticcart-core'); ?></p>
                    <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/dashboard' ) ); ?>" target="_blank" rel="noopener noreferrer" class="ac-btn ac-btn-sm ac-btn-secondary">
                        <?php esc_html_e('Generate Feed', 'agenticcart-core'); ?>
                        <span class="dashicons dashicons-external"></span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include plugin_dir_path(__FILE__) . 'partials/plan-limit-notice.php'; ?>

<!-- Sync Status Card -->
<div class="ac-card">
    <div class="ac-card-header">
        <h3 class="ac-card-title"><?php esc_html_e('Sync Status', 'agenticcart-core'); ?></h3>
        <?php if ($agenticcart_sync_capped): ?>
            <span class="ac-badge ac-badge-warning"><?php esc_html_e('Plan limit reached', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'completed' && $agenticcart_sync_errors > 0): ?>
            <span class="ac-badge ac-badge-warning"><?php esc_html_e('Last sync had errors', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'completed'): ?>
            <span class="ac-badge ac-badge-success"><?php esc_html_e('Last sync successful', 'agenticcart-core'); ?></span>
        <?php elseif ($agenticcart_sync_status === 'running'): ?>
            <span class="ac-badge ac-badge-info"><?php esc_html_e('Sync in progress', 'agenticcart-core'); ?></span>
        <?php else: ?>
            <span class="ac-badge ac-badge-neutral"><?php esc_html_e('Not synced yet', 'agenticcart-core'); ?></span>
        <?php endif; ?>
    </div>
    <div class="ac-card-body">
        <?php if ($agenticcart_sync_finished && $agenticcart_sync_errors > 0 && !$agenticcart_sync_capped): ?>
            <div class="ac-alert ac-alert-warning ac-mb-4">
                <span class="dashicons dashicons-warning ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title">
                        <?php
                        /* translators: %s: number of products. */
                        echo esc_html(sprintf(_n('%s product could not be synced', '%s products could not be synced', $agenticcart_sync_errors, 'agenticcart-core'), number_format($agenticcart_sync_errors)));
                        ?>
                    </div>
                    <div class="ac-alert-message"><?php echo esc_html($agenticcart_sync_error_detail); ?></div>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($agenticcart_sync_capped): ?>
            <div class="ac-alert ac-alert-warning ac-mb-4">
                <span class="dashicons dashicons-warning ac-alert-icon"></span>
                <div class="ac-alert-content">
                    <div class="ac-alert-title"><?php esc_html_e('Sync stopped early - plan limit reached', 'agenticcart-core'); ?></div>
                    <div class="ac-alert-message">
                        <?php
                        if ($agenticcart_sync_cap_message !== '') {
                            echo esc_html($agenticcart_sync_cap_message);
                        } else {
                            esc_html_e('Some products are over your plan limit - upgrade to keep syncing the rest, or remove products to continue.', 'agenticcart-core');
                        }
                        ?>
                        <br>
                        <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/settings/subscription' ) ); ?>" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('Upgrade your plan on AgenticCart', 'agenticcart-core'); ?>
                            <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;"></span>
                        </a>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($agenticcart_sync_finished): ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 20px;">
                <div>
                    <div class="ac-text-muted ac-text-sm"><?php esc_html_e('Products Synced', 'agenticcart-core'); ?></div>
                    <div style="font-size: 20px; font-weight: 600; color: <?php echo esc_attr($agenticcart_sync_capped ? 'var(--ac-warning)' : 'var(--ac-success)'); ?>;">
                        <?php
                        $agenticcart_synced_display = number_format($agenticcart_sync_progress['synced'] ?? 0);
                        $agenticcart_total_display = isset($agenticcart_sync_progress['total']) ? (int) $agenticcart_sync_progress['total'] : 0;
                        if ($agenticcart_sync_capped && $agenticcart_total_display > 0) {
                            echo esc_html(sprintf('%s / %s', $agenticcart_synced_display, number_format($agenticcart_total_display)));
                        } else {
                            echo esc_html($agenticcart_synced_display);
                        }
                        ?>
                    </div>
                </div>
                <div>
                    <div class="ac-text-muted ac-text-sm"><?php esc_html_e('Skipped', 'agenticcart-core'); ?></div>
                    <div style="font-size: 20px; font-weight: 600;">
                        <?php echo esc_html( number_format( $agenticcart_sync_progress['skipped'] ?? 0 ) ); ?>
                    </div>
                </div>
                <div>
                    <div class="ac-text-muted ac-text-sm"><?php esc_html_e('Duration', 'agenticcart-core'); ?></div>
                    <div style="font-size: 20px; font-weight: 600;">
                        <?php echo esc_html( AgenticCart_Background_Sync::format_duration( $agenticcart_sync_progress['elapsed_seconds'] ?? 0 ) ); ?>
                    </div>
                </div>
                <div>
                    <div class="ac-text-muted ac-text-sm"><?php esc_html_e('Speed', 'agenticcart-core'); ?></div>
                    <div style="font-size: 20px; font-weight: 600;">
                        <?php echo esc_html( number_format( $agenticcart_sync_progress['products_per_second'] ?? 0, 1 ) ); ?>/sec
                    </div>
                </div>
            </div>
            <?php if ($agenticcart_last_sync): ?>
                <p class="ac-text-muted ac-text-sm ac-mt-4 ac-mb-0">
                    <?php
                    /* translators: %s: localized completion date and time. */
                    echo esc_html( sprintf( __( 'Completed %s', 'agenticcart-core' ), date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $agenticcart_last_sync ) ) );
                    ?>
                </p>
            <?php endif; ?>
        <?php else: ?>
            <div class="ac-empty-state">
                <div class="ac-empty-icon">
                    <span class="dashicons dashicons-update"></span>
                </div>
                <h4 class="ac-empty-title"><?php esc_html_e('No sync data yet', 'agenticcart-core'); ?></h4>
                <p class="ac-empty-description"><?php esc_html_e('Run your first product sync to see statistics here.', 'agenticcart-core'); ?></p>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=agenticcart-sync' ) ); ?>" class="ac-btn ac-btn-primary">
                    <?php esc_html_e('Start Sync', 'agenticcart-core'); ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php endif; // $agenticcart_has_license ?>

<?php
// Include layout end
include plugin_dir_path(__FILE__) . 'partials/layout-end.php';
?>
