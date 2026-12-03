<?php
/**
 * Request/import burst coalescing for affected-page invalidation and warm-up.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Affected_URL_Coalescing_Trait
{
    /** @var array<string,mixed> */
    private $affected_url_request_batch = array();

    /** Flush generation owning the changes collected by this request. */
    private $affected_url_request_generation = null;

    /** @var string */
    private $affected_url_batch_lock_token = '';

    private $affected_url_batch_read_failed = false;

    private $affected_url_batch_renewed_at = 0.0;

    private $affected_url_batch_lock_ttl = 60;

    private function get_affected_url_batch_state_name()
    {
        return 'ultracache_state:affected_url_batch';
    }

    private function get_affected_url_batch_cron_hook()
    {
        return 'ultracache_flush_affected_url_batch';
    }

    private function content_change_automation_enabled()
    {
        $settings = $this->get_settings();
        return !empty($settings['purge_after_save']) || 'off' !== ($settings['warm_after_save'] ?? 'off');
    }

    private function content_change_warm_requested()
    {
        return 'off' !== ($this->get_settings()['warm_after_save'] ?? 'off');
    }

    private function bind_affected_request_generation()
    {
        $generation = Ultra_Cache_WP::get_warmup_generation();
        if ($this->affected_url_request_generation !== $generation) {
            $this->affected_url_request_batch = $this->get_empty_affected_url_batch();
            $this->affected_url_request_generation = $generation;
        }
    }

    private function affected_request_generation_is_current()
    {
        return null === $this->affected_url_request_generation
            || $this->affected_url_request_generation === Ultra_Cache_WP::get_warmup_generation();
    }

    /** Caller holds the affected-batch owner across the Flush All boundary. */
    private function reset_affected_url_batch_after_cache_flush()
    {
        if ('' === $this->affected_url_batch_lock_token || !$this->renew_affected_url_batch_lock(true)) {
            return false;
        }
        if (!$this->save_persisted_affected_url_batch($this->get_empty_affected_url_batch())) {
            return false;
        }
        $this->affected_url_request_batch = $this->get_empty_affected_url_batch();
        $this->affected_url_request_generation = Ultra_Cache_WP::get_warmup_generation();
        $cleared = wp_clear_scheduled_hook($this->get_affected_url_batch_cron_hook(), array(), true);
        return false !== $cleared && !is_wp_error($cleared);
    }

    /** Normalize persisted object-language metadata only for translated-object providers. */
    private function normalize_affected_url_object_language($language_code)
    {
        $provider = function_exists('ultracache_multilingual_get_provider')
            ? ultracache_multilingual_get_provider()
            : 'none';
        if (!in_array($provider, array('wpml', 'polylang'), true) || !function_exists('ultracache_multilingual_normalize_language_code')) {
            return '';
        }

        return ultracache_multilingual_normalize_language_code($language_code);
    }

    /** Deletions resolve native URLs before the object disappears; no HTML dependency graph. */
    private function normalize_recorded_affected_plan($plan)
    {
        if (!is_array($plan)) { return null; }
        $purge = $this->build_affected_url_plan((array) ($plan['purgeUrls'] ?? array()));
        $warm = $this->build_affected_url_plan((array) ($plan['warmUrls'] ?? array()));
        $sources = array();
        $allowed = array_fill_keys($this->get_allowed_full_site_warm_source_keys(), true);
        foreach ($purge['purgeUrls'] as $url) {
            $sources[$url] = array_intersect_key((array) ($plan['sourceKeys'][$url] ?? array()), $allowed);
        }
        return array('purgeUrls' => $purge['purgeUrls'], 'warmUrls' => array_values(array_intersect($warm['warmUrls'], $purge['purgeUrls'])),
            'sourceKeys' => $sources, 'semanticTags' => array_values(array_filter((array) ($plan['semanticTags'] ?? array()),
                static fn($tag) => is_string($tag) && 1 === preg_match('/\A[A-Za-z0-9_.:-]+\z/D', $tag))));
    }

    private function resolved_affected_plan(array $plan, array $semantic_tags = array())
    {
        $plan['sourceKeys'] = array_intersect_key($this->affected_url_source_memberships,
            array_fill_keys((array) ($plan['purgeUrls'] ?? array()), true));
        $plan['semanticTags'] = $semantic_tags;
        return $this->normalize_recorded_affected_plan($plan);
    }

    private function recorded_affected_warm_plan(array $plan, $language)
    {
        foreach ($plan['sourceKeys'] as $url => $sources) {
            $this->affected_url_source_memberships[$url] = array_merge($this->affected_url_source_memberships[$url] ?? array(), $sources);
        }
        return $this->run_warm_language_context($language, fn() => $this->filter_automatic_warm_plan_sources($plan));
    }

    private function get_empty_affected_url_batch()
    {
        return array(
            'posts' => array(),
            'terms' => array(),
            'reasons' => array(),
            'activeImports' => array(),
            'firstSeenAt' => 0,
            'updatedAt' => 0,
        );
    }

    private function normalize_affected_url_batch($batch)
    {
        $normalized = $this->get_empty_affected_url_batch();
        if (!is_array($batch)) {
            return $normalized;
        }

        foreach ((array) ($batch['posts'] ?? array()) as $post_id => $entry) {
            $post_id = absint($post_id);
            if ($post_id < 1) {
                continue;
            }
            $entry = is_array($entry) ? $entry : array();
            $language = $this->normalize_affected_url_object_language($entry['language'] ?? '');
            $normalized['posts'][(string) $post_id] = array(
                'eventId' => is_string($entry['eventId'] ?? null) ? substr($entry['eventId'], 0, 64) : '',
                'seenAt' => max(0, (float) ($entry['seenAt'] ?? 0)),
                'warm' => !empty($entry['warm']),
                'language' => $language,
                'resolvedPlan' => $this->normalize_recorded_affected_plan($entry['resolvedPlan'] ?? null),
            );
        }

        foreach ((array) ($batch['terms'] ?? array()) as $key => $entry) {
            $entry = is_array($entry) ? $entry : array();
            $taxonomy = sanitize_key((string) ($entry['taxonomy'] ?? ''));
            $term_id = absint($entry['termId'] ?? 0);
            if ('' === $taxonomy || $term_id < 1) {
                continue;
            }
            $term_key = $taxonomy . ':' . $term_id;
            $language = $this->normalize_affected_url_object_language($entry['language'] ?? '');
            $normalized['terms'][$term_key] = array(
                'taxonomy' => $taxonomy,
                'termId' => $term_id,
                'eventId' => is_string($entry['eventId'] ?? null) ? substr($entry['eventId'], 0, 64) : '',
                'seenAt' => max(0, (float) ($entry['seenAt'] ?? 0)),
                'warm' => !empty($entry['warm']),
                'language' => $language,
                'resolvedPlan' => $this->normalize_recorded_affected_plan($entry['resolvedPlan'] ?? null),
            );
        }

        foreach ((array) ($batch['reasons'] ?? array()) as $reason => $count) {
            $reason = sanitize_key((string) $reason);
            $count = max(0, (int) $count);
            if ('' !== $reason && $count > 0) {
                $normalized['reasons'][$reason] = $count;
            }
        }

        foreach ((array) ($batch['activeImports'] ?? array()) as $import_id => $entry) {
            $import_id = absint($import_id);
            if ($import_id < 1) {
                continue;
            }
            $entry = is_array($entry) ? $entry : array();
            $normalized['activeImports'][(string) $import_id] = array(
                'startedAt' => max(0, (int) ($entry['startedAt'] ?? 0)),
                'updatedAt' => max(0, (int) ($entry['updatedAt'] ?? 0)),
            );
        }

        $normalized['firstSeenAt'] = max(0, (int) ($batch['firstSeenAt'] ?? 0));
        $normalized['updatedAt'] = max(0, (int) ($batch['updatedAt'] ?? 0));

        return $normalized;
    }

    private function merge_affected_url_batches(array $base, array $incoming)
    {
        $base = $this->normalize_affected_url_batch($base);
        $incoming = $this->normalize_affected_url_batch($incoming);

        foreach ($incoming['posts'] as $post_id => $entry) {
            $existing = isset($base['posts'][$post_id]) && is_array($base['posts'][$post_id])
                ? $base['posts'][$post_id]
                : array();
            $base['posts'][$post_id] = array(
                'eventId' => !empty($entry['eventId']) ? $entry['eventId'] : (string) ($existing['eventId'] ?? ''),
                'seenAt' => max((float) ($existing['seenAt'] ?? 0), (float) ($entry['seenAt'] ?? 0)),
                'warm' => !empty($existing['warm']) || !empty($entry['warm']),
                'resolvedPlan' => $entry['resolvedPlan'] ?? null,
                'language' => '' !== (string) ($entry['language'] ?? '')
                    ? (string) $entry['language']
                    : (string) ($existing['language'] ?? ''),
            );
        }

        foreach ($incoming['terms'] as $term_key => $entry) {
            $existing = isset($base['terms'][$term_key]) && is_array($base['terms'][$term_key])
                ? $base['terms'][$term_key]
                : array();
            $base['terms'][$term_key] = array(
                'taxonomy' => (string) $entry['taxonomy'],
                'termId' => (int) $entry['termId'],
                'eventId' => !empty($entry['eventId']) ? $entry['eventId'] : (string) ($existing['eventId'] ?? ''),
                'seenAt' => max((float) ($existing['seenAt'] ?? 0), (float) ($entry['seenAt'] ?? 0)),
                'warm' => !empty($existing['warm']) || !empty($entry['warm']),
                'resolvedPlan' => $entry['resolvedPlan'] ?? null,
                'language' => '' !== (string) ($entry['language'] ?? '')
                    ? (string) $entry['language']
                    : (string) ($existing['language'] ?? ''),
            );
        }

        foreach ($incoming['reasons'] as $reason => $count) {
            $base['reasons'][$reason] = max(0, (int) ($base['reasons'][$reason] ?? 0)) + max(0, (int) $count);
        }

        foreach ($incoming['activeImports'] as $import_id => $entry) {
            $existing = isset($base['activeImports'][$import_id]) && is_array($base['activeImports'][$import_id])
                ? $base['activeImports'][$import_id]
                : array();
            $base['activeImports'][$import_id] = array(
                'startedAt' => max(0, (int) ($existing['startedAt'] ?? $entry['startedAt'] ?? 0)),
                'updatedAt' => max((int) ($existing['updatedAt'] ?? 0), (int) ($entry['updatedAt'] ?? 0)),
            );
        }

        $first_seen = array_filter(array(
            (int) ($base['firstSeenAt'] ?? 0),
            (int) ($incoming['firstSeenAt'] ?? 0),
        ));
        $base['firstSeenAt'] = empty($first_seen) ? 0 : min($first_seen);
        $base['updatedAt'] = max((int) ($base['updatedAt'] ?? 0), (int) ($incoming['updatedAt'] ?? 0));

        return $base;
    }

    private function affected_url_batch_has_changes(array $batch)
    {
        return !empty($batch['posts']) || !empty($batch['terms']);
    }

    private function record_affected_batch_reason(array &$batch, $reason)
    {
        $reason = sanitize_key((string) $reason);
        if ('' === $reason) {
            $reason = 'update';
        }
        $batch['reasons'][$reason] = max(0, (int) ($batch['reasons'][$reason] ?? 0)) + 1;
    }

    private function record_affected_post_change($post_id, $reason, $warm = true, $language_code = '')
    {
        if (!$this->content_change_automation_enabled()
            || (empty($this->get_settings()['purge_after_save']) && (!$warm || !$this->content_change_warm_requested()))) { return false; }
        $post_id = absint($post_id);
        if ($post_id < 1) {
            return false;
        }

        $this->bind_affected_request_generation();

        $language_code = $this->normalize_affected_url_object_language($language_code);
        if (
            '' === $language_code
            && function_exists('ultracache_multilingual_get_provider')
            && in_array(ultracache_multilingual_get_provider(), array('wpml', 'polylang'), true)
            && method_exists($this, 'get_wpml_post_language_code')
        ) {
            $language_code = $this->get_wpml_post_language_code($post_id);
        }

        $now = time();
        $batch = $this->normalize_affected_url_batch($this->affected_url_request_batch);
        $key = (string) $post_id;
        $existing = isset($batch['posts'][$key]) && is_array($batch['posts'][$key])
            ? $batch['posts'][$key]
            : array();
        $batch['posts'][$key] = array(
            'eventId' => wp_generate_uuid4(),
            'seenAt' => microtime(true),
            'warm' => !empty($existing['warm']) || (bool) $warm,
            'resolvedPlan' => $existing['resolvedPlan'] ?? null,
            'language' => '' !== $language_code ? $language_code : (string) ($existing['language'] ?? ''),
        );
        $this->record_affected_batch_reason($batch, $reason);
        $batch['firstSeenAt'] = $batch['firstSeenAt'] > 0 ? $batch['firstSeenAt'] : $now;
        $batch['updatedAt'] = $now;
        $this->affected_url_request_batch = $batch;

        return true;
    }

    private function record_affected_term_change($term_id, $taxonomy, $reason, $warm = true, $language_code = '')
    {
        if (!$this->content_change_automation_enabled()
            || (empty($this->get_settings()['purge_after_save']) && (!$warm || !$this->content_change_warm_requested()))) { return false; }
        $term_id = absint($term_id);
        $taxonomy = sanitize_key((string) $taxonomy);
        if ($term_id < 1 || '' === $taxonomy) {
            return false;
        }

        $this->bind_affected_request_generation();

        $language_code = $this->normalize_affected_url_object_language($language_code);
        if (
            '' === $language_code
            && function_exists('ultracache_multilingual_get_provider')
            && in_array(ultracache_multilingual_get_provider(), array('wpml', 'polylang'), true)
            && method_exists($this, 'get_wpml_term_language_code')
        ) {
            $language_code = $this->get_wpml_term_language_code($term_id, $taxonomy);
        }

        $now = time();
        $batch = $this->normalize_affected_url_batch($this->affected_url_request_batch);
        $key = $taxonomy . ':' . $term_id;
        $existing = isset($batch['terms'][$key]) && is_array($batch['terms'][$key])
            ? $batch['terms'][$key]
            : array();
        $batch['terms'][$key] = array(
            'taxonomy' => $taxonomy,
            'termId' => $term_id,
            'eventId' => wp_generate_uuid4(),
            'seenAt' => microtime(true),
            'warm' => !empty($existing['warm']) || (bool) $warm,
            'resolvedPlan' => $existing['resolvedPlan'] ?? null,
            'language' => '' !== $language_code ? $language_code : (string) ($existing['language'] ?? ''),
        );
        $this->record_affected_batch_reason($batch, $reason);
        $batch['firstSeenAt'] = $batch['firstSeenAt'] > 0 ? $batch['firstSeenAt'] : $now;
        $batch['updatedAt'] = $now;
        $this->affected_url_request_batch = $batch;

        return true;
    }

    private function record_affected_term_assignment_change($object_id, $taxonomy, array $terms, array $tt_ids, array $old_tt_ids, $warm = true)
    {
        $object_id = absint($object_id);
        $taxonomy = sanitize_key((string) $taxonomy);
        if ($object_id < 1 || '' === $taxonomy) {
            return false;
        }

        $this->record_affected_post_change($object_id, 'term-assignment', $warm);
        $term_ids = array();

        foreach (array_merge($tt_ids, $old_tt_ids) as $term_taxonomy_id) {
            $term_taxonomy_id = absint($term_taxonomy_id);
            if ($term_taxonomy_id < 1) {
                continue;
            }
            $term = get_term_by('term_taxonomy_id', $term_taxonomy_id, $taxonomy);
            if ($term && !is_wp_error($term)) {
                $term_ids[(int) $term->term_id] = (int) $term->term_id;
            }
        }

        foreach ($terms as $term_value) {
            $term_exists = term_exists($term_value, $taxonomy);
            if (is_array($term_exists) && !empty($term_exists['term_id'])) {
                $term_id = absint($term_exists['term_id']);
            } elseif (is_numeric($term_exists)) {
                $term_id = absint($term_exists);
            } else {
                $term_id = 0;
            }
            if ($term_id > 0) {
                $term_ids[$term_id] = $term_id;
            }
        }

        foreach ($term_ids as $term_id) {
            $this->record_affected_term_change($term_id, $taxonomy, 'term-assignment', $warm);
        }

        return true;
    }

    /** Build the semantic LiteSpeed dependency tags invalidated by one post change. */
    private function get_litespeed_semantic_invalidation_tags_for_post($post_id)
    {
        $post_id = absint($post_id);
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (!$post || 'revision' === $post->post_type || 'auto-draft' === $post->post_status) {
            return array();
        }

        $tags = array();
        if (function_exists('ultracache_get_litespeed_post_tag')) {
            $tags[] = ultracache_get_litespeed_post_tag($post_id);
        }
        if (function_exists('ultracache_get_litespeed_post_type_archive_tag')) {
            $tags[] = ultracache_get_litespeed_post_type_archive_tag($post->post_type);
        }
        if (function_exists('ultracache_get_litespeed_front_tag')) {
            $tags[] = ultracache_get_litespeed_front_tag();
        }
        if ('post' === $post->post_type && function_exists('ultracache_get_litespeed_posts_index_tag')) {
            $tags[] = ultracache_get_litespeed_posts_index_tag();
        }
        if (!empty($post->post_author) && function_exists('ultracache_get_litespeed_author_tag')) {
            $tags[] = ultracache_get_litespeed_author_tag($post->post_author);
        }
        if (function_exists('ultracache_get_litespeed_date_archive_tag')) {
            $tags[] = ultracache_get_litespeed_date_archive_tag();
        }
        if ('product' === $post->post_type && function_exists('ultracache_get_litespeed_shop_tag')) {
            $tags[] = ultracache_get_litespeed_shop_tag();
        }

        $taxonomies = get_object_taxonomies($post->post_type, 'objects');
        foreach ((array) $taxonomies as $taxonomy => $taxonomy_object) {
            if (!is_object($taxonomy_object) || empty($taxonomy_object->public)) {
                continue;
            }
            $term_ids = wp_get_object_terms($post_id, (string) $taxonomy, array('fields' => 'ids'));
            if (is_wp_error($term_ids)) {
                continue;
            }
            foreach ((array) $term_ids as $term_id) {
                if (function_exists('ultracache_get_litespeed_term_tag')) {
                    $tags[] = ultracache_get_litespeed_term_tag($term_id);
                }
            }
        }

        $front_page_id = absint(get_option('page_on_front', 0));
        if ($front_page_id > 0 && $front_page_id === $post_id && function_exists('ultracache_get_litespeed_front_tag')) {
            $tags[] = ultracache_get_litespeed_front_tag();
        }
        $posts_page_id = absint(get_option('page_for_posts', 0));
        if ($posts_page_id > 0 && $posts_page_id === $post_id && function_exists('ultracache_get_litespeed_posts_index_tag')) {
            $tags[] = ultracache_get_litespeed_posts_index_tag();
        }

        $tags = apply_filters('ultracache_litespeed_post_invalidation_tags', $tags, $post_id, $post);
        return function_exists('ultracache_normalize_litespeed_cache_tags')
            ? ultracache_normalize_litespeed_cache_tags((array) $tags, 0)
            : array_values(array_unique(array_filter(array_map('strval', (array) $tags))));
    }

    /** Build the semantic LiteSpeed dependency tags invalidated by one term change. */
    private function get_litespeed_semantic_invalidation_tags_for_term($term_id, $taxonomy)
    {
        $term_id = absint($term_id);
        $taxonomy = sanitize_key((string) $taxonomy);
        if ($term_id < 1 || '' === $taxonomy) {
            return array();
        }
        $tags = array();
        if (function_exists('ultracache_get_litespeed_term_tag')) {
            $tags[] = ultracache_get_litespeed_term_tag($term_id);
        }
        if (function_exists('ultracache_get_litespeed_front_tag')) {
            $tags[] = ultracache_get_litespeed_front_tag();
        }
        $tags = apply_filters('ultracache_litespeed_term_invalidation_tags', $tags, $term_id, $taxonomy);
        return function_exists('ultracache_normalize_litespeed_cache_tags')
            ? ultracache_normalize_litespeed_cache_tags((array) $tags, 0)
            : array_values(array_unique(array_filter(array_map('strval', (array) $tags))));
    }

    /** Queue semantic tags using the same durable LiteSpeed invalidation worker. */
    private function queue_litespeed_semantic_invalidation_tags(array $tags, $reason)
    {
        if (empty($tags) || !class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'enqueue_litespeed_invalidation_tags')) {
            return array('success' => true, 'queued' => false, 'queuedTagCount' => 0);
        }
        $settings = $this->get_settings();
        $stale = class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'is_litespeed_stale_invalidation_enabled')
            ? Ultra_Cache_WP::is_litespeed_stale_invalidation_enabled($settings)
            : !empty($settings['staleWhileRevalidateEnabled']);
        return Ultra_Cache_WP::enqueue_litespeed_invalidation_tags($tags, $stale, sanitize_key((string) $reason));
    }

    private function get_affected_url_batch_lock_name()
    {
        return 'ultracache_affected_url_batch';
    }

    private function acquire_affected_url_batch_lock($ttl = 60)
    {
        if (!function_exists('ultracache_acquire_lock')) {
            return false;
        }
        $token = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : hash('sha256', uniqid('ultracache-affected-', true));
        $ttl = max(10, (int) $ttl);
        if (!ultracache_acquire_lock(
            $this->get_affected_url_batch_lock_name(),
            $token,
            $ttl,
            array('component' => 'affected-url-coalescing')
        )) {
            return false;
        }
        $this->affected_url_batch_lock_token = $token;
        $this->affected_url_batch_lock_ttl = $ttl;
        $this->affected_url_batch_renewed_at = microtime(true);
        return true;
    }

    private function renew_affected_url_batch_lock($force = false)
    {
        if ('' === $this->affected_url_batch_lock_token) { return false; }
        if (!$force && microtime(true) - $this->affected_url_batch_renewed_at < 15) { return true; }
        $owned = ultracache_renew_lock($this->get_affected_url_batch_lock_name(), $this->affected_url_batch_lock_token, $this->affected_url_batch_lock_ttl);
        if ($owned) { $this->affected_url_batch_renewed_at = microtime(true); }
        return $owned;
    }

    private function release_affected_url_batch_lock()
    {
        $token = (string) $this->affected_url_batch_lock_token;
        $this->affected_url_batch_lock_token = '';
        if ('' !== $token && function_exists('ultracache_release_lock')) {
            ultracache_release_lock($this->get_affected_url_batch_lock_name(), $token);
        }
    }

    private function read_persisted_affected_url_batch()
    {
        $read = ultracache_get_state_record_checked($this->get_affected_url_batch_state_name(), false);
        $this->affected_url_batch_read_failed = empty($read['success']);
        if ($this->affected_url_batch_read_failed) {
            $this->record_affected_batch_failure('batch_state_read_failed',
                __('Stored affected-page work could not be read. Existing stored work was left unchanged.', 'ultracache'),
                array('stage' => 'affected-batch-storage', 'detail' => $read['error'] ?? $read['reason'] ?? ''));
        }
        return $this->normalize_affected_url_batch($read['state']['payload'] ?? array());
    }

    private function save_persisted_affected_url_batch(array $batch)
    {
        $batch = $this->normalize_affected_url_batch($batch);
        $name = $this->get_affected_url_batch_state_name();
        if (!$this->affected_url_batch_has_changes($batch) && empty($batch['activeImports'])) {
            $committed = ultracache_delete_state_record($name);
        } else {
            $write = ultracache_mutate_state_record($name, static fn() => $batch, 3, $batch);
            $committed = !empty($write['success']) && ($write['state']['payload'] ?? null) === $batch;
        }
        if (!$committed) {
            $this->record_affected_batch_failure('batch_state_write_failed',
                __('Affected-page progress could not be saved.', 'ultracache'),
                array('stage' => 'affected-batch-storage', 'detail' => $write['error'] ?? $write['reason'] ?? 'state-delete-failed'));
        }
        return $committed;
    }

    /** Normal schema retirement preserves pending work; frontend reads use only owned SQL. */
    public function upgrade_affected_url_batch_storage()
    {
        global $wpdb;
        if (!$this->acquire_affected_url_batch_lock(60)) {
            return new WP_Error('affected_batch_upgrade_busy', 'Affected-page storage upgrade is waiting for its existing owner.');
        }
        try {
            $key = 'ultracache_affected_url_batch_v1';
            $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $key));
            if ('' !== (string) $wpdb->last_error) { return new WP_Error('affected_batch_upgrade_read', $wpdb->last_error); }
            if (null === $raw) { return true; }
            $legacy = maybe_unserialize($raw);
            if (!is_array($legacy)) { return new WP_Error('affected_batch_upgrade_payload', 'The pending affected-page work is unreadable.'); }
            $current = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed || !$this->save_persisted_affected_url_batch($this->merge_affected_url_batches($current, $legacy))) {
                return new WP_Error('affected_batch_upgrade_write', 'Pending affected-page work could not be retained in owned SQL.');
            }
            // Do not delete a concurrent replacement of the old request's work.
            $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND option_value=%s', $wpdb->options, $key, $raw));
            foreach (array($key, 'alloptions', 'notoptions') as $cache_key) { wp_cache_delete($cache_key, 'options'); }
            if (1 !== $deleted) { return new WP_Error('affected_batch_upgrade_changed', 'Affected-page work changed during its storage upgrade; retry the normal upgrade.'); }
            return true;
        } finally { $this->release_affected_url_batch_lock(); }
    }

    private function record_affected_batch_failure($code, $message, array $context)
    {
        if (!class_exists('Ultra_Cache_Error_History')) { return; }
        try { Ultra_Cache_Error_History::record('affected_pages', $code, $message, $context); }
        catch (Throwable $ignored) { /* Diagnostic delivery cannot cancel known request work. */ }
    }

    private function schedule_affected_url_batch_flush($delay = 30)
    {
        $hook = $this->get_affected_url_batch_cron_hook();
        $delay = max(1, (int) $delay);
        // Keep an accepted run. Replacing it on every import heartbeat both
        // postpones known work and loses the only event if the new write fails.
        try {
            if (wp_next_scheduled($hook)) { return true; }
            $scheduled = wp_schedule_single_event(time() + $delay, $hook, array(), true);
        } catch (Throwable $error) {
            $scheduled = new WP_Error('affected_batch_schedule_exception', $error->getMessage());
        }
        if (false === $scheduled || is_wp_error($scheduled)) {
            $this->record_affected_batch_failure('batch_schedule_failed',
                __('The next affected-page cron run could not be scheduled. Check pending work and retry after scheduling recovers. ', 'ultracache')
                    . (is_wp_error($scheduled) ? implode('; ', $scheduled->get_error_messages()) : __('WordPress rejected the cron update.', 'ultracache')),
                array('action' => $hook, 'stage' => 'schedule'));
            return false;
        }
        return true;
    }

    private function merge_request_batch_into_persistent_state($schedule_delay = 300)
    {
        $request_batch = $this->normalize_affected_url_batch($this->affected_url_request_batch);
        if (!$this->affected_url_batch_has_changes($request_batch)) {
            return false;
        }

        if (!$this->acquire_affected_url_batch_lock(30)) {
            $this->schedule_affected_url_batch_flush(5);
            return false;
        }

        try {
            // A request that captured changes before Flush All must not recreate
            // the work that Flush All just retired. Check under the batch owner.
            if (!$this->affected_request_generation_is_current()) {
                $this->affected_url_request_batch = $this->get_empty_affected_url_batch();
                return true;
            }
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) {
                $this->schedule_affected_url_batch_flush(10);
                return false;
            }
            $state = $this->merge_affected_url_batches($state, $request_batch);
            $now = time();
            foreach ($state['activeImports'] as $import_id => $entry) {
                $state['activeImports'][$import_id]['updatedAt'] = $now;
            }
            $state['updatedAt'] = $now;
            if (!$this->save_persisted_affected_url_batch($state)) {
                return false;
            }
        } finally {
            $this->release_affected_url_batch_lock();
        }

        if (!$this->schedule_affected_url_batch_flush($schedule_delay)) { return false; }
        $this->affected_url_request_batch = $this->remove_processed_affected_url_batch_entries(
            $this->normalize_affected_url_batch($this->affected_url_request_batch), $request_batch);
        return true;
    }

    public function handle_wp_all_import_start($import_id)
    {
        if (!$this->content_change_automation_enabled()) { return; }
        $import_id = absint($import_id);
        if ($import_id < 1) {
            return;
        }

        if (!$this->acquire_affected_url_batch_lock(30)) {
            return;
        }

        try {
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) {
                $this->schedule_affected_url_batch_flush(10);
                return;
            }
            $now = time();
            $key = (string) $import_id;
            $existing = isset($state['activeImports'][$key]) && is_array($state['activeImports'][$key])
                ? $state['activeImports'][$key]
                : array();
            $state['activeImports'][$key] = array(
                'startedAt' => max(0, (int) ($existing['startedAt'] ?? $now)),
                'updatedAt' => $now,
            );
            $this->record_affected_batch_reason($state, 'wp-all-import');
            $state['updatedAt'] = $now;
            $this->save_persisted_affected_url_batch($state);
        } finally {
            $this->release_affected_url_batch_lock();
        }

        $this->schedule_affected_url_batch_flush(300);
    }

    public function handle_wp_all_import_record_saved($post_id = 0, $xml_node = null, $is_update = false)
    {
        if (!$this->content_change_automation_enabled()) { return; }
        unset($post_id, $xml_node, $is_update);
        $batch = $this->normalize_affected_url_batch($this->affected_url_request_batch);
        $change_count = count($batch['posts']) + count($batch['terms']);
        if ($change_count >= 100) {
            $this->merge_request_batch_into_persistent_state(300);
            return;
        }

        static $last_heartbeat = 0;
        $now = time();
        if (($now - $last_heartbeat) < 15) {
            return;
        }
        $last_heartbeat = $now;

        if (!$this->acquire_affected_url_batch_lock(30)) {
            return;
        }
        try {
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) {
                $this->schedule_affected_url_batch_flush(10);
                return;
            }
            if (empty($state['activeImports'])) {
                return;
            }
            foreach ($state['activeImports'] as $import_id => $entry) {
                $state['activeImports'][$import_id]['updatedAt'] = $now;
            }
            $state['updatedAt'] = $now;
            $this->save_persisted_affected_url_batch($state);
        } finally {
            $this->release_affected_url_batch_lock();
        }
        $this->schedule_affected_url_batch_flush(300);
    }

    public function handle_wp_all_import_complete($import_id, $import = null)
    {
        if (!$this->content_change_automation_enabled()) { return; }
        unset($import);
        $import_id = absint($import_id);
        $request_batch = $this->normalize_affected_url_batch($this->affected_url_request_batch);
        if (!$this->acquire_affected_url_batch_lock(60)) {
            $this->schedule_affected_url_batch_flush(5);
            return;
        }

        try {
            if (!$this->affected_request_generation_is_current()) {
                $request_batch = $this->get_empty_affected_url_batch();
                $this->affected_url_request_batch = $request_batch;
            }
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) {
                $this->schedule_affected_url_batch_flush(10);
                return;
            }
            if ($this->affected_url_batch_has_changes($request_batch)) {
                $state = $this->merge_affected_url_batches($state, $request_batch);
            }
            if ($import_id > 0) {
                unset($state['activeImports'][(string) $import_id]);
            }
            $state['updatedAt'] = time();
            if (!$this->save_persisted_affected_url_batch($state)) {
                $this->schedule_affected_url_batch_flush(5);
                return;
            }
        } finally {
            $this->release_affected_url_batch_lock();
        }

        if ($this->schedule_affected_url_batch_flush(300)) {
            $this->affected_url_request_batch = $this->remove_processed_affected_url_batch_entries(
                $this->normalize_affected_url_batch($this->affected_url_request_batch), $request_batch);
        }
        // Without a scheduled run, shutdown still owns these known changes
        // and can queue them directly through flush_request_affected_url_batch.
    }

    public function flush_request_affected_url_batch()
    {
        if (!$this->affected_url_batch_has_changes($this->normalize_affected_url_batch($this->affected_url_request_batch))) {
            return;
        }
        // Every automatic content change uses the existing five-minute batch.
        // Saving a small post must not execute discovery/purge/refill at shutdown.
        try {
            $this->merge_request_batch_into_persistent_state(300);
        } catch (Throwable $error) {
            $this->record_affected_batch_failure('batch_coalescing_failed',
                __('Content changes could not be queued for their automatic batch.', 'ultracache'),
                array('stage' => 'coalescing', 'detail' => $error->getMessage()));
        }
    }

    private function slice_affected_url_batch(array $state, $post_limit = 250, $term_limit = 250)
    {
        $slice = $this->get_empty_affected_url_batch();
        $slice['posts'] = array_slice((array) $state['posts'], 0, max(1, (int) $post_limit), true);
        $slice['terms'] = array_slice((array) $state['terms'], 0, max(1, (int) $term_limit), true);
        $slice['reasons'] = (array) $state['reasons'];
        $slice['firstSeenAt'] = (int) $state['firstSeenAt'];
        $slice['updatedAt'] = (int) $state['updatedAt'];
        return $slice;
    }

    private function remove_processed_affected_url_batch_entries(array $state, array $processed)
    {
        foreach ($processed['posts'] as $post_id => $entry) {
            if (
                isset($state['posts'][$post_id])
                && $state['posts'][$post_id] === $entry
            ) {
                unset($state['posts'][$post_id]);
            }
        }
        foreach ($processed['terms'] as $term_key => $entry) {
            if (
                isset($state['terms'][$term_key])
                && $state['terms'][$term_key] === $entry
            ) {
                unset($state['terms'][$term_key]);
            }
        }
        if (empty($state['posts']) && empty($state['terms'])) {
            $state['reasons'] = array();
            $state['firstSeenAt'] = 0;
        }
        $state['updatedAt'] = time();
        return $state;
    }

    /** Retain failed work after untouched entries, without overwriting newer saves. */
    private function rotate_failed_affected_url_batch_entries(array $state, array $failed)
    {
        foreach (array('posts', 'terms') as $kind) {
            foreach ($failed[$kind] as $key => $entry) {
                if (isset($state[$kind][$key]) && $state[$kind][$key] === $entry) {
                    unset($state[$kind][$key]);
                    $state[$kind][$key] = $entry;
                }
            }
        }
        $state['updatedAt'] = time();
        return $state;
    }

    public function process_persisted_affected_url_batch()
    {
        if (!$this->acquire_affected_url_batch_lock(60)) {
            $this->schedule_affected_url_batch_flush(10);
            return array('success' => false, 'busy' => true, 'remaining' => null);
        }
        // The same owner must cover selection, actual invalidation and ACK. An
        // old selected slice may not wake after a newer manual Warm has finished.
        try {
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) {
                $this->schedule_affected_url_batch_flush(10);
                return array('success' => false, 'remaining' => null);
            }
            $slice = $this->slice_affected_url_batch($state);
            if (!$this->affected_url_batch_has_changes($slice)) {
                return array('success' => true, 'processed' => 0, 'before' => 0, 'remaining' => 0);
            }
            $before = count($state['posts']) + count($state['terms']);
            $batch_reason = !empty($slice['reasons']['wp-all-import']) ? 'import-burst' : 'update-burst';
            $applied = false; $failure_detail = '';
            try {
                $result = $this->apply_affected_url_batch($slice, $batch_reason, function ($phase) {
                    if (!$this->renew_affected_url_batch_lock('plan' !== $phase)) {
                        throw new RuntimeException('Affected-page processing no longer owns its selected batch.');
                    }
                });
                $applied = !empty($result['success']);
            } catch (Throwable $error) { $failure_detail = $error->getMessage(); }
            if (!$this->renew_affected_url_batch_lock(true)) {
                $this->schedule_affected_url_batch_flush(10);
                return array('success' => false, 'ownershipLost' => true, 'remaining' => null);
            }
            $state = $this->read_persisted_affected_url_batch();
            if ($this->affected_url_batch_read_failed) { return array('success' => false, 'remaining' => null); }
            $state = $applied ? $this->remove_processed_affected_url_batch_entries($state, $slice)
                : $this->rotate_failed_affected_url_batch_entries($state, $slice);
            if (!$this->save_persisted_affected_url_batch($state)) {
                $this->schedule_affected_url_batch_flush(5);
                return array('success' => false, 'remaining' => null);
            }
            $remaining = count($state['posts']) + count($state['terms']);
            if (!$applied) {
                $this->record_affected_batch_failure('batch_retry_pending', trim(sprintf(
                    __('Affected-page work for %1$d post(s) and %2$d term(s) did not complete. It is retained for retry after other pending entries. %3$s', 'ultracache'),
                    count($slice['posts']), count($slice['terms']), $failure_detail)), array('stage' => $batch_reason));
            }
            if ($remaining) { $this->schedule_affected_url_batch_flush($applied ? 5 : 30); }
            return array('success' => $applied, 'processed' => $applied ? count($slice['posts']) + count($slice['terms']) : 0,
                'before' => $before, 'remaining' => $remaining);
        } finally { $this->release_affected_url_batch_lock(); }
    }

    private function apply_affected_url_batch(array $batch, $reason, $heartbeat = null)
    {
        $batch = $this->normalize_affected_url_batch($batch);
        $settings = $this->get_settings();
        $purge_enabled = !empty($settings['purge_after_save']);
        $warm_mode = (string) ($settings['warm_after_save'] ?? 'off');
        if (!$purge_enabled && 'off' === $warm_mode) {
            return array('success' => true, 'purged' => false, 'postCount' => 0, 'termCount' => 0,
                'purgeUrlCount' => 0, 'warmUrlCount' => 0);
        }
        $this->affected_url_source_memberships = array();
        $this->affected_menu_source_urls = array();
        $purge_plans = array();
        $warm_plans = array();
        $semantic_tags = array();
        $change_times = array();
        $record_change_times = function (array $plan, array $entry) use (&$change_times) {
            foreach (array_merge($plan['purgeUrls'], $plan['warmUrls']) as $url) {
                $url = $this->normalize_url($url);
                $change_times[$url] = max($change_times[$url] ?? 0, (float) ($entry['seenAt'] ?? 0));
            }
        };
        $post_count = 0;
        $term_count = 0;

        foreach ($batch['posts'] as $post_id => $entry) {
            if (is_callable($heartbeat)) { $heartbeat('plan'); }
            $post_id = absint($post_id);
            if (is_array($entry['resolvedPlan'] ?? null)) {
                $plan = $entry['resolvedPlan'];
                $record_change_times($plan, $entry);
                if ($purge_enabled) {
                    $purge_plans[] = $plan;
                    foreach ($plan['semanticTags'] as $tag) { $semantic_tags[$tag] = $tag; }
                }
                if (!empty($entry['warm']) && 'related' === $warm_mode) {
                    $warm_plans[] = $this->recorded_affected_warm_plan($plan, (string) ($entry['language'] ?? ''));
                }
                ++$post_count;
                continue;
            }
            $post = $post_id > 0 ? get_post($post_id) : null;
            if (!$post || 'revision' === $post->post_type || 'auto-draft' === $post->post_status) {
                continue;
            }
            $plan = ($purge_enabled || 'related' === $warm_mode)
                ? $this->get_affected_url_plan_for_post($post_id, (string) ($entry['language'] ?? ''), 'related' === $warm_mode)
                : $this->get_saved_object_warm_plan($post_id, '', (string) ($entry['language'] ?? ''));
            $record_change_times($plan, $entry);
            if ($purge_enabled) { $purge_plans[] = $plan; }
            foreach ($purge_enabled ? $this->get_litespeed_semantic_invalidation_tags_for_post($post_id) : array() as $semantic_tag) {
                $semantic_tags[$semantic_tag] = $semantic_tag;
            }
            if (!empty($entry['warm']) && 'off' !== $warm_mode) {
                if ('saved' === $warm_mode) { $plan = $this->get_saved_object_warm_plan($post_id, '', (string) ($entry['language'] ?? '')); }
                $warm_plans[] = 'publish' === $post->post_status
                    ? $plan
                    : $this->exclude_post_permalink_from_affected_url_plan(
                        $plan,
                        $post_id,
                        (string) ($entry['language'] ?? '')
                    );
            }
            ++$post_count;
        }

        foreach ($batch['terms'] as $entry) {
            if (is_callable($heartbeat)) { $heartbeat('plan'); }
            $term_id = absint($entry['termId'] ?? 0);
            $taxonomy = sanitize_key((string) ($entry['taxonomy'] ?? ''));
            if ($term_id < 1 || '' === $taxonomy) {
                continue;
            }
            if (is_array($entry['resolvedPlan'] ?? null)) {
                $plan = $entry['resolvedPlan'];
                $record_change_times($plan, $entry);
                if ($purge_enabled) {
                    $purge_plans[] = $plan;
                    foreach ($plan['semanticTags'] as $tag) { $semantic_tags[$tag] = $tag; }
                }
                if (!empty($entry['warm']) && 'related' === $warm_mode) {
                    $warm_plans[] = $this->recorded_affected_warm_plan($plan, (string) ($entry['language'] ?? ''));
                }
                ++$term_count;
                continue;
            }
            $plan = ($purge_enabled || 'related' === $warm_mode)
                ? $this->get_affected_url_plan_for_term($term_id, $taxonomy, (string) ($entry['language'] ?? ''), 'related' === $warm_mode)
                : $this->get_saved_object_warm_plan($term_id, $taxonomy, (string) ($entry['language'] ?? ''));
            $record_change_times($plan, $entry);
            if ($purge_enabled) { $purge_plans[] = $plan; }
            foreach ($purge_enabled ? $this->get_litespeed_semantic_invalidation_tags_for_term($term_id, $taxonomy) : array() as $semantic_tag) {
                $semantic_tags[$semantic_tag] = $semantic_tag;
            }
            if (!empty($entry['warm']) && 'off' !== $warm_mode) {
                $warm_plans[] = 'saved' === $warm_mode
                    ? $this->get_saved_object_warm_plan($term_id, $taxonomy, (string) ($entry['language'] ?? '')) : $plan;
            }
            ++$term_count;
        }

        $purge_plan = $this->merge_affected_url_plans($purge_plans);
        $warm_plan = $this->merge_affected_url_plans($warm_plans);
        $warm_plan['warmUrls'] = array_values(array_filter($warm_plan['warmUrls'],
            fn($url) => !$this->completed_warm_covers_change($url, $change_times[$this->normalize_url($url)] ?? 0)));
        $settings = $this->get_settings();
        $shared_warm_owns_litespeed_refill = !empty($warm_plan['warmUrls'])
            && 'off' !== $warm_mode
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'enqueue_targeted_warm_pipeline_urls');
        if (is_callable($heartbeat)) { $heartbeat('purge'); }
        $purged = empty($purge_plan['purgeUrls'])
            ? false
            : $this->purge_urls(
                $purge_plan['purgeUrls'],
                'related-burst',
                array(
                    '_content_change_times' => $change_times,
                    'post_count' => $post_count,
                    'term_count' => $term_count,
                    'reason' => sanitize_key((string) $reason),
                    'warm_url_count' => count($warm_plan['warmUrls']),
                    // The shared rebuild below owns selected HTML/Varnish refill.
                    // Keep native invalidation independent of the page-warm rate.
                    'varnish_refill' => false,
                    'litespeed_refill_managed_by_shared_warm' => $shared_warm_owns_litespeed_refill,
                )
            );

        if (is_callable($heartbeat)) { $heartbeat('purge-complete'); }
        $queue_result = $this->queue_affected_url_plan_rebuild(
            array(
                'purgeUrls' => $purge_plan['purgeUrls'],
                'warmUrls' => $warm_plan['warmUrls'],
            ),
            $reason
        );

        $litespeed_refill_fallback = array('success' => true, 'queued' => false, 'queuedUrlCount' => 0);
        if (
            $shared_warm_owns_litespeed_refill
            && (empty($queue_result['success']) || empty($queue_result['queued']) || max(0, (int) ($queue_result['queuedUrlCount'] ?? 0)) < 1)
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'enqueue_litespeed_invalidation_urls')
        ) {
            $litespeed_refill_fallback = Ultra_Cache_WP::enqueue_litespeed_invalidation_urls(
                (array) $purge_plan['purgeUrls'],
                class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'is_litespeed_stale_invalidation_enabled')
                    ? Ultra_Cache_WP::is_litespeed_stale_invalidation_enabled($settings)
                    : !empty($settings['staleWhileRevalidateEnabled']),
                'affected-warm-fallback',
                true
            );
        }

        $semantic_queue = $this->queue_litespeed_semantic_invalidation_tags(array_values($semantic_tags), 'semantic-' . sanitize_key((string) $reason));
        $queue_success = (empty($purge_plan['purgeUrls']) || $purged)
            && (empty($warm_plan['warmUrls']) || !empty($queue_result['success']))
            && (empty($semantic_tags) || !empty($semantic_queue['success']));

        return array(
            'success' => $queue_success,
            'purged' => (bool) $purged,
            'postCount' => $post_count,
            'termCount' => $term_count,
            'purgeUrlCount' => count($purge_plan['purgeUrls']),
            'warmUrlCount' => count($warm_plan['warmUrls']),
            'semanticTagCount' => count($semantic_tags),
            'semanticQueue' => $semantic_queue,
            'queue' => $queue_result,
            'liteSpeedRefillFallback' => $litespeed_refill_fallback,
        );
    }
}
