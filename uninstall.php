<?php
/**
 * AgenticCart Core Uninstall
 *
 * This file is executed when the plugin is uninstalled via WordPress admin.
 * It removes all plugin data from the database.
 *
 * The option list and the cleanup routine are defined once and reused for the
 * single-site and multisite paths. They used to be two hand-maintained copies
 * and had already drifted: the multisite branch never removed
 * agenticcart_retry_queue and never unscheduled agenticcart_retry_sync, so every
 * subsite in a network kept the retry queue and a cron event with no handler
 * behind it after the plugin was gone.
 */

// Exit if accessed directly or not called by WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$agenticcart_options = array(
    'agenticcart_api_key',
    'agenticcart_other_install',
    'agenticcart_license_status',
    'agenticcart_license_data',
    'agenticcart_last_verified',
    'agenticcart_integration_id',
    'agenticcart_integration_token',
    'agenticcart_integration_id_changed',
    'agenticcart_last_verification_error',
    'agenticcart_retry_queue',
    'agenticcart_sync_progress_detailed',
    'agenticcart_live_updates_enabled',
    'agenticcart_initial_sync_done',
    'agenticcart_show_onboarding_return_prompt',
    'agenticcart_writeback_enabled',
    'agenticcart_writeback_last_run',
    'agenticcart_widget_enabled',
    'agenticcart_widget_token',
    'agenticcart_widget_script_url',
    'agenticcart_widget_error',
);

$agenticcart_cron_hooks = array(
    'agenticcart_retry_sync',
    'agenticcart_verify_license_cron',
    'agenticcart_run_background_sync',
    'agenticcart_writeback_cron',
);

/**
 * Remove every option and scheduled event this plugin owns on the current site.
 *
 * @param string[] $options    Option names to delete.
 * @param string[] $cron_hooks Cron hooks to unschedule.
 * @return void
 */
function agenticcart_uninstall_current_site($options, $cron_hooks) {
    foreach ($options as $option) {
        delete_option($option);
    }

    foreach ($cron_hooks as $hook) {
        // Loop rather than a single unschedule: a hook can hold more than one
        // queued event, and clearing only the next one leaves the rest firing.
        while (($timestamp = wp_next_scheduled($hook)) !== false) {
            wp_unschedule_event($timestamp, $hook);
        }
    }

    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('agenticcart_run_background_sync', array(), 'agenticcart');
    }

    // Left by the self-hosted updater of 2.2.0 to 2.8.5 on copies installed from agenticcart.ai.
    delete_transient('agenticcart_update_info');
    delete_transient('agenticcart_catalog_status');
    delete_transient('agenticcart_activated');

    // Rate-limit buckets have dynamic HMAC-based names. Remove both values and
    // timeout rows so uninstall leaves no plugin-owned transient behind.
    global $wpdb;
    $value_like = $wpdb->esc_like('_transient_agenticcart_action_rl_') . '%';
    $timeout_like = $wpdb->esc_like('_transient_timeout_agenticcart_action_rl_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall must remove dynamically named transient rows.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $value_like,
            $timeout_like
        )
    );
}

if (is_multisite()) {
    $agenticcart_blog_ids = array_map(
        'intval',
        (array) get_sites(
            array(
                'fields' => 'ids',
                'number' => 0,
            )
        )
    );

    foreach ($agenticcart_blog_ids as $agenticcart_blog_id) {
        switch_to_blog($agenticcart_blog_id);
        agenticcart_uninstall_current_site($agenticcart_options, $agenticcart_cron_hooks);
        restore_current_blog();
    }
} else {
    agenticcart_uninstall_current_site($agenticcart_options, $agenticcart_cron_hooks);
}

// User metadata is global on multisite, so delete it once after site cleanup.
delete_metadata('user', 0, 'agenticcart_wishlist', '', true);
