<?php
/**
 * AgenticCart_Writeback (since 2.8.0)
 *
 * Writes product data the merchant approved in the AgenticCart dashboard into this
 * store - and only where the product has no value yet:
 *
 *   attribute          Google's product facts (colour, material, pattern, size, gender,
 *                      age group) as GLOBAL attributes: the Google for WooCommerce plugin
 *                      can only map global attributes. Coded values (gender, age group)
 *                      are not shown on the product page.
 *   brand              the product_brand taxonomy (WooCommerce 9.6+), if the product has none
 *   seo_description    Yoast SEO or Rank Math meta description, if one of them is active
 *   short_description  the product's short description
 *
 * Title, description, GTIN, prices and images are never touched.
 *
 * Pull, never push: every 15 minutes (WP-Cron) and on "Apply now" the plugin asks
 * AgenticCart for approved values, writes them and reports each one back. WordPress
 * gets no inbound endpoint. The switch in Settings stops it at any time; an undo in
 * the dashboard reaches the shop the same way and only removes a value that is
 * still the one AgenticCart wrote.
 */

defined('ABSPATH') || exit;

class AgenticCart_Writeback {

    const CRON_HOOK = 'agenticcart_writeback_cron';
    const SCHEDULE = 'agenticcart_15min';
    const OPTION_ENABLED = 'agenticcart_writeback_enabled';
    const OPTION_LAST_RUN = 'agenticcart_writeback_last_run';
    const BATCH = 50;
    const MAX_BATCHES_PER_RUN = 4;
    const BRAND_TAXONOMY = 'product_brand';

    /** True while this class writes: the realtime sync hooks stay quiet meanwhile. */
    public static $applying = false;

    public function __construct() {
        add_filter('cron_schedules', array($this, 'schedules'));
        add_action(self::CRON_HOOK, array($this, 'run'));
        add_action('init', array($this, 'ensure_scheduled'));
        add_action('admin_post_agenticcart_writeback_now', array($this, 'run_now'));
    }

    public function schedules($schedules) {
        $schedules[self::SCHEDULE] = array(
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display' => __('Every 15 minutes (AgenticCart)', 'agenticcart-core'),
        );
        return $schedules;
    }

    /** The local switch (default on) and a connected store. */
    public static function is_enabled() {
        return get_option(self::OPTION_ENABLED, 'yes') === 'yes'
            && trim((string) get_option('agenticcart_integration_token', '')) !== '';
    }

