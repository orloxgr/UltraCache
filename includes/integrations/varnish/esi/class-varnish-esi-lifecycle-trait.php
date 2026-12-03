<?php
/**
 * Cached ESI fragment lifecycle operations.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_ESI_Lifecycle_Trait
{
    /**
     * Invalidate one exact fragment context, including its private partitions.
     *
     * The signed fragment URL is deterministic for the registered fragment ID
     * and normalized public context. Purging this URL does not invalidate any
     * parent page; the next parent delivery refetches only this fragment.
     *
     * @param string $fragment_id Registered public fragment ID.
     * @param array  $context     Exact public fragment context.
     * @return array|WP_Error
     */
    public static function purge_public_varnish_esi_fragment($fragment_id, array $context = array())
    {
        $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
        $definition = $registry->get($fragment_id);
        if (null === $definition || ('public' !== (string) ($definition['scope'] ?? '')
            && ((int) ($definition['ttl'] ?? 0) < 1 || !is_callable($definition['cache_claim'] ?? null)))) {
            return new WP_Error(
                'ultracache_esi_fragment_not_registered',
                __('The cacheable ESI fragment is not registered.', 'ultracache')
            );
        }

        $normalized_context = $registry->normalize_context($definition, $context);
        if (is_wp_error($normalized_context)) {
            return $normalized_context;
        }

        $url = function_exists('ultracache_get_varnish_esi_fragment_url')
            ? ultracache_get_varnish_esi_fragment_url((string) $definition['id'], $normalized_context)
            : new WP_Error('ultracache_esi_url_api_unavailable', __('The ESI fragment URL API is unavailable.', 'ultracache'));
        if (is_wp_error($url)) {
            return $url;
        }

        $url = esc_url_raw((string) $url);
        if ('' === $url
            || !function_exists('ultracache_is_strict_frontend_loopback_url')
            || !ultracache_is_strict_frontend_loopback_url($url)) {
            return new WP_Error(
                'ultracache_esi_fragment_url_untrusted',
                __('The ESI fragment URL is not an exact trusted frontend URL for this site.', 'ultracache')
            );
        }

        $context_hash = $registry->get_context_hash((string) $definition['id'], $normalized_context);
        do_action('ultracache_before_esi_fragment_purge', $definition['id'], $normalized_context, $url, $context_hash);

        $sql_success = true;
        if ('public' === $definition['scope']) {
            $token = $registry->create_context_token($definition['id'], $normalized_context);
            $sql_success = !is_wp_error($token)
                && Ultra_Cache_Fragment_Cache::invalidate_tag(Ultra_Cache_Fragment_Cache::public_tag($token));
            if (!ultracache_varnish_esi_is_configured()) {
                $result = array('success' => $sql_success, 'fragmentId' => (string) $definition['id'],
                    'contextHash' => $context_hash, 'url' => $url, 'sql' => $sql_success, 'varnish' => array(),
                    'message' => self::maybe_translate($sql_success
                        ? 'The exact public fragment context was invalidated.' : 'The public fragment context could not be invalidated.'));
                do_action('ultracache_after_esi_fragment_purge', $result, $definition, $normalized_context);
                return apply_filters('ultracache_esi_fragment_purge_result', $result, $definition, $normalized_context);
            }
        }

        if (!method_exists(static::class, 'varnish_flush_url')) {
            $result = array(
                'success' => false,
                'fragmentId' => (string) $definition['id'],
                'contextHash' => $context_hash,
                'url' => $url,
                'message' => self::maybe_translate('Varnish exact-URL invalidation is unavailable.'),
                'varnish' => array(),
            );
            if (method_exists(static::class, 'record_varnish_esi_fragment_invalidation_result')) {
                self::record_varnish_esi_fragment_invalidation_result(false);
            }
            do_action('ultracache_after_esi_fragment_purge', $result, $definition, $normalized_context);
            return $result;
        }

        $varnish_result = self::varnish_flush_url($url);
        $success = $sql_success && is_array($varnish_result) && !empty($varnish_result['success']);
        $result = array(
            'success' => $success,
            'fragmentId' => (string) $definition['id'],
            'contextHash' => $context_hash,
            'url' => $url,
            'message' => !$sql_success ? self::maybe_translate('The public fragment context could not be invalidated.')
                : ($success ? self::maybe_translate('The exact ESI fragment URL was invalidated.')
                    : (string) ($varnish_result['message'] ?? self::maybe_translate('The exact ESI fragment URL could not be invalidated.'))),
            'varnish' => is_array($varnish_result) ? $varnish_result : array(),
        );
        if ('public' === $definition['scope']) { $result['sql'] = $sql_success; }

        if (method_exists(static::class, 'record_varnish_esi_fragment_invalidation_result')) {
            self::record_varnish_esi_fragment_invalidation_result($success);
        }

        do_action('ultracache_after_esi_fragment_purge', $result, $definition, $normalized_context);
        return apply_filters('ultracache_esi_fragment_purge_result', $result, $definition, $normalized_context);
    }
}
