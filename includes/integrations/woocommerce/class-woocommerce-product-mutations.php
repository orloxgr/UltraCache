<?php
/** Invalidate only actual product dependencies through existing native tags. */
defined('ABSPATH') || exit;

final class Ultra_Cache_WooCommerce_Product_Mutations
{
    private static $dependencies = array();

    public static function content_tags(array $ids)
    {
        $tags = array();
        foreach (self::positive_ids($ids) as $id) {
            $tag = Ultra_Cache_Varnish_Delivery::private_owner_tag('woocommerce-product|' . $id);
            self::$dependencies[$id] = $tag;
            $tags[] = $tag;
        }
        return $tags;
    }

    /** Native tag revisions track invalidation; this marker never grants session validity. */
    public static function capture_evidence()
    {
        return array('known' => true, 'reference' => array('version' => 1,
            'provider' => 'woocommerce-products', 'ids' => array_keys(self::$dependencies)));
    }

    public static function read_evidence(array $reference)
    {
        if (1 !== ($reference['version'] ?? null) || 'woocommerce-products' !== ($reference['provider'] ?? null)
            || count($reference) !== 3 || !is_array($reference['ids'] ?? null)
            || !array_is_list($reference['ids']) || self::positive_ids($reference['ids']) !== $reference['ids']) {
            return array('known' => false);
        }
        $dependencies = array();
        foreach ($reference['ids'] as $id) {
            $tag = substr(Ultra_Cache_Varnish_Delivery::private_owner_tag('woocommerce-product|' . $id), strlen('uc-owner-'));
            $dependencies[$tag] = hash('sha256', 'woocommerce-product-events-v1|' . $id);
        }
        return array('known' => true, 'matches' => true, 'dependencies' => $dependencies);
    }

    /** Registration observes native events; it performs no reads or native RPC. */
    public static function register()
    {
        // Use completed product/content lifecycle events. Generic post/term metadata can
        // be asset bookkeeping performed while rendering an unchanged product;
        // treating every such write as product content invalidates its own fill.
        $actions = array(
            'woocommerce_after_product_object_save' => array('product_save', 2),
            'woocommerce_product_set_stock' => array('stock_write', 1),
            'woocommerce_variation_set_stock' => array('stock_write', 1),
            'woocommerce_product_set_stock_status' => array('stock_status', 3),
            'woocommerce_variation_set_stock_status' => array('stock_status', 3),
            'wp_after_insert_post' => array('post_saved', 4),
            'deleted_post' => array('post_delete', 2),
            'edited_term' => array('term_edited', 3),
            'delete_term' => array('term_deleted', 5),
            'edited_term_taxonomy' => array('term_taxonomy_write', 3),
            'added_term_relationship' => array('relationship_add', 3),
            'deleted_term_relationships' => array('relationship_delete', 3),
        );
        foreach ($actions as $hook => $definition) {
            $callback = array(__CLASS__, $definition[0]);
            if (false === has_action($hook, $callback)) { add_action($hook, $callback, PHP_INT_MAX, $definition[1]); }
        }
    }