    public function ensure_scheduled() {
        if (!self::is_enabled()) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            return;
        }
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON_HOOK);
        }
    }

    /** "Apply now" button in Settings. */
    public function run_now() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', 'agenticcart-core'));
        }
        check_admin_referer('agenticcart_writeback_now');
        $this->run();
        wp_safe_redirect(add_query_arg('agenticcart_writeback', 'done', wp_get_referer() ?: admin_url('admin.php?page=agenticcart-settings')));
        exit;
    }

    /**
     * Pull, write, acknowledge - a few batches per run.
     *
     * @return array<string,int> tally per result status
     */
    public function run() {
        $tally = array('applied' => 0, 'skipped' => 0, 'undone' => 0, 'failed' => 0);
        if (!self::is_enabled()) {
            return $tally;
        }
        require_once AGENTICCART_PLUGIN_DIR . 'classes/sync/class-agentic-api-client.php';
        $client = new AgenticCart_API_Client();
        for ($i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++) {
            $pull = $client->writeback_pull(self::BATCH);
            if (empty($pull['success']) || empty($pull['ops'])) {
                break;
            }
            $results = array();
            self::$applying = true;
            try {
                foreach ($pull['ops'] as $op) {
                    $result = $this->apply($op, !empty($pull['visible_attributes']));
                    $results[] = $result;
                    $tally[$result['status']] = ($tally[$result['status']] ?? 0) + 1;
                }
            } finally {
                self::$applying = false;
            }
            $client->writeback_ack($results);
            if (count($pull['ops']) < self::BATCH) {
                break;
            }
        }
        update_option(self::OPTION_LAST_RUN, array('time' => time(), 'tally' => $tally), false);
        return $tally;
    }

    /**
     * One value. Never throws: a broken product must not stop the batch.
     *
     * @param array $op {id, op, product_id, field, key, label, value, hidden, applied_name, previous_value}
     * @param bool  $visible new attributes visible on the product page
     * @return array{id:string,status:string,applied_name?:string,previous_value?:string,error?:string}
     */
    public function apply(array $op, $visible) {
        $id = isset($op['id']) ? (string) $op['id'] : '';
        try {
            $product = wc_get_product(absint($op['product_id'] ?? 0));
            if (!$product || $product->is_type('variation')) {
                return array('id' => $id, 'status' => ($op['op'] ?? '') === 'revert' ? 'undone' : 'failed', 'error' => 'product not found');
            }
            $value = trim((string) ($op['value'] ?? ''));
            if ($value === '') {
                return array('id' => $id, 'status' => 'failed', 'error' => 'empty value');
            }
            $revert = ($op['op'] ?? '') === 'revert';
            switch ((string) ($op['field'] ?? '')) {
                case 'attribute':
                    return $revert ? $this->revert_attribute($id, $product, $op, $value) : $this->set_attribute($id, $product, $op, $value, $visible);
                case 'brand':
                    return $revert ? $this->revert_brand($id, $product, $value) : $this->set_brand($id, $product, $value);
                case 'seo_description':
                    return $revert ? $this->revert_seo($id, $product, $op, $value) : $this->set_seo($id, $product, $value);
                case 'short_description':
                    return $revert ? $this->revert_short_description($id, $product, $op, $value) : $this->set_short_description($id, $product, $value);
            }
            return array('id' => $id, 'status' => 'failed', 'error' => 'unknown field');
        } catch (Throwable $e) {
            return array('id' => $id, 'status' => 'failed', 'error' => substr($e->getMessage(), 0, 300));
        }
    }

    // ------------------------------------------------------------ attributes

    private function set_attribute($id, WC_Product $product, array $op, $value, $visible) {
        $label = trim((string) ($op['label'] ?? '')) ?: (string) ($op['key'] ?? '');
        $key = (string) ($op['key'] ?? '');
        if ($this->find_product_attribute($product, $label, $key) !== null) {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'already set');
        }
        $taxonomy = $this->attribute_taxonomy($label, $key);
        if (is_wp_error($taxonomy)) {
            return array('id' => $id, 'status' => 'failed', 'error' => $taxonomy->get_error_message());
        }
        $term = term_exists($value, $taxonomy);
        if (!$term) {
            $term = wp_insert_term($value, $taxonomy);
        }
        if (is_wp_error($term)) {
            return array('id' => $id, 'status' => 'failed', 'error' => $term->get_error_message());
        }
        $term_id = (int) (is_array($term) ? $term['term_id'] : $term);

        $attributes = $product->get_attributes();
        $attribute = new WC_Product_Attribute();
        $attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy));
        $attribute->set_name($taxonomy);
        $attribute->set_options(array($term_id));
        $attribute->set_position(count($attributes));
        $attribute->set_visible($visible && empty($op['hidden']));
        $attribute->set_variation(false);
        $attributes[$taxonomy] = $attribute;
        $product->set_attributes($attributes);
        $product->save();
        // The slug ("material"), not the label: that is the name the catalog sync sends
        // back (AgenticCart_Bulk_Processor), which AgenticCart's loop guard compares.
        return array('id' => $id, 'status' => 'applied', 'applied_name' => wc_attribute_taxonomy_slug($taxonomy), 'previous_value' => '');
    }

    private function revert_attribute($id, WC_Product $product, array $op, $value) {
        $label = trim((string) ($op['applied_name'] ?? '')) ?: trim((string) ($op['label'] ?? ''));
        $name = $this->find_product_attribute($product, $label, (string) ($op['key'] ?? ''));
        if ($name === null) {
            return array('id' => $id, 'status' => 'undone', 'error' => 'already removed');
        }
        $attributes = $product->get_attributes();
        $attribute = $attributes[$name];
        $current = $attribute->is_taxonomy() ? wc_get_product_terms($product->get_id(), $attribute->get_name(), array('fields' => 'names')) : $attribute->get_options();
        if (count($current) !== 1 || strtolower(trim((string) $current[0])) !== strtolower($value)) {
            return array('id' => $id, 'status' => 'undone', 'error' => 'changed in the shop, left as is');
        }
        unset($attributes[$name]);
        $product->set_attributes($attributes);
        $product->save();
        if ($attribute->is_taxonomy()) {
            wp_remove_object_terms($product->get_id(), $attribute->get_options(), $attribute->get_name());
        }
        return array('id' => $id, 'status' => 'undone');
    }

    /** Key of the product attribute that already covers this fact, or null. */
    private function find_product_attribute(WC_Product $product, $label, $key) {
        $wanted = array_filter(array(strtolower($label), strtolower($key), sanitize_title($label), sanitize_title($key)));
        foreach ($product->get_attributes() as $name => $attribute) {
            $names = array(strtolower($attribute->get_name()), sanitize_title($attribute->get_name()));
            if ($attribute->is_taxonomy()) {
                $names[] = strtolower(wc_attribute_label($attribute->get_name()));
                $names[] = wc_attribute_taxonomy_slug($attribute->get_name());
            }
            if (array_intersect($wanted, $names)) {
                return $name;
            }
        }
        return null;
    }

    /** The global attribute (pa_*) for this fact: an existing one with the same name, else a new one. */
    private function attribute_taxonomy($label, $key) {
        $candidates = array(strtolower($label), strtolower($key), wc_sanitize_taxonomy_name($label), wc_sanitize_taxonomy_name($key));
        foreach (wc_get_attribute_taxonomies() as $tax) {
            if (array_intersect($candidates, array(strtolower($tax->attribute_label), strtolower($tax->attribute_name)))) {
                return wc_attribute_taxonomy_name($tax->attribute_name);
            }
        }
        $slug = substr(wc_sanitize_taxonomy_name($label), 0, 28);
        if ($slug === '' || wc_check_if_attribute_name_is_reserved($slug)) {
            $slug = substr(wc_sanitize_taxonomy_name($key), 0, 28);
        }
        // A new attribute is a column heading on the product page: start it with a capital
        // where the script has one ("material" -> "Material"); other scripts stay as they are.
        $name = function_exists('mb_substr') ? mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) : ucfirst($label);
        $created = wc_create_attribute(array('name' => $name, 'slug' => $slug, 'type' => 'select', 'has_archives' => false));
        if (is_wp_error($created)) {
            return $created;
        }
        $taxonomy = wc_attribute_taxonomy_name($slug);
        // A new attribute's taxonomy is registered on the next request; this one needs it now.
        if (!taxonomy_exists($taxonomy)) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied the way WooCommerce registers attribute taxonomies.
            register_taxonomy($taxonomy, apply_filters('woocommerce_taxonomy_objects_' . $taxonomy, array('product')), array(
                'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false,
            ));
        }
        return $taxonomy;
    }

    // ----------------------------------------------------------------- brand

    private function set_brand($id, WC_Product $product, $value) {
        if (!taxonomy_exists(self::BRAND_TAXONOMY)) {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'no brand taxonomy (WooCommerce 9.6+)');
        }
        if (wp_get_object_terms($product->get_id(), self::BRAND_TAXONOMY, array('fields' => 'ids'))) {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'already set');
        }
        $term = term_exists($value, self::BRAND_TAXONOMY) ?: wp_insert_term($value, self::BRAND_TAXONOMY);
        if (is_wp_error($term)) {
            return array('id' => $id, 'status' => 'failed', 'error' => $term->get_error_message());
        }
        wp_set_object_terms($product->get_id(), array((int) (is_array($term) ? $term['term_id'] : $term)), self::BRAND_TAXONOMY);
        return array('id' => $id, 'status' => 'applied', 'applied_name' => $value, 'previous_value' => '');
    }

    private function revert_brand($id, WC_Product $product, $value) {
        if (!taxonomy_exists(self::BRAND_TAXONOMY)) {
            return array('id' => $id, 'status' => 'undone');
        }
        $names = wp_get_object_terms($product->get_id(), self::BRAND_TAXONOMY, array('fields' => 'names'));
        if (count($names) !== 1 || strtolower($names[0]) !== strtolower($value)) {
            return array('id' => $id, 'status' => 'undone', 'error' => 'changed in the shop, left as is');
        }
        wp_set_object_terms($product->get_id(), array(), self::BRAND_TAXONOMY);
        return array('id' => $id, 'status' => 'undone');
    }

    // ------------------------------------------------------------ SEO / text

    /** Meta key of the active SEO plugin, or ''. */
    private function seo_meta_key() {
        if (defined('WPSEO_VERSION')) {
            return '_yoast_wpseo_metadesc';
        }
        if (class_exists('RankMath')) {
            return 'rank_math_description';
        }
        return '';
    }

    private function set_seo($id, WC_Product $product, $value) {
        $meta = $this->seo_meta_key();
        if ($meta === '') {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'no SEO plugin (Yoast SEO or Rank Math)');
        }
        if (trim((string) get_post_meta($product->get_id(), $meta, true)) !== '') {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'already set');
        }
        update_post_meta($product->get_id(), $meta, sanitize_text_field($value));
        return array('id' => $id, 'status' => 'applied', 'applied_name' => $meta, 'previous_value' => '');
    }

    private function revert_seo($id, WC_Product $product, array $op, $value) {
        $meta = trim((string) ($op['applied_name'] ?? '')) ?: $this->seo_meta_key();
        if ($meta === '' || trim((string) get_post_meta($product->get_id(), $meta, true)) !== $value) {
            return array('id' => $id, 'status' => 'undone', 'error' => 'changed in the shop, left as is');
        }
        $previous = (string) ($op['previous_value'] ?? '');
        if ($previous === '') {
            delete_post_meta($product->get_id(), $meta);
        } else {
            update_post_meta($product->get_id(), $meta, $previous);
        }
        return array('id' => $id, 'status' => 'undone');
    }

    private function set_short_description($id, WC_Product $product, $value) {
        if (trim(wp_strip_all_tags((string) $product->get_short_description())) !== '') {
            return array('id' => $id, 'status' => 'skipped', 'error' => 'already set');
        }
        $product->set_short_description(wp_kses_post($value));
        $product->save();
        return array('id' => $id, 'status' => 'applied', 'applied_name' => 'short_description', 'previous_value' => '');
    }

    private function revert_short_description($id, WC_Product $product, array $op, $value) {
        if (trim(wp_strip_all_tags((string) $product->get_short_description())) !== trim(wp_strip_all_tags($value))) {
            return array('id' => $id, 'status' => 'undone', 'error' => 'changed in the shop, left as is');
        }
        $product->set_short_description(wp_kses_post((string) ($op['previous_value'] ?? '')));
        $product->save();
        return array('id' => $id, 'status' => 'undone');
    }
}
