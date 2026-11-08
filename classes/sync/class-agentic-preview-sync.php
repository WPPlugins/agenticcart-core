<?php
/**
 * Preview sample sync helper.
 *
 * Builds and sends a small WooCommerce product sample after the plugin
 * has been paired with AgenticCart.
 *
 * @package AgenticCart
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Preview_Sync {

    /**
     * Maximum number of preview products to send.
     */
    const SAMPLE_SIZE = 24;

    /**
     * Candidate pool size before scoring/selecting the final sample.
     */
    const CANDIDATE_POOL_SIZE = 72;

    /**
     * Build and send a preview sample.
     *
     * @return array
     */
    public function send_preview_sample() {
        $sync_dir = __DIR__;
        if (file_exists($sync_dir . '/class-agentic-api-client.php')) {
            require_once $sync_dir . '/class-agentic-api-client.php';
        }
        if (file_exists($sync_dir . '/class-agentic-bulk-processor.php')) {
            require_once $sync_dir . '/class-agentic-bulk-processor.php';
        }

        $agenticcart_api_client = new AgenticCart_API_Client();
        if (!$agenticcart_api_client->has_integration_token()) {
            return [
                'success' => false,
                'error' => __('Integration token not configured. Connect the store first.', 'agenticcart-core'),
            ];
        }

        $agenticcart_total_products = wp_count_posts('product');
        $agenticcart_total_estimate = isset($agenticcart_total_products->publish) ? max(0, (int) $agenticcart_total_products->publish) : 0;

        // Count product variations (WooCommerce stores them as product_variation post type)
        $agenticcart_total_variations = wp_count_posts('product_variation');
        $agenticcart_total_variants = isset($agenticcart_total_variations->publish) ? max(0, (int) $agenticcart_total_variations->publish) : 0;
        if ($agenticcart_total_estimate <= 0) {
            return [
                'success' => false,
                'error' => __('No published products are available for a preview sample.', 'agenticcart-core'),
            ];
        }

        $agenticcart_candidate_ids = get_posts([
            'post_type' => 'product',
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => self::CANDIDATE_POOL_SIZE,
            'orderby' => 'date',
            'order' => 'DESC',
            'no_found_rows' => true,
            'suppress_filters' => false,
        ]);

        $agenticcart_candidate_ids = array_values(array_unique(array_map('intval', is_array($agenticcart_candidate_ids) ? $agenticcart_candidate_ids : [])));
        if (empty($agenticcart_candidate_ids)) {
            return [
                'success' => false,
                'error' => __('No published products are available for a preview sample.', 'agenticcart-core'),
            ];
        }

        $agenticcart_bulk_processor = new AgenticCart_Bulk_Processor();
        $agenticcart_bulk_processor->bulk_load_chunk_data($agenticcart_candidate_ids);

        $agenticcart_scored_products = [];
        foreach ($agenticcart_candidate_ids as $agenticcart_product_id) {
            $agenticcart_payload = $agenticcart_bulk_processor->build_product_payload($agenticcart_product_id);
            if (!is_array($agenticcart_payload) || empty($agenticcart_payload['name'])) {
                continue;
            }

            $agenticcart_score = 0;
            if (!empty($agenticcart_payload['images'])) {
                $agenticcart_score += 4;
            }
            if ((string) ($agenticcart_payload['price'] ?? '') !== '') {
                $agenticcart_score += 3;
            }
            if (!empty($agenticcart_payload['in_stock'])) {
                $agenticcart_score += 2;
            }
            if (!empty($agenticcart_payload['categories'])) {
                $agenticcart_score += 1;
            }
            if ((string) ($agenticcart_payload['type'] ?? 'simple') === 'simple') {
                $agenticcart_score += 1;
            }

            $agenticcart_scored_products[] = [
                'score' => $agenticcart_score,
                'product_id' => $agenticcart_product_id,
                'payload' => $agenticcart_payload,
            ];
        }

        if (empty($agenticcart_scored_products)) {
            return [
                'success' => false,
                'error' => __('Could not build a usable preview sample from this catalog.', 'agenticcart-core'),
            ];
        }

        usort($agenticcart_scored_products, static function ($agenticcart_left, $agenticcart_right) {
            if (($agenticcart_left['score'] ?? 0) === ($agenticcart_right['score'] ?? 0)) {
                return (int) ($agenticcart_right['product_id'] ?? 0) <=> (int) ($agenticcart_left['product_id'] ?? 0);
            }

            return (int) ($agenticcart_right['score'] ?? 0) <=> (int) ($agenticcart_left['score'] ?? 0);
        });

        $agenticcart_preview_products = [];
        foreach (array_slice($agenticcart_scored_products, 0, self::SAMPLE_SIZE) as $agenticcart_item) {
            $agenticcart_payload = is_array($agenticcart_item['payload'] ?? null) ? $agenticcart_item['payload'] : [];
            $agenticcart_product_id = (int) ($agenticcart_item['product_id'] ?? 0);
            if ($agenticcart_product_id <= 0 || empty($agenticcart_payload)) {
                continue;
            }

            $agenticcart_preview_products[] = [
                'external_product_id' => (string) $agenticcart_product_id,
                'raw_product' => $agenticcart_payload,
                'product_type' => sanitize_key((string) ($agenticcart_payload['type'] ?? 'simple')),
            ];
        }

        if (empty($agenticcart_preview_products)) {
            return [
                'success' => false,
                'error' => __('Could not build a usable preview sample from this catalog.', 'agenticcart-core'),
            ];
        }

        return $agenticcart_api_client->sync_preview_products($agenticcart_preview_products, $agenticcart_total_estimate, $agenticcart_total_variants);
    }
}
