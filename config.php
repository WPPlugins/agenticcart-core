<?php
/**
 * AgenticCart Core Configuration
 *
 * Runtime settings for the plugin
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// API endpoint configuration.
//
// Priority:
//   1) AGENTICCART_API_URL constant in wp-config.php - the WordPress-idiomatic
//      way to point a test store at a non-production connector.
//   2) AGENTICCART_API_URL environment variable - used by our Docker dev setup.
//   3) Production. The only value a real store should ever run on.
//
// This default is not decoration: AgenticCart_Core::get_config() merges this file
// OVER the defaults in agenticcart-core.php, so whatever stands here IS the host
// every merchant talks to. From 2026-04-20 (737d5efc) until 2026-08-10 this line
// carried 'http://host.docker.internal:8000' and shipped that way in releases
// 2.1.2 through 2.4.0 - invisible to us because our own staging store overrides it
// via docker-compose, so every test we ran passed against a value no customer has.
$agenticcart_base_api_url = 'https://agenticcart.ai';
if (defined('AGENTICCART_API_URL') && AGENTICCART_API_URL) {
    $agenticcart_base_api_url = (string) AGENTICCART_API_URL;
} elseif (getenv('AGENTICCART_API_URL')) {
    $agenticcart_base_api_url = (string) getenv('AGENTICCART_API_URL');
}

// SSL verification follows the endpoint we actually call, not the site we run on.
// A store reachable at shop.local - or on a host that happens to export
// DOCKER_ENV=true - must never silently drop TLS verification on a request to
// agenticcart.ai, which is what gating this on the site host did.
$agenticcart_api_host = (string) (wp_parse_url($agenticcart_base_api_url, PHP_URL_HOST) ?: '');
$agenticcart_api_is_local = (
    stripos($agenticcart_base_api_url, 'https://') !== 0 ||
    $agenticcart_api_host === 'localhost' ||
    $agenticcart_api_host === '127.0.0.1' ||
    $agenticcart_api_host === 'host.docker.internal' ||
    substr($agenticcart_api_host, -6) === '.local'
);

return array(
    /**
     * API Configuration
     */
    'api' => array(
        // Single API base URL for all environments.
        'base_url' => $agenticcart_base_api_url,

        // SSL verification - off only when the API base itself is a local/plain-HTTP
        // dev endpoint (see the derivation above), never because of the site's host.
        'ssl_verify' => !$agenticcart_api_is_local,

        // Bulk-request timeout in seconds. Shopper-facing and realtime requests
        // apply shorter method-specific caps in the API client.
        'timeout' => 120,

    ),

    /**
     * Sync Configuration
     */
    'sync' => array(
        // Products per API batch sent to AgenticCart server
        // Larger batches = fewer HTTP round-trips = faster throughput
        // Recommended: 200 for most sites, 100 for low-memory hosts
        'batch_size' => 200,

        // Products to process per memory chunk in WordPress
        // Safe for 128MB+ memory limit (typical product ~5-15KB)
        'chunk_size' => 200,

        // RPC chunk size (passed to API for Supabase bulk operations)
        // Larger = fewer RPC calls, but more memory per call
        'db_chunk_size' => 100,
    ),

    /**
     * Debug Settings
     */
    'debug' => array(
        // Enable detailed logging
        'enabled' => false,

        // Log API requests
        'log_requests' => false,

        // Log API responses
        'log_responses' => false,
    ),
);
