<?php
/**
 * Says how many products the plan leaves out. They stay synced, so the sync count alone reads as "all fine".
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . '../../classes/sync/class-agentic-api-client.php';
$agenticcart_catalog_status = (new AgenticCart_API_Client())->get_catalog_status();
$agenticcart_over_limit = (int) ($agenticcart_catalog_status['over_limit'] ?? 0);

if ($agenticcart_over_limit > 0): ?>
<div class="ac-alert ac-alert-warning ac-mb-4">
    <span class="dashicons dashicons-warning ac-alert-icon"></span>
    <div class="ac-alert-content">
        <div class="ac-alert-title">
            <?php
            /* translators: %s: number of products. */
            echo esc_html(sprintf(_n('%s product is not offered to AI assistants', '%s products are not offered to AI assistants', $agenticcart_over_limit, 'agenticcart-core'), number_format_i18n($agenticcart_over_limit)));
            ?>
        </div>
        <div class="ac-alert-message">
            <?php
            echo esc_html(sprintf(
                /* translators: 1: products the plan covers, 2: products synced from this store. */
                __('Your plan covers %1$s products across your stores, and this store has %2$s. Products in stock and changed most recently go first. The others stay synced and come back when you upgrade.', 'agenticcart-core'),
                number_format_i18n((int) ($agenticcart_catalog_status['limit'] ?? 0)),
                number_format_i18n((int) ($agenticcart_catalog_status['active'] ?? 0))
            ));
            ?>
            <br>
            <a href="<?php echo esc_url( AgenticCart_Core::app_url( '/app/settings/subscription' ) ); ?>" target="_blank" rel="noopener noreferrer">
                <?php esc_html_e('Upgrade your plan on AgenticCart', 'agenticcart-core'); ?>
                <span class="dashicons dashicons-external" style="font-size:12px;width:12px;height:12px;"></span>
            </a>
        </div>
    </div>
</div>
<?php endif;