    public static function product_save($product, $store)
    {
        if ($product instanceof WC_Product && is_object($store)) {
            self::touch(array($product->get_id(), $product->get_parent_id()));
        }
    }
    public static function stock_write($product) { self::product_save($product, $product); }
    public static function stock_status($id, $status, $product)
    {
        if ($product instanceof WC_Product) { self::product_save($product, $product); }
        elseif (self::is_product($id)) { self::touch(array($id)); }
    }
    public static function post_saved($id, $post, $update = false, $before = null)
    {
        if (($post instanceof WP_Post && self::product_type($post->post_type))
            || ($before instanceof WP_Post && self::product_type($before->post_type))) {
            self::touch(array($id, $post->post_parent, $before instanceof WP_Post ? $before->post_parent : 0));
        }
    }
    public static function post_delete($id, $post = null)
    {
        if ($post instanceof WP_Post && self::product_type($post->post_type)) { self::touch(array($id, $post->post_parent)); }
    }
    public static function term_edited($id, $tt_id, $taxonomy)
    {
        global $wpdb;
        self::touch(self::select_ids('SELECT DISTINCT p.ID FROM %i t INNER JOIN %i r ON r.term_taxonomy_id=t.term_taxonomy_id INNER JOIN %i p ON p.ID=r.object_id WHERE t.term_id=%d AND p.post_type IN (%s,%s)',
            array($wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->posts, (int) $id, 'product', 'product_variation')));
    }
    public static function term_deleted($id, $tt_id, $taxonomy, $deleted, $object_ids)
    {
        // The relationships have gone; Core supplies their former object IDs.
        self::touch(array_values(array_filter(self::positive_ids((array) $object_ids), array(__CLASS__, 'is_product'))));
    }
    public static function term_taxonomy_write($tt_id, $taxonomy, $args = array())
    {
        global $wpdb;
        self::touch(self::select_ids('SELECT DISTINCT p.ID FROM %i r INNER JOIN %i p ON p.ID=r.object_id WHERE r.term_taxonomy_id=%d AND p.post_type IN (%s,%s)',
            array($wpdb->term_relationships, $wpdb->posts, (int) $tt_id, 'product', 'product_variation')));
    }
    public static function relationship_add($id, $tt_id, $taxonomy) { if (self::is_product($id)) { self::touch(array($id)); } }
    public static function relationship_delete($id, $tt_ids, $taxonomy) { self::relationship_add($id, 0, $taxonomy); }

    private static function product_type($type) { return in_array($type, array('product', 'product_variation'), true); }
    private static function is_product($id)
    {
        try { return (int) $id > 0 && self::product_type(get_post_type((int) $id)); }
        catch (Throwable $error) { self::report_failure('product-identity-unavailable'); return false; }
    }
    private static function positive_ids(array $ids) { return array_values(array_unique(array_filter(array_map('absint', $ids)))); }
    private static function select_ids($sql, array $args)
    {
        global $wpdb;
        try {
            $ids = $wpdb->get_col($wpdb->prepare($sql, $args));
            if ('' !== $wpdb->last_error || !is_array($ids)) { throw new RuntimeException('product-dependencies-unavailable'); }
            return self::positive_ids($ids);
        } catch (Throwable $error) { self::report_failure('product-dependencies-unavailable'); return array(); }
    }
    private static function touch(array $ids)
    {
        $ids = self::positive_ids($ids);
        if (!$ids) { return; }
        try {
            $owner = Ultra_Cache_Varnish_Private_Mutations::current();
            if (!$owner) {
                $connection = Ultra_Cache_WP::get_varnish_cli_settings();
                if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? null)
                    || empty($connection['key']) || empty($connection['servers'])
                    || !Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection)) {
                    if (empty($connection['enabled']) && ultracache_fragment_caching_enabled()
                        && ultracache_fragment_ajax_is_selected()) {
                        foreach (self::content_tags($ids) as $tag) { Ultra_Cache_Fragment_Cache::invalidate_tag($tag); }
                    }
                    return;
                }
                $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
                    Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy());
            }
            if (is_wp_error($owner)) { self::report_failure('product-invalidation-owner-unavailable'); return; }
            foreach ($ids as $id) {
                $entry = $owner->invalidate_event('woocommerce-product|' . $id, PHP_INT_MAX);
                if (!is_wp_error($entry) && 'acknowledged' === ($entry['state'] ?? null)) { continue; }
                else { self::report_failure('product-invalidation-not-confirmed'); }
            }
        } catch (Throwable $error) { self::report_failure('product-invalidation-not-confirmed'); }
    }
    private static function report_failure($reason)
    {
        try { Ultra_Cache_WP::record_cache_purge_error('varnish', 'product_dependency_invalidation_failed',
            'Product fragment invalidation could not be completed.', array('action' => 'invalidate_product_fragments', 'stage' => 'product-dependencies', 'reason' => $reason)); }
        catch (Throwable $ignored) { /* Cache notification does not replace the native business write. */ }
    }
}
