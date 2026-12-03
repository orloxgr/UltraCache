<?php
/**
 * Warm crawl runner and loopback execution.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Warm_Runner_Trait
{
        private $editor_meta_invalidations = array();
        private $terms_before_update = array();
        private $woocommerce_stock_before_update = array();

        /** Coalesce editor/import meta-only changes into the normal post purge plan. */
        public function handle_editor_post_meta_update($meta_ids, $post_id, $meta_key, $meta_value = null)
        {
            if (!$this->content_change_automation_enabled()) { return; }
            unset($meta_ids, $meta_value);
            $post_id = (int) $post_id;
            $meta_key = (string) $meta_key;
            if ($post_id < 1 || isset($this->editor_meta_invalidations[$post_id])
                || in_array($meta_key, array('_edit_lock', '_edit_last'), true)
                || 0 === strpos(ltrim($meta_key, '_'), 'ultracache_')) {
                return;
            }
            // Public frontend view/session counters must not evict a hot page.
            // is_admin() also includes anonymous admin-AJAX requests. Both admin
            // and REST writes need actual edit rights; CLI is an explicit backend.
            $editor_context = (defined('WP_CLI') && WP_CLI)
                || ((is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) && current_user_can('edit_post', $post_id));
            if (!$editor_context || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
                return;
            }
            $post = get_post($post_id);
            $type = $post ? get_post_type_object($post->post_type) : null;
            if (!$post || 'publish' !== $post->post_status || 'attachment' === $post->post_type
                || !$type || (empty($type->public) && empty($type->publicly_queryable))) {
                return;
            }
            $this->editor_meta_invalidations[$post_id] = true;
            $settings = $this->get_settings();
            $warm = $this->content_change_warm_requested();
            $this->record_affected_post_change($post_id, 'post-meta', $warm);
        }
        private function queue_affected_url_plan_rebuild(array $affected_plan, $reason)
        {
            $settings = $this->get_settings();
            if (!$this->content_change_warm_requested()) {
                return array(
                    'success' => true,
                    'queued' => false,
                    'queuedUrlCount' => 0,
                    'message' => __('Automatic warming after content changes is disabled.', 'ultracache'),
                );
            }

            $warm_urls = isset($affected_plan['warmUrls']) && is_array($affected_plan['warmUrls'])
                ? array_values($affected_plan['warmUrls'])
                : array();
            if (empty($warm_urls)) {
                return array(
                    'success' => true,
                    'queued' => false,
                    'queuedUrlCount' => 0,
                    'message' => __('No cacheable affected HTML URLs require rebuilding.', 'ultracache'),
                );
            }

            if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'enqueue_targeted_warm_pipeline_urls')) {
                return array(
                    'success' => false,
                    'queued' => false,
                    'queuedUrlCount' => 0,
                    'message' => __('The shared affected-page warm pipeline is unavailable.', 'ultracache'),
                );
            }

            $reason = sanitize_key((string) $reason);
            if (0 !== strpos($reason, 'affected-')) {
                $reason = 'affected-' . $reason;
            }

            return Ultra_Cache_WP::enqueue_targeted_warm_pipeline_urls(
                $warm_urls,
                false,
                substr($reason, 0, 32)
            );
        }

        /** Saved-only mode resolves one native object, without archive discovery. */
        private function get_saved_object_warm_plan($object_id, $taxonomy = '', $language_code = '')
        {
            $plan = $this->run_warm_language_context($language_code, function () use ($object_id, $taxonomy) {
                $urls = array();
                if ('' !== $taxonomy) {
                    $term = get_term($object_id, $taxonomy);
                    $url = $term && !is_wp_error($term) ? get_term_link($term) : false;
                    if (is_string($url)) { $this->append_related_url($urls, $url, $this->affected_taxonomy_source_key($taxonomy)); }
                } else {
                    $post = get_post($object_id);
                    if ($post && 'publish' === $post->post_status) {
                        $url = $this->safe_get_permalink($object_id);
                        if (is_string($url)) {
                            $this->append_related_url($urls, $url, $this->affected_post_source_key($post->post_type));
                            if ((int) get_option('page_on_front') === (int) $object_id || (int) get_option('page_for_posts') === (int) $object_id) {
                                $this->append_related_url($urls, $url, 'homepage');
                            }
                        }
                    }
                }
                return $this->filter_automatic_warm_plan_sources($this->build_affected_url_plan(array_values($urls)));
            });
            return function_exists('ultracache_multilingual_get_provider') && in_array(ultracache_multilingual_get_provider(), array('wpml', 'polylang'), true)
                ? $this->filter_wpml_affected_plan_warm_by_policy($plan, $language_code)
                : $this->expand_affected_url_plan_for_shared_object_renderings($plan);
        }
        private function exclude_post_permalink_from_affected_url_plan(array $affected_plan, $post_id, $language_code = '')
        {
            $post_id = (int) $post_id;
            if ($post_id <= 0) {
                return $affected_plan;
            }

            $front_page_id = (int) get_option('page_on_front');
            $posts_page_id = (int) get_option('page_for_posts');
            if ($post_id === $front_page_id || $post_id === $posts_page_id) {
                return $affected_plan;
            }

            $permalink = $this->run_warm_language_context(
                $language_code,
                function () use ($post_id) {
                    return $this->safe_get_permalink($post_id);
                }
            );
            $permalink = is_string($permalink) ? trim($permalink) : '';
            if ('' === $permalink) {
                return $affected_plan;
            }

            $permalinks = function_exists('ultracache_multilingual_expand_shared_object_public_urls')
                ? ultracache_multilingual_expand_shared_object_public_urls(array($permalink))
                : array($permalink);
            $excluded = array();
            foreach ($permalinks as $candidate) {
                $candidate = $this->normalize_url((string) $candidate);
                if ('' !== $candidate) {
                    $excluded[$candidate] = true;
                }
            }
            if (empty($excluded)) {
                return $affected_plan;
            }

            $affected_plan['warmUrls'] = array_values(array_filter(
                (array) ($affected_plan['warmUrls'] ?? array()),
                function ($url) use ($excluded) {
                    return !isset($excluded[$this->normalize_url($url)]);
                }
            ));

            return $affected_plan;
        }
        private function exclude_term_permalink_from_affected_url_plan(array $affected_plan, $term_id, $taxonomy, $language_code = '')
        {
            $term_id = absint($term_id);
            $taxonomy = sanitize_key((string) $taxonomy);
            if ($term_id < 1 || '' === $taxonomy) {
                return $affected_plan;
            }

            $term_link = $this->run_warm_language_context(
                $language_code,
                function () use ($term_id, $taxonomy) {
                    $url = get_term_link($term_id, $taxonomy);
                    return is_wp_error($url) ? '' : (string) $url;
                }
            );
            $term_link = trim((string) $term_link);
            if ('' === $term_link) {
                return $affected_plan;
            }

            $term_links = function_exists('ultracache_multilingual_expand_shared_object_public_urls')
                ? ultracache_multilingual_expand_shared_object_public_urls(array($term_link))
                : array($term_link);
            $excluded = array();
            foreach ($term_links as $candidate) {
                $candidate = $this->normalize_url((string) $candidate);
                if ('' !== $candidate) {
                    $excluded[$candidate] = true;
                }
            }
            if (empty($excluded)) {
                return $affected_plan;
            }

            $affected_plan['warmUrls'] = array_values(array_filter(
                (array) ($affected_plan['warmUrls'] ?? array()),
                function ($url) use ($excluded) {
                    return !isset($excluded[$this->normalize_url($url)]);
                }
            ));

            return $affected_plan;
        }

        /** Native Woo passes its already-loaded product before its stock SQL. */
        public function capture_woocommerce_stock_before_update($object)
        {
            if (!$this->content_change_automation_enabled() || !is_object($object)
                || !method_exists($object, 'get_id') || !method_exists($object, 'get_stock_quantity')) { return; }
            $this->woocommerce_stock_before_update[(int) $object->get_id()] = array('quantity' => $object->get_stock_quantity());
        }

        public function handle_woocommerce_object_update($object, $changed_props = null)
        {
            if (!$this->content_change_automation_enabled() || (is_array($changed_props) && !$changed_props)) { return; }
            $post_id = 0;

            if (is_numeric($object)) {
                $post_id = (int) $object;
            } elseif (is_object($object) && method_exists($object, 'get_id')) {
                $post_id = (int) $object->get_id();
            }

            if ($post_id <= 0) {
                return;
            }
            if (null === $changed_props && isset($this->woocommerce_stock_before_update[$post_id])
                && is_object($object) && method_exists($object, 'get_stock_quantity')) {
                $before = $this->woocommerce_stock_before_update[$post_id]['quantity'];
                unset($this->woocommerce_stock_before_update[$post_id]);
                if ((string) $before === (string) $object->get_stock_quantity()) { return; }
            }

            $this->handle_post_update($post_id);

            if (function_exists('wp_get_post_parent_id')) {
                $parent_id = (int) wp_get_post_parent_id($post_id);
                if ($parent_id > 0) {
                    $this->handle_post_update($parent_id);
                }
            }
        }
        /** Comment visibility/count changes retire the existing related HTML,
         * without resetting media/LCP discovery or scheduling a new warm.
         */
        public function handle_comment_update($post_id)
        {
            $this->record_affected_post_change((int) $post_id, 'comment-change', false);
        }

        public function handle_post_update($post_id, $post_after = null, $update = true, $post_before = null)
        {
            if (!$this->content_change_automation_enabled()) { return; }
            if ($update && $post_after instanceof WP_Post && $post_before instanceof WP_Post) {
                $changed = false;
                foreach (array('post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name',
                    'post_parent', 'menu_order', 'post_password', 'post_author', 'post_type',
                    'post_date', 'post_date_gmt', 'comment_status', 'ping_status') as $field) {
                    if ((string) $post_before->$field !== (string) $post_after->$field) { $changed = true; break; }
                }
                if (!$changed) { return; }
            }
            $post_id = (int) $post_id;
            if ($post_id <= 0 || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
                return;
            }

            if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
                return;
            }

            $post = get_post($post_id);
            if (!$post || 'auto-draft' === $post->post_status || 'revision' === $post->post_type) {
                return;
            }
            if ('publish' !== $post->post_status && !($post_before instanceof WP_Post && 'publish' === $post_before->post_status)) {
                return;
            }

            if (method_exists($this, 'ultracache_reset_lcp_observation_lifecycle_for_post')) {
                $this->ultracache_reset_lcp_observation_lifecycle_for_post($post_id);
            }

            $settings = $this->get_settings();
            $warm = $this->content_change_warm_requested();
            if ('publish' === $post->post_status) { unset($this->affected_url_request_batch['posts'][(string) $post_id]['resolvedPlan']); }
            $this->record_affected_post_change(
                $post_id,
                'publish' === $post->post_status ? 'post-save' : 'post-status',
                $warm
            );
        }
        /**
         * Reconcile one translated post after WPML has finalized translation state.
         *
         * save_post remains the normal WordPress trigger. This additive WPML hook
         * updates the coalesced record with the finalized language code and does
         * not create a sibling-translation purge fan-out.
         */
        public function handle_polylang_after_save_post($post_id)
        {
            $this->handle_wpml_after_save_post($post_id, 0, $this->get_wpml_post_language_code($post_id));
        }

        public function handle_polylang_after_save_term($term_id, $taxonomy)
        {
            $this->handle_term_update($term_id, 0, $taxonomy);
        }

        public function handle_wpml_after_save_post($post_id, $trid = 0, $language_code = '', $source_language = '')
        {
            if (!$this->content_change_automation_enabled() || !isset($this->affected_url_request_batch['posts'][(string) $post_id])) { return; }
            $post_id = absint($post_id);
            if ($post_id < 1 || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
                return;
            }

            $post = get_post($post_id);
            if (!$post || 'revision' === $post->post_type || 'auto-draft' === $post->post_status) {
                return;
            }

            $language_code = function_exists('ultracache_multilingual_normalize_language_code')
                ? ultracache_multilingual_normalize_language_code($language_code)
                : '';
            if ('' === $language_code && method_exists($this, 'get_wpml_post_language_code')) {
                $language_code = $this->get_wpml_post_language_code($post_id);
            }

            $settings = $this->get_settings();
            $warm = $this->content_change_warm_requested();
            $this->record_affected_post_change(
                $post_id,
                'wpml-post-save',
                $warm,
                $language_code
            );
        }

        public function handle_post_deletion($post_id)
        {
            if (!$this->content_change_automation_enabled()) { return; }
            $post_id = (int) $post_id;
            if ($post_id <= 0 || wp_is_post_revision($post_id)) { return; }
            $warm = 'related' === ($this->get_settings()['warm_after_save'] ?? 'off');
            if (empty($this->get_settings()['purge_after_save']) && !$warm) { return; }
            $language = $this->get_wpml_post_language_code($post_id);
            $plan = $this->exclude_post_permalink_from_affected_url_plan(
                $this->get_affected_url_plan_for_post($post_id, $language), $post_id, $language);
            $tags = !empty($this->get_settings()['purge_after_save']) ? $this->get_litespeed_semantic_invalidation_tags_for_post($post_id) : array();
            if ($this->record_affected_post_change($post_id, 'post-delete', $warm, $language)) {
                $this->affected_url_request_batch['posts'][(string) $post_id]['resolvedPlan'] = $this->resolved_affected_plan($plan, $tags);
            }
        }
        public function capture_term_before_update($term_id, $taxonomy)
        {
            if (!$this->content_change_automation_enabled()) { return; }
            $term = get_term($term_id, $taxonomy);
            if ($term && !is_wp_error($term)) { $this->terms_before_update[$taxonomy . ':' . $term_id] = clone $term; }
        }

        public function handle_term_update($term_id, $tt_id = 0, $taxonomy = '')
        {
            if (!$this->content_change_automation_enabled()) { return; }
            $term_id = (int) $term_id;
            $taxonomy = is_string($taxonomy) ? $taxonomy : '';
            if ($term_id <= 0 || '' === $taxonomy) {
                return;
            }

            $key = $taxonomy . ':' . $term_id;
            if (isset($this->terms_before_update[$key])) {
                $before = $this->terms_before_update[$key];
                unset($this->terms_before_update[$key]);
                $after = get_term($term_id, $taxonomy);
                if ($after && !is_wp_error($after)) {
                    $changed = false;
                    foreach (array('name', 'slug', 'description', 'parent') as $field) {
                        if ((string) $before->$field !== (string) $after->$field) { $changed = true; break; }
                    }
                    if (!$changed) { return; }
                }
            }

            $this->record_affected_term_change($term_id, $taxonomy, 'term-update', true);
        }
        public function handle_term_deletion($term_id, $taxonomy)
        {
            if (!$this->content_change_automation_enabled()) { return; }
            $term_id = absint($term_id); $taxonomy = sanitize_key((string) $taxonomy);
            $object = get_taxonomy($taxonomy);
            if ($term_id < 1 || !$object || empty($object->public)) { return; }
            $warm = 'related' === ($this->get_settings()['warm_after_save'] ?? 'off');
            if (empty($this->get_settings()['purge_after_save']) && !$warm) { return; }
            $language = $this->get_wpml_term_language_code($term_id, $taxonomy);
            $plan = $this->exclude_term_permalink_from_affected_url_plan(
                $this->get_affected_url_plan_for_term($term_id, $taxonomy, $language), $term_id, $taxonomy, $language);
            $tags = !empty($this->get_settings()['purge_after_save']) ? $this->get_litespeed_semantic_invalidation_tags_for_term($term_id, $taxonomy) : array();
            if ($this->record_affected_term_change($term_id, $taxonomy, 'term-delete', $warm, $language)) {
                $this->affected_url_request_batch['terms'][$taxonomy . ':' . $term_id]['resolvedPlan'] = $this->resolved_affected_plan($plan, $tags);
            }
        }

        public function handle_object_terms_set($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids = array())
        {
            if (!$this->content_change_automation_enabled()) { return; }
            $previous = array_values(array_unique(array_map('intval', (array) $old_tt_ids)));
            $current = array_values(array_unique(array_map('intval', $append ? array_merge((array) $old_tt_ids, (array) $tt_ids) : (array) $tt_ids)));
            sort($previous); sort($current);
            if ($previous === $current) { return; }
            $object_id = (int) $object_id;
            $taxonomy = is_string($taxonomy) ? $taxonomy : '';
            if ($object_id <= 0 || '' === $taxonomy || wp_is_post_revision($object_id)) {
                return;
            }

            $taxonomy_object = get_taxonomy($taxonomy);
            if (!$taxonomy_object || empty($taxonomy_object->public)) {
                return;
            }

            $post = get_post($object_id);
            if (!$post) {
                return;
            }

            $this->record_affected_term_assignment_change(
                $object_id,
                $taxonomy,
                (array) $terms,
                (array) $tt_ids,
                (array) $old_tt_ids,
                'publish' === $post->post_status
            );
        }
        public function handle_navigation_update($menu_id = 0, $menu_data = array())
        {
            $this->purge_urls(
                $this->get_all_language_site_front_urls(true),
                'navigation',
                array(
                    'menu_id' => (int) $menu_id,
                )
            );
        }
        public function handle_sidebars_widgets_update($old_value, $value)
        {
            if ($old_value === $value) {
                return;
            }

            $this->purge_urls($this->get_all_language_site_front_urls(true), 'widgets');
        }
        public function handle_front_page_option_change($old_value = null, $value = null)
        {
            if ((string) $old_value === (string) $value) {
                return;
            }

            $this->purge_urls($this->get_all_language_site_front_urls(true), 'front-settings');
        }
        public function handle_global_frontend_change()
        {
            $this->clear_runtime_font_css_map_cache();
            $this->delete_frontpage_css_bundle();
            $this->purge_urls($this->get_all_language_site_front_urls(true), 'global-front');
        }
        public function pre_render_page($post_id)
        {
            $post_id = (int) $post_id;
            if ($post_id <= 0 || wp_is_post_revision($post_id)) {
                return false;
            }

            $url = get_permalink($post_id);
            if (!$url) {
                return false;
            }

            $result = $this->warm_url($url);
            return !empty($result['success']);
        }
        private function is_html_loopback_response($response, $body = '')
        {
            $content_type = strtolower(trim((string) wp_remote_retrieve_header($response, 'content-type')));
            if ('' !== $content_type) {
                return false !== strpos($content_type, 'text/html') || false !== strpos($content_type, 'application/xhtml+xml');
            }

            $sample = ltrim((string) $body);
            if ('' === $sample) {
                return false;
            }

            $prefix = strtolower(substr($sample, 0, 512));
            return 0 === strpos($prefix, '<!doctype html') || 0 === strpos($prefix, '<html') || false !== strpos($prefix, '<html');
        }
        private function should_verify_loopback_ssl($url)
        {
            return !function_exists('ultracache_is_local_https_url') || !ultracache_is_local_https_url($url);
        }
        private function get_loopback_cache_status($response)
        {
            $header = wp_remote_retrieve_header($response, 'x-ultra-cache');
            $values = is_array($header) ? $header : explode(',', (string) $header);
            $status = '';

            foreach ($values as $value) {
                $candidate = strtoupper(trim((string) $value));
                if (in_array($candidate, array('BYPASS', 'SKIP', 'MISS', 'STORE', 'HIT', 'STALE'), true)) {
                    $status = $candidate;
                }
            }

            return $status;
        }
        private function get_loopback_cache_reason($response)
        {
            $header = wp_remote_retrieve_header($response, 'x-ultra-cache-reason');
            if (is_array($header)) {
                $header = end($header);
            }

            return sanitize_key((string) $header);
        }
        private function get_loopback_response_cookie_diagnostics($response)
        {
            $names_header = wp_remote_retrieve_header($response, 'x-ultra-cache-set-cookie-names');
            if (is_array($names_header)) {
                $names_header = implode(',', array_map('strval', $names_header));
            }
            $names = array();
            foreach (explode(',', (string) $names_header) as $name) {
                $name = preg_replace('/[^A-Za-z0-9_\-.]/', '', trim((string) $name));
                if ('' !== (string) $name) {
                    $names[(string) $name] = (string) $name;
                }
            }

            $policy = wp_remote_retrieve_header($response, 'x-ultra-cache-response-cookie-policy');
            if (is_array($policy)) {
                $policy = end($policy);
            }

            return array(
                'names' => array_values($names),
                'policy' => sanitize_key((string) $policy),
            );
        }
        private function get_loopback_cache_rejection_message($response)
        {
            $status = $this->get_loopback_cache_status($response);
            if (!in_array($status, array('BYPASS', 'SKIP'), true)) {
                return '';
            }

            $reason = $this->get_loopback_cache_reason($response);

            if (0 === strpos($reason, 'session-bound-nonce-')) {
                /* translators: %s: WordPress nonce action. */
                return sprintf(__('The page generated a visitor-specific nonce (%s). Its HTML cannot be shared between sessions.', 'ultracache'), substr($reason, strlen('session-bound-nonce-')));
            }

            if ('write-failed' === $reason) {
                // Manual warm-up performs its own controlled cache-file write from the
                // fetched HTML below. A frontend loopback storage miss should not stop
                // the manual warm-up when the response itself is a cacheable 200 HTML page.
                return '';
            }

            if ('' !== $reason) {
                /* translators: %s: cache bypass reason. */
                $message = __('Page is not cacheable (%s).', 'ultracache');
                return sprintf($message, $reason);
            }

            return __('Page is not cacheable.', 'ultracache');
        }
        private function get_runtime_locks_dir()
        {
            return trailingslashit(ULTRACACHE_CACHE_DIR) . 'locks/';
        }
        private function is_runtime_lock_file_path($file)
        {
            $file = wp_normalize_path((string) $file);
            if ('' === $file || is_link($file) || '.lock' !== substr($file, -5)) {
                return false;
            }

            $dir = wp_normalize_path($this->get_runtime_locks_dir());
            if (function_exists('ultracache_path_has_dir_prefix')) {
                if (!ultracache_path_has_dir_prefix($file, $dir)) {
                    return false;
                }
            } elseif (0 !== strpos($file, trailingslashit($dir))) {
                return false;
            }

            $base = basename($file);
            return (bool) preg_match('/^(?:purge-all|page-cache-write-[a-f0-9]{32}|page-cache-build-(?:[a-f0-9]{32}|slot-[0-9]+)|css-(?:bundle|entry)-[a-f0-9]{32})\.lock$/i', $base);
        }
        /** Open a native mutex without requiring writable diagnostic payloads. */
        private function acquire_runtime_lock_handle($file, $mode, &$busy = null, $deadline = 0, $context = 'runtime-lock')
        {
            $busy = false;
            while (true) {
                $cause = '';
                $target = $this->resolve_runtime_lock_target($file, $cause);
                if ('' === $target) {
                    $this->set_cache_write_error('runtime_lock_path_failed', $cause,
                        array('file' => $file, 'stage' => 'lock-target', 'context' => $context));
                    return false;
                }
                $handle = $this->page_cache_file_operation(static fn() => fopen($target, 'c'), $cause);
                if (!$handle) {
                    $handle = $this->page_cache_file_operation(static fn() => fopen($target, 'rb'), $cause);
                }
                if (!$handle) {
                    $this->set_cache_write_error('runtime_lock_open_failed', 'Could not open native cache coordination: ' . $cause,
                        array('file' => $file, 'stage' => 'lock-open', 'context' => $context, 'nativeCause' => $cause));
                    return false;
                }
                do {
                    $would_block = 0;
                    $locked = $this->page_cache_file_operation(static function () use ($handle, $mode, &$would_block) {
                        return flock($handle, $mode, $would_block);
                    }, $cause);
                    if ($locked || !$would_block || $deadline <= 0 || microtime(true) >= $deadline) { break; }
                    usleep(10000);
                } while (true);
                if (!$locked) {
                    @fclose($handle); $busy = (bool) $would_block;
                    if (!$busy) {
                        $this->set_cache_write_error('runtime_lock_failed', 'Could not acquire native cache coordination: ' . $cause,
                            array('file' => $file, 'stage' => 'lock-acquire', 'context' => $context, 'nativeCause' => $cause));
                    }
                    return false;
                }
                if ($this->runtime_lock_handle_names_path($handle, $file, $cause)) { return $handle; }
                @flock($handle, LOCK_UN); @fclose($handle);
                if ('' !== $cause) {
                    $this->set_cache_write_error('runtime_lock_identity_failed', 'Could not observe the owned cache coordination file: ' . $cause,
                        array('file' => $file, 'stage' => 'lock-identity', 'context' => $context, 'nativeCause' => $cause));
                    return false;
                }
                // A real owner removed/replaced the entry while this FD was
                // queued. Reopen the named resource instead of owning an orphan.
            }
        }

        /** Resolve the actual mutex target before a create-capable native open. */
        private function resolve_runtime_lock_target($file, &$cause)
        {
            $cause = ''; $target = wp_normalize_path((string) $file); $seen = array();
            clearstatcache(true, $target);
            while (is_link($target)) {
                if (isset($seen[$target])) { $cause = 'The cache coordination link contains a cycle.'; return ''; }
                $seen[$target] = true;
                $link = $this->page_cache_file_operation(static fn() => readlink($target), $cause);
                if (!is_string($link) || '' === $link) { return ''; }
                $link = wp_normalize_path($link);
                $target = preg_match('#^(?:[a-zA-Z]:/|/)#', $link) ? $link : dirname($target) . '/' . $link;
                $target = ultracache_normalize_filesystem_path_for_guard($target);
                clearstatcache(true, $target);
            }
            $target = ultracache_normalize_filesystem_path_for_guard($target);
            if (!ultracache_is_allowed_writable_path($target, 'runtime-lock')) {
                $cause = 'The cache coordination target is outside trusted writable storage.';
                return '';
            }
            return $target;
        }

        private function runtime_lock_handle_names_path($handle, $file, &$cause)
        {
            $cause = ''; clearstatcache(true, $file);
            $opened = $this->page_cache_file_operation(static fn() => fstat($handle), $cause);
            if (!is_array($opened)) { return false; }
            $named = $this->page_cache_file_operation(static fn() => stat($file), $cause);
            if (!is_array($named)) {
                $observation = '';
                if ($this->page_cache_data_path_is_absent($file, $observation)) { $cause = ''; return false; }
                // The name can be recreated between stat and the parent listing.
                // Compare that current inode before treating the earlier absence
                // as a storage failure. A replacement makes the caller reopen it.
                clearstatcache(true, $file);
                $retry_cause = '';
                $named = $this->page_cache_file_operation(static fn() => stat($file), $retry_cause);
                if (!is_array($named)) {
                    $cause .= '' !== $observation ? ' | ' . $observation : '';
                    $cause .= '' !== $retry_cause ? ' | ' . $retry_cause : '';
                    return false;
                }
            }
            $cause = '';
            if (0100000 !== ($named['mode'] & 0170000)) {
                $cause = 'The named coordination entry is not a regular file.';
                return false;
            }
            return $opened['dev'] === $named['dev'] && $opened['ino'] === $named['ino'];
        }

        private function delete_runtime_lock_file($file, $context = 'runtime_lock_release', $owned_handle = null)
        {
            $file = wp_normalize_path((string) $file);
            if ('' === $file || !$this->is_runtime_lock_file_path($file)) { return false; }
            $temporary = !is_resource($owned_handle); $busy = false;
            $handle = $temporary ? $this->acquire_runtime_lock_handle($file, LOCK_EX | LOCK_NB, $busy, 0, $context) : $owned_handle;
            if (!$handle) { return false; }
            try {
                $cause = '';
                if (!$this->runtime_lock_handle_names_path($handle, $file, $cause)) {
                    if ('' === $cause) { return true; } // This owner's entry is already gone; do not delete its replacement.
                    $this->set_cache_write_error('runtime_lock_identity_failed', $cause, array('file' => $file, 'stage' => 'lock-delete', 'context' => $context));
                    return false;
                }
                return $this->delete_page_cache_data_path($file, false, $context);
            } finally {
                if ($temporary) { @flock($handle, LOCK_UN); @fclose($handle); }
            }
        }

        private function is_runtime_lock_active($name)
        {
            if ('' === (string) $name) { return false; }
            $busy = false;
            // Admission readers are not purges. Probe only for the exclusive
            // purge owner without conflicting with those short shared entries.
            $mode = 'purge-all' === (string) $name ? LOCK_SH | LOCK_NB : LOCK_EX | LOCK_NB;
            $handle = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file($name), $mode, $busy, 0, 'runtime-owner-probe');
            if (!$handle) { return $busy ? true : null; }
            @flock($handle, LOCK_UN); @fclose($handle);
            return false;
        }

        private function acquire_runtime_lock($name, $ttl = 180, &$busy = null, $blocking = false)
        {
            $busy = false;
            $name = (string) $name;
            if ('' === $name) {
                return false;
            }

            if (isset($this->runtime_locks[$name]) || ('purge-all' === $name
                && (!empty($this->page_cache_mutation_locks) || $this->has_page_cache_publication_readers()))) {
                // Preserve the existing reentrant rejection; do not wait on our own FD.
                return false;
            }

            if ('purge-all' !== $name && false !== $this->is_runtime_lock_active('purge-all')) {
                return false;
            }

            $this->maybe_cleanup_stale_runtime_locks();

            $file = $this->get_runtime_lock_file($name);
            $handle = $this->acquire_runtime_lock_handle($file, ('purge-all' === $name || $blocking) ? LOCK_EX : LOCK_EX | LOCK_NB, $busy);
            if (!$handle) { return false; }

            if ('purge-all' === $name) {
                $path = $this->get_runtime_lock_file('page-cache-publication');
                $barrier_busy = false;
                $barrier = $this->acquire_runtime_lock_handle($path, LOCK_EX, $barrier_busy, 0, 'purge-publication');
                if (!$barrier) {
                    @flock($handle, LOCK_UN); @fclose($handle);
                    return false;
                }
                $this->runtime_publication_barriers[$name] = $barrier;
            }

            $this->runtime_locks[$name] = $handle;
            return true;
        }
        private function maybe_cleanup_stale_runtime_locks()
        {
            static $checked = false;
            if ($checked) {
                return 0;
            }
            $checked = true;

            // Keep the normal HIT/MISS path cheap. Locks are also deleted on normal release;
            // this maintenance only handles orphaned files left by timeouts/fatals/killed PHP workers.
            if (wp_rand(1, 200) !== 1 && '1' !== sanitize_text_field(ultracache_query_value('ultracache_lock_maintenance'))) {
                return 0;
            }

            return $this->cleanup_stale_runtime_locks(2 * HOUR_IN_SECONDS, 250);
        }
        private function cleanup_stale_runtime_locks($age_seconds = 7200, $max_delete = 250)
        {
            $dir = $this->get_runtime_locks_dir();
            if (!is_dir($dir) || !is_readable($dir)) {
                return 0;
            }

            $age_seconds = max(300, (int) $age_seconds);
            $max_delete = max(1, min(1000, (int) $max_delete));
            $now = time();
            $deleted = 0;
            $files = (array) glob(trailingslashit($dir) . '*.lock');

            foreach ($files as $file) {
                $file = wp_normalize_path((string) $file);
                if (!$this->is_runtime_lock_file_path($file) || !is_file($file)) {
                    continue;
                }
                if ('purge-all.lock' === basename($file)) { continue; }
                $mtime = $this->page_cache_data_file_mtime($file, 'runtime_lock_cleanup');
                if (!$mtime || ($now - (int) $mtime) < $age_seconds) {
                    continue;
                }

                if ($this->delete_runtime_lock_file($file, 'runtime_lock_cleanup')) {
                    $deleted++;
                }
                if ($deleted >= $max_delete) {
                    break;
                }
            }

            if ($deleted > 0) {
                $this->record_cache_event('runtime-lock-cleanup', array(
                    'deleted' => $deleted,
                    'age_seconds' => $age_seconds,
                ));
            }

            return $deleted;
        }
        private function release_runtime_lock($name, $delete_file = true)
        {
            $name = (string) $name;
            if (empty($this->runtime_locks[$name])) {
                return;
            }

            $handle = $this->runtime_locks[$name];
            $file = $delete_file && 'purge-all' !== $name ? $this->get_runtime_lock_file($name) : '';

            if ($delete_file && '' !== $file && is_string($file)) {
                $this->delete_runtime_lock_file($file, 'runtime_lock_release', $handle);
            }
            @flock($handle, LOCK_UN); @fclose($handle);
            unset($this->runtime_locks[$name]);

            if (isset($this->runtime_publication_barriers[$name])) {
                $barrier = $this->runtime_publication_barriers[$name];
                unset($this->runtime_publication_barriers[$name]);
                @flock($barrier, LOCK_UN); @fclose($barrier);
            }
        }
        private function is_authenticated_ultracache_internal_warm_request()
        {
            return function_exists('ultracache_is_authenticated_internal_request')
                && ultracache_is_authenticated_internal_request('warm');
        }

        private function is_ultracache_internal_loopback_request()
        {
            return function_exists('ultracache_is_authenticated_internal_request')
                && ultracache_is_authenticated_internal_request();
        }
        public function warm_url($url, array $args = array())
        {
            $args = is_array($args) ? $args : array();

            // A direct caller that requests targeted invalidation must enter the
            // shared page pipeline first; its purge and writers coordinate at
            // their actual cache resources. The pipeline removes this flag before
            // delegating back to warm_url(), preventing recursion.
            if (!empty($args['purge_target_first']) && method_exists($this, 'warm_page_pipeline')) {
                if (empty($args['warm_context'])) {
                    $args['warm_context'] = 'manual';
                }
                return $this->warm_page_pipeline($url, $args);
            }

            if (isset($args['_warm_public_contexts'])) {
                return $this->warm_selected_public_contexts($url, $args);
            }

            // A requested warm remains requested after an actual purge: read a
            // fresh source instead of publishing the response that preceded it.
            do {
                $source = $this->capture_page_cache_source($url);
                $invalidated = false;
                $previous_esi = $this->collector_esi_provenance();
                try { $result = $this->warm_url_from_source($url, $args, $source, $invalidated); }
                finally {
                    $this->ultracache_issued_esi_directives = $previous_esi['varnish'];
                    $this->litespeed_esi_issued_blocks = $previous_esi['litespeed'];
                    $this->release_page_cache_source($source);
                }
                if ($invalidated) {
                    $this->record_cache_event('warm-source-invalidated-by-purge', array('url' => $url));
                }
            } while ($invalidated);
            return $result;
        }

        private function warm_url_from_source($url, array $args, array $source, &$invalidated)
        {
            return $this->with_collector_operation(function () use ($url,$args,$source,&$invalidated) {
                return $this->warm_url_from_owned_source($url,$args,$source,$invalidated);
            });
        }

        private function warm_url_from_owned_source($url, array $args, array $source, &$invalidated)
        {
            $heartbeat = isset($args['_warm_pipeline_heartbeat']) && is_callable($args['_warm_pipeline_heartbeat'])
                ? $args['_warm_pipeline_heartbeat']
                : null;
            unset($args['_warm_pipeline_heartbeat']);
            $run_heartbeat = static function ($stage) use ($heartbeat) {
                if (!is_callable($heartbeat)) {
                    return true;
                }
                try {
                    return false !== call_user_func($heartbeat, sanitize_key((string) $stage));
                } catch (Throwable $error) {
                    unset($error);
                    return false;
                }
            };
            $ownership_lost_result = static function ($url, array $buckets = array(), array $files = array()) {
                return array(
                    'success' => false,
                    'cached' => false,
                    'skipped' => false,
                    'retryable' => true,
                    'terminal' => false,
                    'ownershipLost' => true,
                    'failureClass' => 'ownership-lost',
                    'url' => esc_url_raw((string) $url),
                    'message' => __('Warm-up ownership expired or was transferred before the current HTML stage completed.', 'ultracache'),
                    'files' => array_values($files),
                    'buckets' => array_values($buckets),
                );
            };
            $ignore_runtime_bypass = !empty($args['ignore_runtime_bypass']);
            $force_refresh = !empty($args['force_refresh']);
            $force_apache_static_alias = !empty($args['force_apache_static_alias']);
            $settings_for_warm = $this->get_settings();
            $requested_public_cookies = null;
            if (array_key_exists('public_cookies', $args)) {
                $requested_public_cookies = is_array($args['public_cookies'])
                    ? $this->normalize_warm_public_cookies($args['public_cookies']) : false;
                if (false === $requested_public_cookies) {
                    return array('success' => false, 'cached' => false, 'terminal' => true,
                        'failureClass' => 'warm-public-context-invalid', 'message' => __('The public warm context is invalid.', 'ultracache'));
                }
            }
            $warm_esi_enabled = ultracache_litespeed_esi_is_enabled() || ultracache_varnish_esi_is_enabled();
            $url = esc_url_raw((string) $url);
            if (!$this->is_cacheable_local_url($url)) {
                $result = array(
                    'success' => false,
                    'cached'  => false,
                    'url'     => $url,
                    'message' => __('Only local site URLs can be warmed.', 'ultracache'),
                    'files'   => array(),
                );

                return $result;
            }

            if ($this->should_bypass_preload_url($url, array('ignore_runtime_bypass' => $ignore_runtime_bypass))) {
                $bypass_reason = (string) $this->last_bypass_reason;
                $bypass_message = 'URL is configured to bypass cache: ' . $bypass_reason;
                if ('donotcachepage' === strtolower($bypass_reason)) {
                    $bypass_message .= ' (DONOTCACHEPAGE was set during the warm request; this is commonly caused by debugging/logged-in tooling such as Query Monitor, admin-bar integrations, or plugins that intentionally bypass page cache.)';
                }
                $result = array(
                    'success' => false,
                    'cached'  => false,
                    'skipped' => true,
                    'url'     => $url,
                    'message' => $bypass_message,
                    'files'   => array(),
                );

                return $result;
            }

            // An upgrade changes the guest declaration. Waiting for shutdown
            // would send this first loopback with the old native policy.
            Ultra_Cache_Public_Selection_Registration::prepare_warm();
            // One authenticated source render and one final publication for this
            // selected cookie context. Image support is negotiated in the markup.
            $buckets = array('html');

            $skip_css_bundle = !empty($args['skip_css_bundle']);
            $css_bundle_requested = !$skip_css_bundle && !empty($args['build_css_bundle']);
            $css_bundle_result = array();

            $cached_files = array();
            $completed_public_cookies = null;
            $cached_buckets = array();
            $failed_buckets = array();
            $bucket_errors = array();
            $dependency_warnings = array();
            $response_cookie_names_observed = array();
            $response_cookie_policies_observed = array();
            $last_error = '';
            $retryable_failure = false;
            $terminal_failure = false;
            $internal_request_token = function_exists('ultracache_create_runtime_control_token')
                ? ultracache_create_runtime_control_token()
                : '';
            $force_refresh_details = array();
            $force_refresh_reached_bucket_count = 0;
            if ('' === $internal_request_token) {
                $result = array(
                    'success' => false,
                    'cached'  => false,
                    'url'     => $url,
                    'message' => __('Could not authenticate the internal cache warm request.', 'ultracache'),
                    'files'   => array(),
                    'buckets' => $buckets,
                );

                return $result;
            }

            foreach ($buckets as $request_bucket) {
                $request_url = $url;
                if ($force_refresh && empty($settings_for_warm['unused_php_session_cache_enabled'])) {
                    $request_nonce = function_exists('wp_generate_uuid4')
                        ? str_replace('-', '', wp_generate_uuid4())
                        : wp_generate_password(24, false, false);
                    $request_url = add_query_arg(
                        array(
                            'ultracache_revalidate' => '1',
                            'ultracache_rt'         => $internal_request_token,
                            'ultracache_rv'         => substr((string) $request_nonce, 0, 32),
                        ),
                        $url
                    );
                }
                if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $request_bucket) . '-before')) {
                    return $ownership_lost_result($url, $buckets, $cached_files);
                }
                $accept_header = ultracache_get_html_request_accept();
                $php_session_admission = array();
                $native_session_source = null;
                $request_timeout = 0; // The server owns execution limits.
                $request_args = array(
                    'method'      => 'GET',
                    'timeout'     => $request_timeout,
                    'redirection' => 0,
                    'sslverify'   => $this->should_verify_loopback_ssl($url),
                    'user-agent'  => 'Mozilla/5.0 (compatible; UltraCache-Warm/' . ULTRACACHE_VERSION . '; +https://wordpress.org)',
                    'headers'     => array_filter(
                        array(
                            'Accept'                          => $accept_header,
                            'PageSpeed'                       => 'off',
                            'ModPagespeed'                    => 'off',
                            'X-UltraCache-Warm'               => '1',
                            'X-UltraCache-Internal-Request'   => '1',
                            'X-UltraCache-Warm-Source'        => 'raw-v1',
                            'X-UltraCache-Warm-Registry'      => '1',
                            'X-UltraCache-Force-Refresh'      => $force_refresh ? '1' : '',
                            'X-UltraCache-Revalidate'         => $force_refresh ? '1' : '',
                            'X-UltraCache-Runtime-Token'              => $internal_request_token,
                            'X-UltraCache-VCL-Signature'      => $force_refresh && function_exists('ultracache_get_varnish_revalidation_vcl_signature') ? ultracache_get_varnish_revalidation_vcl_signature() : '',
                            'Cache-Control'                   => 'no-cache, no-store, must-revalidate, max-age=0',
                            'Pragma'                          => 'no-cache',
                        )
                    ),
                );
                if ($requested_public_cookies) {
                    $request_args['headers']['Cookie'] = ultracache_page_cache_public_cookie_header($requested_public_cookies);
                }
                if (!empty($settings_for_warm['unused_php_session_cache_enabled'])) {
                    require_once __DIR__.'/../session/class-php-session-source.php';
                    $native_session_source = Ultra_Cache_Collector_Store::create_session_observation($url,$this->collector_settings_identity(),'native');
                    if (is_wp_error($native_session_source)) {
                        return array('success'=>false,'cached'=>false,'url'=>$url,'message'=>$native_session_source->get_error_message(),
                            'failureClass'=>'session-source-unavailable','retryable'=>false,'terminal'=>true);
                    }
                    // A fresh native control is the normal Warm source GET,
                    // with one-use provenance. It reaches origin even when a
                    // previous public proxy object exists, without cache-busting.
                    $request_args['headers'] = array_merge($request_args['headers'],
                        Ultra_Cache_PHP_Session_Source::request_headers($native_session_source,$accept_header));
                }
                $response = ultracache_safe_loopback_remote_request($request_url, $request_args, 'warm_url');

                if (is_wp_error($response)) {
                    $last_error = $response->get_error_message();
                    $retryable_failure = true;
                    if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $request_bucket) . '-after')) {
                        return $ownership_lost_result($url, $buckets, $cached_files);
                    }
                    continue;
                }

                if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $request_bucket) . '-network-after')) {
                    return $ownership_lost_result($url, $buckets, $cached_files);
                }
                $code = (int) wp_remote_retrieve_response_code($response);
                $html = wp_remote_retrieve_body($response);
                $response_headers = wp_remote_retrieve_headers($response);
                $warm_body_contract = strtolower(trim((string) wp_remote_retrieve_header($response, 'x-ultracache-warm-body-contract')));
                $response_body_is_raw = 'raw-v1' === $warm_body_contract;
                $litespeed_semantic_tags = null;
                $litespeed_tag_header = trim((string) wp_remote_retrieve_header($response, 'x-litespeed-tag'));
                if ('' !== $litespeed_tag_header) {
                    $candidate_litespeed_tags = preg_split('/\s*,\s*/', $litespeed_tag_header);
                    $candidate_litespeed_tags = is_array($candidate_litespeed_tags) ? $candidate_litespeed_tags : array();
                    $litespeed_semantic_tags = function_exists('ultracache_normalize_litespeed_cache_tags')
                        ? ultracache_normalize_litespeed_cache_tags($candidate_litespeed_tags, 0)
                        : array_values(array_unique(array_filter(array_map('strval', $candidate_litespeed_tags))));
                }
                $response_cookie_diagnostics = $this->get_loopback_response_cookie_diagnostics($response);
                foreach ((array) ($response_cookie_diagnostics['names'] ?? array()) as $response_cookie_name) {
                    $response_cookie_names_observed[(string) $response_cookie_name] = (string) $response_cookie_name;
                }
                $response_cookie_policy = sanitize_key((string) ($response_cookie_diagnostics['policy'] ?? ''));
                if ('' !== $response_cookie_policy) {
                    $response_cookie_policies_observed[$response_cookie_policy] = $response_cookie_policy;
                }
                if ($force_refresh) {
                    $force_refresh_marker = trim((string) wp_remote_retrieve_header($response, 'x-ultra-cache-force-refresh'));
                    $reached_origin = 'wp-engine' === strtolower($force_refresh_marker);
                    if ($reached_origin) {
                        ++$force_refresh_reached_bucket_count;
                    }
                    $force_refresh_details[] = array(
                        'bucket' => (string) $request_bucket,
                        'httpCode' => $code,
                        'reachedOrigin' => $reached_origin,
                        'marker' => sanitize_text_field($force_refresh_marker),
                        'bodyContract' => sanitize_key($warm_body_contract),
                        'responseBodyRaw' => $response_body_is_raw,
                        'transport' => 'public-route',
                        'headers' => array(
                            'via' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'via')),
                            'server' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'server')),
                            'xVarnish' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-varnish')),
                            'xVarnishCache' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-varnish-cache')),
                            'xCache' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-cache')),
                            'xCacheStatus' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-cache-status')),
                            'xProxyCache' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-proxy-cache')),
                            'age' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'age')),
                            'ultraCache' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-ultra-cache')),
                            'ultraCacheSource' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-ultra-cache-source')),
                            'ultraCacheVariant' => sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-ultracache-variant')),
                            'responseCookieNames' => array_values((array) ($response_cookie_diagnostics['names'] ?? array())),
                            'responseCookiePolicy' => $response_cookie_policy,
                        ),
                    );
                }
                if (200 !== $code || empty($html)) {
                    $is_redirect = in_array($code, array(301, 302, 303, 307, 308), true);
                    $delivery_error = (string) wp_remote_retrieve_header($response, 'x-ultracache-delivery-error');
                    $delivery_error = preg_match('/\A[a-z][a-z0-9-]{0,95}\z/D', $delivery_error) ? $delivery_error : '';
                    $last_error = $is_redirect
                        ? 'Remote page redirected; the exact queued URL was not warmed.'
                        : (200 !== $code ? sprintf('Remote page returned HTTP %d instead of HTTP 200.', $code) : 'Remote page returned an empty body.');
                    if ('' !== $delivery_error) {
                        $last_error .= ' UltraCache delivery: ' . $delivery_error . '.';
                    }
                    $http_retryable = 0 === $code || 408 === $code || 425 === $code || 429 === $code || $code >= 500 || (200 === $code && empty($html));
                    $retryable_failure = $retryable_failure || $http_retryable;
                    $terminal_failure = $terminal_failure || !$http_retryable;
                    $request_retryable = $retryable_failure && !$terminal_failure;
                    $redirect_url = '';
                    if ($is_redirect) {
                        $location = trim((string) wp_remote_retrieve_header($response, 'location'));
                        if ('' !== $location && class_exists('WP_Http') && method_exists('WP_Http', 'make_absolute_url')) {
                            $location = WP_Http::make_absolute_url($location, $url);
                        }
                        $location = esc_url_raw($location);
                        if ('' !== $location) {
                            $location = wp_http_validate_url($location) ? $location : '';
                        }
                        if ('' !== $location
                            && function_exists('ultracache_is_strict_frontend_loopback_url')
                            && ultracache_is_strict_frontend_loopback_url($location)) {
                            $redirect_url = $location;
                        }
                    }
                    $result = array(
                        'success'  => false,
                        'cached'   => false,
                        // A terminal HTTP rejection is still a failed warm,
                        // not an intentional cache-policy exclusion.
                        'skipped'  => false,
                        'retryable' => $request_retryable,
                        'terminal' => !$request_retryable,
                        'failureClass' => $is_redirect ? 'canonical-redirect' : ($request_retryable ? 'http-transient' : (200 === $code ? 'empty-response' : 'http-terminal')),
                        'url'      => $url,
                        'redirectUrl' => $redirect_url,
                        'message'  => $last_error,
                        'files'    => $cached_files,
                        'buckets'  => $buckets,
                        'httpCode' => $code,
                        'deliveryError' => $delivery_error,
                    );
                    if ($force_refresh) {
                        $result['forceRefreshRequested'] = true;
                        $result['forceRefreshReachedOrigin'] = false;
                        $result['forceRefreshDetails'] = $force_refresh_details;
                    }
                    if ($css_bundle_requested) {
                        $result['cssBundle'] = array('success' => false, 'skipped' => true, 'outcome' => 'dependency-skipped', 'message' => __('CSS bundle was not built because the page request failed.', 'ultracache'));
                    }

                    return $result;
                }

                if (!$this->is_html_loopback_response($response, $html)) {
                    $last_error = 'Remote page did not return an HTML Content-Type.';
                    $result = array(
                        'success' => false,
                        'cached'  => false,
                        'skipped' => true,
                        'retryable' => false,
                        'terminal' => true,
                        'failureClass' => 'non-html-response',
                        'url'     => $url,
                        'message' => $last_error,
                        'files'   => array(),
                        'buckets' => $buckets,
                    );
                    if ($css_bundle_requested) {
                        $result['cssBundle'] = array('success' => false, 'skipped' => true, 'outcome' => 'dependency-skipped', 'message' => __('CSS bundle skipped because the remote response was not HTML.', 'ultracache'));
                    }

                    return $result;
                }

                $cache_rejection_message = $this->get_loopback_cache_rejection_message($response);
                $native_source_facts = array();
                if ($native_session_source !== null) {
                    $observed = Ultra_Cache_Collector_Store::read_session_observation($native_session_source['observation_key']);
                    $native_source_facts = is_wp_error($observed) ? null : json_decode($observed['body_facts'],true);
                    if (!is_array($native_source_facts) || ($native_source_facts['sourceKind'] ?? '') !== 'native'
                        || ($native_source_facts['bodyHash'] ?? '') !== hash('sha256',$html)
                        || empty($native_source_facts['settingsCurrent']) || !empty($native_source_facts['reason'])
                        || !empty($native_source_facts['partialOutput']) || !empty($native_source_facts['headersAlreadySent'])
                        || wp_remote_retrieve_header($response,'x-ultracache-session-source') !== 'observed') {
                        $cache_rejection_message = 'The private native Warm source did not return complete current provenance.';
                        $native_source_facts = array();
                    } elseif (empty($native_source_facts['nativeSessionPresent'])
                        && (!empty($native_source_facts['applicationPrivacy']) || !empty($native_source_facts['donotcachepage'])
                            || !empty($native_source_facts['sessionBoundNonce']) || !empty($native_source_facts['storeReason'])
                            || empty($native_source_facts['eligibility']['cacheable']))) {
                        $cache_rejection_message = 'The native Warm source retained a private application policy: '
                            .($native_source_facts['storeReason'] ?: ($native_source_facts['eligibility']['reason'] ?? 'application-private')).'.';
                    }
                }
                if (!empty($settings_for_warm['unused_php_session_cache_enabled'])
                    && !empty($native_source_facts['nativeSessionPresent'])) {
                    require_once __DIR__.'/../session/class-php-session-probe.php';
                    $session_source = Ultra_Cache_PHP_Session_Probe::run($url,$accept_header,$run_heartbeat,
                        static fn($body,$registry,$approval,$proof)=>array('body'=>$body,'registry'=>$registry,'approval'=>$approval,'proof'=>$proof));
                    if (!is_wp_error($session_source)) {
                        $html = $session_source['body']; $php_session_admission = $session_source['approval'];
                        // This is an internal public-source result, not a copy of
                        // any probe visitor's response cookies or transport policy.
                        $response = array('response'=>array('code'=>200),'body'=>$html,
                            'headers'=>array('x-ultracache-warm-registry'=>$session_source['registry']));
                        $cache_rejection_message = '';
                    } else {
                        $cache_rejection_message .= ' '.$session_source->get_error_message();
                    }
                }
                if ('' !== $cache_rejection_message) {
                    $last_error = $cache_rejection_message;
                    $result = array(
                        'success' => false,
                        'cached'  => false,
                        'skipped' => true,
                        'retryable' => false,
                        'terminal' => true,
                        'failureClass' => 'cache-rejected',
                        'url'     => $url,
                        'message' => $last_error,
                        'files'   => array(),
                        'buckets' => $buckets,
                        'responseCookieNames' => array_values($response_cookie_names_observed),
                        'responseCookiePolicies' => array_values($response_cookie_policies_observed),
                    );
                    if ($css_bundle_requested) {
                        $result['cssBundle'] = array('success' => false, 'skipped' => true, 'outcome' => 'dependency-skipped', 'message' => __('CSS bundle skipped because the page rejected cache storage.', 'ultracache'));
                    }

                    return $result;
                }

                $source_html = (string) $html;
                $bucket = $request_bucket;

                do {
                    if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $bucket) . '-storage-before')) {
                        return $ownership_lost_result($url, $buckets, $cached_files);
                    }

                    $bucket_html = $source_html;
                    $committed_snapshot = null;
                    $collector_result = null;
                    $registry = null;
                    $public_cookies = array();
                    // Every real source may issue a public Variant, including
                    // generic names outside the installed-provider Actions map.
                    // Use that same captured context for storage AND verification.
                    {
                        try {
                            $registry_error = (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry-error');
                            if ('' !== $registry_error) { throw new RuntimeException(rawurldecode($registry_error)); }
                            $registry = $this->read_warm_collector_registry($url,
                                (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry'));
                            $public_cookies = $registry['public_cookies'] ?? array();
                            // The signed source registry owns the actual issuer-resolved
                            // context. Incoming values need not survive an issuer update;
                            // every representation must still describe the same result.
                            if (null !== $completed_public_cookies && $completed_public_cookies !== $public_cookies) {
                                throw new RuntimeException('The provider selected different public cookie contexts across Warm representations.');
                            }
                        } catch (Throwable $failure) {
                            $last_error = $failure->getMessage();
                            $failed_buckets[] = (string) $bucket; $terminal_failure = true;
                            $bucket_errors[] = array('bucket' => (string) $bucket, 'code' => 'warm_source_capture_failed',
                                'message' => $last_error, 'stage' => 'source-capture');
                            Ultra_Cache_Error_History::record('warm', 'warm_source_capture_failed', $last_error,
                                array('url' => $url, 'stage' => 'source-capture', 'bucket' => (string) $bucket));
                            continue;
                        }
                    }
                    $selected_subsystems = $this->collector_selected_subsystems($settings_for_warm, $url);
                    if ($selected_subsystems || $css_bundle_requested || $php_session_admission) {
                        $registry_key = (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry');
                        $registry_error = (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry-error');
                        $collector_result = '' !== $registry_error
                            ? new WP_Error('warm_source_capture_failed', rawurldecode($registry_error), array('stage' => 'source-capture'))
                            : $this->process_warm_collector_page($bucket_html, $url,
                                $registry_key, $source, $run_heartbeat, $css_bundle_requested, $force_apache_static_alias, $php_session_admission, $registry);
                        if (is_wp_error($collector_result)) {
                            if ('render_invalidated_by_purge' === ($this->get_last_cache_write_error()['code'] ?? '')) {
                                $invalidated = true;
                                return array('success' => false, 'cached' => false, 'url' => $url);
                            }
                            $last_error = $collector_result->get_error_message();
                            $failed_buckets[] = (string) $bucket;
                            $failure_data = $collector_result->get_error_data();
                            $notices = is_array($failure_data) ? ($failure_data['sourceNotices'] ?? array()) : array();
                            if ($notices) {
                                $messages = array();
                                foreach ($notices as $notice) {
                                    $coverage = $notice['coverage'] ?? 'analysis-failed';
                                    $message = 'JavaScript ' . ($notice['source'] ?: __('inline script', 'ultracache')) . ': '
                                        . ($notice['detail'] ?? $coverage);
                                    $messages[] = $message;
                                    $bucket_errors[] = array('bucket' => (string) $bucket, 'code' => 'javascript-' . $coverage,
                                        'message' => $message, 'stage' => 'javascript', 'source' => $notice['source'] ?? '');
                                    if ('analysis-failed' === $coverage) { $terminal_failure = true; }
                                    else { $retryable_failure = true; }
                                }
                                $last_error = implode('; ', $messages);
                            } else {
                                $terminal_failure = true;
                                $bucket_errors[] = array('bucket' => (string) $bucket, 'code' => $collector_result->get_error_code(),
                                    'message' => $last_error, 'stage' => $failure_data['stage'] ?? 'subsystems');
                            }
                            Ultra_Cache_Error_History::record('warm', 'warm_subsystem_failed', $last_error,
                                array('url' => $url, 'stage' => 'subsystems', 'bucket' => (string) $bucket));
                            continue;
                        }
                        $bucket_html = $collector_result['html'];
                        $committed_snapshot = $collector_result['snapshot'];
                        if (is_array($collector_result['cssBundle'] ?? null)) {
                            $css_bundle_result = $collector_result['cssBundle'];
                        }
                        if ($css_bundle_requested) {
                            $css_bundle_result = $collector_result['cssBundle'] ?? array('success' => false, 'skipped' => true,
                                'outcome' => 'scope-skipped', 'message' => __('CSS bundle skipped for this URL by the selected CSS Bundling Scope.', 'ultracache'));
                            if (!isset($css_bundle_result['outcome'])) {
                                $css_bundle_result['outcome'] = !empty($css_bundle_result['success']) ? 'built' : 'skipped';
                            }
                        }
                    } else {
                        // No selected optimization depends on processing tables.
                        if ($warm_esi_enabled) {
                            try {
                                $registry_error = (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry-error');
                                if ('' !== $registry_error) { throw new RuntimeException(rawurldecode($registry_error)); }
                                $registry = $registry ?? $this->read_warm_collector_registry($url,
                                    (string) wp_remote_retrieve_header($response, 'x-ultracache-warm-registry'));
                                $this->ultracache_issued_esi_directives = $registry['esi_provenance']['varnish'] ?? array();
                                $this->litespeed_esi_issued_blocks = $registry['esi_provenance']['litespeed'] ?? array();
                            } catch (Throwable $failure) {
                                $last_error = $failure->getMessage();
                                $failed_buckets[] = (string) $bucket;
                                $terminal_failure = true;
                                $bucket_errors[] = array('bucket' => (string) $bucket, 'code' => 'warm_source_capture_failed',
                                    'message' => $last_error, 'stage' => 'source-capture');
                                Ultra_Cache_Error_History::record('warm', 'warm_source_capture_failed', $last_error,
                                    array('url' => $url, 'stage' => 'source-capture', 'bucket' => (string) $bucket));
                                continue;
                            }
                        }
                        $bucket_html = $this->normalize_protocol_relative_urls_in_html($bucket_html);
                        $bucket_html = ultracache_rewrite_final_html_structure($bucket_html, array('url' => $url), $settings_for_warm);
                    }

                    $file_path = $this->get_cache_path($url, $public_cookies);
                    if (empty($file_path)) {
                        $last_error = 'Could not determine cache path.';
                        $terminal_failure = true;
                        if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $bucket) . '-after')) {
                            return $ownership_lost_result($url, $buckets, $cached_files);
                        }
                        continue;
                    }

                    $wrote = is_array($committed_snapshot) || $this->write_cache_file($file_path, $bucket_html, $url, $litespeed_semantic_tags,
                        $force_apache_static_alias, $committed_snapshot, $response_headers, $source, false,
                        array('public_cookies' => $public_cookies,
                            'locale' => $registry['locale'] ?? ultracache_varnish_esi_get_current_locale(),
                            'language' => $registry['language'] ?? ultracache_varnish_esi_get_current_language(),
                            'source_form_nonces' => $registry['source_form_nonces'] ?? array(),
                            'guest_cookie_runtime' => !empty($registry['guest_cookie_runtime']),
                            'cookie_vary_owned' => $response_body_is_raw
                            && 'policy-only' === trim((string) wp_remote_retrieve_header($response, 'x-ultracache-cookie-vary'))
                            && hash_equals((string) ($settings_for_warm['cookie_policy_digest'] ?? ''),
                                trim((string) wp_remote_retrieve_header($response, 'x-ultracache-cookie-settings')))));
                    if (!$wrote || !file_exists($file_path)) {
                        $write_error_details = method_exists($this, 'get_last_cache_write_error')
                            ? $this->get_last_cache_write_error()
                            : array();
                        $write_error = method_exists($this, 'get_last_cache_write_error_message') ? $this->get_last_cache_write_error_message() : '';
                        $write_error_code = sanitize_key((string) ($write_error_details['code'] ?? 'cache-write-failed'));
                        if ('render_invalidated_by_purge' === $write_error_code) {
                            $invalidated = true;
                            return array('success' => false, 'cached' => false, 'url' => $url);
                        }
                        $last_error = '' !== (string) $write_error ? 'Failed to write cache file: ' . (string) $write_error : 'Failed to write cache file.';
                        $failed_buckets[] = (string) $bucket;
                        $bucket_errors[(string) $bucket] = array(
                            'bucket' => (string) $bucket,
                            'code' => $write_error_code,
                            'message' => (string) ($write_error_details['message'] ?? $last_error),
                            'file' => basename((string) ($write_error_details['file'] ?? $file_path)),
                            'rotationFailedHash' => (string) ($write_error_details['rotationFailedHash'] ?? ''),
                        );
                        if ('query_variant_limit_reached' === $write_error_code) {
                            $terminal_failure = true;
                        } else {
                            $retryable_failure = true;
                        }
                        if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $bucket) . '-after')) {
                            return $ownership_lost_result($url, $buckets, $cached_files);
                        }
                        continue;
                    }

                    $cached_files[] = $file_path;
                    $completed_public_cookies = $public_cookies;
                    $cached_buckets[] = (string) $bucket;
                    if (!$run_heartbeat('html-bucket-' . sanitize_key((string) $bucket) . '-after')) {
                        return $ownership_lost_result($url, $buckets, $cached_files);
                    }
                } while (false);
            }

            $success = !empty($buckets) && count($cached_files) === count($buckets);
            $failed_buckets = array_values(array_unique(array_map('strval', $failed_buckets)));
            $cached_buckets = array_values(array_unique(array_map('strval', $cached_buckets)));
            $query_variant_limit_skipped = !$success && empty($cached_files) && !empty($bucket_errors);
            if ($query_variant_limit_skipped) {
                foreach ($bucket_errors as $bucket_error) {
                    if ('query_variant_limit_reached' !== sanitize_key((string) ($bucket_error['code'] ?? ''))) {
                        $query_variant_limit_skipped = false;
                        break;
                    }
                }
            }
            if ($success) {
                $this->record_cache_event('warm', array('url' => $url, 'files' => $cached_files, 'cached_buckets' => $cached_buckets));
            }

            $html_failure_class = '';
            if ($query_variant_limit_skipped) {
                $html_failure_class = 'query-variant-limit-reached';
            } elseif (!$success) {
                $html_failure_class = $terminal_failure ? 'html-terminal' : ($retryable_failure ? 'html-transient' : 'cache-write-failed');
            }
            $cached_message = __('Cached.', 'ultracache');
            if ($css_bundle_requested && !empty($css_bundle_result['success'])) {
                $cached_message = __('Cached + CSS.', 'ultracache');
            } elseif ($css_bundle_requested && !empty($css_bundle_result['skipped']) && !empty($css_bundle_result['message'])) {
                $cached_message .= ' ' . $css_bundle_result['message'];
            }
            $result = array(
                'success' => $success,
                'cached'  => $success,
                'skipped' => $query_variant_limit_skipped,
                'url'     => $url,
                'message' => $success
                    ? $cached_message
                    : ($query_variant_limit_skipped
                        ? __('Query cache combination limit reached; this new query variant intentionally bypassed cache.', 'ultracache')
                        : ('' !== $last_error ? $last_error : __('Cache write failed.', 'ultracache'))),
                'files'   => $cached_files,
                'buckets' => $buckets,
                'cachedBuckets' => $cached_buckets,
                'failedBuckets' => $failed_buckets,
                'bucketErrors' => $bucket_errors,
                'responseCookieNames' => array_values($response_cookie_names_observed),
                'responseCookiePolicies' => array_values($response_cookie_policies_observed),
                'public_cookies' => $completed_public_cookies ?? array(),
                'sourceRenderCount' => 1,
                'retryable' => !$success && !$query_variant_limit_skipped && $retryable_failure && !$terminal_failure,
                'terminal' => !$success && ($query_variant_limit_skipped || !$retryable_failure || $terminal_failure),
                'deferred' => false,
                'pauseReason' => '',
                'failureClass' => $html_failure_class,
            );

            if ($dependency_warnings) {
                $result['dependencyWarnings'] = array_values($dependency_warnings);
                if ($success) { $result['message'] = __('HTML cache saved; source dependencies need attention. ', 'ultracache') . implode('; ', $dependency_warnings); }
            }

            if ($force_refresh) {
                $expected_bucket_count = count($buckets);
                $result['forceRefreshRequested'] = true;
                $result['forceRefreshReachedOrigin'] = $expected_bucket_count > 0
                    && $force_refresh_reached_bucket_count === $expected_bucket_count;
                $result['forceRefreshReachedBucketCount'] = $force_refresh_reached_bucket_count;
                $result['forceRefreshExpectedBucketCount'] = $expected_bucket_count;
                $result['forceRefreshDetails'] = $force_refresh_details;
            }

            if ($css_bundle_requested || !empty($css_bundle_result)) {
                $result['cssBundle'] = is_array($css_bundle_result) ? $css_bundle_result : array();
                if (!$success && !empty($css_bundle_result['message'])) {
                    $result['message'] = '' !== (string) $last_error ? (string) $last_error : (string) $css_bundle_result['message'];
                }
            }



            return $result;
        }

}
