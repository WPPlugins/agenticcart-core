<?php
/**
 * API Client for AgenticCart Website Communication
 *
 * Handles all HTTP requests to the AgenticCart website API
 *
 * @package AgenticCart
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_API_Client {

    /** Keep shopper-facing requests short so a slow SaaS response cannot stall the store. */
    private const STOREFRONT_AUTH_TIMEOUT = 8;
    private const STOREFRONT_EVENT_TIMEOUT = 5;

    /**
     * API base URL
     *
     * @var string
     */
    private $api_url;

    /**
     * License key for authentication
     *
     * @var string
     */
    private $license_key;
    private $integration_token;
    private $integration_id;

    /**
     * Domain name
     *
     * @var string
     */
    private $domain;

    /**
     * SSL verification setting
     *
     * @var bool
     */
    private $ssl_verify;

    /**
     * Request timeout in seconds
     *
     * @var int
     */
    private $timeout;

    /**
     * Maximum retry attempts for timeout errors
     *
     * @var int
     */
    private $max_retries = 3;

    /**
     * Retry delays in milliseconds (exponential backoff)
     *
     * @var array
     */
    private $retry_delays = [1000, 3000, 5000]; // 1s, 3s, 5s

    /**
     * Constructor
     */
    public function __construct() {
        $config = AgenticCart_Core::get_config();
        $api_config = $config['api'];

        $this->api_url = esc_url_raw(rtrim((string) ($api_config['base_url'] ?? 'https://agenticcart.ai'), '/'));

        $this->ssl_verify = (bool) $api_config['ssl_verify'];
        $this->timeout = absint($api_config['timeout']);

        // Get license key from options — sanitize DB values
        $this->license_key = sanitize_text_field((string) get_option('agenticcart_api_key', ''));
        $this->integration_token = sanitize_text_field((string) get_option('agenticcart_integration_token', ''));
        $this->integration_id = sanitize_text_field((string) get_option('agenticcart_integration_id', ''));

        // Get domain
        $this->domain = $this->get_site_domain();
    }

    /**
     * Get site domain without protocol
     *
     * @return string
     */
    private function get_site_domain() {
        $site_url = get_site_url();
        $parsed = wp_parse_url($site_url);
        $host = (string) ($parsed['host'] ?? '');
        $port = isset($parsed['port']) ? (int) $parsed['port'] : 0;

        $host = sanitize_text_field($host);

        if ($host !== '' && $port > 0) {
            $normalized_host = strtolower($host);
            if (in_array($normalized_host, ['localhost', '127.0.0.1', '::1'], true) || substr($normalized_host, -6) === '.local') {
                return sanitize_text_field($host . ':' . $port);
            }
        }

        return $host;
    }

    /**
     * Sync raw products to website
     *
     * @param array $products Array of products with external_product_id, raw_product, product_type
     * @param bool $sync_complete Flag indicating this is the final batch (triggers feed generation)
     * @param int $total_products Total expected products (sent on every batch for progress tracking)
     * @param int $chunk_size Hint for server-side database chunking (default 50)
     * @param string|null $sync_session_token Session token from first batch to skip auth on subsequent batches
     * @param string $sync_mode Sync intent: 'bulk' (full/manual sync) or 'realtime' (hook-triggered delta sync)
     * @return array Response with success status and details
     */
    /**
     * Send the shop's settings alone, without products: after something changed that is not a product (the
     * shipping zones). One short attempt - the same settings travel with every product sync anyway.
     *
     * @return array{success: bool, error?: string}
     */
    public function push_settings() {
        if (empty($this->license_key)) {
            return ['success' => false, 'error' => 'no license key'];
        }
        if (self::host_taken_by_other_site(true)) {
            return ['success' => false, 'error' => self::host_taken_message()];
        }
        $version_data = [
            'p' => defined('AGENTICCART_VERSION') ? AGENTICCART_VERSION : null,
            'wp' => get_bloginfo('version'),
            'wc' => defined('WC_VERSION') ? WC_VERSION : null
        ];
        $store_settings = AgenticCart_Core::get_woocommerce_store_settings();
        // read again: the settings are cached for the request, and the zones changed during it
        $store_settings['shipping_zones'] = AgenticCart_Core::fresh_shipping_zones();
        $response = wp_remote_post($this->api_url . '/api/products/raw-sync.php', [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-License-Key' => $this->license_key
            ],
            'body' => wp_json_encode([
                'domain' => $this->domain,
                'products' => [],
                'settings_only' => true,
                'install_url' => self::install_url(),
                'integration' => [
                    'type' => 'woocommerce',
                    'name' => 'AgenticCart Core',
                    'version' => wp_json_encode($version_data),
                    'settings' => map_deep($store_settings, 'sanitize_text_field')
                ]
            ]),
            'timeout' => min(max(1, $this->timeout), 10),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body'
        ]);
        if (is_wp_error($response)) {
            return ['success' => false, 'error' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return $code >= 200 && $code < 300 ? ['success' => true] : ['success' => false, 'error' => 'HTTP ' . $code];
    }

    public function sync_raw_products($products, $sync_complete = false, $total_products = 0, $chunk_size = 50, $sync_session_token = null, $sync_mode = 'bulk') {
        if (empty($this->license_key)) {
            return [
                'success' => false,
                'error' => __('No license key yet. Add it under AgenticCart > Settings.', 'agenticcart-core')
            ];
        }
        if (self::host_taken_by_other_site(true)) {
            return ['success' => false, 'error' => self::host_taken_message()];
        }

        // Allow empty products array only if sync_complete is true (signals end of sync)
        if (empty($products) && !$sync_complete) {
            return [
                'success' => false,
                'error' => __('No products provided for sync', 'agenticcart-core')
            ];
        }

        // Sanitize all inputs
        $products = $this->sanitize_products($products);
        $sync_complete = (bool) $sync_complete;
        $total_products = absint($total_products);
        $chunk_size = absint($chunk_size);
        $sync_mode = in_array($sync_mode, ['bulk', 'realtime'], true) ? $sync_mode : 'bulk';

        // Collect integration metadata (version + settings)
        $version_data = [
            'p' => defined('AGENTICCART_VERSION') ? AGENTICCART_VERSION : null,
            'wp' => get_bloginfo('version'),
            'wc' => defined('WC_VERSION') ? WC_VERSION : null
        ];
        $store_settings = map_deep(
            AgenticCart_Core::get_woocommerce_store_settings(),
            'sanitize_text_field'
        );

        // Prepare request body
        $request_body = [
            'domain' => $this->domain,
            'products' => $products,
            'sync_complete' => $sync_complete,
            'total_products' => $total_products,
            'chunk_size' => $chunk_size,
            'sync_mode' => $sync_mode,
            'install_url' => self::install_url(),
            'integration' => [
                'type' => 'woocommerce',
                'name' => 'AgenticCart Core',
                'version' => wp_json_encode($version_data),
                'settings' => $store_settings
            ]
        ];

        // Include session token if provided (skips auth on server side)
        if (!empty($sync_session_token)) {
            $request_body['sync_session_token'] = sanitize_text_field(wp_unslash((string) $sync_session_token));
        }

        // Make request with retry logic for timeouts. Realtime calls run during
        // WordPress shutdown, so keep them to one short attempt and let the
        // persistent retry queue redeliver an unconfirmed batch later.
        $endpoint = $this->api_url . '/api/products/raw-sync.php';
        $attempt = 0;
        $last_error = null;
        $request_timeout = $sync_mode === 'realtime'
            ? min(max(1, $this->timeout), 10)
            : $this->timeout;
        $max_retries = $sync_mode === 'realtime' ? 0 : $this->max_retries;

        while ($attempt <= $max_retries) {
            $attempt++;

            $response = wp_remote_post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-License-Key' => $this->license_key
                ],
                'body' => wp_json_encode($request_body),
                'timeout' => $request_timeout,
                'sslverify' => $this->ssl_verify,
                'data_format' => 'body'
            ]);

            // Handle WP errors (including timeouts)
            if (is_wp_error($response)) {
                $error_code = $response->get_error_code();
                $error_message = $response->get_error_message();

                // Check if it's a timeout error
                $is_timeout = $this->is_timeout_error($response);

                if ($is_timeout) {
                    // For timeouts, the server likely processed the request successfully
                    // The products are saved via upsert, so even if we got a timeout,
                    // the data is probably already in the database
                    $last_error = $error_message;

                    // If this is not the last attempt, retry with exponential backoff
                    if ($attempt <= $max_retries) {
                        $delay_ms = $this->retry_delays[$attempt - 1] ?? 5000;
                        AgenticCart_Core::debug_log(sprintf(
                            '[AgenticCart] Timeout on attempt %d/%d, retrying in %dms...',
                            $attempt,
                            $max_retries + 1,
                            $delay_ms
                        ));
                        usleep($delay_ms * 1000); // Convert ms to microseconds
                        continue;
                    }

                    // Final timeout: the server MAY have saved the batch (upsert is
                    // idempotent), but we never got confirmation. Reporting this as a
                    // green "synced" hides genuine failures (e.g. DB down), so we
                    // return an explicit unconfirmed state instead. The caller treats
                    // it as a non-success and surfaces it rather than inflating the
                    // synced count; the merchant can re-run the sync or check the
                    // product count to confirm.
                    return [
                        'success' => false,
                        'code' => 'timeout_unconfirmed',
                        'timeout_unconfirmed' => true,
                        'error' => sprintf(
                            /* translators: %s: transport timeout message. */
                            __('Request timed out before the server confirmed the batch (%s). These products are not confirmed as synced - re-run the sync or verify your product count.', 'agenticcart-core'),
                            $last_error !== null ? $last_error : __('no response', 'agenticcart-core')
                        )
                    ];
                }

                // Non-timeout error, don't retry
                return [
                    'success' => false,
                    /* translators: %s: API transport error message. */
                    'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $error_message)
                ];
            }

            // Parse successful response
            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            $data = json_decode($body, true, 512);

            // Check for JSON decode errors
            if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
                return [
                    'success' => false,
                    /* translators: %s: JSON decoding error message. */
                    'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                    'status_code' => $status_code
                ];
            }

            // Handle non-200 responses
            if ($status_code !== 200) {
                $error = isset($data['error'])
                    ? sanitize_text_field((string) $data['error'])
                    : __('Unknown error', 'agenticcart-core');

                $failure = [
                    'success' => false,
                    'error' => $error,
                    'status_code' => $status_code,
                ];

                // Propagate the server-supplied error code so callers can
                // distinguish e.g. plan-limit rejections from real failures.
                if (isset($data['code']) && is_string($data['code'])) {
                    $failure['code'] = sanitize_key($data['code']);
                }
                if (self::note_other_install($status_code, $data)) {
                    $failure['error'] = self::other_install_message();
                }

                return $failure;
            }

            self::clear_other_install();

            // Return successful response
            return $this->normalize_sync_response($data);
        }

        // Should not reach here, but just in case
        return [
            'success' => false,
            'error' => sprintf(
                /* translators: 1: number of attempts, 2: final error message. */
                __('API request failed after %1$d attempts: %2$s', 'agenticcart-core'),
                $attempt,
                $last_error ? $last_error : __('Unknown error', 'agenticcart-core')
            )
        ];
    }

    /**
     * Connect the plugin to an onboarding session using a one-time code.
     *
     * @param string $connect_code One-time code from onboarding.
     * @return array
     */
    public function connect_with_code($connect_code) {
        $connect_code = sanitize_text_field(wp_unslash($connect_code));
        if ($connect_code === '') {
            return [
                'success' => false,
                'error' => __('Connect code is required.', 'agenticcart-core')
            ];
        }
        if (self::host_taken_by_other_site()) {
            return ['success' => false, 'error' => self::host_taken_message()];
        }

        $store_settings = map_deep(
            AgenticCart_Core::get_woocommerce_store_settings(),
            'sanitize_text_field'
        );

        $endpoint = $this->api_url . '/api/plugin/connect.php';
        $request_body = wp_json_encode([
            'connect_code' => $connect_code,
            'domain' => $this->domain,
            'site_url' => esc_url_raw(get_site_url()),
            'install_url' => self::install_url(),
            'plugin_version' => defined('AGENTICCART_VERSION') ? sanitize_text_field(AGENTICCART_VERSION) : null,
            'wp_version' => sanitize_text_field(get_bloginfo('version')),
            'wc_version' => defined('WC_VERSION') ? sanitize_text_field(WC_VERSION) : null,
            'store_settings' => $store_settings,
        ]);

        $max_retries = 3;
        $last_error = '';
        $response = null;
        $status_code = 0;
        $data = null;

        for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
            $response = wp_remote_post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => $request_body,
                'timeout' => $this->timeout,
                'sslverify' => $this->ssl_verify,
                'data_format' => 'body'
            ]);

            if (is_wp_error($response)) {
                $last_error = $response->get_error_message();
                if ($attempt < $max_retries) {
                    sleep($attempt); // 1s, 2s backoff
                    continue;
                }
                return [
                    'success' => false,
                    /* translators: %1$s: error message, %2$d: number of attempts. */
                    'error' => sprintf(__('API request failed after %2$d attempts: %1$s', 'agenticcart-core'), $last_error, $max_retries)
                ];
            }

            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true, 512);

            // Retry on server errors (5xx) or empty response
            if ($status_code >= 500 || ($body === '' && $status_code === 0)) {
                $last_error = sprintf('HTTP %d', $status_code);
                if ($attempt < $max_retries) {
                    sleep($attempt);
                    continue;
                }
                return [
                    'success' => false,
                    /* translators: %1$s: error detail, %2$d: number of attempts. */
                    'error' => sprintf(__('Server error after %2$d attempts: %1$s', 'agenticcart-core'), $last_error, $max_retries),
                    'status_code' => $status_code
                ];
            }

            // Don't retry on client errors (4xx) — those are permanent (bad code, expired, etc.)
            break;
        }

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: JSON decoding error message. */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code
            ];
        }

        if ($status_code !== 200) {
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Unknown error', 'agenticcart-core'),
                'status_code' => $status_code
            ];
        }

        $payload = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
        $token = isset($payload['integration_token']) ? sanitize_text_field((string) $payload['integration_token']) : '';
        $integration_id = isset($payload['integration_id']) ? sanitize_text_field((string) $payload['integration_id']) : '';

        if ($token !== '') {
            update_option('agenticcart_integration_token', $token, false);
            $this->integration_token = $token;
        }
        if ($integration_id !== '') {
            update_option('agenticcart_integration_id', $integration_id, false);
            $this->integration_id = $integration_id;
        }
        self::clear_other_install();
        delete_transient('agenticcart_catalog_status');

        return [
            'success' => true,
            'integration_id' => $integration_id,
            'mode' => isset($payload['mode']) ? sanitize_text_field((string) $payload['mode']) : 'preview_only',
            'preview_sync_preexisting' => !empty($payload['preview_sync_preexisting']),
            'connect_source' => isset($payload['connect_source']) ? sanitize_text_field((string) $payload['connect_source']) : 'dashboard',
        ];
    }

    /**
     * Sync a capped preview sample before subscription.
     *
     * @param array $products Preview sample products.
     * @param int $total_products_estimate Estimated full catalog size.
     * @return array
     */
    public function sync_preview_products($products, $total_products_estimate = 0, $total_variants_count = 0) {
        if (empty($this->integration_token)) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')
            ];
        }
        if (self::host_taken_by_other_site(true)) {
            return ['success' => false, 'error' => self::host_taken_message()];
        }

        if (empty($products)) {
            return [
                'success' => false,
                'error' => __('No products provided for preview sync', 'agenticcart-core')
            ];
        }

        $products = $this->sanitize_products($products);
        $total_products_estimate = absint($total_products_estimate);
        $total_variants_count = absint($total_variants_count);

        $endpoint = $this->api_url . '/api/products/preview-sync.php';
        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart Preview] Sending sample | integration_id=%s | domain=%s | products=%d | total_estimate=%d | endpoint=%s',
            $this->integration_id,
            $this->domain,
            count($products),
            $total_products_estimate,
            $endpoint
        ));

        $response = wp_remote_post($endpoint, [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Integration-Token' => $this->integration_token,
            ],
            'body' => wp_json_encode([
                'integration_id' => $this->integration_id,
                'domain' => $this->domain,
                'products' => $products,
                'install_url' => self::install_url(),
                'total_products_estimate' => $total_products_estimate,
                'total_variants_count' => $total_variants_count,
            ]),
            'timeout' => $this->timeout,
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body'
        ]);

        if (is_wp_error($response)) {
            AgenticCart_Core::debug_log(sprintf(
                '[AgenticCart Preview] Transport error | integration_id=%s | domain=%s | error=%s',
                $this->integration_id,
                $this->domain,
                $response->get_error_message()
            ));
            return [
                'success' => false,
                /* translators: %s: API transport error message. */
                'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        AgenticCart_Core::debug_log(sprintf(
            '[AgenticCart Preview] Response received | integration_id=%s | status=%d | body=%s',
            $this->integration_id,
            $status_code,
            is_string($body) ? $body : ''
        ));
        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: JSON decoding error message. */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code
            ];
        }

        if ($status_code !== 200) {
            if (self::note_other_install($status_code, $data)) {
                return ['success' => false, 'code' => 'other_install', 'error' => self::other_install_message(), 'status_code' => $status_code];
            }
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Unknown error', 'agenticcart-core'),
                'status_code' => $status_code
            ];
        }

        return $this->normalize_sync_response($data);
    }

    /**
     * Report a failed preview sync state to the backend.
     *
     * @param string $error_message Failure reason.
     * @return array
     */
    public function mark_preview_sync_failed($error_message) {
        return $this->update_preview_sync_status('failed', $error_message);
    }

    /**
     * Report that a preview sync retry is pending.
     *
     * @return array
     */
    public function mark_preview_sync_pending() {
        return $this->update_preview_sync_status('pending');
    }

    /**
     * Fetch the current preview sync status from the backend.
     *
     * @return array
     */
    public function get_preview_sync_status() {
        if (empty($this->integration_token)) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')
            ];
        }

        $endpoint = $this->api_url . '/api/products/preview-sync-status.php';
        $response = wp_remote_get($endpoint, [
            'headers' => [
                'X-Integration-Token' => $this->integration_token,
            ],
            'timeout' => $this->timeout,
            'sslverify' => $this->ssl_verify,
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                /* translators: %s: API transport error message. */
                'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: JSON decoding error message. */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code
            ];
        }

        if ($status_code !== 200) {
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Unknown error', 'agenticcart-core'),
                'status_code' => $status_code
            ];
        }

        $payload = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
        return [
            'success' => true,
            'data' => [
                'status' => sanitize_key((string) ($payload['status'] ?? 'not_started')),
                'sample_size' => max(0, (int) ($payload['sample_size'] ?? 0)),
                'categories_count' => max(0, (int) ($payload['categories_count'] ?? 0)),
                'total_products_estimate' => max(0, (int) ($payload['total_products_estimate'] ?? 0)),
                'last_requested_at' => sanitize_text_field((string) ($payload['last_requested_at'] ?? '')),
                'last_synced_at' => sanitize_text_field((string) ($payload['last_synced_at'] ?? '')),
                'failed_at' => sanitize_text_field((string) ($payload['failed_at'] ?? '')),
                'last_error' => sanitize_text_field((string) ($payload['last_error'] ?? '')),
            ],
        ];
    }

    /**
     * Update preview sync state on the backend.
     *
     * @param string $status Status to set.
     * @param string $error_message Optional failure reason.
     * @return array
     */
    private function update_preview_sync_status($status, $error_message = '') {
        if (empty($this->integration_token)) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')
            ];
        }

        $endpoint = $this->api_url . '/api/products/preview-sync-status.php';
        $response = wp_remote_post($endpoint, [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Integration-Token' => $this->integration_token,
            ],
            'body' => wp_json_encode([
                'integration_id' => $this->integration_id,
                'status' => sanitize_key((string) $status),
                'error' => sanitize_text_field((string) $error_message),
            ]),
            'timeout' => $this->timeout,
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body'
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                /* translators: %s: API transport error message. */
                'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: JSON decoding error message. */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code
            ];
        }

        if ($status_code !== 200) {
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Unknown error', 'agenticcart-core'),
                'status_code' => $status_code
            ];
        }

        return [
            'success' => !empty($data['success']),
            'status' => sanitize_key((string) ($data['status'] ?? '')),
        ];
    }

    /**
     * Test API connection
     *
     * @return array Connection test result
     */
    public function test_connection() {
        if (empty($this->license_key)) {
            return [
                'success' => false,
                'error' => __('No license key yet', 'agenticcart-core')
            ];
        }

        $result = AgenticCart_Core::verify_api_key($this->license_key);

        if (!empty($result['success']) && !empty($result['valid'])) {
            return [
                'success' => true,
                'message' => __('Connection works', 'agenticcart-core')
            ];
        }

        if (!empty($result['success']) && empty($result['valid'])) {
            return [
                'success' => false,
                'error' => isset($result['error']) && '' !== $result['error']
                    ? $result['error']
                    : __('The connection works, but the license key is not valid.', 'agenticcart-core')
            ];
        }

        return [
            'success' => false,
            'error' => isset($result['error']) ? $result['error'] : __('Connection test failed', 'agenticcart-core')
        ];
    }

    /**
     * AgenticCart keeps one store per host. Two sites of a network on the same host
     * would share one catalog, and each full sync would take the other's products off.
     * So the site connected first keeps the host.
     *
     * @param bool $only_earlier Count only sites with a lower id: of two already connected, the first wins.
     * @return bool
     */
    public static function host_taken_by_other_site($only_earlier = false) {
        if (!is_multisite()) {
            return false;
        }
        $current = get_current_blog_id();
        $sites = get_sites(array('domain' => get_blog_details()->domain, 'fields' => 'ids', 'number' => 200));
        foreach ($sites as $site_id) {
            $site_id = (int) $site_id;
            if ($site_id === $current || ($only_earlier && $site_id > $current)) {
                continue;
            }
            switch_to_blog($site_id);
            $connected = get_option('agenticcart_integration_token', '') !== '' || get_option('agenticcart_api_key', '') !== '';
            restore_current_blog();
            if ($connected) {
                return true;
            }
        }
        return false;
    }

    /**
     * Where this WordPress lives. The server keeps one install per store (PluginInstallGuard).
     * The option itself: realtime sync runs in the shopper's request, and this must not change
     * with anything that request filters.
     *
     * @return string
     */
    public static function install_url() {
        return esc_url_raw((string) get_option('siteurl'));
    }

    /**
     * Remember that the server refused this site because another install owns the store.
     *
     * @param int $status_code
     * @param mixed $data Decoded response.
     * @return bool Whether that is what this response says.
     */
    private static function note_other_install($status_code, $data) {
        if ((int) $status_code !== 409 || !is_array($data) || ($data['code'] ?? '') !== 'other_install') {
            return false;
        }
        update_option('agenticcart_other_install', esc_url_raw((string) ($data['connected_from'] ?? '')), false);
        return true;
    }

    private static function clear_other_install() {
        if (get_option('agenticcart_other_install', false) !== false) {
            delete_option('agenticcart_other_install');
        }
    }

    private static function other_install_message() {
        return sprintf(
            /* translators: %s: address of the WordPress installation connected to AgenticCart. */
            __('This domain is connected to AgenticCart from another WordPress installation (%s), so this site can\'t sync. Connect this site with a new code to make it the store.', 'agenticcart-core'),
            (string) get_option('agenticcart_other_install', '')
        );
    }

    /**
     * How much of this store's catalog the plan covers (since 2.8.3). For the admin pages,
     * so it answers fast or not at all, and a failed answer is remembered for a minute.
     *
     * @return array{limit?:int|null, active?:int, over_limit?:int} Empty when unknown.
     */
    public function get_catalog_status() {
        $cached = get_transient('agenticcart_catalog_status');
        if (is_array($cached)) {
            return $cached;
        }
        $status = [];
        if (!empty($this->integration_token) || !empty($this->license_key)) {
            $headers = ['Content-Type' => 'application/json'];
            if (!empty($this->integration_token)) {
                $headers['X-Integration-Token'] = $this->integration_token;
            } else {
                $headers['X-License-Key'] = $this->license_key;
            }
            $response = wp_remote_post($this->api_url . '/api/plugin/catalog-status.php', [
                'headers' => $headers,
                'body' => wp_json_encode(['domain' => $this->domain]),
                'timeout' => 5,
                'sslverify' => $this->ssl_verify,
                'data_format' => 'body',
            ]);
            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
                $data = json_decode(wp_remote_retrieve_body($response), true);
                if (!empty($data['success']) && isset($data['data']) && is_array($data['data'])) {
                    $status = [
                        'limit' => isset($data['data']['limit']) ? (int) $data['data']['limit'] : null,
                        'active' => (int) ($data['data']['active'] ?? 0),
                        'over_limit' => (int) ($data['data']['over_limit'] ?? 0),
                    ];
                }
            }
        }
        set_transient('agenticcart_catalog_status', $status, $status ? 5 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS);
        return $status;
    }

    private static function host_taken_message() {
        return __('Another site in this network already uses AgenticCart on this domain. AgenticCart keeps one store per domain, so give this store its own domain or subdomain.', 'agenticcart-core');
    }

    /**
     * Get current API URL
     *
     * @return string
     */
    public function get_api_url() {
        return $this->api_url;
    }

    /**
     * Get current domain
     *
     * @return string
     */
    public function get_domain() {
        return $this->domain;
    }

    /**
     * Check if license key is configured
     *
     * @return bool
     */
    public function has_license_key() {
        return !empty($this->license_key);
    }

    /**
     * Check if integration token is configured
     *
     * @return bool
     */
    public function has_integration_token() {
        return !empty($this->integration_token);
    }

    /**
     * Normalize remote sync response to a predictable, allowlisted structure.
     *
     * @param mixed $data Decoded remote response.
     * @return array
     */
    private function normalize_sync_response($data) {
        if (!is_array($data)) {
            return [
                'success' => false,
                'error' => __('Invalid response format from API', 'agenticcart-core'),
            ];
        }

        $normalized = [
            'success' => !empty($data['success']),
            'synced' => isset($data['synced']) ? max(0, (int) $data['synced']) : 0,
            'skipped' => isset($data['skipped']) ? max(0, (int) $data['skipped']) : 0,
            'errors' => isset($data['errors']) ? max(0, (int) $data['errors']) : 0,
            'errors_detail' => [],
        ];

        if (isset($data['error'])) {
            $normalized['error'] = sanitize_text_field((string) $data['error']);
        }

        if (isset($data['status_code'])) {
            $normalized['status_code'] = (int) $data['status_code'];
        }

        if (!empty($data['integration_id'])) {
            $normalized['integration_id'] = sanitize_text_field((string) $data['integration_id']);
        }

        if (!empty($data['sync_session_token'])) {
            $normalized['sync_session_token'] = sanitize_text_field((string) $data['sync_session_token']);
        }

        if (!empty($data['timeout_assumed_success'])) {
            $normalized['timeout_assumed_success'] = true;
        }

        if (isset($data['note'])) {
            $normalized['note'] = sanitize_text_field((string) $data['note']);
        }

        if (!empty($data['errors_detail']) && is_array($data['errors_detail'])) {
            foreach ($data['errors_detail'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $normalized_item = [];

                if (isset($item['product_id'])) {
                    $normalized_item['product_id'] = max(0, (int) $item['product_id']);
                }
                if (isset($item['batch'])) {
                    $normalized_item['batch'] = (bool) $item['batch'];
                }
                if (isset($item['error'])) {
                    $normalized_item['error'] = sanitize_text_field((string) $item['error']);
                }

                if (!empty($normalized_item)) {
                    $normalized['errors_detail'][] = $normalized_item;
                }
            }
        }

        return $normalized;
    }

    /**
     * Validate a hosted-chat storefront action against AgenticCart.
     *
     * The browser only sends a short-lived stream key. The plugin proves its
     * integration identity server-side with the stored integration token.
     *
     * @param string $stream_key Short-lived stream key from /api/chat/config.
     * @param string $origin Browser origin that initiated the action.
     * @return array
     */
    public function authorize_chat_action($stream_key, $origin = '') {
        if (empty($this->integration_token)) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')
            ];
        }

        $stream_key = sanitize_text_field(wp_unslash($stream_key));
        $origin = esc_url_raw(wp_unslash($origin));
        if ($stream_key === '') {
            return [
                'success' => false,
                'error' => __('Missing stream key.', 'agenticcart-core')
            ];
        }

        $response = wp_remote_post($this->api_url . '/api/plugin/authorize-chat-action.php', [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Integration-Token' => $this->integration_token,
            ],
            'body' => wp_json_encode([
                'stream_key' => $stream_key,
                'origin' => $origin,
            ]),
            'timeout' => min(max(1, $this->timeout), self::STOREFRONT_AUTH_TIMEOUT),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                /* translators: %s: WP_Error message returned by wp_remote_post(). */
                'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message()),
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: human-readable JSON parse error from json_last_error_msg(). */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code,
            ];
        }

        if ($status_code !== 200 || empty($data['success']) || empty($data['data']['authorized'])) {
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Storefront action was not authorized.', 'agenticcart-core'),
                'status_code' => $status_code,
            ];
        }

        $remote_data = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
        return [
            'success' => true,
            'data' => [
                'authorized' => !empty($remote_data['authorized']),
                'integration_id' => isset($remote_data['integration_id']) ? sanitize_text_field((string) $remote_data['integration_id']) : '',
                'session_id' => isset($remote_data['session_id']) ? sanitize_text_field((string) $remote_data['session_id']) : '',
            ],
        ];
    }

    /**
     * Redeem a one-click checkout ticket from the AgenticCart storefront (since 2.6.0).
     *
     * AgenticCart only hands the cart lines to the integration the ticket was issued
     * for, once. The lines are re-validated locally before anything enters the cart.
     *
     * @param string $ticket 64 hex characters from ?agenticcart_checkout=.
     * @return array {success: bool, lines?: array, error?: string}
     */
    public function redeem_cart_handoff($ticket) {
        if (empty($this->integration_token)) {
            return ['success' => false, 'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')];
        }
        $ticket = sanitize_key((string) $ticket);
        if (!preg_match('/^[0-9a-f]{64}$/', $ticket)) {
            return ['success' => false, 'error' => __('Invalid checkout link.', 'agenticcart-core')];
        }

        $response = wp_remote_post($this->api_url . '/api/plugin/cart-handoff.php', [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Integration-Token' => $this->integration_token,
            ],
            'body' => wp_json_encode(['ticket' => $ticket]),
            'timeout' => min(max(1, $this->timeout), self::STOREFRONT_AUTH_TIMEOUT),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);
        if (is_wp_error($response)) {
            /* translators: %s: WP_Error message returned by wp_remote_post(). */
            return ['success' => false, 'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())];
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || empty($data['success']) || !isset($data['data']['lines']) || !is_array($data['data']['lines'])) {
            return ['success' => false, 'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Checkout link could not be redeemed.', 'agenticcart-core')];
        }

        $lines = [];
        foreach ($data['data']['lines'] as $line) {
            if (!is_array($line)) {
                continue;
            }
            $lines[] = [
                'product_id' => absint($line['product_id'] ?? 0),
                'variation_id' => absint($line['variation_id'] ?? 0),
                'quantity' => absint($line['quantity'] ?? 1),
                'title' => sanitize_text_field((string) ($line['title'] ?? '')),
            ];
        }
        return ['success' => true, 'lines' => $lines];
    }

    /**
     * Embed token + widget script URL of this store's storefront agent (since 2.6.0),
     * for the "show the assistant on this shop" switch.
     *
     * @return array {success: bool, embed_token?: string, script_url?: string, error?: string}
     */
    /**
     * Report an order AgenticCart brought in (since 2.7.0, see AgenticCart_Order_Reporter
     * for what is and is not sent). Background job - never on the shopper's request.
     *
     * @param array $payload Order payload without personal data.
     * @return array{success:bool, error?:string}
     */
    public function report_order_event(array $payload) {
        if (empty($this->integration_token)) {
            return ['success' => false, 'error' => __('Connect the store first.', 'agenticcart-core')];
        }
        $response = wp_remote_post($this->api_url . '/api/plugin/order-event.php', [
            'headers' => ['Content-Type' => 'application/json', 'X-Integration-Token' => $this->integration_token],
            'body' => wp_json_encode($payload),
            'timeout' => min(max(1, $this->timeout), 15),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);
        if (is_wp_error($response)) {
            /* translators: %s: WP_Error message returned by wp_remote_post(). */
            return ['success' => false, 'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return ['success' => wp_remote_retrieve_response_code($response) === 200 && !empty($data['success'])];
    }

    /**
     * Product data the merchant approved in AgenticCart, to write into this store
     * (since 2.8.0, see AgenticCart_Writeback). Background job.
     *
     * @param int $limit values per batch
     * @return array{success:bool, ops?:array, visible_attributes?:bool, error?:string}
     */
    public function writeback_pull($limit = 50) {
        if (empty($this->integration_token)) {
            return ['success' => false, 'error' => __('Connect the store first.', 'agenticcart-core')];
        }
        $response = wp_remote_post($this->api_url . '/api/plugin/writeback-pull.php', [
            'headers' => ['Content-Type' => 'application/json', 'X-Integration-Token' => $this->integration_token],
            'body' => wp_json_encode(['limit' => absint($limit), 'install_url' => self::install_url()]),
            'timeout' => min(max(1, $this->timeout), 30),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);
        if (is_wp_error($response)) {
            /* translators: %s: WP_Error message returned by wp_remote_post(). */
            return ['success' => false, 'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        self::note_other_install(wp_remote_retrieve_response_code($response), $data);
        if (wp_remote_retrieve_response_code($response) !== 200 || empty($data['success']) || !isset($data['data']['ops']) || !is_array($data['data']['ops'])) {
            return ['success' => false, 'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('No answer from AgenticCart.', 'agenticcart-core')];
        }
        return [
            'success' => true,
            'ops' => array_values(array_filter($data['data']['ops'], 'is_array')),
            'visible_attributes' => !empty($data['data']['visible_attributes']),
        ];
    }

    /**
     * Report what AgenticCart_Writeback did with each value (since 2.8.0).
     *
     * @param array $results [{id, status, applied_name?, previous_value?, error?}]
     * @return array{success:bool}
     */
    public function writeback_ack(array $results) {
        if (empty($this->integration_token) || $results === []) {
            return ['success' => false];
        }
        $response = wp_remote_post($this->api_url . '/api/plugin/writeback-ack.php', [
            'headers' => ['Content-Type' => 'application/json', 'X-Integration-Token' => $this->integration_token],
            'body' => wp_json_encode(['results' => array_values($results)]),
            'timeout' => min(max(1, $this->timeout), 30),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);
        if (is_wp_error($response)) {
            return ['success' => false];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return ['success' => wp_remote_retrieve_response_code($response) === 200 && !empty($data['success'])];
    }

    public function get_widget_config() {
        if (empty($this->integration_token)) {
            return ['success' => false, 'error' => __('Connect the store first.', 'agenticcart-core')];
        }
        $response = wp_remote_post($this->api_url . '/api/plugin/widget-config.php', [
            'headers' => ['Content-Type' => 'application/json', 'X-Integration-Token' => $this->integration_token],
            'body' => wp_json_encode(['site_url' => home_url('/')]),
            'timeout' => min(max(1, $this->timeout), 15),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);
        if (is_wp_error($response)) {
            /* translators: %s: WP_Error message returned by wp_remote_post(). */
            return ['success' => false, 'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message())];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $token = isset($data['data']['embed_token']) ? (string) $data['data']['embed_token'] : '';
        $script = isset($data['data']['script_url']) ? esc_url_raw((string) $data['data']['script_url']) : '';
        if (wp_remote_retrieve_response_code($response) !== 200 || !preg_match('/^embed_[0-9a-f]{32}$/', $token) || $script === '') {
            return ['success' => false, 'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('The assistant could not be loaded.', 'agenticcart-core')];
        }
        return ['success' => true, 'embed_token' => $token, 'script_url' => $script];
    }

    /**
     * Track a storefront action executed from hosted chat.
     *
     * @param string $event_type Action type.
     * @param array  $payload Event payload.
     * @return array
     */
    public function track_storefront_action($event_type, $payload = []) {
        if (empty($this->integration_token)) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core')
            ];
        }

        $allowed_types = ['cart_add', 'wishlist_add', 'checkout_prepare'];
        $event_type = sanitize_key((string) $event_type);
        if (!in_array($event_type, $allowed_types, true)) {
            return [
                'success' => false,
                'error' => __('Unsupported storefront action type.', 'agenticcart-core')
            ];
        }

        $response = wp_remote_post($this->api_url . '/api/plugin/storefront-action-event.php', [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Integration-Token' => $this->integration_token,
            ],
            'body' => wp_json_encode([
                'event_type' => $event_type,
                'session_id' => isset($payload['session_id']) ? sanitize_text_field(wp_unslash((string) $payload['session_id'])) : '',
                'product_external_id' => isset($payload['product_external_id']) ? sanitize_text_field(wp_unslash((string) $payload['product_external_id'])) : '',
                'product_title' => isset($payload['product_title']) ? sanitize_text_field(wp_unslash((string) $payload['product_title'])) : '',
                'metadata' => isset($payload['metadata']) && is_array($payload['metadata']) ? map_deep($payload['metadata'], 'sanitize_text_field') : [],
            ]),
            'timeout' => min(max(1, $this->timeout), self::STOREFRONT_EVENT_TIMEOUT),
            'sslverify' => $this->ssl_verify,
            'data_format' => 'body',
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                /* translators: %s: WP_Error message returned by wp_remote_post(). */
                'error' => sprintf(__('API request failed: %s', 'agenticcart-core'), $response->get_error_message()),
            ];
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'success' => false,
                /* translators: %s: human-readable JSON parse error from json_last_error_msg(). */
                'error' => sprintf(__('Invalid JSON response from API: %s', 'agenticcart-core'), json_last_error_msg()),
                'status_code' => $status_code,
            ];
        }

        if ($status_code !== 200 || empty($data['success'])) {
            return [
                'success' => false,
                'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : __('Unknown error', 'agenticcart-core'),
                'status_code' => $status_code,
            ];
        }

        return [
            'success' => true,
            'data' => [
                'event_id' => isset($data['data']['event_id']) ? sanitize_text_field((string) $data['data']['event_id']) : '',
            ],
        ];
    }

    /**
     * Sanitize product array for API transmission.
     *
     * Enforces a typed allowlist per product — never passes raw data.
     *
     * @param array $products Raw product array.
     * @return array Sanitized products.
     */
    private function sanitize_products($products) {
        if (!is_array($products)) {
            return [];
        }

        $sanitized = [];
        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }

            $sanitized[] = [
                'external_product_id' => isset($product['external_product_id'])
                    ? sanitize_text_field(wp_unslash((string) $product['external_product_id']))
                    : '',
                'product_type' => isset($product['product_type'])
                    ? sanitize_key((string) $product['product_type'])
                    : '',
                'raw_product' => isset($product['raw_product']) && is_array($product['raw_product'])
                    ? $this->sanitize_raw_value($product['raw_product'])
                    : [],
            ];
        }

        return $sanitized;
    }

    /**
     * Text fields as text, but sanitize_text_field() must not touch two kinds of value:
     * it removes every %xx, which turned the address of a product with a Japanese or
     * Arabic name into /product/qa--/, and it removes all tags without leaving a space,
     * which turned <p>One.</p><p>Two.</p> into "One.Two." for the AI and on cards.
     *
     * @param mixed  $value Value from the product payload.
     * @param string $key   Its field name.
     * @return mixed
     */
    private function sanitize_raw_value($value, $key = '') {
        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $child_key => $child) {
                $sanitized[$child_key] = $this->sanitize_raw_value($child, (string) $child_key);
            }
            return $sanitized;
        }
        if (!is_scalar($value)) {
            return $value;
        }
        if (in_array($key, ['description', 'short_description'], true)) {
            return wp_kses_post((string) $value);
        }
        if (in_array($key, ['permalink', 'src', 'url'], true)) {
            return esc_url_raw((string) $value);
        }
        return sanitize_text_field((string) $value);
    }

    /**
     * Determine whether a WP_Error represents a timeout rather than a broader transport failure.
     *
     * @param WP_Error $error HTTP error object.
     * @return bool
     */
    private function is_timeout_error($error) {
        $error_message = strtolower((string) $error->get_error_message());

        return false !== strpos($error_message, 'timed out')
            || false !== strpos($error_message, 'operation timed out')
            || false !== strpos($error_message, 'timeout');
    }

}
