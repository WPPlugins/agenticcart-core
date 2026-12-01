<?php
/**
 * Plugin Name: AgenticCart – Sell in ChatGPT, Claude & Gemini for WooCommerce
 * Plugin URI: https://agenticcart.ai
 * Description: Sell your WooCommerce products inside ChatGPT, Claude and Gemini through AgenticCart: catalog sync, cart hand-off to your checkout and order reports.
 * Version: 2.9.1
 * Author: AgenticCart
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: agenticcart-core
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
if (!defined('AGENTICCART_VERSION')) {
    // Single source of truth: read the version straight from THIS plugin's header
    // — the exact value WordPress reports as the installed version — so the updater
    // (and every other consumer) can never drift from the header the build/release
    // pipeline reads. A hardcoded constant here previously drifted to '2.1.2' while
    // the header said 2.2.0, so the updater thought every store was permanently out
    // of date and showed a phantom "update available".
    // Prefixed and unset: anything left at file scope here is a global, and an
    // unprefixed one is a name collision waiting to happen with another plugin.
    $agenticcart_file_header = function_exists('get_file_data')
        ? get_file_data(__FILE__, array('Version' => 'Version'))
        : array();
    define('AGENTICCART_VERSION', !empty($agenticcart_file_header['Version']) ? $agenticcart_file_header['Version'] : '2.8.0');
    unset($agenticcart_file_header);
}
define('AGENTICCART_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('AGENTICCART_PLUGIN_URL', plugin_dir_url(__FILE__));
define('AGENTICCART_PLUGIN_FILE', __FILE__);

/**
 * Main AgenticCart Core Class
 */
class AgenticCart_Core {

    /**
     * Single instance of the class
     */
    private static $instance = null;

    /**
     * Cache TTL for license verification (24 hours in seconds)
     */
    const LICENSE_CACHE_TTL = 86400;

    /**
     * Grace period for offline validation (7 days in seconds)
     */
    const LICENSE_GRACE_PERIOD = 604800;

