<?php
/**
 * High-Performance Bulk Product Processor
 *
 * Optimized for 200+ products/second by:
 * - Bulk loading product data via direct SQL
 * - Pre-fetching all meta, categories, tags in single queries
 * - Non-blocking API batch sends
 *
 * @package AgenticCart
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Bulk_Processor {

    /**
     * Products to process per chunk (memory management)
     * Configurable via config.php, defaults to 200
     * Safe for 99% of WordPress sites (128MB+ memory)
     */
    private $chunk_size = 200;

    /**
     * Products per API batch
     * Configurable via config.php, defaults to 200
     * Reduces HTTP round-trips for better throughput
     */
    private $batch_size = 200;

    /**
     * Database chunk size hint (passed to API for internal chunking)
     * Configurable via config.php, defaults to 100
     * Larger chunks = fewer RPC calls to Supabase
     */
    private $db_chunk_size = 100;

    /**
     * Cached data for current chunk
     */
    private $product_meta = [];
    private $product_posts = [];
    private $product_categories = [];
    private $product_tags = [];
    private $product_brands = [];
    private $product_shipping_classes = [];
    private $product_visibility_terms = [];
    private $product_types = [];
    private $product_attributes = [];
    private $product_images = [];
    private $variations_data = [];
    private $attachment_urls = [];

    /**
     * Whether debug logging is enabled.
     *
     * @var bool
     */
    private $debug_enabled = false;

    /**
     * Constructor - load configurable settings
     */
    public function __construct() {
        $config = AgenticCart_Core::get_config();
        $this->debug_enabled = ! empty( $config['debug']['enabled'] );

        if (isset($config['sync']['batch_size'])) {
            $this->batch_size = (int) $config['sync']['batch_size'];
        }
        if (isset($config['sync']['chunk_size'])) {
            $this->chunk_size = (int) $config['sync']['chunk_size'];
        }
        if (isset($config['sync']['db_chunk_size'])) {
            $this->db_chunk_size = (int) $config['sync']['db_chunk_size'];
        }
    }

    /**
     * Get the database chunk size hint for API requests
     */
    public function get_db_chunk_size() {
        return $this->db_chunk_size;
    }

    /**
     * Process all products with bulk optimization
     *
     * @param callable $progress_callback Called with progress updates
     * @param callable $batch_sender Called to send batch to API
     * @return array Results
     */
    public function process_all($progress_callback, $batch_sender) {
        global $wpdb;
        $sync_started_at = time();

        // Get all product IDs.
        //
        // Prepared even though both values are literals we control. It costs
        // nothing, and it means no reviewer has to work out whether a query built
        // from a string is safe - the table name is $wpdb->posts, a core property,
        // and everything else is a placeholder.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
        $product_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s ORDER BY ID ASC",
                'product',
                'publish'
            )
        );
        $product_ids = array_map('intval', $product_ids);

        $total = count($product_ids);
        $processed = 0;
        $total_synced = 0;
        $total_skipped = 0;
        $total_errors = 0;
        $errors_detail = [];
        $batch_num = 0;
        $plan_limit_reached = false;
        $plan_limit_error = '';
        $sync_refused = false;

        // Log start
        $this->log_debug(
            sprintf(
                '[AgenticCart Sync] START - Total products: %d | Memory limit: %s | Initial memory: %s',
                $total,
                ini_get('memory_limit'),
                size_format(memory_get_usage(true))
            )
        );

        // Process in chunks
        $chunks = array_chunk($product_ids, $this->chunk_size);

        foreach ($chunks as $chunk_ids) {
            // Bulk load all data for this chunk
            $this->bulk_load_chunk_data($chunk_ids);

            // Build payloads
            $buffer = [];
            foreach ($chunk_ids as $product_id) {
                $payload = $this->build_product_payload($product_id);

                if ($payload) {
                    $buffer[] = [
                        'external_product_id' => (string) $product_id,
                        'raw_product' => $payload,
                        'product_type' => $payload['type'] ?? 'simple'
                    ];
                }

                // Send batch when full
                if (count($buffer) >= $this->batch_size) {
                    $batch_num++;
                    $batch_start = microtime(true);

                    $this->log_debug(
                        sprintf(
                            '[AgenticCart Sync] Sending batch %d (%d products) | Memory: %s',
                            $batch_num,
                            count($buffer),
                            size_format(memory_get_usage(true))
                        )
                    );

                    // Regular batch, not final
                    $result = $batch_sender($buffer, false);
                    $batch_time = microtime(true) - $batch_start;

                    $this->log_debug(
                        sprintf(
                            '[AgenticCart Sync] Batch %d complete in %.2fs | Synced: %d, Skipped: %d, Errors: %d',
                            $batch_num,
                            $batch_time,
                            $result['synced'] ?? 0,
                            $result['skipped'] ?? 0,
                            $result['errors'] ?? 0
                        )
                    );

                    $total_synced += $result['synced'] ?? 0;
                    $total_skipped += $result['skipped'] ?? 0;
                    $total_errors += $result['errors'] ?? 0;

                    if (!empty($result['errors_detail'])) {
                        $errors_detail = array_merge($errors_detail, array_slice($result['errors_detail'], 0, 5));
                    }

                    // This site isn't the store: nothing more to send, not even the finish.
                    if (!empty($result['stop_sync'])) {
                        $sync_refused = true;
                        $buffer = [];
                        unset($result);
                        gc_collect_cycles();
                        break 2; // exit both foreach loops
                    }

                    // Plan limit hit on the server: stop pushing more batches.
                    // Every subsequent batch would be rejected with the same
                    // 402 — no point wasting bandwidth or inflating the error
                    // counter. We still send a final sync_complete=true signal
                    // below so the server finalizes feed generation for the
                    // products that did land.
                    if (!empty($result['plan_limit_reached'])) {
                        $plan_limit_reached = true;
                        $plan_limit_error = isset($result['plan_limit_error'])
                            ? (string) $result['plan_limit_error']
                            : '';
                        $buffer = [];
                        unset($result);
                        gc_collect_cycles();
                        break 2; // exit both foreach loops
                    }

                    // Release memory after each batch
                    $buffer = [];
                    unset($result);
                    gc_collect_cycles();
                }

                $processed++;

                // Report progress every 100 products, and always on the last one.
                //
                // Was every 500 with no final flush, which meant any catalog under
                // 500 products reported nothing at all: the admin sat at 0% and
                // "0 / 15" for the whole run and still showed 0 when it finished.
                // Larger catalogs ended on the last multiple of 500, so 1,200
                // products finished reading "1,000 processed". Measured on the
                // staging store on 2026-08-10: 15 of 15 synced, progress said 0.
                //
                // 100 keeps the write volume sane - a 42,000-product catalog costs
                // 420 writes to a non-autoloaded option spread over minutes.
                if ($processed % 100 === 0 || $processed === $total) {
                    $memory_current = memory_get_usage(true);
                    $memory_peak = memory_get_peak_usage(true);

                    // Log memory usage to WP error log
                        $this->log_debug(
                            sprintf(
                                '[AgenticCart Sync] Processed: %d/%d | Memory: %s / Peak: %s | Speed: %.1f/sec',
                                $processed,
                                $total,
                                size_format($memory_current),
                                size_format($memory_peak),
                                $processed / max( 1, time() - $sync_started_at )
                            )
                        );

                    $progress_callback([
                        'processed' => $processed,
                        'synced' => $total_synced,
                        'skipped' => $total_skipped,
                        'errors' => $total_errors,
                        'current_batch' => $batch_num,
                        'last_product_id' => $product_id,
                        'errors_detail' => array_slice($errors_detail, -10),
                    ]);
                }
            }

            // Clear chunk cache
            $this->clear_cache();
        }

        // Send remaining products (final partial batch) OR signal sync complete.
        // Skip the partial buffer when the plan limit has been reached — those
        // products would also be rejected. In that case we still fire an empty
        // sync_complete=true signal so the server finalizes feed generation
        // for everything that landed before the cap.
        if ($sync_refused) {
            $this->log_debug('[AgenticCart Sync] Refused: another WordPress installation owns this store');
        } else if (!$plan_limit_reached && !empty($buffer)) {
            $batch_num++;
            $batch_start = microtime(true);

            $this->log_debug(
                sprintf(
                    '[AgenticCart Sync] Sending final batch %d (%d products) | Memory: %s',
                    $batch_num,
                    count($buffer),
                    size_format(memory_get_usage(true))
                )
            );

            // Final batch - pass true to trigger feed generation
            $result = $batch_sender($buffer, true);
            $batch_time = microtime(true) - $batch_start;

            $this->log_debug(
                sprintf(
                    '[AgenticCart Sync] Final batch %d complete in %.2fs | Synced: %d, Skipped: %d, Errors: %d',
                    $batch_num,
                    $batch_time,
                    $result['synced'] ?? 0,
                    $result['skipped'] ?? 0,
                    $result['errors'] ?? 0
                )
            );

            $total_synced += $result['synced'] ?? 0;
            $total_skipped += $result['skipped'] ?? 0;
            $total_errors += $result['errors'] ?? 0;

            if (!empty($result['errors_detail'])) {
                $errors_detail = array_merge($errors_detail, array_slice($result['errors_detail'], 0, 5));
            }

            if (!empty($result['plan_limit_reached'])) {
                $plan_limit_reached = true;
                $plan_limit_error = isset($result['plan_limit_error'])
                    ? (string) $result['plan_limit_error']
                    : '';
            }
        } else if ($batch_num > 0) {
            // No remaining buffer but we did send batches - send empty final signal
            // This handles the case where total products is exactly divisible by batch size
            // AND the case where we broke out early on a plan-limit hit.
            $this->log_debug(
                $plan_limit_reached
                    ? '[AgenticCart Sync] Sending sync_complete signal (plan limit reached — finalizing feed for synced products)'
                    : '[AgenticCart Sync] Sending sync_complete signal (no remaining products)'
            );
            $result = $batch_sender([], true);

            if (!empty($result['errors'])) {
                $total_errors += $result['errors'];
            }
            if (!empty($result['errors_detail'])) {
                $errors_detail = array_merge($errors_detail, array_slice($result['errors_detail'], 0, 5));
            }
        }

        // Log completion
        $this->log_debug(
            sprintf(
                '[AgenticCart Sync] COMPLETE - Synced: %d, Skipped: %d, Errors: %d | Batches: %d | Peak memory: %s',
                $total_synced,
                $total_skipped,
                $total_errors,
                $batch_num,
                size_format(memory_get_peak_usage(true))
            )
        );

        return [
            'total' => $total,
            'processed' => $processed,
            'synced' => $total_synced,
            'skipped' => $total_skipped,
            'errors' => $total_errors,
            'errors_detail' => array_slice($errors_detail, -20),
            'batches' => $batch_num,
            'plan_limit_reached' => $plan_limit_reached,
            'plan_limit_error' => $plan_limit_error,
        ];
    }

    /**
     * Bulk load all data for a chunk of products
     * Public so external callers can load a single product's data. The old
     * realtime-hooks class used this; kept public in case future sync paths
     * need it too.
     *
     * @param array $product_ids Array of product IDs to load
     */
    public function bulk_load_chunk_data($product_ids) {
        global $wpdb;

        if (empty($product_ids)) return;

        // Ensure all IDs are positive integers before SQL interpolation
        $product_ids = array_map('absint', $product_ids);
        $product_ids = array_filter($product_ids);
        if (empty($product_ids)) return;

        $ids_placeholder = implode(',', array_fill(0, count($product_ids), '%d'));

        // 0. Bulk load post data
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
        $posts = $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT ID, post_title, post_content, post_excerpt, post_password, post_name, post_date, post_modified, post_status
                FROM {$wpdb->posts}
                WHERE ID IN (" . implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) ) . ")
                ",
                ...$product_ids
            )
        );

        $this->product_posts = [];
        foreach ($posts as $post) {
            $this->product_posts[$post->ID] = $post;
        }

        // 1. Bulk load all post meta
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
        $meta_results = $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT post_id, meta_key, meta_value
                FROM {$wpdb->postmeta}
                WHERE post_id IN (" . implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) ) . ")
                ",
                ...$product_ids
            )
        );

        $this->product_meta = [];
        foreach ($meta_results as $row) {
            if (!isset($this->product_meta[$row->post_id])) {
                $this->product_meta[$row->post_id] = [];
            }
            $this->product_meta[$row->post_id][$row->meta_key] = $row->meta_value;
        }

        // 2. Bulk load common taxonomies in one query for better performance.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
        $taxonomy_results = $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT tr.object_id, t.term_id, t.name, t.slug, tt.taxonomy, tt.parent
                FROM {$wpdb->term_relationships} tr
                JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                WHERE tr.object_id IN (" . implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) ) . ")
                AND tt.taxonomy IN ('product_type', 'product_cat', 'product_tag', 'product_brand', 'product_shipping_class', 'product_visibility')
                ",
                ...$product_ids
            )
        );

        // Initialize taxonomy caches
        $this->product_categories = [];
        $this->product_tags = [];
        $this->product_brands = [];
        $this->product_shipping_classes = [];
        $this->product_visibility_terms = [];
        $this->product_types = [];

        // WooCommerce files every product without a category under its default
        // category ("Uncategorized", named in the site's language). It says
        // nothing about the product, so it is marked and AgenticCart leaves it out.
        $default_category_id = (int) get_option('default_product_cat', 0);

        // Sort results into appropriate caches
        foreach ($taxonomy_results as $row) {
            $object_id = $row->object_id;

            switch ($row->taxonomy) {
                case 'product_cat':
                    if (!isset($this->product_categories[$object_id])) {
                        $this->product_categories[$object_id] = [];
                    }
                    $category = [
                        'id' => (int) $row->term_id,
                        'name' => $row->name,
                        'slug' => $row->slug,
                        'parent' => (int) $row->parent,
                    ];
                    if ($default_category_id > 0 && (int) $row->term_id === $default_category_id) {
                        $category['is_default'] = true;
                    }
                    $this->product_categories[$object_id][] = $category;
                    break;

                case 'product_tag':
                    if (!isset($this->product_tags[$object_id])) {
                        $this->product_tags[$object_id] = [];
                    }
                    $this->product_tags[$object_id][] = [
                        'id' => (int) $row->term_id,
                        'name' => $row->name,
                        'slug' => $row->slug,
                    ];
                    break;

                case 'product_brand':
                    // Store first brand found (primary brand)
                    if (!isset($this->product_brands[$object_id])) {
                        $this->product_brands[$object_id] = $row->name;
                    }
                    break;

                case 'product_shipping_class':
                    // Store shipping class slug (WooCommerce uses slug for shipping calculations)
                    if (!isset($this->product_shipping_classes[$object_id])) {
                        $this->product_shipping_classes[$object_id] = $row->slug;
                    }
                    break;

                case 'product_type':
                    $this->product_types[$object_id] = $row->slug;
                    break;
                case 'product_visibility':
                    if (!isset($this->product_visibility_terms[$object_id])) {
                        $this->product_visibility_terms[$object_id] = [];
                    }
                    $this->product_visibility_terms[$object_id][] = $row->slug;
                    break;
            }
        }

        // 4. Bulk load product attributes
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
        $attr_results = $wpdb->get_results(
            $wpdb->prepare(
                "
                SELECT tr.object_id, t.name as attr_value, t.slug as attr_slug,
                       tt.taxonomy, REPLACE(tt.taxonomy, 'pa_', '') as attr_name
                FROM {$wpdb->term_relationships} tr
                JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                WHERE tr.object_id IN (" . implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) ) . ")
                AND tt.taxonomy LIKE %s
                ",
                ...array_merge( $product_ids, array( 'pa_%' ) )
            )
        );

        $this->product_attributes = [];
        foreach ($attr_results as $row) {
            if (!isset($this->product_attributes[$row->object_id])) {
                $this->product_attributes[$row->object_id] = [];
            }
            if (!isset($this->product_attributes[$row->object_id][$row->attr_name])) {
                $this->product_attributes[$row->object_id][$row->attr_name] = [
                    'name' => $row->attr_name,
                    'options' => [],
                ];
            }
            $this->product_attributes[$row->object_id][$row->attr_name]['options'][] = $row->attr_value;
        }

        // 5. Bulk load images and their URLs
        $this->product_images = [];
        $all_image_ids = [];
        foreach ($product_ids as $pid) {
            $meta = $this->product_meta[$pid] ?? [];
            $thumbnail_id = $meta['_thumbnail_id'] ?? null;
            $gallery_ids = isset($meta['_product_image_gallery']) ? explode(',', $meta['_product_image_gallery']) : [];

            $image_ids = array_filter(array_merge([$thumbnail_id], $gallery_ids));
            $this->product_images[$pid] = $image_ids;
            $all_image_ids = array_merge($all_image_ids, $image_ids);
        }

        // Bulk load attachment URLs
        $this->attachment_urls = [];
        if (!empty($all_image_ids)) {
            $all_image_ids = array_unique(array_filter($all_image_ids));
            $all_image_ids = array_map('intval', $all_image_ids);
            // Get attachment metadata with file paths
            // Cache upload_dir statically to avoid repeated calls
            static $base_url = null;
            if ($base_url === null) {
                $upload_dir = wp_upload_dir();
                $base_url = $upload_dir['baseurl'];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
            $attachments = $wpdb->get_results(
                $wpdb->prepare(
                    "
                    SELECT p.ID, pm.meta_value as file_path
                    FROM {$wpdb->posts} p
                    JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attached_file'
                    WHERE p.ID IN (" . implode( ', ', array_fill( 0, count( $all_image_ids ), '%d' ) ) . ")
                    ",
                    ...$all_image_ids
                )
            );

            foreach ($attachments as $att) {
                $attachment_url = $base_url . '/' . ltrim((string) $att->file_path, '/');
                // Mirror wp_get_attachment_url()'s filter so media-offload/CDN
                // plugins can replace the local uploads URL without re-querying
                // attachment metadata for every image in a large batch.
                $this->attachment_urls[$att->ID] = (string) apply_filters(
                    'wp_get_attachment_url', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentionally invokes the WordPress core filter for media/CDN compatibility.
                    $attachment_url,
                    (int) $att->ID
                );
            }
        }

        // 6. Load variations for variable products
        $variable_ids = [];
        foreach ($product_ids as $pid) {
            $meta = $this->product_meta[$pid] ?? [];
            if (isset($meta['_product_attributes']) && !empty($meta['_product_attributes'])) {
                $variable_ids[] = $pid;
            }
        }

        if (!empty($variable_ids)) {
            $variable_ids = array_map('intval', $variable_ids);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
            $variations = $wpdb->get_results(
                $wpdb->prepare(
                    "
                    SELECT ID, post_parent FROM {$wpdb->posts}
                    WHERE post_parent IN (" . implode( ', ', array_fill( 0, count( $variable_ids ), '%d' ) ) . ")
                    AND post_type = 'product_variation'
                    AND post_status = 'publish'
                    ",
                    ...$variable_ids
                )
            );

            $variation_ids = [];
            $this->variations_data = [];
            foreach ($variations as $v) {
                $variation_ids[] = $v->ID;
                if (!isset($this->variations_data[$v->post_parent])) {
                    $this->variations_data[$v->post_parent] = [];
                }
                $this->variations_data[$v->post_parent][] = $v->ID;
            }

            // Bulk load variation meta
            if (!empty($variation_ids)) {
                $variation_ids = array_map('intval', $variation_ids);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk sync intentionally uses direct SQL for high-throughput internal reads.
                $var_meta = $wpdb->get_results(
                    $wpdb->prepare(
                        "
                        SELECT post_id, meta_key, meta_value
                        FROM {$wpdb->postmeta}
                        WHERE post_id IN (" . implode( ', ', array_fill( 0, count( $variation_ids ), '%d' ) ) . ")
                        ",
                        ...$variation_ids
                    )
                );

                foreach ($var_meta as $row) {
                    if (!isset($this->product_meta[$row->post_id])) {
                        $this->product_meta[$row->post_id] = [];
                    }
                    $this->product_meta[$row->post_id][$row->meta_key] = $row->meta_value;
                }
            }
        }
    }

    /**
     * Build product payload from cached data (zero DB calls)
     * Public so external callers can load a single product's data. The old
     * realtime-hooks class used this; kept public in case future sync paths
     * need it too.
     *
     * @param int $product_id Product ID
     * @return array|null Product payload or null if not found
     */
    public function build_product_payload($product_id) {
        $meta = $this->product_meta[$product_id] ?? [];
        $post = $this->product_posts[$product_id] ?? null;

        if (!$post) return null;

        // Virtual and downloadable are flags on a simple product. Sent as types they were
        // refused by AgenticCart, and with them everything else in the batch.
        $wc_type = $this->product_types[$product_id] ?? 'simple';
        $type = 'simple';
        if (!empty($this->variations_data[$product_id])) {
            $type = 'variable';
        } elseif (in_array($wc_type, ['external', 'grouped'], true)) {
            $type = $wc_type;
        }
        $tax_status = $meta['_tax_status'] ?? 'taxable';
        $tax_class = $meta['_tax_class'] ?? '';

        $permalink = get_permalink($product_id);
        if (!$permalink) {
            return null;
        }

        // Build payload
        $payload = [
            'type' => $type,
            'name' => $post->post_title,
            'slug' => $post->post_name,
            'permalink' => $permalink,
            'description' => $post->post_content,
            'short_description' => $post->post_excerpt,
            'sku' => $meta['_sku'] ?? '',
            // Not get_woocommerce_currency(): currency switchers filter it for the shopper's session, and
            // the realtime sync of a stock change runs inside that session. Prices here are the base prices.
            'currency' => get_option('woocommerce_currency', 'USD'),
            'weight_unit' => get_option('woocommerce_weight_unit', 'kg'),
            'dimension_unit' => get_option('woocommerce_dimension_unit', 'cm'),
            'price' => $this->shop_price($type === 'grouped' ? $this->grouped_from_price($product_id) : ($meta['_price'] ?? ''), $tax_status, $tax_class),
            'regular_price' => $this->shop_price($meta['_regular_price'] ?? '', $tax_status, $tax_class),
            'sale_price' => $this->shop_price($meta['_sale_price'] ?? '', $tax_status, $tax_class),
            'date_on_sale_from' => $this->format_timestamp($meta['_sale_price_dates_from'] ?? null),
            'date_on_sale_to' => $this->format_timestamp($meta['_sale_price_dates_to'] ?? null),
            'stock_status' => $meta['_stock_status'] ?? 'instock',
            'stock_quantity' => isset($meta['_stock']) ? (int) $meta['_stock'] : null,
            'manage_stock' => ($meta['_manage_stock'] ?? 'no') === 'yes',
            'weight' => $meta['_weight'] ?? '',
            'length' => $meta['_length'] ?? '',
            'width' => $meta['_width'] ?? '',
            'height' => $meta['_height'] ?? '',
            'categories' => $this->product_categories[$product_id] ?? [],
            'tags' => $this->product_tags[$product_id] ?? [],
            'brand' => $this->product_brands[$product_id] ?? null,
            'attributes' => array_values($this->product_attributes[$product_id] ?? []),
            'date_created' => $post->post_date,
            'date_modified' => $post->post_modified,
            // Review/rating data
            'review_count' => (int) ($meta['_wc_review_count'] ?? 0),
            'average_rating' => $meta['_wc_average_rating'] ?? '0',
            // Related products
            'upsell_ids' => $this->unserialize_ids($meta['_upsell_ids'] ?? ''),
            'cross_sell_ids' => $this->unserialize_ids($meta['_crosssell_ids'] ?? ''),
            // Shipping and tax
            'shipping_class' => $this->product_shipping_classes[$product_id] ?? '',
            'tax_status' => $meta['_tax_status'] ?? 'taxable',
            'tax_class' => $meta['_tax_class'] ?? '',
            // Additional product flags
            'on_sale' => !empty($meta['_sale_price']),
            'in_stock' => ($meta['_stock_status'] ?? 'instock') === 'instock',
            'backorders' => $meta['_backorders'] ?? 'no',
            'backorders_allowed' => in_array($meta['_backorders'] ?? 'no', ['yes', 'notify'], true),
            'virtual' => ($meta['_virtual'] ?? 'no') === 'yes',
            'downloadable' => ($meta['_downloadable'] ?? 'no') === 'yes',
            'sold_individually' => ($meta['_sold_individually'] ?? 'no') === 'yes',
            'featured' => ($meta['_featured'] ?? 'no') === 'yes',
            // A password-protected product is not for the public, wherever it is listed.
            'catalog_visibility' => $post->post_password !== '' ? 'hidden' : $this->get_catalog_visibility($product_id),
            'purchasable' => !in_array($type, ['external', 'grouped'], true) && $post->post_status === 'publish' && ($meta['_stock_status'] ?? 'instock') !== 'outofstock',
            // Meta data for mapper extraction methods (GTIN, MPN, brand, etc.)
            'meta_data' => $this->build_meta_data($product_id),
        ];

        // Add images (using cached URLs - no DB calls)
        $image_ids = $this->product_images[$product_id] ?? [];
        $payload['images'] = [];
        foreach ($image_ids as $img_id) {
            if ($img_id && isset($this->attachment_urls[$img_id])) {
                $payload['images'][] = ['src' => $this->attachment_urls[$img_id]];
            }
        }

        // Add variations for variable products
        if ($type === 'variable' && !empty($this->variations_data[$product_id])) {
            $payload['variations'] = [];
            foreach ($this->variations_data[$product_id] as $var_id) {
                $var_meta = $this->product_meta[$var_id] ?? [];
                $var_attrs = [];
                $var_tax_class = ($var_meta['_tax_class'] ?? 'parent') === 'parent' ? $tax_class : (string) $var_meta['_tax_class'];

                // Get variation attributes
                foreach ($var_meta as $key => $value) {
                    if (strpos($key, 'attribute_') === 0) {
                        $attr_name = str_replace('attribute_pa_', '', str_replace('attribute_', '', $key));
                        $var_attrs[] = [
                            'name' => $attr_name,
                            'option' => $value,
                        ];
                    }
                }

                $payload['variations'][] = [
                    'id' => $var_id,
                    'sku' => $var_meta['_sku'] ?? '',
                    'gtin' => $var_meta['_global_unique_id'] ?? '',
                    'price' => $this->shop_price($var_meta['_price'] ?? '', $tax_status, $var_tax_class),
                    'regular_price' => $this->shop_price($var_meta['_regular_price'] ?? '', $tax_status, $var_tax_class),
                    'sale_price' => $this->shop_price($var_meta['_sale_price'] ?? '', $tax_status, $var_tax_class),
                    'date_on_sale_from' => $this->format_timestamp($var_meta['_sale_price_dates_from'] ?? null),
                    'date_on_sale_to' => $this->format_timestamp($var_meta['_sale_price_dates_to'] ?? null),
                    'stock_status' => $var_meta['_stock_status'] ?? 'instock',
                    'stock_quantity' => isset($var_meta['_stock']) ? (int) $var_meta['_stock'] : null,
                    'weight' => $var_meta['_weight'] ?? '',
                    'attributes' => $var_attrs,
                ];
            }
        }

        return $payload;
    }

    /**
     * The price as this shop shows it. A shop that keeps net prices and shows gross ones
     * (or the other way round) would otherwise quote 60.00 in the chat and 71.40 at checkout.
     *
     * @param string $price      Stored price.
     * @param string $tax_status Product tax status.
     * @param string $tax_class  Product tax class.
     * @return string
     */
    private function shop_price($price, $tax_status, $tax_class) {
        if ($price === '' || !is_numeric($price) || 'taxable' !== $tax_status || !wc_tax_enabled()) {
            return $price;
        }
        $shows_gross = 'incl' === get_option('woocommerce_tax_display_shop');
        if ($shows_gross === wc_prices_include_tax()) {
            return $price;
        }
        $rates = WC_Tax::get_base_tax_rates($tax_class);
        $tax = array_sum(WC_Tax::calc_tax((float) $price, $rates, wc_prices_include_tax()));
        return (string) round($shows_gross ? (float) $price + $tax : (float) $price - $tax, wc_get_price_decimals());
    }

    /**
     * A grouped product has no price of its own: the cheapest item it offers.
     *
     * @param int $product_id Product ID.
     * @return string
     */
    private function grouped_from_price($product_id) {
        $product = wc_get_product($product_id);
        $prices = [];
        foreach ($product ? $product->get_children() : [] as $child_id) {
            $child = wc_get_product($child_id);
            if ($child && '' !== (string) $child->get_price('edit')) {
                $prices[] = (float) $child->get_price('edit');
            }
        }
        return $prices ? (string) min($prices) : '';
    }

    /**
     * Get catalog visibility using WooCommerce's product_visibility taxonomy.
     *
     * @param int $product_id Product ID.
     * @return string
     */
    private function get_catalog_visibility($product_id) {
        $visibility_terms = $this->product_visibility_terms[$product_id] ?? [];

        if (in_array('exclude-from-search', $visibility_terms, true) && in_array('exclude-from-catalog', $visibility_terms, true)) {
            return 'hidden';
        }
        if (in_array('exclude-from-search', $visibility_terms, true)) {
            return 'catalog';
        }
        if (in_array('exclude-from-catalog', $visibility_terms, true)) {
            return 'search';
        }

        return 'visible';
    }

    /**
     * Format Unix timestamp to ISO 8601 date string
     *
     * @param string|null $timestamp Unix timestamp or null
     * @return string|null Formatted date or null
     */
    private function format_timestamp($timestamp) {
        if (empty($timestamp)) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', (int) $timestamp);
    }

    /**
     * Log debug messages only when plugin debug mode is enabled.
     *
     * @param string $message Debug message.
     * @return void
     */
    private function log_debug($message) {
        if ($this->debug_enabled) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Centralized debug logging helper guarded by plugin config.
            error_log($message);
        }
    }

    /**
     * Unserialize product IDs from meta value
     *
     * @param string $value Serialized or empty value
     * @return array Array of product IDs
     */
    private function unserialize_ids($value) {
        if (empty($value)) {
            return [];
        }
        $ids = maybe_unserialize($value);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Relevant meta keys for mapper extraction methods (static for performance)
     * Keys the WooCommerceMapper searches for GTIN, MPN, brand, material, condition, etc.
     */
    private static $relevant_meta_keys = [
        // GTIN identifiers (including WooCommerce 8.4+ native field)
        '_global_unique_id', '_gtin', 'gtin', '_upc', 'upc', '_ean', 'ean', '_isbn', 'isbn',
        // MPN identifiers
        '_mpn', 'mpn', '_part_number', 'part_number',
        // Brand/manufacturer
        '_brand', 'brand', '_manufacturer', 'manufacturer',
        // Material
        '_material', 'material',
        // Condition
        '_condition', 'condition', 'product_condition',
        // Video and 3D
        '_video_url', 'video_url', '_product_video',
        '_3d_model_url', '3d_model_url',
        // Availability
        '_availability_date', 'availability_date', '_backorder_date',
        // Size and gender
        '_size_system', 'size_system',
        '_gender', 'gender', '_target_gender',
        '_age_group', 'age_group',
    ];

    /**
     * Build meta_data array for mapper extraction methods
     * Only includes keys that the WooCommerceMapper searches for
     *
     * @param int $product_id Product ID
     * @return array Meta data in key/value format
     */
    private function build_meta_data($product_id) {
        $meta = $this->product_meta[$product_id] ?? [];
        $meta_data = [];

        foreach (self::$relevant_meta_keys as $key) {
            if (isset($meta[$key]) && $meta[$key] !== '') {
                $meta_data[] = [
                    'key' => $key,
                    'value' => $meta[$key],
                ];
            }
        }

        return $meta_data;
    }

    /**
     * Clear cached data and force garbage collection
     * Uses selective cache clearing instead of global wp_cache_flush()
     * to avoid impacting other WordPress operations during large syncs
     */
    private function clear_cache() {
        // Get product IDs before clearing for selective cache deletion
        $product_ids = array_keys($this->product_posts);

        // Clear our internal caches
        $this->product_meta = [];
        $this->product_posts = [];
        $this->product_categories = [];
        $this->product_tags = [];
        $this->product_brands = [];
        $this->product_shipping_classes = [];
        $this->product_visibility_terms = [];
        $this->product_types = [];
        $this->product_attributes = [];
        $this->product_images = [];
        $this->variations_data = [];
        $this->attachment_urls = [];

        // Selective cache clearing - only clear product-related caches
        // instead of wp_cache_flush() which clears everything
        foreach ($product_ids as $product_id) {
            wp_cache_delete($product_id, 'posts');
            wp_cache_delete($product_id, 'post_meta');
            clean_post_cache($product_id);
        }

        // Force garbage collection
        gc_collect_cycles();
    }
}
