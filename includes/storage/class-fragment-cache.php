<?php
/** Fragment bodies in the existing revisioned SQL store, shared by all application transports. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Fragment_Cache
{
    const BODY_PREFIX = 'ultracache_state:fragment_body:';
    const TAG_PREFIX = 'ultracache_state:fragment_tag:';

    public static function component_tag($id)
    {
        return Ultra_Cache_Varnish_Delivery::private_owner_tag('fragment-policy|' . $id);
    }

    /** The canonical signed descriptor includes fragment, context, locale and language. */
    public static function public_tag($token)
    {
        return 'uc-owner-' . hash('sha256', "public-fragment\n" . $token);
    }

    public static function public_claim($token, array $definition)
    {
        if (!ultracache_fragment_caching_enabled() || 'public' !== ($definition['scope'] ?? '')
            || (int) ($definition['ttl'] ?? 0) < 1) { return null; }
        $namespace = self::namespace(array(self::public_tag($token), self::component_tag($definition['id'])));
        if (is_wp_error($namespace)) { return $namespace; }
        return array('ownerKey' => 'public', 'sqlGeneration' => $namespace['generation'],
            'key' => hash('sha256', serialize(array($token, (int) $definition['ttl'], $namespace))),
            'deadline' => microtime(true) + (int) $definition['ttl']);
    }

    public static function namespace(array $tags)
    {
        global $wpdb;
        $names = array(); $values = array();
        foreach (array_unique($tags) as $tag) {
            if (!is_string($tag) || !preg_match('/\Auc-owner-[a-f0-9]{64}\z/D', $tag)) {
                return new WP_Error('ultracache_fragment_tag', 'The fragment dependency is invalid.');
            }
            $name = self::TAG_PREFIX . substr($tag, strlen('uc-owner-'));
            $names[] = $name; $values[$name] = null;
        }
        if ($names) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT lock_name,revision,token FROM %i WHERE record_kind=%s AND lock_name IN ('
                . implode(',', array_fill(0, count($names), '%s')) . ')',
                array_merge(array(ultracache_get_locks_table_name(), 'state'), $names)), ARRAY_A);
            if ('' !== (string) $wpdb->last_error || !is_array($rows)) {
                return new WP_Error('ultracache_fragment_dependencies', 'Fragment dependencies could not be read.');
            }
            foreach ($rows as $row) { $values[$row['lock_name']] = array((int) $row['revision'], $row['token']); }
        }
        ksort($values, SORT_STRING);
        return array('generation' => Ultra_Cache_WP::get_warmup_generation(),
            'digest' => hash('sha256', serialize(array(ULTRACACHE_VERSION, $values))));
    }

    /** The name remains stable for this owner/context while its state-specific claim changes. */
    private static function name($url, array $claim)
    {
        return self::BODY_PREFIX . hash('sha256', $url . "\n" . $claim['ownerKey']);
    }

    public static function read($url, array $claim)
    {
        if (!ultracache_fragment_caching_enabled()) { return null; }
        $read = ultracache_get_state_record_checked(self::name($url, $claim), false);
        if (empty($read['success'])) { return new WP_Error('ultracache_fragment_cache_read', 'The fragment cache could not be read.'); }
        $payload = $read['state']['payload'] ?? array();
        if (empty($read['found']) || ($payload['key'] ?? '') !== $claim['key']
            || !is_numeric($payload['deadline'] ?? null) || $payload['deadline'] <= microtime(true)) { return null; }
        $html = base64_decode($payload['bodyBase64'] ?? '', true);
        if (!is_string($html)) { return new WP_Error('ultracache_fragment_cache_body', 'The fragment cache body is invalid.'); }
        return array('html' => $html, 'deadline' => min((float) $payload['deadline'], $claim['deadline']));
    }

    /** Only publish through the same page-purge admission owner used by existing HTML/CSS writers. */
    public static function write($url, array $claim, $html)
    {
        if (!ultracache_fragment_caching_enabled() || $claim['deadline'] <= microtime(true)) { return false; }
        return Ultra_Cache_Engine::get_instance()->with_fragment_publication_owner(static function () use ($url, $claim, $html) {
            if ($claim['sqlGeneration'] !== Ultra_Cache_WP::get_warmup_generation()) { return false; }
            $name = self::name($url, $claim);
            $read = ultracache_get_state_record_checked($name);
            if (empty($read['success'])) { return new WP_Error('ultracache_fragment_cache_read', 'The fragment cache could not be read for publication.'); }
            $payload = array('key' => $claim['key'], 'bodyBase64' => base64_encode($html), 'deadline' => $claim['deadline']);
            $current = $read['state'] ?? array();
            $result = empty($read['found']) ? ultracache_create_state_record($name, $payload, (int) ceil($claim['deadline']))
                : ultracache_compare_and_swap_state_record($name, $current['revision'], $payload, $current['incarnation'], (int) ceil($claim['deadline']));
            if (!empty($result['success'])) { return true; }
            if (!empty($result['conflict']) || 'storage_retired' === ($result['reason'] ?? '')) { return false; }
            return new WP_Error('ultracache_fragment_cache_write', 'The fragment cache publication failed.');
        });
    }

    public static function invalidate_tag($tag)
    {
        if (!is_string($tag) || !preg_match('/\Auc-owner-[a-f0-9]{64}\z/D', $tag)) { return false; }
        $result = ultracache_mutate_state_record(self::TAG_PREFIX . substr($tag, strlen('uc-owner-')),
            static fn($payload) => array('generation' => wp_generate_uuid4()));
        return !empty($result['success']);
    }

    public static function purge()
    {
        return false !== ultracache_delete_coordination_records_by_prefix('state', self::BODY_PREFIX);
    }

    /** Existing scheduled maintenance owns bounded expiry; there is no new queue or cron. */
    public static function prune($limit)
    {
        global $wpdb;
        $result = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE record_kind='state' AND lock_name LIKE %s AND expires_at>0 AND expires_at<=%d LIMIT %d",
            ultracache_get_locks_table_name(), $wpdb->esc_like(self::BODY_PREFIX) . '%', time(), max(1, (int) $limit)));
        return false === $result ? new WP_Error('ultracache_fragment_cache_cleanup', 'Expired fragment bodies could not be removed.') : (int) $result;
    }
}