    /**
     * Get instance
     */
    public static function instance() {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        // Initialize plugin after all plugins are loaded
        add_action('plugins_loaded', array($this, 'init'), 10);

        // Register cron for license re-verification
        add_action('agenticcart_verify_license_cron', array($this, 'cron_verify_license'));

        // Schedule cron on plugin activation
        register_activation_hook(AGENTICCART_PLUGIN_FILE, array($this, 'schedule_license_cron'));

        // Show the overview once after the merchant activated the plugin by hand
        register_activation_hook(AGENTICCART_PLUGIN_FILE, array($this, 'remember_activation'));
        add_action('admin_init', array($this, 'open_overview_once'));
        add_filter('plugin_action_links_' . plugin_basename(AGENTICCART_PLUGIN_FILE), array($this, 'plugin_links'));

        // Clear cron on plugin deactivation
        register_deactivation_hook(AGENTICCART_PLUGIN_FILE, array($this, 'clear_license_cron'));

        // WordPress privacy tools and suggested privacy-policy text must remain
        // available even when WooCommerce is temporarily inactive.
        add_action('admin_init', array($this, 'add_privacy_policy_content'));
        add_filter('wp_privacy_personal_data_exporters', array($this, 'register_personal_data_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array($this, 'register_personal_data_eraser'));
    }

    /**
     * A single, deliberate activation opens the overview; updates, bulk and network activations do not.
     *
     * @param bool $network_wide Activated for a whole network.
     */
    public function remember_activation($network_wide = false) {
        if (!$network_wide && is_admin() && !wp_doing_ajax() && get_option('agenticcart_integration_token', '') === '') {
            set_transient('agenticcart_activated', 1, MINUTE_IN_SECONDS);
        }
    }

    /**
     * Open the overview once after activation.
     */
    public function open_overview_once() {
        if (!get_transient('agenticcart_activated')) {
            return;
        }
        delete_transient('agenticcart_activated');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether to redirect; WordPress sets it after its own checked bulk action.
        if (wp_doing_ajax() || isset($_GET['activate-multi']) || is_network_admin() || !current_user_can('manage_woocommerce') || !$this->is_woocommerce_active()) {
            return;
        }
        wp_safe_redirect(admin_url('admin.php?page=agenticcart'));
        exit;
    }

    /**
     * Link in the plugin list.
     *
     * @param array $links Existing links.
     * @return array
     */
    public function plugin_links($links) {
        if (!$this->is_woocommerce_active() || !current_user_can('manage_woocommerce')) {
            return $links;
        }
        $connected = get_option('agenticcart_integration_token', '') !== '';
        $label = $connected ? __('Settings', 'agenticcart-core') : __('See your preview', 'agenticcart-core');
        $page = $connected ? 'agenticcart-settings' : 'agenticcart';
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . $page)) . '">' . esc_html($label) . '</a>');
        return $links;
    }

    /**
     * Schedule the license verification cron job
     */
    public function schedule_license_cron() {
        if (!wp_next_scheduled('agenticcart_verify_license_cron')) {
            wp_schedule_event(time(), 'daily', 'agenticcart_verify_license_cron');
        }

        if (get_option('agenticcart_retry_queue', array())
            && !wp_next_scheduled('agenticcart_retry_sync')) {
            wp_schedule_single_event(time() + 60, 'agenticcart_retry_sync');
        }
    }

    /**
     * Clear the license verification cron job
     */
    public function clear_license_cron() {
        $cron_hooks = array(
            'agenticcart_verify_license_cron',
            'agenticcart_retry_sync',
            'agenticcart_run_background_sync',
            'agenticcart_writeback_cron',
        );

        foreach ($cron_hooks as $hook) {
            while (($timestamp = wp_next_scheduled($hook)) !== false) {
                wp_unschedule_event($timestamp, $hook);
            }
        }

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('agenticcart_run_background_sync', array(), 'agenticcart');
        }
    }

    /**
     * Add precise, editable disclosure text to WordPress's Privacy Policy guide.
     */
    public function add_privacy_policy_content() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $service_link = '<a href="https://agenticcart.ai" rel="external noopener noreferrer" target="_blank">agenticcart.ai</a>';
        $privacy_link = '<a href="https://agenticcart.ai/privacy" rel="external noopener noreferrer" target="_blank">AgenticCart Privacy Policy</a>';
        $policy_text = '<p>' . sprintf(
            /* translators: %s: AgenticCart website link. */
            esc_html__('When a store administrator deliberately connects this WooCommerce store to %s, the plugin sends the site URL and domain, WordPress, WooCommerce and plugin versions, and the store profile. The profile can include the shop name, public shop URL, currency, measurement units, country, business address, city, postal code, and public terms, privacy and returns URLs.', 'agenticcart-core'),
            wp_kses_post($service_link)
        ) . '</p>';
        $policy_text .= '<p>' . esc_html__('After connection, the plugin sends a preview of up to 24 published products and, when synchronization runs, catalog data including product and variation IDs, titles, descriptions, prices, SKUs, stock, images, categories and attributes. When a shopper uses an AgenticCart storefront action, the plugin sends a pseudonymous storefront session identifier, the product involved and the requested action for authorization and event recording. It does not send the shopper name, email, postal address or payment details.', 'agenticcart-core') . '</p>';
        $policy_text .= '<p>' . esc_html__('For orders checked out from an AgenticCart cart, or that WooCommerce order attribution traces to an AI assistant, the plugin reports the order ID and number, status, currency, totals, refunded amount, line items, order date, a hash of the checkout ticket, and the attribution source type, UTM source and medium and the referrer host name, so the store owner can see revenue per AI assistant. It does not send the customer name, email, postal address, phone number or payment details, and it does not report other orders.', 'agenticcart-core') . '</p>';
        $policy_text .= '<p>' . sprintf(
            /* translators: %s: AgenticCart privacy-policy link. */
            esc_html__('For logged-in shoppers, wishlist product IDs are stored in WordPress user metadata. Guest wishlist IDs are stored in the WooCommerce session. Short-lived HMAC fingerprints of a source IP address and storefront stream key are stored locally for abuse prevention; the raw values are not stored by the limiter. WordPress privacy export and erasure requests include the logged-in wishlist. Data already held by the hosted service is managed in the AgenticCart dashboard. See the %s for service-side retention and deletion details.', 'agenticcart-core'),
            wp_kses_post($privacy_link)
        ) . '</p>';

        wp_add_privacy_policy_content(
            __('AgenticCart', 'agenticcart-core'),
            wp_kses_post($policy_text)
        );
    }

    /**
     * Register AgenticCart with the WordPress personal-data exporter.
     */
    public function register_personal_data_exporter($exporters) {
        $exporters['agenticcart-core'] = array(
            'exporter_friendly_name' => __('AgenticCart', 'agenticcart-core'),
            'callback' => array($this, 'export_personal_data'),
        );

        return $exporters;
    }

    /**
     * Export the wishlist saved for a registered WordPress user.
     */
    public function export_personal_data($email_address, $page = 1) {
        $data = array();
        $user = get_user_by('email', sanitize_email($email_address));
        if (!$user || (int) $page > 1) {
            return array('data' => $data, 'done' => true);
        }

        $wishlist = get_user_meta($user->ID, 'agenticcart_wishlist', true);
        if (is_array($wishlist) && !empty($wishlist)) {
            $product_ids = array_values(array_filter(array_map('absint', $wishlist)));
            $data[] = array(
                'group_id' => 'agenticcart-core',
                'group_label' => __('AgenticCart', 'agenticcart-core'),
                'item_id' => 'agenticcart-wishlist-' . (int) $user->ID,
                'data' => array(
                    array(
                        'name' => __('Wishlist product IDs', 'agenticcart-core'),
                        'value' => implode(', ', $product_ids),
                    ),
                ),
            );
        }

        return array('data' => $data, 'done' => true);
    }

    /**
     * Erase the wishlist saved for a registered WordPress user.
     */
    public function register_personal_data_eraser($erasers) {
        $erasers['agenticcart-core'] = array(
            'eraser_friendly_name' => __('AgenticCart', 'agenticcart-core'),
            'callback' => array($this, 'erase_personal_data'),
        );

        return $erasers;
    }

    /**
     * Handle one WordPress personal-data erasure request.
     */
    public function erase_personal_data($email_address, $page = 1) {
        $removed = false;
        $retained = false;
        $messages = array();
        $user = get_user_by('email', sanitize_email($email_address));
        if ($user && (int) $page <= 1 && metadata_exists('user', $user->ID, 'agenticcart_wishlist')) {
            $removed = delete_user_meta($user->ID, 'agenticcart_wishlist');
            $retained = !$removed;
            if ($retained) {
                $messages[] = __('The AgenticCart wishlist could not be removed.', 'agenticcart-core');
            }
        }

        return array(
            'items_removed' => (bool) $removed,
            'items_retained' => $retained,
            'messages' => $messages,
            'done' => true,
        );
    }

    /**
     * Cron job to verify license periodically
     */
    public function cron_verify_license() {
        $api_key = get_option('agenticcart_api_key', '');

        if (empty($api_key)) {
            return;
        }

        // Perform verification
        $result = self::verify_api_key($api_key);

        if ($result['success'] && $result['valid']) {
            update_option('agenticcart_license_status', 'valid');
            update_option('agenticcart_license_data', $result['data']);
            update_option('agenticcart_last_verified', current_time('mysql'));
            delete_option('agenticcart_last_verification_error');
        } else {
            // Store error but don't immediately invalidate (grace period)
            update_option('agenticcart_last_verification_error', array(
                'error' => isset($result['error']) ? $result['error'] : 'Unknown error',
                'timestamp' => current_time('mysql')
            ));
        }
    }

    /**
     * Initialize the plugin
     */
    public function init() {
        // Check if WooCommerce is active
        if (!$this->is_woocommerce_active()) {
            add_action('admin_notices', array($this, 'woocommerce_missing_notice'));
            return;
        }

        // Register the sync worker in every request context. Action Scheduler
        // and WP-Cron do not necessarily execute inside wp-admin, so this cannot
        // live in the admin-only controller.
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-background-sync.php';
        add_action(
            AgenticCart_Background_Sync::ACTION_HOOK,
            array('AgenticCart_Background_Sync', 'execute_sync')
        );

        // Load admin UI (only in admin context)
        if (is_admin()) {
            require_once AGENTICCART_PLUGIN_DIR . 'core/plugin.php';
        }

        // Real-time product sync hooks. Per-product WooCommerce events (save,
        // trash, delete, unpublish, stock change) push a delta to
        // /api/products/raw-sync.php with sync_mode='realtime', debounced onto
        // 'shutdown'. Without these the catalog only ever updates when a human
        // presses "Sync now", so the storefront quotes stale prices and keeps
        // recommending deleted products.
        //
        // The class no-ops unless the store is connected and licensed, so
        // loading it unconditionally is safe.
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-product-hooks.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-storefront-actions.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-cart-handoff.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-widget.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/storefront/class-agentic-order-reporter.php';
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-writeback.php';

        new AgenticCart_Storefront_Actions();
        // One-click checkout of a whole AgenticCart chat cart (?agenticcart_checkout=<ticket>).
        new AgenticCart_Cart_Handoff();
        // The shopping assistant on the shop's own pages (switch in the plugin settings).
        new AgenticCart_Widget();
        // Orders the AgenticCart storefront or an AI assistant brought in (no personal data).
        new AgenticCart_Order_Reporter();
        // Product data the merchant approved in AgenticCart, written into empty fields (since 2.8.0).
        new AgenticCart_Writeback();

        // Plugin is ready
        do_action('agenticcart_core_loaded');
    }

    /**
     * Check if WooCommerce is active
     */
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }

    /**
     * WooCommerce missing notice
     */
    public function woocommerce_missing_notice() {
        ?>
        <div class="error">
            <p><?php esc_html_e('AgenticCart needs WooCommerce to be installed and active.', 'agenticcart-core'); ?></p>
        </div>
        <?php
    }

    /**
     * Get plugin configuration
     *
     * @return array Plugin configuration
     */
    public static function get_config() {
        static $config = null;

        $default_config = array(
            'api' => array(
                'base_url' => 'https://agenticcart.ai',
                'ssl_verify' => true,
                'timeout' => 15,
            ),
            'debug' => array(
                'enabled' => false,
                'log_requests' => false,
                'log_responses' => false,
            ),
        );

        if ($config === null) {
            $config_file = AGENTICCART_PLUGIN_DIR . 'config.php';
            if (file_exists($config_file)) {
                $file_config = require $config_file;
                $config = is_array($file_config) ? array_replace_recursive($default_config, $file_config) : $default_config;
            } else {
                $config = $default_config;
            }
        }

        return $config;
    }

    /**
     * Build a URL to the AgenticCart web app / dashboard using the configured
     * API base URL — so a non-production connector links to the right host
     * instead of hardcoded production. Real merchants keep agenticcart.ai
     * (the default); a staging connector points at its configured base_url.
     *
     * @param string $path Path to append (e.g. '/onboarding?step=preview').
     * @return string
     */
    public static function app_url($path = '') {
        $config = self::get_config();
        $base = rtrim((string) ($config['api']['base_url'] ?? 'https://agenticcart.ai'), '/');
        $path = (string) $path;
        if ($path !== '' && strpos($path, '/') !== 0) {
            $path = '/' . $path;
        }
        return $base . $path;
    }

    /**
     * Get WooCommerce store settings for integration
     *
     * Collects currency, weight/dimension units, legal page URLs, and store identity
     * to be stored with the integration for proper ACP feed generation.
     *
     * @return array Store settings array
     */
    public static function get_woocommerce_store_settings() {
        // Cached for the request. send_products() calls this once per batch, and
        // the bulk processor runs every batch of a sync inside a single request -
        // so on a catalog that has no returns page, an uncached call costs eight
        // get_page_by_path() lookups plus two full-text page searches per batch.
        // None of these values can change while a request is running.
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $settings = array(
            // Store identity (required for ACP)
            'seller_name' => null,
            'seller_url' => null,

            // Units and currency
            'currency' => 'USD',
            'weight_unit' => 'kg',
            'dimension_unit' => 'cm',

            // Legal pages
            'tos_url' => null,
            'privacy_policy_url' => null,
            'return_policy_url' => null,
            'return_window_days' => null,

            // Location
            'shop_country' => null,
            'shop_address' => null,
            'shop_city' => null,
            'shop_postcode' => null,
        );

        // Get WordPress site name (seller_name for ACP)
        $site_name = get_bloginfo('name');
        if (!empty($site_name)) {
            $settings['seller_name'] = $site_name;
        }

        // Get home URL (seller_url for ACP)
        $home_url = home_url();
        if (!empty($home_url)) {
            $settings['seller_url'] = $home_url;
        }

        // Only collect WooCommerce settings if WooCommerce is active. Normalized
        // like every other path - this used to return raw, which meant the one
        // case that skips WooCommerce also skipped sanitizing.
        if (!class_exists('WooCommerce')) {
            $cached = self::normalize_store_settings($settings);
            return $cached;
        }

        // Currency (e.g., USD, EUR, GBP)
        $currency = get_option('woocommerce_currency', 'USD');
        if (!empty($currency)) {
            $settings['currency'] = strtoupper($currency);
        }

        // Weight unit (e.g., kg, g, lbs, oz)
        $weight_unit = get_option('woocommerce_weight_unit', 'kg');
        if (!empty($weight_unit)) {
            $settings['weight_unit'] = strtolower($weight_unit);
        }

        // Dimension unit (e.g., cm, m, mm, in, yd)
        $dimension_unit = get_option('woocommerce_dimension_unit', 'cm');
        if (!empty($dimension_unit)) {
            $settings['dimension_unit'] = strtolower($dimension_unit);
        }

        // Terms of Service / Terms and Conditions page
        $terms_page_id = wc_terms_and_conditions_page_id();
        if ($terms_page_id > 0) {
            $terms_url = get_permalink($terms_page_id);
            if ($terms_url) {
                $settings['tos_url'] = $terms_url;
            }
        }

        // Privacy Policy page (WordPress core function)
        $privacy_policy_url = get_privacy_policy_url();
        if (!empty($privacy_policy_url)) {
            $settings['privacy_policy_url'] = $privacy_policy_url;
        }

        // Try to find Return Policy page (WooCommerce doesn't have a dedicated setting)
        $return_policy_url = self::find_return_policy_page();
        if (!empty($return_policy_url)) {
            $settings['return_policy_url'] = $return_policy_url;
        }

        // Store location settings
        $default_country = get_option('woocommerce_default_country', '');
        if (!empty($default_country)) {
            // Format is "US:CA" for country:state, extract country
            $country_parts = explode(':', $default_country);
            $settings['shop_country'] = $country_parts[0];
        }

        $store_address = get_option('woocommerce_store_address', '');
        if (!empty($store_address)) {
            $settings['shop_address'] = $store_address;
        }

        $store_city = get_option('woocommerce_store_city', '');
        if (!empty($store_city)) {
            $settings['shop_city'] = $store_city;
        }

        $store_postcode = get_option('woocommerce_store_postcode', '');
        if (!empty($store_postcode)) {
            $settings['shop_postcode'] = $store_postcode;
        }

        // The countries the shop ships to (WooCommerce > Settings > General: selling and shipping locations),
        // preselected as the ChatGPT feed's target countries. "Sell to all countries" says nothing specific,
        // so a list longer than 60 countries is not sent.
        if (function_exists('WC') && WC() && isset(WC()->countries) && is_object(WC()->countries)) {
            $ship_to = WC()->countries->get_shipping_countries();
            if (is_array($ship_to) && !empty($ship_to) && count($ship_to) <= 60) {
                $settings['sell_countries'] = array_keys($ship_to);
            }
        }

        // The shop's shipping zones and their costs (TODO.md §134): AgenticCart proposes them as the shipping
        // settings in the merchant's Google Merchant Center, and writes them there only when the merchant confirms.
        $settings['shipping_zones'] = self::get_shipping_zones();

        $cached = self::normalize_store_settings($settings);
        return $cached;
    }

    /** The zones as they are now, in the shape that is sent (the store settings themselves are cached per request). */
    public static function fresh_shipping_zones() {
        return self::normalize_shipping_zones(self::get_shipping_zones());
    }

    /**
     * WooCommerce shipping zones in a plain shape: where each zone ships to and what its enabled methods cost.
     * Costs are sent as WooCommerce stores them (a number, or a formula such as "10 + 2 * [qty]"); the server
     * decides what it can turn into a Google shipping rate. Bounded: 30 zones, 10 methods each.
     *
     * @return array|null
     */
    private static function get_shipping_zones() {
        if (!class_exists('WC_Shipping_Zones') || !class_exists('WC_Shipping_Zone') || !function_exists('WC')) {
            return null;
        }
        $continents = (WC() && isset(WC()->countries) && is_object(WC()->countries)) ? WC()->countries->get_continents() : array();
        $zones = array();
        $raw = WC_Shipping_Zones::get_zones();
        // Zone 0 ("Locations not covered by your other zones") comes last, as WooCommerce matches it last.
        $rest = new WC_Shipping_Zone(0);
        $raw[] = array('id' => 0, 'zone_name' => $rest->get_zone_name(), 'zone_locations' => array(), 'shipping_methods' => $rest->get_shipping_methods(true));
        foreach (array_slice($raw, 0, 30) as $z) {
            $countries = array();
            $partial = false;
            foreach ((array) ($z['zone_locations'] ?? array()) as $loc) {
                $type = is_object($loc) ? (string) $loc->type : '';
                $code = is_object($loc) ? (string) $loc->code : '';
                if ('country' === $type) {
                    $countries[] = $code;
                } elseif ('continent' === $type && isset($continents[$code]['countries'])) {
                    $countries = array_merge($countries, (array) $continents[$code]['countries']);
                } elseif ('state' === $type) {
                    $countries[] = strtok($code, ':');
                    $partial = true;     // only part of that country
                } elseif ('postcode' === $type) {
                    $partial = true;
                }
            }
            $methods = array();
            foreach ((array) ($z['shipping_methods'] ?? array()) as $m) {
                if (!is_object($m) || 'yes' !== $m->enabled || count($methods) >= 10) {
                    continue;
                }
                $row = array('type' => (string) $m->id, 'title' => (string) $m->get_title());
                if ('flat_rate' === $m->id) {
                    $row['cost'] = (string) $m->get_option('cost');
                    $row['tax_status'] = (string) $m->get_option('tax_status');
                    // costs per shipping class make the rate depend on the cart: not one flat rate
                    foreach ((array) $m->instance_settings as $k => $v) {
                        if (0 === strpos((string) $k, 'class_cost_') && '' !== trim((string) $v)) {
                            $row['class_costs'] = true;
                            break;
                        }
                    }
                } elseif ('free_shipping' === $m->id) {
                    $row['requires'] = (string) $m->get_option('requires');
                    $row['min_amount'] = (string) $m->get_option('min_amount');
                }
                $methods[] = $row;
            }
            $zones[] = array(
                'id' => (int) ($z['id'] ?? $z['zone_id'] ?? 0),
                'name' => (string) ($z['zone_name'] ?? ''),
                'countries' => array_values(array_unique($countries)),
                'partial' => $partial,
                'rest' => 0 === (int) ($z['id'] ?? $z['zone_id'] ?? 0),
                'methods' => $methods,
            );
        }
        return array(
            'zones' => $zones,
            'prices_include_tax' => function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : null,
            'calc_taxes' => function_exists('wc_tax_enabled') ? wc_tax_enabled() : null,
        );
    }

    /**
     * Try to find a return policy page by checking common page slugs
     *
     * WooCommerce doesn't have a dedicated return policy setting,
     * so we check for pages with common return policy slugs.
     *
     * @return string|null Return policy URL if found, null otherwise
     */
    private static function find_return_policy_page() {
        // Common slugs for return policy pages
        $common_slugs = array(
            'returns',
            'return-policy',
            'refund-policy',
            'refunds',
            'shipping-returns',
            'shipping-and-returns',
            'returns-and-refunds',
            'return-and-refund-policy',
        );

        foreach ($common_slugs as $slug) {
            $page = get_page_by_path($slug);
            if ($page && $page->post_status === 'publish') {
                return get_permalink($page->ID);
            }
        }

        // Also check for pages with "return" or "refund" in the title
        $pages = get_posts(array(
            'post_type' => 'page',
            'post_status' => 'publish',
            'posts_per_page' => 5,
            's' => 'return policy',
            'orderby' => 'relevance',
        ));

        if (!empty($pages)) {
            // Return the first matching page
            return get_permalink($pages[0]->ID);
        }

        // Try searching for "refund"
        $refund_pages = get_posts(array(
            'post_type' => 'page',
            'post_status' => 'publish',
            'posts_per_page' => 5,
            's' => 'refund policy',
            'orderby' => 'relevance',
        ));

        if (!empty($refund_pages)) {
            return get_permalink($refund_pages[0]->ID);
        }

        return null;
    }

    /**
     * Verify API key with AgenticCart server
     *
     * @param string $api_key The API key to verify
     * @return array Verification result with success, valid, data, and error keys
     */
    public static function verify_api_key($api_key) {
        $api_key = trim((string)$api_key);
        if (empty($api_key)) {
            return array(
                'success' => false,
                'valid' => false,
                'error' => __('Enter your license key.', 'agenticcart-core')
            );
        }

        // Load config
        $config = self::get_config();
        $api_config = $config['api'];

        $api_base_url = rtrim((string) ($api_config['base_url'] ?? 'https://agenticcart.ai'), '/');

        // Get current site domain
        $site_url = get_site_url();
        $parsed_site_url = wp_parse_url($site_url);
        $domain = $parsed_site_url['host'] ?? '';

        // Collect integration data with version info (compact format)
        $version_data = array(
            'p' => AGENTICCART_VERSION,
            'wp' => get_bloginfo('version'),
            'wc' => defined('WC_VERSION') ? WC_VERSION : null
        );

        // Collect WooCommerce store settings
        $store_settings = self::get_woocommerce_store_settings();

        $integration_data = array(
            'type' => 'woocommerce',
            'name' => 'AgenticCart Core',
            'version' => wp_json_encode($version_data),
            'site_url' => $site_url,
            'settings' => $store_settings
        );

        // Build API endpoint URL
        $api_url = $api_base_url . '/api/license/verify.php';

        // Log request if debug is enabled
        if (!empty($config['debug']['log_requests'])) {
            self::debug_log("AgenticCart API Request: {$api_url}");
            // The key is fingerprinted, never excerpted. Fifteen leading characters
            // is enough of a credential to matter if a debug log is ever shared,
            // and a hash still tells you whether two runs used the same key -
            // which is the only thing this line was ever needed for.
            self::debug_log("AgenticCart Request Data: " . wp_json_encode(array(
                'license_key_fingerprint' => substr(hash('sha256', $api_key), 0, 12),
                'domain' => $domain,
                'integration' => $integration_data
            )));
        }

        // Prepare request
        $response = wp_remote_post($api_url, array(
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode(array(
                'license_key' => $api_key,
                'domain' => $domain,
                'integration' => $integration_data
            )),
            'timeout' => $api_config['timeout'],
            'sslverify' => $api_config['ssl_verify']
        ));

        // Check for errors
        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'valid' => false,
                'error' => sprintf(
                    /* translators: %s: connection error message. */
                    __('Connection error: %s', 'agenticcart-core'),
                    $response->get_error_message()
                )
            );
        }

        // Parse response
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        // Log response if debug is enabled
        if (!empty($config['debug']['log_responses'])) {
            self::debug_log("AgenticCart API Response: " . $body);
        }

        if (json_last_error() !== JSON_ERROR_NONE) {
            return array(
                'success' => false,
                'valid' => false,
                'error' => __('Invalid response from server', 'agenticcart-core')
            );
        }

        return self::normalize_license_verification_response($data);
    }

    /**
     * Check if license is valid using cached data with grace period fallback
     *
     * This method should be used for runtime license checks (e.g., before API calls)
     * to avoid unnecessary network requests and handle offline scenarios.
     *
     * @return array ['valid' => bool, 'source' => string, 'data' => array|null, 'warning' => string|null]
     */
    public static function is_license_valid() {
        $api_key = get_option('agenticcart_api_key', '');

        if (empty($api_key)) {
            return array(
                'valid' => false,
                'source' => 'missing',
                'data' => null,
                'warning' => null
            );
        }

        $license_status = get_option('agenticcart_license_status', '');
        $license_data = get_option('agenticcart_license_data', array());
        $last_verified = get_option('agenticcart_last_verified', '');
        $last_error = get_option('agenticcart_last_verification_error', array());

        // If never verified, return invalid
        if (empty($last_verified)) {
            return array(
                'valid' => false,
                'source' => 'never_verified',
                'data' => null,
                'warning' => __('Your license key has not been checked yet. Save it again under Settings.', 'agenticcart-core')
            );
        }

        $last_verified_time = strtotime($last_verified);
        if (false === $last_verified_time) {
            return array(
                'valid' => false,
                'source' => 'invalid_timestamp',
                'data' => null,
                'warning' => __('The last license check could not be read. Save your license key again under Settings.', 'agenticcart-core')
            );
        }

        $now = time();
        $time_since_verification = $now - $last_verified_time;

        // Check if within cache TTL (24 hours) - use cached data
        if ($license_status === 'valid' && $time_since_verification < self::LICENSE_CACHE_TTL) {
            return array(
                'valid' => true,
                'source' => 'cache',
                'data' => $license_data,
                'warning' => null
            );
        }

        // Check if within grace period (7 days) - use cached data with warning
        if ($license_status === 'valid' && $time_since_verification < self::LICENSE_GRACE_PERIOD) {
            $warning = null;

            // If there's a recent verification error, include it
            if (!empty($last_error)) {
                $warning = sprintf(
                    /* translators: %s: license verification error message. */
                    __('The last license check failed: %s. Your store keeps working for now.', 'agenticcart-core'),
                    $last_error['error']
                );
            } else {
                $days_since = floor($time_since_verification / 86400);
                $warning = sprintf(
                    /* translators: %d: number of days since the last license verification. */
                    __('Your license was last checked %d days ago. The next check runs on its own.', 'agenticcart-core'),
                    $days_since
                );
            }

            return array(
                'valid' => true,
                'source' => 'grace_period',
                'data' => $license_data,
                'warning' => $warning
            );
        }

        // Outside grace period - license is invalid
        return array(
            'valid' => false,
            'source' => 'expired',
            'data' => null,
            'warning' => __('Your license could not be checked for 7 days. Make sure your server can reach agenticcart.ai, then save the key again.', 'agenticcart-core')
        );
    }

    /**
     * Get license status for display purposes
     *
     * @return array Status information for UI display
     */
    public static function get_license_display_status() {
        $check = self::is_license_valid();
        $last_verified = get_option('agenticcart_last_verified', '');
        $last_error = get_option('agenticcart_last_verification_error', array());

        return array(
            'is_valid' => $check['valid'],
            'source' => $check['source'],
            'warning' => $check['warning'],
            'last_verified' => $last_verified,
            'last_error' => $last_error,
            'license_data' => $check['data']
        );
    }

    /**
     * Normalize remote license verification response to an allowlisted structure.
     *
     * @param mixed $data Decoded remote response.
     * @return array
     */
    private static function normalize_license_verification_response($data) {
        if (!is_array($data)) {
            return array(
                'success' => false,
                'valid' => false,
                'error' => __('Invalid response from server', 'agenticcart-core'),
                'data' => array(),
            );
        }

        $normalized = array(
            'success' => !empty($data['success']),
            'valid' => !empty($data['valid']),
            'error' => isset($data['error']) ? sanitize_text_field((string) $data['error']) : '',
            'data' => array(),
        );

        $remote_data = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();
        $allowed_keys = array(
            'status',
            'plan',
            'license_key',
            'license_id',
            'customer_id',
            'expires_at',
            'expires_on',
            'valid_until',
            'domain',
            'domains',
            'integration_id',
            'features',
            'limits',
        );

        foreach ($allowed_keys as $key) {
            if (!array_key_exists($key, $remote_data)) {
                continue;
            }

            $value = $remote_data[$key];

            if (is_string($value)) {
                $normalized['data'][$key] = sanitize_text_field($value);
            } elseif (is_scalar($value) || $value === null) {
                $normalized['data'][$key] = $value;
            } elseif (is_array($value)) {
                $normalized['data'][$key] = self::sanitize_recursive($value);
            }
        }

        return $normalized;
    }

    /**
     * Recursively sanitize arrays received from remote endpoints.
     *
     * @param mixed $value Remote value.
     * @return mixed
     */
    private static function sanitize_recursive($value) {
        if (is_array($value)) {
            $sanitized = array();
            foreach ($value as $key => $item) {
                $sanitized_key = is_string($key) ? sanitize_key($key) : $key;
                $sanitized[$sanitized_key] = self::sanitize_recursive($item);
            }

            return $sanitized;
        }

        if (is_string($value)) {
            return sanitize_text_field($value);
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return null;
    }

    /**
     * Normalize WooCommerce store settings before sending them to the remote API.
     *
     * @param array $settings Raw store settings.
     * @return array
     */
    private static function normalize_store_settings($settings) {
        $normalized = is_array($settings) ? $settings : array();

        $url_keys = array(
            'seller_url',
            'tos_url',
            'privacy_policy_url',
            'return_policy_url',
        );

        foreach ($url_keys as $key) {
            $normalized[$key] = !empty($normalized[$key]) ? esc_url_raw((string) $normalized[$key]) : null;
        }

        $text_keys = array(
            'seller_name',
            'shop_address',
            'shop_city',
            'shop_postcode',
        );

        foreach ($text_keys as $key) {
            $normalized[$key] = isset($normalized[$key]) && null !== $normalized[$key]
                ? sanitize_text_field((string) $normalized[$key])
                : null;
        }

        $allowed_currencies = function_exists('get_woocommerce_currencies')
            ? array_keys(get_woocommerce_currencies())
            : array();
        $allowed_weight_units = array('kg', 'g', 'lbs', 'oz');
        $allowed_dimension_units = array('m', 'cm', 'mm', 'in', 'yd');

        $currency = isset($normalized['currency']) ? strtoupper(sanitize_text_field((string) $normalized['currency'])) : 'USD';
        $weight_unit = isset($normalized['weight_unit']) ? strtolower(sanitize_text_field((string) $normalized['weight_unit'])) : 'kg';
        $dimension_unit = isset($normalized['dimension_unit']) ? strtolower(sanitize_text_field((string) $normalized['dimension_unit'])) : 'cm';
        $shop_country = isset($normalized['shop_country']) ? strtoupper(sanitize_text_field((string) $normalized['shop_country'])) : null;
        $return_window_days = isset($normalized['return_window_days']) ? absint($normalized['return_window_days']) : null;

        $normalized['currency'] = in_array($currency, $allowed_currencies, true) ? $currency : 'USD';
        $normalized['weight_unit'] = in_array($weight_unit, $allowed_weight_units, true) ? $weight_unit : 'kg';
        $normalized['dimension_unit'] = in_array($dimension_unit, $allowed_dimension_units, true) ? $dimension_unit : 'cm';
        $normalized['shop_country'] = preg_match('/^[A-Z]{2}$/', (string) $shop_country) ? $shop_country : null;

        $sell_countries = array();
        if (isset($normalized['sell_countries']) && is_array($normalized['sell_countries'])) {
            foreach ($normalized['sell_countries'] as $code) {
                $code = strtoupper(sanitize_text_field((string) $code));
                if (preg_match('/^[A-Z]{2}$/', $code) && !in_array($code, $sell_countries, true)) {
                    $sell_countries[] = $code;
                }
            }
        }
        $normalized['sell_countries'] = !empty($sell_countries) ? array_slice($sell_countries, 0, 60) : null;
        $normalized['return_window_days'] = null !== $return_window_days ? $return_window_days : null;
        $normalized['shipping_zones'] = self::normalize_shipping_zones($normalized['shipping_zones'] ?? null);

        return $normalized;
    }

    /** Only the shape get_shipping_zones() builds, every text sanitized; anything else becomes null. */
    private static function normalize_shipping_zones($in) {
        if (!is_array($in) || !isset($in['zones']) || !is_array($in['zones'])) {
            return null;
        }
        $types = array('flat_rate', 'free_shipping', 'local_pickup', 'pickup_location');
        $zones = array();
        foreach (array_slice($in['zones'], 0, 30) as $z) {
            if (!is_array($z)) {
                continue;
            }
            $countries = array();
            foreach ((array) ($z['countries'] ?? array()) as $c) {
                $c = strtoupper(sanitize_text_field((string) $c));
                if (preg_match('/^[A-Z]{2}$/', $c)) {
                    $countries[] = $c;
                }
            }
            $methods = array();
            foreach (array_slice((array) ($z['methods'] ?? array()), 0, 10) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $type = sanitize_key((string) ($m['type'] ?? ''));
                $row = array('type' => in_array($type, $types, true) ? $type : 'other', 'title' => mb_substr(sanitize_text_field((string) ($m['title'] ?? '')), 0, 80));
                foreach (array('cost', 'min_amount') as $k) {
                    if (isset($m[$k])) {
                        $row[$k] = mb_substr(sanitize_text_field((string) $m[$k]), 0, 80);
                    }
                }
                foreach (array('requires', 'tax_status') as $k) {
                    if (isset($m[$k])) {
                        $row[$k] = sanitize_key((string) $m[$k]);
                    }
                }
                if (!empty($m['class_costs'])) {
                    $row['class_costs'] = true;
                }
                $methods[] = $row;
            }
            $zones[] = array(
                'id' => absint($z['id'] ?? 0),
                'name' => mb_substr(sanitize_text_field((string) ($z['name'] ?? '')), 0, 80),
                'countries' => array_slice(array_values(array_unique($countries)), 0, 250),
                'partial' => !empty($z['partial']),
                'rest' => !empty($z['rest']),
                'methods' => $methods,
            );
        }
        return array(
            'zones' => $zones,
            'prices_include_tax' => isset($in['prices_include_tax']) ? (bool) $in['prices_include_tax'] : null,
            'calc_taxes' => isset($in['calc_taxes']) ? (bool) $in['calc_taxes'] : null,
        );
    }

    /**
     * Log debug messages when plugin debug logging is enabled.
     *
     * @param string $message Debug message.
     * @return void
     */
    public static function debug_log($message) {
        $config = self::get_config();
        if (!empty($config['debug']['enabled'])) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Centralized debug logging helper guarded by plugin config.
            error_log($message);
        }
    }
}

/**
 * Initialize AgenticCart Core
 */
function agenticcart_core() {
    return AgenticCart_Core::instance();
}

// Declare HPOS compatibility
add_action('before_woocommerce_init', function() {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

// Start the plugin
agenticcart_core();
