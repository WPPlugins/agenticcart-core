<?php
/**
 * What a shop that is not connected yet sees: its own products the way an AI assistant offers them,
 * and what its product data lacks today.
 *
 * Everything here is worked out on this site. No request leaves it: the merchant has not agreed to
 * anything at this point (WordPress.org guideline 7).
 */

if (!defined('ABSPATH')) {
    exit;
}

class AgenticCart_Store_Preview {

    /** Products the check looks at: enough to show a pattern, small enough for a page load. */
    private const CHECK_LIMIT = 100;

    /** A text shorter than this answers hardly any shopper question. */
    private const MIN_WORDS = 40;

    /** Host of this shop without www. */
    public static function host(): string {
        return preg_replace('/^www\./', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
    }

    /** Where the scan and the account start, with this shop's address filled in when the web can reach it. */
    public static function start_url(): string {
        $args = array('src' => 'page:woocommerce-plugin');
        $host = self::host();
        $local = $host === '' || strpos($host, '.') === false || preg_match('/\.(local|localhost|test|invalid|example)$/', $host) || filter_var($host, FILTER_VALIDATE_IP);
        if (!$local) {
            $args['url'] = rawurlencode($host);
        }
        return add_query_arg($args, AgenticCart_Core::app_url('/start'));
    }

    /**
     * The scene: shop, question, products.
     *
     * @return array{example: bool, shop: string, host: string, question: string, search: string, answer: string, products: array<int, array<string, string>>, total: int}
     */
    public static function scene(): array {
        $shop = html_entity_decode(wp_strip_all_tags((string) get_bloginfo('name')), ENT_QUOTES);
        $shop = $shop !== '' ? $shop : self::host();
        $total = (int) (wp_count_posts('product')->publish ?? 0);
        list($category, $products) = self::pick();
        $example = count($products) < 2;
        if ($example) {
            $category = __('desk accessories', 'agenticcart-core');
            $products = self::examples();
        }
        return array(
            'example' => $example,
            'shop' => $shop,
            'host' => self::host(),
            'question' => $category !== ''
                /* translators: 1: product category, 2: shop name. */
                ? sprintf(__('Show me %1$s from %2$s.', 'agenticcart-core'), $category, $shop)
                /* translators: %s: shop name. */
                : sprintf(__('What can I buy from %s?', 'agenticcart-core'), $shop),
            'search' => $category !== '' ? $category : $shop,
            'answer' => count($products) === 2
                ? __('Here are two, both in stock:', 'agenticcart-core')
                : __('Here are three, all in stock:', 'agenticcart-core'),
            'products' => $products,
            'total' => $total,
        );
    }

    /** Best-selling visible products, from the category that has most of them. */
    private static function pick(): array {
        $ids = get_posts(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'has_password' => false,
            'fields' => 'ids',
            'numberposts' => 40,
            'meta_key' => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One bounded query on our own screen, only before the store is connected.
            'orderby' => array('meta_value_num' => 'DESC', 'date' => 'DESC'),
            'suppress_filters' => false,
        ));
        $default = (int) get_option('default_product_cat', 0);
        $found = array();
        $groups = array();
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!$product || !$product->is_in_stock() || !$product->is_visible() || $product->get_price() === '') {
                continue;
            }
            $found[$id] = $product;
            foreach ($product->get_category_ids() as $term_id) {
                if ((int) $term_id !== $default) {
                    $groups[(int) $term_id][] = $id;
                }
            }
        }
        $category = '';
        $pool = array_keys($found);
        uasort($groups, function ($a, $b) { return count($b) <=> count($a); });
        $term_id = (int) key($groups);
        if ($term_id && count($groups[$term_id]) >= 3) {
            $term = get_term($term_id, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $category = html_entity_decode($term->name, ENT_QUOTES);
                $pool = $groups[$term_id];
            }
        }
        // Products with a picture first, otherwise in sales order.
        usort($pool, function ($a, $b) use ($found) { return ($found[$b]->get_image_id() ? 1 : 0) <=> ($found[$a]->get_image_id() ? 1 : 0); });
        $out = array();
        foreach (array_slice($pool, 0, 3) as $id) {
            $out[] = self::card($found[$id]);
        }
        return array($category, $out);
    }

    private static function card(WC_Product $product): array {
        $price = $product->is_type('variable')
            ? (string) $product->get_variation_price('min', true)
            : (string) wc_get_price_to_display($product);
        $text = html_entity_decode(wp_strip_all_tags(wc_price((float) $price)), ENT_QUOTES);
        if ($product->is_type('variable') && (string) $product->get_variation_price('min', true) !== (string) $product->get_variation_price('max', true)) {
            /* translators: %s: lowest price. */
            $text = sprintf(__('from %s', 'agenticcart-core'), $text);
        }
        $image = $product->get_image_id() ? wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail') : '';
        return array(
            'title' => html_entity_decode(wp_strip_all_tags($product->get_name()), ENT_QUOTES),
            'price' => $text,
            'image' => $image ? (string) $image : '',
            'art' => '',
        );
    }

    /** A shop without products: our own example, drawn, and said to be one. */
    private static function examples(): array {
        $price = function ($v) { return html_entity_decode(wp_strip_all_tags(wc_price($v)), ENT_QUOTES); };
        return array(
            array('title' => __('Desk lamp, oak and linen', 'agenticcart-core'), 'price' => $price(89), 'image' => '', 'art' => 'lamp'),
            array('title' => __('Ceramic mug, matte blue', 'agenticcart-core'), 'price' => $price(18), 'image' => '', 'art' => 'mug'),
            array('title' => __('Laptop stand, aluminium', 'agenticcart-core'), 'price' => $price(59), 'image' => '', 'art' => 'stand'),
        );
    }

    /**
     * What the newest products lack. Only findings that concern at least one product.
     *
     * @return array{checked: int, total: int, findings: array<int, array{n: int, label: string, fix: string}>}
     */
    public static function check(): array {
        $total = (int) (wp_count_posts('product')->publish ?? 0);
        $products = wc_get_products(array('status' => 'publish', 'limit' => self::CHECK_LIMIT, 'orderby' => 'date', 'order' => 'DESC'));
        $default = (int) get_option('default_product_cat', 0);
        $n = array('facts' => 0, 'category' => 0, 'text' => 0, 'brand' => 0, 'gtin' => 0, 'image' => 0);
        foreach ($products as $product) {
            $facts = 0;
            $brand = taxonomy_exists('product_brand') && has_term('', 'product_brand', $product->get_id());
            foreach ($product->get_attributes() as $key => $attribute) {
                if ($attribute instanceof WC_Product_Attribute && $attribute->get_options()) {
                    $facts++;
                    $brand = $brand || strpos((string) $key, 'brand') !== false;
                }
            }
            $n['facts'] += $facts === 0 ? 1 : 0;
            $n['brand'] += $brand ? 0 : 1;
            $n['category'] += array_diff(array_map('intval', $product->get_category_ids()), array($default)) ? 0 : 1;
            $n['text'] += self::words($product->get_short_description() . ' ' . $product->get_description()) < self::MIN_WORDS ? 1 : 0;
            $n['image'] += $product->get_image_id() ? 0 : 1;
            $n['gtin'] += self::has_gtin($product) ? 0 : 1;
        }
        $ours = __('AI SEO helps', 'agenticcart-core');
        $yours = __('Add it in WooCommerce', 'agenticcart-core');
        $labels = array(
            'facts' => array(__('no facts such as colour, material or size', 'agenticcart-core'), $ours),
            'category' => array(__('no real category', 'agenticcart-core'), $ours),
            'text' => array(__('too little text to answer a question', 'agenticcart-core'), $ours),
            'brand' => array(__('no brand', 'agenticcart-core'), $ours),
            'gtin' => array(__('no barcode number (GTIN)', 'agenticcart-core'), $yours),
            'image' => array(__('no picture', 'agenticcart-core'), $yours),
        );
        $findings = array();
        foreach ($labels as $key => $label) {
            if ($n[$key] > 0) {
                $findings[] = array('n' => $n[$key], 'label' => $label[0], 'fix' => $label[1], 'ours' => $label[1] === $ours);
            }
        }
        usort($findings, function ($a, $b) { return array($b['ours'], $b['n']) <=> array($a['ours'], $a['n']); });
        return array('checked' => count($products), 'total' => $total, 'findings' => array_slice($findings, 0, 5));
    }

    private static function has_gtin(WC_Product $product): bool {
        if (method_exists($product, 'get_global_unique_id') && (string) $product->get_global_unique_id() !== '') {
            return true;
        }
        foreach (array('_gtin', 'gtin', '_ean', 'ean', '_upc', 'upc', '_alg_ean', '_wpm_gtin_code') as $key) {
            if ((string) get_post_meta($product->get_id(), $key, true) !== '') {
                return true;
            }
        }
        foreach (array_slice($product->get_children(), 0, 10) as $child) {
            if (get_post_type($child) === 'product_variation' && (string) get_post_meta($child, '_global_unique_id', true) !== '') {
                return true;
            }
        }
        return false;
    }

    /** Words, or for scripts without spaces a third of the characters. */
    private static function words(string $html): int {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(strip_shortcodes($html)), ENT_QUOTES)));
        if ($text === '') {
            return 0;
        }
        $words = count(explode(' ', $text));
        $chars = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        return preg_match('/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}\x{0e00}-\x{0e7f}]/u', $text) ? (int) max($words, $chars / 3) : $words;
    }
}
