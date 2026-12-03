<?php
/**
 * Same-origin public and private ESI fragment endpoints.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-public-fragment-seeds-trait.php';

trait Ultra_Cache_WP_Varnish_ESI_Endpoint_Trait
{
    use Ultra_Cache_WP_Public_Fragment_Seeds_Trait;
    /** Whole-document results are request-owned, never publication/cache metadata. */
    private $varnish_private_document_fragments = array();
    /** Final request-local provider facts, never shared publication metadata. */
    private $varnish_private_reuse_claims = array();

    public function get_varnish_private_reuse_claims()
    {
        return Ultra_Cache_Varnish_Delivery::is_preparing() ? $this->varnish_private_reuse_claims : array();
    }
    /**
     * Register the ESI query variable.
     *
     * @param array $query_vars Public query variables.
     * @return array
     */
    public function register_varnish_esi_query_var(array $query_vars)
    {
        $query_vars[] = 'ultracache_esi';
        $query_vars[] = 'ultracache_esi_probe';
        $query_vars[] = 'ultracache_esi_probe_fragment';
        $query_vars[] = 'ultracache_esi_probe_private';
        $query_vars[] = 'ultracache_esi_probe_private_fragment';
        return array_values(array_unique($query_vars));
    }

    /**
     * Skip only the main posts query for a signed fragment that explicitly
     * declares it does not need main-query state.
     *
     * WordPress and integration bootstrap still run normally. Custom fragments
     * remain query-dependent unless they explicitly opt out in their registered
     * definition.
     *
     * @param array|null $posts Short-circuit posts value.
     * @param WP_Query   $query Current query object.
     * @return array|null
     */
    public function maybe_bypass_varnish_esi_fragment_main_query($posts, $query)
    {
        if (null !== $posts || !is_object($query) || !method_exists($query, 'is_main_query') || !$query->is_main_query()) {
            return $posts;
        }
        if (Ultra_Cache_Varnish_Delivery::is_fragment_operation()) {
            if (Ultra_Cache_Varnish_Delivery::fragment_needs_main_query()) { return $posts; }
            // Core caches even a posts_pre_query short circuit. An intentionally
            // skipped source query must never replace the real page's result.
            $query->set('cache_results', false);
            return array();
        }

        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            return $posts;
        }

        $token = method_exists($query, 'get') ? $query->get('ultracache_esi') : '';
        if (!is_string($token) || '' === trim($token)) {
            return $posts;
        }

        $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token(rawurldecode($token));
        if (is_wp_error($decoded)) {
            return $posts;
        }

        $definition = is_array($decoded['definition'] ?? null) ? $decoded['definition'] : array();
        if (empty($definition) || !empty($definition['needs_main_query'])) {
            return $posts;
        }

        $scope = 'private' === (string) ($definition['scope'] ?? '') ? 'private' : 'public';
        $scope_enabled = 'private' === $scope
            ? function_exists('ultracache_varnish_esi_private_definition_is_enabled')
                && ultracache_varnish_esi_private_definition_is_enabled($definition)
            : ultracache_fragment_definition_is_enabled($definition);
        if (!$scope_enabled) {
            return $posts;
        }

        $query->set('cache_results', false);
        do_action('ultracache_esi_main_query_bypassed', (string) ($definition['id'] ?? ''), $definition);
        return array();
    }

    /**
     * Serve one signed ESI fragment before normal template handling.
     *
     * @return void
     */
    public function maybe_serve_varnish_esi_fragment()
    {
        $probe_parent_token = get_query_var('ultracache_esi_probe', '');
        if (is_string($probe_parent_token) && '' !== trim($probe_parent_token)) {
            $this->serve_varnish_esi_probe_response($probe_parent_token, 'parent');
        }

        $probe_fragment_token = get_query_var('ultracache_esi_probe_fragment', '');
        if (is_string($probe_fragment_token) && '' !== trim($probe_fragment_token)) {
            $this->serve_varnish_esi_probe_response($probe_fragment_token, 'fragment');
        }

        $private_probe_parent_token = get_query_var('ultracache_esi_probe_private', '');
        if (is_string($private_probe_parent_token) && '' !== trim($private_probe_parent_token)) {
            $this->serve_varnish_private_esi_probe_response($private_probe_parent_token, 'parent');
        }

        $private_probe_fragment_token = get_query_var('ultracache_esi_probe_private_fragment', '');
        if (is_string($private_probe_fragment_token) && '' !== trim($private_probe_fragment_token)) {
            $this->serve_varnish_private_esi_probe_response($private_probe_fragment_token, 'fragment');
        }

        $token = get_query_var('ultracache_esi', '');
        if (!is_string($token) || '' === trim($token)) {
            return;
        }

        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }
            $this->send_varnish_esi_error_response(405);
        }

        $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token(rawurldecode($token));
        if (is_wp_error($decoded)) {
            do_action('ultracache_esi_endpoint_error', $decoded, 'token');
            $this->send_varnish_esi_error_response(404);
        }

        $definition = is_array($decoded['definition'] ?? null) ? $decoded['definition'] : array();
        $context = is_array($decoded['context'] ?? null) ? $decoded['context'] : array();
        $definition = Ultra_Cache_ESI_Nonces::resolve_varnish_definition($definition, $context, ultracache_query_value('esi_identity'));
        if (is_wp_error($definition)) {
            do_action('ultracache_esi_endpoint_error', $definition, 'nonce-identity');
            $this->send_varnish_esi_error_response(404);
        }
        if ('wordpress-nonce-public' === ($definition['id'] ?? '')) {
            $definition['ttl'] = Ultra_Cache_ESI_Nonces::ttl($context['action']);
        }
        $locale = isset($decoded['locale']) ? (string) $decoded['locale'] : '';
        $language = isset($decoded['language']) ? (string) $decoded['language'] : '';
        $scope = 'private' === (string) ($definition['scope'] ?? '') ? 'private' : 'public';
        $scope_enabled = 'private' === $scope
            ? function_exists('ultracache_varnish_esi_private_definition_is_enabled')
                && ultracache_varnish_esi_private_definition_is_enabled($definition)
            : ultracache_fragment_definition_is_enabled($definition);
        if (!$scope_enabled) {
            $this->send_varnish_esi_error_response(404);
        }

        $request_state = $this->prepare_varnish_esi_fragment_request_context($definition, $locale, $language);
        if (is_wp_error($request_state)) {
            do_action('ultracache_esi_endpoint_error', $request_state, 'transport');
            $this->send_varnish_esi_error_response('private' === $scope ? 403 : 404);
        }

        $context_hash = Ultra_Cache_Varnish_ESI_Registry::instance()->get_context_hash((string) $definition['id'], $context);
        if ('HEAD' === $method) {
            $this->restore_varnish_esi_fragment_request_context($request_state);
            $this->send_varnish_esi_fragment_success_headers(
                $definition,
                $scope,
                $context_hash,
                0,
                0,
                $request_state,
                false,
                true,
                ''
            );
            do_action('ultracache_esi_fragment_head', $definition['id'], $context, $definition);
            exit;
        }

        $rendered = 'public' === $scope
            ? $this->render_varnish_public_fragment($definition, $context)
            : $this->render_varnish_esi_registered_fragment($definition, $context);
        if ('public' === $scope) { $definition = $rendered['definition']; }
        $output = $rendered['output'];
        $contained_error = $rendered['containedError'];
        $contained_error_code = $rendered['errorCode'];

        $this->restore_varnish_esi_fragment_request_context($request_state);

        if (is_wp_error($output) || !is_string($output)) {
            $this->send_varnish_esi_error_response(500);
        }

        $output_bytes = strlen($output);
        $render_duration_ms = $rendered['durationMs'];
        if ('public' === $scope) {
            if (!headers_sent()) { header('X-UltraCache-Fragment-Cache: ' . $rendered['cacheOutcome']); }
        }
        $this->send_varnish_esi_fragment_success_headers(
            $definition,
            $scope,
            $context_hash,
            $output_bytes,
            $render_duration_ms,
            $request_state,
            $contained_error,
            false,
            $contained_error_code
        );

        if ('private' === $scope) { do_action('ultracache_after_esi_fragment_render', $definition['id'], $context, $definition, $output_bytes); }
        if ('HEAD' !== $method) {
            echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Registered renderer output is intentional frontend HTML.
        }
        exit;
    }

    /** Render inline for a private document or the component's explicit Native choice. */
    public function render_varnish_private_document_definition(array $definition, array $context)
    {
        if (!Ultra_Cache_Varnish_Delivery::renders_private_document()
            && 'native' !== ultracache_fragment_delivery_mode($definition)) { return ''; }
        $key = Ultra_Cache_Varnish_ESI_Registry::instance()->get_context_hash($definition['id'], $context);
        if (array_key_exists($key, $this->varnish_private_document_fragments)) { return $this->varnish_private_document_fragments[$key]; }
        $rendered = $this->render_varnish_esi_registered_fragment($definition, $context);
        if (is_wp_error($rendered['output'])) { return ''; }
        do_action('ultracache_after_esi_fragment_render', $definition['id'], $context, $definition, strlen($rendered['output']));
        return $this->varnish_private_document_fragments[$key] = $rendered['output'];
    }

    /** The ordinary endpoint and pre-header preparation use the same renderer/fallback. */
    private function render_varnish_esi_registered_fragment(array $definition, array $context)
    {
        $scope = $definition['scope'];
        $render_started_at = microtime(true);
        $contained_error = false;
        $contained_error_code = '';
        try {
            do_action('ultracache_before_esi_fragment_render', $definition['id'], $context, $definition);
            $output = Ultra_Cache_Varnish_ESI_Registry::instance()->render($definition, $context, 'renderer');
            if (is_wp_error($output)) {
                do_action('ultracache_esi_endpoint_error', $output, 'renderer');
            } else {
                $output = apply_filters('ultracache_esi_fragment_output', $output, $definition['id'], $context, $definition);
                $output = Ultra_Cache_Media_Converter::get_instance()->rewrite_fragment_image_urls($output, $context);
            }
        } catch (Throwable $e) {
            do_action('ultracache_esi_fragment_render_error', $definition['id'], $e);
            $output = new WP_Error('ultracache_esi_fragment_render_failed', __('The ESI fragment renderer failed.', 'ultracache'));
        }

        if (is_wp_error($output)) {
            $contained_error = true;
            Ultra_Cache_Varnish_Delivery::note_contained_fragment_error();
            $contained_error_code = sanitize_key((string) $output->get_error_code());
            $fallback = Ultra_Cache_Varnish_ESI_Registry::instance()->render($definition, $context, 'fallback');
            $output = is_wp_error($fallback) ? $fallback : (string) $fallback;
            do_action('ultracache_esi_fragment_error_contained', $definition['id'], $context, $definition, $contained_error_code);
            if ('private' === $scope) {
                do_action('ultracache_esi_private_fragment_error_contained', $definition['id'], $context, $definition);
            }
        }

        if (!is_wp_error($output) && is_string($output)) {
            $output = $this->neutralize_varnish_esi_fragment_output($output);
            $output = ultracache_esi_bound_fragment_output('varnish', $definition, $output, 'endpoint-output');
        }

        return array('output' => $output, 'containedError' => $contained_error, 'errorCode' => $contained_error_code,
            'durationMs' => max(0, min(600000, (int) round((microtime(true) - $render_started_at) * 1000))));
    }

    /** Render each signed private-capable URL once under this real application request. */
    public function prepare_varnish_delivery_fragments(array $manifest, array $entry)
    {
        if (!Ultra_Cache_Varnish_Delivery::is_preparing() || Ultra_Cache_Varnish_Delivery::is_document()) {
            return new WP_Error('ultracache_delivery_context', 'No authenticated delivery preparation is active.');
        }
        $fragments = $this->render_varnish_delivery_fragments($manifest);
        if (is_wp_error($fragments)) { return $fragments; }
        $envelope = array('schemaVersion' => 1, 'requestId' => $entry['requestId'],
            'originalUrl' => $entry['originalUrl'], 'renderedFragments' => $fragments);
        if (class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)) {
            $candidate = Ultra_Cache_Varnish_Backend_Mutations::candidate_for_delivery($manifest);
            if (is_array($candidate)) { $envelope['reuseCandidate'] = $candidate; }
        }
        if (true === ($manifest['cookieDelivery'] ?? false)) { $envelope['cookieDelivery'] = true; }
        if (Ultra_Cache_Varnish_Delivery::request_snapshot_is_declared()) {
            $parent = Ultra_Cache_Varnish_Delivery::public_parent($manifest);
            if (is_wp_error($parent)) { return $parent; }
            $envelope['publicParent'] = $parent;
        }
        $json = wp_json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : new WP_Error('ultracache_delivery_encode', 'Fragment preparation could not be encoded.');
    }

    /** Same renderer and real bootstrap, without a proxy envelope or native cache claim. */
    public function render_varnish_document_fragments(array $manifest)
    {
        if (!Ultra_Cache_Varnish_Delivery::is_document()) {
            return new WP_Error('ultracache_delivery_context', 'No document composition is active.');
        }
        return $this->render_varnish_delivery_fragments($manifest);
    }

    public function render_selected_publication_fragments(array $manifest)
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_request() || !Ultra_Cache_Varnish_Delivery::is_preparing()) {
            return new WP_Error('ultracache_public_selection_context', 'No authenticated public selection is active.');
        }
        return $this->render_varnish_delivery_fragments($manifest);
    }

    /** Read the actual registered provider's inputs in its existing signed context. */
    public function get_guest_publication_fragment_claim(array $decoded, array $manifest, $url)
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || !Ultra_Cache_Varnish_Delivery::is_preparing()
            || 'private' !== ($decoded['definition']['scope'] ?? '') || empty($decoded['definition']['guest_public'])) { return null; }
        $state = $this->prepare_varnish_esi_fragment_request_context($decoded['definition'], $decoded['locale'], $decoded['language']);
        if (is_wp_error($state)) { return null; }
        try {
            // A complete anonymous document can have known inputs even when
            // this provider deliberately never caches its private output.
            // This declaration grants no private body reuse or lifetime.
            if(is_callable($decoded['definition']['guest_inputs'] ?? null)) {
                try { $inputs=call_user_func($decoded['definition']['guest_inputs'],$decoded['context'],$decoded['definition']); }
                catch(Throwable $error) { return null; }
                if(!is_array($inputs)) { return null; }
                $empty=ultracache_esi_cookie_input_projection($inputs,'');
                $actual=ultracache_esi_cookie_input_projection($inputs,ultracache_server_value('HTTP_COOKIE'));
                if(is_wp_error($empty)||is_wp_error($actual)||!hash_equals($empty['frame'],$actual['frame'])) { return null; }
                return array('guestOnly'=>true,'inputs'=>$actual['inputs'],'provider'=>$decoded['definition']['id']);
            }
            $claim = Ultra_Cache_Varnish_Delivery::private_cache_claim($decoded['definition'], $decoded['context'], $manifest, $url);
            if (!is_array($claim) || !is_array($claim['reuseIdentity']) || !is_array($claim['reuseInputs'])) { return null; }
            $cache = Ultra_Cache_Varnish_Delivery::private_cache_descriptor($claim, $body_valid_until);
            return null === $cache ? null : array('cache' => $cache, 'identity' => $claim['reuseIdentity'],
                'inputs' => $claim['reuseInputs'], 'provider' => $decoded['definition']['id'],
                'authorityNamespace' => $claim['authorityNamespace'], 'bodyValidUntil' => $body_valid_until,
                'cookieWork' => $claim['reuseCookieWork']);
        } finally { $this->restore_varnish_esi_fragment_request_context($state); }
    }

    /** Materialize a supported guest context without changing its ordinary scope. */
    public function render_guest_publication_fragment(array $decoded, $prepared = null)
    {
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || !Ultra_Cache_Varnish_Delivery::is_preparing()) {
            return new WP_Error('ultracache_guest_context', 'No authenticated guest publication is active.');
        }
        $definition = $decoded['definition'];
        if ('private' === $definition['scope'] && empty($definition['guest_public'])) {
            return new WP_Error('ultracache_guest_renderer', 'The renderer has no public guest contract.');
        }
        $state = $this->prepare_varnish_esi_fragment_request_context($definition, $decoded['locale'], $decoded['language']);
        if (is_wp_error($state)) { return $state; }
        try {
            if (str_starts_with($definition['id'], 'wordpress-nonce-')) {
                return Ultra_Cache_ESI_Nonces::render_guest($decoded['context'], $definition);
            }
            $public_endpoint = 'public' === $definition['scope'] && !is_string($prepared);
            $rendered = $public_endpoint
                ? $this->render_varnish_public_fragment($definition, $decoded['context'])
                : (is_string($prepared) ? array('output' => Ultra_Cache_Media_Converter::get_instance()
                    ->rewrite_fragment_image_urls($prepared, $decoded['context']), 'containedError' => false)
                    : $this->render_varnish_esi_registered_fragment($definition, $decoded['context']));
            if (is_wp_error($rendered['output']) || !empty($rendered['containedError'])) {
                return new WP_Error('ultracache_guest_render_failed', 'The guest renderer did not complete.');
            }
            $deadline = null;
            if ('public' === $definition['scope']) {
                $deadline = $public_endpoint ? (null !== $rendered['validUntil'] ? (int) floor($rendered['validUntil']) : time())
                    : time() + max(0, (int) $definition['ttl']);
                if ($public_endpoint) { $rendered['context'] = $decoded['context']; }
            }
            $result = array('html' => $rendered['output'], 'validUntil' => $deadline);
            // Captured wrapper HTML still needs full closure expansion; it is
            // not automatically the ordinary public endpoint representation.
            if ($public_endpoint) { $result['publicSeed'] = $rendered; }
            return $result;
        } finally { $this->restore_varnish_esi_fragment_request_context($state); }
    }

    public function render_fragment_operation_fragments(array $manifest)
    {
        if (!Ultra_Cache_Varnish_Delivery::is_fragment_operation() || !Ultra_Cache_Varnish_Delivery::is_preparing()) {
            return new WP_Error('ultracache_fragment_operation', 'No verified fragment operation is active.');
        }
        $failed = array();
        $fragments = $this->render_varnish_delivery_fragments($manifest, $failed);
        if (is_wp_error($fragments)) { return $fragments; }
        return array('renderedFragments' => $fragments, 'failedFragments' => $failed,
            'claims' => $this->varnish_private_reuse_claims);
    }

    private function render_varnish_delivery_fragments(array $manifest, array &$failed = array())
    {
        $batch = Ultra_Cache_Varnish_Delivery::is_fragment_operation();
        $blocks_error = null;
        if (class_exists('Ultra_Cache_Engine') && method_exists('Ultra_Cache_Engine', 'get_instance')) {
            $blocks = Ultra_Cache_Engine::get_instance()->prepare_woocommerce_blocks_esi_batch($manifest);
            if (is_wp_error($blocks)) {
                if (!$batch) { return $blocks; }
                $blocks_error = $blocks;
            }
            // Obtain the native Store API state, including cart/totals updates,
            // before classic or Blocks claims capture their application state.
            // Only a cache miss needs the complete native block render bundle.
            foreach ($manifest['fragments'] as $url => $occurrences) {
                if ($blocks_error) { break; }
                $decoded = Ultra_Cache_Varnish_Delivery::fragment($url);
                if (is_wp_error($decoded)) { return $decoded; }
                if ('woocommerce-block-mini-cart' !== $decoded['definition']['id']) { continue; }
                $definition = Ultra_Cache_ESI_Nonces::resolve_varnish_definition($decoded['definition'], $decoded['context'], $decoded['selector']);
                if (is_wp_error($definition)) { return $definition; }
                if (!ultracache_fragment_definition_is_enabled($definition)) {
                    if ($batch) { continue; }
                    return new WP_Error('ultracache_delivery_fragment_disabled', 'The private fragment is unavailable.');
                }
                $state = $this->prepare_varnish_esi_fragment_request_context($definition, $decoded['locale'], $decoded['language']);
                if (is_wp_error($state)) { if ($batch) { continue; } return $state; }
                try {
                    $prepared = Ultra_Cache_Engine::get_instance()->prepare_woocommerce_blocks_esi_application();
                    if (false === $prepared) {
                        $rendered = $this->render_varnish_esi_registered_fragment($definition, $decoded['context']);
                        $prepared = is_wp_error($rendered['output']) ? $rendered['output'] : true;
                    }
                }
                finally { $this->restore_varnish_esi_fragment_request_context($state); }
                if (is_wp_error($prepared)) {
                    if (!$batch) { return $prepared; }
                    $blocks_error = $prepared;
                }
                break;
            }
        }
        // Native cart loading can normalize a classic empty-cart session too,
        // even when this manifest contains no Blocks. Persist that real work
        // before ANY fragment captures its namespace. save_data() is a no-op
        // for a clean session; later native writes still invalidate anew.
        if (function_exists('WC') && WC() && WC()->session instanceof Ultra_Cache_WooCommerce_Tracked_Session) {
            WC()->session->save_data();
        }
        $this->varnish_private_reuse_claims = array();
        $fragments = array();
        $debug = ultracache_debug_enabled();
        $cache_claims = array(); $reuse_refusals = array();
        foreach ($manifest['fragments'] as $url => $occurrences) {
            $decoded = Ultra_Cache_Varnish_Delivery::fragment($url);
            if (is_wp_error($decoded)) { return $decoded; }
            $definition = Ultra_Cache_ESI_Nonces::resolve_varnish_definition($decoded['definition'], $decoded['context'], $decoded['selector']);
            if (is_wp_error($definition)) {
                if (!$batch) { return $definition; }
                $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 409, 'code' => 'context-unavailable');
                continue;
            }
            if ($blocks_error && 'woocommerce-block-mini-cart' === $definition['id']) {
                $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 503, 'code' => 'renderer-failed');
                continue;
            }
            if (!ultracache_fragment_definition_is_enabled($definition)) {
                if ($batch) {
                    $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 409, 'code' => 'fragment-disabled');
                    continue;
                }
                return new WP_Error('ultracache_delivery_fragment_disabled', 'The private fragment is unavailable.');
            }
            $state = $this->prepare_varnish_esi_fragment_request_context($definition, $decoded['locale'], $decoded['language']);
            if (is_wp_error($state)) {
                if ($batch) {
                    $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 409, 'code' => 'context-unavailable');
                    continue;
                }
                return $state;
            }
            $rendered_now = false;
            $status_before = http_response_code(); $location_before = array();
            if ($batch) {
                foreach (headers_list() as $header) { if (0 === stripos($header, 'Location:')) { $location_before[] = $header; } }
            }
            try {
                $claim = Ultra_Cache_Varnish_Delivery::private_cache_claim($definition, $decoded['context'], $manifest, $url, $debug);
                if (is_wp_error($claim)) {
                    do_action('ultracache_esi_endpoint_error', $claim, 'private-cache-claim');
                    $claim = null;
                }
                if (!is_array($claim) && $debug) { $reuse_refusals[$definition['id']]['initial-provider-state'] = true; }
                $hit = is_array($claim) && ($claim['cacheReadAllowed'] ?? true)
                    ? (Ultra_Cache_Varnish_Delivery::fragment_uses_sql() ? Ultra_Cache_Fragment_Cache::read($url, $claim)
                        : self::lookup_varnish_private_fragment($url, $claim['key'])) : null;
                if (is_wp_error($hit)) {
                    do_action('ultracache_esi_endpoint_error', $hit, 'private-cache-lookup');
                    if ($debug) { $reuse_refusals[$definition['id']]['lookup'] = $hit->get_error_code(); }
                    $hit = null;
                    $claim = null; // A failed lookup remains ordinary request-local delivery.
                }
                if (is_array($hit)) {
                    $rendered = array('output' => $hit['html'], 'containedError' => false);
                    $claim['deadline'] = min($claim['deadline'], $hit['deadline']);
                    do_action('ultracache_esi_private_fragment_cache_hit', $definition['id'], $decoded['context'], $definition);
                } else {
                    $rendered_now = true;
                    $cookies_before = Ultra_Cache_Varnish_Delivery::cookie_headers();
                    $rendered = $this->render_varnish_esi_registered_fragment($definition, $decoded['context']);
                }
            }
            finally { $this->restore_varnish_esi_fragment_request_context($state); }
            if ($batch && (is_wp_error($rendered['output']) || !empty($rendered['containedError']))) {
                $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 503, 'code' => 'renderer-failed');
                continue;
            }
            if (is_wp_error($rendered['output'])) { return $rendered['output']; }
            if ($rendered_now) {
                do_action('ultracache_after_esi_fragment_render', $definition['id'], $decoded['context'], $definition, strlen($rendered['output']));
                if (is_array($claim)) {
                    // Include existing after-render hooks in the decision. They
                    // keep their original restored context; re-enter the signed
                    // private context solely for the current-state comparison.
                    $check_state = $this->prepare_varnish_esi_fragment_request_context($definition, $decoded['locale'], $decoded['language']);
                    if (is_wp_error($check_state)) {
                        if ($debug) { $reuse_refusals[$definition['id']]['after-context'] = $check_state->get_error_code(); }
                        $claim = null;
                    }
                    else {
                        try { $after = Ultra_Cache_Varnish_Delivery::private_cache_claim($definition, $decoded['context'], $manifest, $url, $debug); }
                        finally { $this->restore_varnish_esi_fragment_request_context($check_state); }
                        $after_headers = Ultra_Cache_Varnish_Delivery::cookie_headers();
                        $before_required = is_array($claim['reuseInputs'])
                            ? Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs($cookies_before, $claim['reuseInputs']) : $cookies_before;
                        $after_required = is_array($claim['reuseInputs'])
                            ? Ultra_Cache_Varnish_Delivery::cookie_headers_for_inputs($after_headers, $claim['reuseInputs']) : $after_headers;
                        if (is_wp_error($after) || !is_array($after) || !hash_equals($claim['key'], $after['key'])
                            || null === $before_required || null === $after_required || $before_required !== $after_required
                            || !empty($rendered['containedError'])) {
                            if ($debug) {
                                $reuse_refusals[$definition['id']]['after-render'] = array('claimAvailable' => is_array($after),
                                    'sameKey' => is_array($after) && hash_equals($claim['key'], $after['key']),
                                    'sameRequiredCookieWork' => $before_required === $after_required,
                                    'containedError' => !empty($rendered['containedError']));
                            }
                            $claim = null;
                        }
                    }
                }
            }
            if (is_array($claim)) {
                $cache_claims[count($fragments)] = array('claim' => $claim, 'definition' => $definition,
                    'context' => $decoded['context'], 'locale' => $decoded['locale'], 'language' => $decoded['language']);
            }
            if ($batch) {
                $location_after = array();
                foreach (headers_list() as $header) { if (0 === stripos($header, 'Location:')) { $location_after[] = $header; } }
                $redirected = $location_after !== $location_before || (http_response_code() >= 300 && http_response_code() < 400 && http_response_code() !== $status_before);
                $status_changed = http_response_code() !== $status_before && http_response_code() !== 200;
                if ($redirected || $status_changed) {
                    header_remove('Location');
                    foreach ($location_before as $header) { header($header, false); }
                    if ($status_before) { http_response_code($status_before); }
                    unset($cache_claims[count($fragments)]);
                    $failed[] = array('url' => $url, 'occurrences' => $occurrences, 'status' => 502,
                        'code' => $redirected ? 'fragment-redirect' : 'renderer-failed');
                    continue;
                }
            }
            $fragments[] = array('url' => $url, 'html' => $rendered['output'], 'occurrences' => $occurrences);
        }
        foreach ($cache_claims as $index => $candidate) {
            // A later renderer or cache-hit hook can mutate a previously
            // rendered owner's state. Validate the complete final snapshot,
            // not just each fragment immediately after its own renderer.
            $state = $this->prepare_varnish_esi_fragment_request_context($candidate['definition'], $candidate['locale'], $candidate['language']);
            if (is_wp_error($state)) {
                if ($debug) { $reuse_refusals[$candidate['definition']['id']]['final-context'] = $state->get_error_code(); }
                continue;
            }
            try { $current = Ultra_Cache_Varnish_Delivery::private_cache_claim($candidate['definition'],
                $candidate['context'], $manifest, $fragments[$index]['url'], $debug); }
            finally { $this->restore_varnish_esi_fragment_request_context($state); }
            $claim = $candidate['claim'];
            if (!is_array($current) || !hash_equals($claim['key'], $current['key'])
                || $claim['reuseIdentity'] !== $current['reuseIdentity'] || $claim['reuseInputs'] !== $current['reuseInputs']
                || $claim['authorityNamespace'] !== $current['authorityNamespace']
                || $claim['reuseCookieWork'] !== $current['reuseCookieWork']) {
                if ($debug) {
                    $different = array();
                    foreach (array('key', 'reuseIdentity', 'reuseInputs', 'authorityNamespace', 'reuseCookieWork') as $field) {
                        if (!is_array($current) || ($claim[$field] ?? null) !== ($current[$field] ?? null)) { $different[] = $field; }
                    }
                    $reuse_refusals[$candidate['definition']['id']]['final-changed-fields'] = $different;
                }
                if ($batch && is_array($current) && !hash_equals($claim['key'], $current['key'])) {
                    $failed[] = array('url' => $fragments[$index]['url'], 'occurrences' => $fragments[$index]['occurrences'],
                        'status' => 409, 'code' => 'state-conflict');
                    unset($fragments[$index]);
                }
                continue;
            }
            $claim['deadline'] = min($claim['deadline'], $current['deadline']);
            $cache = Ultra_Cache_Varnish_Delivery::private_cache_descriptor($claim, $body_valid_until);
            if ($cache !== null) {
                if (Ultra_Cache_Varnish_Delivery::fragment_uses_sql()) {
                    $claim['deadline'] = min($claim['deadline'], $body_valid_until);
                    $stored = Ultra_Cache_Fragment_Cache::write($fragments[$index]['url'], $claim, $fragments[$index]['html']);
                    if (is_wp_error($stored)) { do_action('ultracache_esi_endpoint_error', $stored, 'fragment-cache-publication'); }
                    if (true === $stored) {
                        $identity = $current['reuseIdentity'];
                        // Content dependencies invalidate a shared guest body;
                        // they do not make it belong to a personal owner.
                        $anonymous = is_array($identity) && 'anonymous' === ($identity['identityState'] ?? null)
                            && array_key_exists('owner', $identity) && null === $identity['owner'];
                        // Observation only: no owner, key, cookie or authority enters the response.
                        $fragments[$index]['cacheScope'] = $anonymous ? 'anonymous' : 'private';
                    }
                }
                $fragments[$index]['cache'] = $cache;
                if (is_array($current['reuseIdentity']) && is_array($current['reuseInputs'])) {
                    $this->varnish_private_reuse_claims[$fragments[$index]['url']] = array('cache' => $cache,
                        'identity' => $current['reuseIdentity'], 'inputs' => $current['reuseInputs'], 'provider' => $candidate['definition']['id'],
                        'authorityNamespace' => $current['authorityNamespace'], 'debugAuthority' => $current['debugAuthority'],
                        'bodyValidUntil' => $body_valid_until,
                        'cookieWork' => $current['reuseCookieWork']);
                } elseif ($debug) {
                    $reuse_refusals[$candidate['definition']['id']]['metadata'] = array(
                        'identityAvailable' => is_array($current['reuseIdentity']), 'inputsAvailable' => is_array($current['reuseInputs']));
                }
            } elseif ($debug) {
                $reuse_refusals[$candidate['definition']['id']]['body-lifetime'] = array(
                    'remainingSeconds' => $claim['deadline'] - microtime(true),
                    'nonceRemainingSeconds' => null === Ultra_Cache_ESI_Nonces::observed_valid_until() ? null
                        : Ultra_Cache_ESI_Nonces::observed_valid_until() - time());
            }
        }
        if (!$batch && class_exists('Ultra_Cache_Varnish_Backend_Mutations', false)) {
            Ultra_Cache_Varnish_Backend_Mutations::capture_reuse_candidate($manifest, $this->varnish_private_reuse_claims, $reuse_refusals);
        }
        return array_values($fragments);
    }

    /**
     * Send bounded success headers for a fragment GET or HEAD response.
     *
     * @param array  $definition          Fragment definition.
     * @param string $scope               public or private.
     * @param string $context_hash        Stable context hash.
     * @param int    $output_bytes        Rendered output bytes.
     * @param int    $render_duration_ms  Render duration.
     * @param array  $request_state       Restricted request state.
     * @param bool   $contained_error     Whether fallback contained an error.
     * @param bool   $head_only           Whether this is a HEAD response.
     * @param string $contained_error_code Stable contained error code.
     * @return void
     */
    private function send_varnish_esi_fragment_success_headers(
        array $definition,
        $scope,
        $context_hash,
        $output_bytes,
        $render_duration_ms,
        array $request_state,
        $contained_error,
        $head_only,
        $contained_error_code
    ) {
        if (headers_sent()) {
            return;
        }

        header_remove('Cache-Control');
        header_remove('Pragma');
        header_remove('Expires');
        header_remove('Set-Cookie');
        header_remove('Surrogate-Control');
        header_remove('Vary');
        header_remove('ETag');
        header_remove('Last-Modified');
        header_remove('Content-Length');
        header_remove('X-UltraCache-Cacheable');
        header_remove('X-UltraCache-Surrogate-TTL');
        header_remove('X-UltraCache-Stale-While-Revalidate');
        status_header(200);
        foreach ($this->varnish_esi_fragment_success_headers($definition, $scope, $context_hash, $output_bytes,
            $render_duration_ms, $request_state, $contained_error, $head_only, $contained_error_code) as $line) { header($line); }
    }

    /** One header contract for ordinary endpoints and authenticated public seed rows. */
    private function varnish_esi_fragment_success_headers(array $definition, $scope, $context_hash, $output_bytes,
        $render_duration_ms, array $request_state, $contained_error, $head_only, $contained_error_code)
    {
        $headers = array('Content-Type: text/html; charset=' . get_option('blog_charset', 'UTF-8'));
        if ($contained_error || $head_only || 'private' === $scope) {
            $headers[] = 'Cache-Control: private, no-store, max-age=0, must-revalidate';
            $headers[] = 'Surrogate-Control: no-store';
            $headers[] = 'X-UltraCache-Cacheable: 0';
            $headers[] = 'X-UltraCache-Surrogate-TTL: 0';
        } else {
            $headers[] = 'Cache-Control: public, max-age=0, s-maxage=' . (string) absint($definition['ttl']);
            $headers[] = 'X-UltraCache-Cacheable: 1';
            $headers[] = 'X-UltraCache-Surrogate-TTL: ' . (string) absint($definition['ttl']);
        }
        $headers[] = 'X-Content-Type-Options: nosniff';
        $headers[] = 'X-Robots-Tag: noindex, nofollow, noarchive';
        $headers[] = 'X-UltraCache-ESI-Fragment: ' . sanitize_key((string) $definition['id']);
        $headers[] = 'X-UltraCache-ESI-Scope: ' . $scope;
        $headers[] = 'X-UltraCache-ESI-TTL: ' . (string) absint($definition['ttl'] ?? 0);
        $headers[] = 'X-UltraCache-ESI-Context: ' . $context_hash;
        $headers[] = 'X-UltraCache-ESI-Bytes: ' . (string) max(0, (int) $output_bytes);
        $headers[] = 'X-UltraCache-ESI-Render-Ms: ' . (string) max(0, (int) $render_duration_ms);
        if ($head_only) {
            $headers[] = 'X-UltraCache-ESI-Head: 1';
        }
        if ('private' === $scope) {
            $headers[] = 'X-UltraCache-ESI-Private: 1';
            $headers[] = 'X-UltraCache-ESI-Cookie-Count: ' . (string) absint($request_state['cookieCount'] ?? 0);
        }
        if ($contained_error) {
            $headers[] = 'X-UltraCache-ESI-Error-Contained: 1';
            if ('' !== $contained_error_code) {
                $headers[] = 'X-UltraCache-ESI-Error-Code: ' . substr($contained_error_code, 0, 64);
            }
        }
        return $headers;
    }

    /**
     * Prevent fragment output from introducing nested or untrusted ESI markup.
     *
     * @param string $output Fragment HTML.
     * @return string
     */
    private function neutralize_varnish_esi_fragment_output($output)
    {
        $output = preg_replace_callback('/<\s*(\/?)\s*esi:/i', static function ($matches) {
            return '&lt;' . (!empty($matches[1]) ? '/' : '') . 'esi:';
        }, (string) $output);
        $output = preg_replace('/<!--\s*esi\b/i', '&lt;!--esi', (string) $output);

        return is_string($output) ? $output : '';
    }

    /**
     * Restrict the active request to a fragment's cookie scope.
     *
     * @param array  $definition Fragment definition.
     * @param string $locale     Signed parent locale.
     * @param string $language   Signed parent WPML language code.
     * @return array|WP_Error
     */
    private function prepare_varnish_esi_fragment_request_context(array $definition, $locale = '', $language = '')
    {
        $scope = 'private' === (string) ($definition['scope'] ?? '') ? 'private' : 'public';
        $cookie_header_present = isset($_SERVER['HTTP_COOKIE']);
        // Keep the exact caller representation for restoration.
        $cookie_header = $cookie_header_present ? $_SERVER['HTTP_COOKIE'] : '';
        $state = array(
            'cookies' => isset($_COOKIE) && is_array($_COOKIE) ? $_COOKIE : array(),
            'cookieHeaderPresent' => $cookie_header_present,
            'cookieHeader' => $cookie_header,
            'userId' => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
            'cookieCount' => 0,
            'localeSwitched' => false,
            'wpmlLanguage' => '',
            'wpmlPreviousLanguage' => '',
            'wpmlLanguageSwitched' => false,
        );

        $language = function_exists('ultracache_multilingual_normalize_language_code')
            ? ultracache_multilingual_normalize_language_code($language)
            : strtolower(trim((string) $language));
        if ('' !== $language) {
            if (!function_exists('ultracache_multilingual_is_active') || !ultracache_multilingual_is_active()
                || !function_exists('ultracache_multilingual_get_active_languages')) {
                return new WP_Error('ultracache_esi_wpml_language_unavailable', __('The signed ESI language context is unavailable.', 'ultracache'));
            }
            $active_languages = ultracache_multilingual_get_active_languages();
            if (!isset($active_languages[$language])) {
                return new WP_Error('ultracache_esi_wpml_language_inactive', __('The signed ESI language is no longer active.', 'ultracache'));
            }
            $state['wpmlLanguage'] = $language;
            $state['wpmlPreviousLanguage'] = function_exists('ultracache_multilingual_get_current_language')
                ? ultracache_multilingual_get_current_language()
                : '';
        }

        $delivery_preparing = Ultra_Cache_Varnish_Delivery::is_preparing();
        if ('private' === $scope && !$delivery_preparing) {
            $internal_marker = trim((string) ultracache_server_value('HTTP_X_ESI_PRIVATE_REQUEST'));
            $request_level = absint(ultracache_server_value('HTTP_X_ESI_REQUEST_LEVEL'));
            if ('1' !== $internal_marker || $request_level < 1) {
                return new WP_Error('ultracache_esi_private_transport_required', __('The private ESI request did not arrive through the verified internal transport.', 'ultracache'));
            }

            $filtered = Ultra_Cache_Varnish_ESI_Registry::instance()->filter_cookie_header(
                $definition,
                (string) ultracache_server_value('HTTP_COOKIE')
            );
            if (is_wp_error($filtered)) {
                return $filtered;
            }

            // Normal WordPress callbacks receive escaped request globals.
            $_COOKIE = wp_slash((array) ($filtered['cookies'] ?? array()));
            $_SERVER['HTTP_COOKIE'] = wp_slash((string) ($filtered['header'] ?? ''));
            $state['cookieCount'] = absint($filtered['count'] ?? 0);
        } elseif ('public' === $scope) {
            $_COOKIE = array();
            $public_values = (array) ($definition['public_cookie_values'] ?? array());
            foreach ($public_values as $name => $value) { $_COOKIE[str_replace('.', '_', $name)] = wp_slash(rawurldecode(base64_decode($value))); }
            $_SERVER['HTTP_COOKIE'] = wp_slash((string) ultracache_page_cache_public_cookie_header($public_values));
        } else {
            $state['cookieCount'] = count((array) ($_COOKIE ?? array()));
        }

        if ((!$delivery_preparing || $scope === 'public') && function_exists('wp_set_current_user')) {
            wp_set_current_user(0);
            if ('private' === $scope && function_exists('wp_validate_auth_cookie')) {
                $user_id = (int) wp_validate_auth_cookie('', 'logged_in');
                if ($user_id > 0) {
                    wp_set_current_user($user_id);
                }
            }
        }

        if ('' !== (string) $state['wpmlLanguage']
            && (string) $state['wpmlPreviousLanguage'] !== (string) $state['wpmlLanguage']
            && function_exists('do_action')) {
            do_action('wpml_switch_language', (string) $state['wpmlLanguage']);
            $current_language = function_exists('ultracache_multilingual_get_current_language')
                ? ultracache_multilingual_get_current_language()
                : '';
            $state['wpmlLanguageSwitched'] = (string) $state['wpmlPreviousLanguage'] !== $current_language;
            if ((string) $state['wpmlLanguage'] !== $current_language) {
                $this->restore_varnish_esi_fragment_request_context($state);
                return new WP_Error('ultracache_esi_wpml_language_switch_failed', __('The signed ESI language context could not be activated.', 'ultracache'));
            }
        }

        $locale = preg_replace('/[^A-Za-z0-9_@.-]/', '', (string) $locale);
        if (
            is_string($locale)
            && strlen($locale) >= 2
            && strlen($locale) <= 32
            && function_exists('switch_to_locale')
        ) {
            $state['localeSwitched'] = (bool) switch_to_locale($locale);
        }

        return $state;
    }

    /**
     * Restore request globals after fragment rendering.
     *
     * @param array $state Saved request state.
     * @return void
     */
    private function restore_varnish_esi_fragment_request_context(array $state)
    {
        $_COOKIE = isset($state['cookies']) && is_array($state['cookies']) ? $state['cookies'] : array();
        if (!empty($state['cookieHeaderPresent'])) {
            $_SERVER['HTTP_COOKIE'] = (string) ($state['cookieHeader'] ?? '');
        } else {
            unset($_SERVER['HTTP_COOKIE']);
        }
        if (function_exists('wp_set_current_user')) {
            wp_set_current_user((int) ($state['userId'] ?? 0));
        }
        if (!empty($state['localeSwitched']) && function_exists('restore_previous_locale')) {
            restore_previous_locale();
        }
        if (!empty($state['wpmlLanguageSwitched']) && function_exists('do_action')) {
            $previous_language = isset($state['wpmlPreviousLanguage']) ? (string) $state['wpmlPreviousLanguage'] : '';
            do_action('wpml_switch_language', '' !== $previous_language ? $previous_language : ('polylang' === ultracache_multilingual_get_provider() ? 'all' : null));
        }
    }


    /**
     * Serve a short-lived parent or fragment response used by Redetect Varnish Capabilities.
     *
     * @param string $token Signed probe token.
     * @param string $kind  parent or fragment.
     * @return void
     */
    private function serve_varnish_esi_probe_response($token, $kind)
    {
        $kind = 'fragment' === $kind ? 'fragment' : 'parent';
        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }
            $this->send_varnish_esi_error_response(405);
        }

        if (!method_exists(static::class, 'decode_varnish_esi_probe_token')) {
            $this->send_varnish_esi_error_response(404);
        }
        $decoded = self::decode_varnish_esi_probe_token(rawurldecode((string) $token), $kind);
        if (is_wp_error($decoded)) {
            do_action('ultracache_esi_endpoint_error', $decoded, 'probe-' . $kind);
            $this->send_varnish_esi_error_response(404);
        }

        if (function_exists('wp_set_current_user')) {
            wp_set_current_user(0);
        }
        $_COOKIE = array();
        $_SERVER['HTTP_COOKIE'] = '';

        $nonce = (string) ($decoded['nonce'] ?? '');
        $body = '';
        if ('fragment' === $kind) {
            try {
                $render_token = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $render_token = substr(md5(uniqid('ultracache-esi-render-', true)), 0, 16);
            }
            $body = '<span data-ultracache-esi-probe="fragment">ULTRACACHE_ESI_FRAGMENT_' . esc_html($nonce)
                . ' ULTRACACHE_ESI_RENDER_' . esc_html($render_token) . '</span>';
        } else {
            $fragment_token = self::create_varnish_esi_probe_token('fragment', $nonce, (int) ($decoded['exp'] ?? (time() + 300)));
            $fragment_url = add_query_arg('ultracache_esi_probe_fragment', $fragment_token, home_url('/'));
            $fragment_url = wp_make_link_relative($fragment_url);
            if (!is_string($fragment_url) || '' === $fragment_url || '/' !== substr($fragment_url, 0, 1)) {
                $this->send_varnish_esi_error_response(500);
            }

            $body = '<!doctype html><html><head><meta charset="utf-8"><title>ESI capability probe</title></head><body>'
                . '<div data-ultracache-esi-probe="parent">ULTRACACHE_ESI_PARENT_' . esc_html($nonce) . '</div>'
                . '<esi:include src="' . esc_attr($fragment_url) . '" />'
                . '<esi:remove><span data-ultracache-esi-probe="fallback">ULTRACACHE_ESI_FALLBACK_' . esc_html($nonce) . '</span></esi:remove>'
                . "<div data-ultracache-esi-attribute='<esi:include src=\"" . esc_attr($fragment_url) . "\" />'></div>"
                . '</body></html>';
        }

        if (!headers_sent()) {
            header_remove('Cache-Control');
            header_remove('Pragma');
            header_remove('Expires');
            header_remove('Set-Cookie');
            header_remove('Surrogate-Control');
            header_remove('Vary');
            status_header(200);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: public, max-age=0, s-maxage=120');
            header('Vary: Accept-Encoding');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            header('X-UltraCache-ESI-Probe: ' . $kind);
            if ('parent' === $kind) {
                header('Surrogate-Control: content="ESI/1.0"');
            }
        }

        if ('HEAD' !== $method) {
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Signed diagnostic HTML is generated entirely by UltraCache.
        }
        exit;
    }

    /**
     * Read the bounded raw Cookie header used by the private ESI transport probe.
     *
     * WooCommerce may normalize its public cart cookies before the signed probe
     * endpoint executes. The transport proof therefore reads only the original
     * backend Cookie header and never uses these values outside diagnostics.
     *
     * @return array<string,string>
     */
    private function get_varnish_private_probe_transport_cookies()
    {
        $filtered = Ultra_Cache_Varnish_ESI_Registry::instance()->filter_cookie_header(
            array(
                'scope' => 'private',
                'cookie_names' => array(
                    'esi_session',
                    'woocommerce_items_in_cart',
                    'woocommerce_cart_hash',
                    'wp_woocommerce_session_probe',
                ),
                'cookie_prefixes' => array(),
                'max_cookie_header_bytes' => 8192,
                'max_cookie_value_bytes' => 256,
                'max_cookie_count' => 4,
            ),
            (string) ultracache_server_value('HTTP_COOKIE')
        );

        return is_wp_error($filtered) ? array() : (array) ($filtered['cookies'] ?? array());
    }

    /**
     * Serve the private/session ESI transport capability probe.
     *
     * @param string $token Signed probe token.
     * @param string $kind  parent or fragment.
     * @return void
     */
    private function serve_varnish_private_esi_probe_response($token, $kind)
    {
        $kind = 'fragment' === $kind ? 'fragment' : 'parent';
        $token_kind = 'fragment' === $kind ? 'private-fragment' : 'private-parent';
        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }
            $this->send_varnish_esi_error_response(405);
        }

        if (!method_exists(static::class, 'decode_varnish_esi_probe_token')) {
            $this->send_varnish_esi_error_response(404);
        }
        $decoded = self::decode_varnish_esi_probe_token(rawurldecode((string) $token), $token_kind);
        if (is_wp_error($decoded)) {
            do_action('ultracache_esi_endpoint_error', $decoded, 'probe-' . $token_kind);
            $this->send_varnish_esi_error_response(404);
        }

        $nonce = (string) ($decoded['nonce'] ?? '');
        $body = '';
        if ('fragment' === $kind) {
            $internal_marker = trim((string) ultracache_server_value('HTTP_X_ESI_PRIVATE_REQUEST'));
            $request_level = absint(ultracache_server_value('HTTP_X_ESI_REQUEST_LEVEL'));
            if ('1' !== $internal_marker || $request_level < 1) {
                $this->send_varnish_esi_error_response(403);
            }

            $transport_cookies = $this->get_varnish_private_probe_transport_cookies();
            $session = sanitize_key((string) ($transport_cookies['esi_session'] ?? ''));
            if ('' === $session || strlen($session) > 64) {
                $this->send_varnish_esi_error_response(403);
            }
            $woocommerce_items = sanitize_key((string) ($transport_cookies['woocommerce_items_in_cart'] ?? ''));
            $woocommerce_hash = sanitize_key((string) ($transport_cookies['woocommerce_cart_hash'] ?? ''));
            $woocommerce_session = sanitize_key((string) ($transport_cookies['wp_woocommerce_session_probe'] ?? ''));
            try {
                $render_token = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $render_token = substr(md5(uniqid('ultracache-esi-private-render-', true)), 0, 16);
            }
            $body = '<span data-ultracache-esi-probe="private-fragment">ULTRACACHE_ESI_PRIVATE_FRAGMENT_' . esc_html($nonce)
                . ' ULTRACACHE_ESI_PRIVATE_SESSION_' . esc_html($session)
                . ' ULTRACACHE_ESI_WOO_ITEMS_' . esc_html($woocommerce_items)
                . ' ULTRACACHE_ESI_WOO_HASH_' . esc_html($woocommerce_hash)
                . ' ULTRACACHE_ESI_WOO_SESSION_' . esc_html($woocommerce_session)
                . (2 === absint(ultracache_server_value('HTTP_X_ULTRACACHE_ESI_TRANSPORT_VERSION'))
                    ? ' ULTRACACHE_ESI_COOKIE_TRANSPORT_V2' : '')
                . (1 === absint(ultracache_server_value('HTTP_X_ULTRACACHE_ESI_ADAPTIVE_NONCE_VERSION'))
                    ? ' ULTRACACHE_ESI_ADAPTIVE_NONCE_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_VERSION')
                    ? ' ULTRACACHE_ESI_DELIVERY_CONTINUATION_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_REQUEST_SNAPSHOT_VERSION')
                    ? ' ULTRACACHE_ESI_REQUEST_SNAPSHOT_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_CACHE_VERSION')
                    ? ' ULTRACACHE_ESI_PRIVATE_CACHE_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_PRIVATE_DOCUMENT_VERSION')
                    ? ' ULTRACACHE_ESI_PRIVATE_DOCUMENT_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_VCL_DELIVERY_OUTCOME_VERSION')
                    ? ' ULTRACACHE_ESI_DELIVERY_OUTCOME_V1' : '')
                . ('1' === (string) ultracache_server_value('HTTP_X_ULTRACACHE_VCL_COOKIE_DELIVERY_VERSION')
                    ? ' ULTRACACHE_COOKIE_DELIVERY_V1' : '')
                . ' ULTRACACHE_ESI_PRIVATE_RENDER_' . esc_html($render_token) . '</span>';
        } else {
            try {
                $parent_render_token = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $parent_render_token = substr(md5(uniqid('ultracache-esi-private-parent-', true)), 0, 16);
            }
            $fragment_token = self::create_varnish_esi_probe_token('private-fragment', $nonce, (int) ($decoded['exp'] ?? (time() + 300)));
            $fragment_url = add_query_arg(
                array(
                    'ultracache_esi_probe_private_fragment' => $fragment_token,
                    'esi_scope' => 'private',
                ),
                home_url('/')
            );
            $fragment_url = wp_make_link_relative($fragment_url);
            if (!is_string($fragment_url) || '' === $fragment_url || '/' !== substr($fragment_url, 0, 1)) {
                $this->send_varnish_esi_error_response(500);
            }

            $failing_url = add_query_arg(
                array(
                    'ultracache_esi_probe_private_fragment' => 'invalid',
                    'esi_scope' => 'private',
                ),
                home_url('/')
            );
            $failing_url = wp_make_link_relative($failing_url);
            $body = '<!doctype html><html><head><meta charset="utf-8"><title>Private ESI capability probe</title></head><body>'
                . '<div data-ultracache-esi-probe="private-parent">ULTRACACHE_ESI_PRIVATE_PARENT_' . esc_html($nonce)
                . ' ULTRACACHE_ESI_PRIVATE_PARENT_RENDER_' . esc_html($parent_render_token) . '</div>'
                . '<esi:include src="' . esc_attr($fragment_url) . '" onerror="continue" />'
                . '<esi:remove><span>ULTRACACHE_ESI_PRIVATE_FALLBACK_' . esc_html($nonce) . '</span></esi:remove>'
                . '<esi:include src="' . esc_attr($failing_url) . '" onerror="continue" />'
                . '<span>ULTRACACHE_ESI_PRIVATE_TAIL_' . esc_html($nonce) . '</span>'
                . '</body></html>';
        }

        if (!headers_sent()) {
            header_remove('Cache-Control');
            header_remove('Pragma');
            header_remove('Expires');
            header_remove('Set-Cookie');
            header_remove('Surrogate-Control');
            header_remove('Vary');
            status_header(200);
            header('Content-Type: text/html; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            header('X-UltraCache-ESI-Probe: private-' . $kind);
            if ('parent' === $kind) {
                header('Cache-Control: public, max-age=0, s-maxage=120');
                header('Vary: Accept-Encoding');
                header('Surrogate-Control: content="ESI/1.0"');
                header('X-UltraCache-ESI-Shared-Parent: 1');
            } else {
                header('Cache-Control: private, no-store, max-age=0, must-revalidate');
                header('Surrogate-Control: no-store');
                header('X-UltraCache-ESI-Private: 1');
            }
        }

        if ('HEAD' !== $method) {
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Signed diagnostic HTML is generated entirely by UltraCache.
        }
        exit;
    }

    /**
     * Send a minimal non-cacheable endpoint error.
     *
     * @param int $status HTTP status.
     * @return void
     */
    private function send_varnish_esi_error_response($status)
    {
        $status = in_array((int) $status, array(403, 404, 405, 500), true) ? (int) $status : 404;
        if (!headers_sent()) {
            header_remove('Set-Cookie');
            header_remove('Vary');
            header_remove('ETag');
            header_remove('Last-Modified');
            header_remove('Content-Length');
            header_remove('X-UltraCache-Cacheable');
            header_remove('X-UltraCache-Surrogate-TTL');
            status_header($status);
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
            header('Surrogate-Control: no-store');
            header('X-UltraCache-Cacheable: 0');
            header('X-UltraCache-Surrogate-TTL: 0');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        }
        exit;
    }
}
