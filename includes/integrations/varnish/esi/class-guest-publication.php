<?php
/** Shared guest publication and the independent application cookie lifecycle. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Guest_Publication
{
    private static $runtime_requested = false;
    private static $issuer = null;

    /** This switch owns deferred issuance, independently of page-cache controls. */
    public static function cookie_delivery_enabled()
    {
        return !empty(Ultra_Cache_WP::get_settings()['independent_cookie_delivery_enabled']);
    }

    public static function policy()
    {
        $settings = Ultra_Cache_WP::get_settings();
        $query_policy = class_exists('Ultra_Cache_Part_Delivery_Preview', false)
            ? Ultra_Cache_Part_Delivery_Preview::site_query_policy($settings) : ultracache_get_query_cache_policy($settings);
        return hash('sha256', serialize(array('guest-publication-2', ULTRACACHE_VERSION,
            self::cookie_delivery_enabled(), $settings['cookie_delivery_decisions'] ?? array(),
            $settings['cookie_policy_digest'], $query_policy['fingerprint'],
            get_option('active_plugins', array()),
            get_site_option('active_sitewide_plugins', array()), get_option('stylesheet'))));
    }

    public static function available()
    {
        // Protocol 1 does not guess a country/currency that needs application resolution.
        // Composing supported anonymous parts is page delivery. The separate
        // cookie setting controls only an actual deferred issuer operation.
        return !Ultra_Cache_Public_Variants::requires_resolution((array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array()));
    }

    public static function entry(array $entry)
    {
        $version = ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_GUEST_PUBLICATION_VERSION');
        $policy = ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_GUEST_PUBLICATION_POLICY');
        if ('' === $version && '' === $policy) { return $entry; }
        $epoch = ultracache_server_value('HTTP_X_ULTRACACHE_VCL_PUBLIC_SELECTION_EPOCH');
        $canonical = ultracache_server_value('HTTP_X_ULTRACACHE_DELIVERY_GUEST_PUBLICATION_CANONICAL_URL');
        // The existing guest fill accepts only the projected source tuple.
        // The negotiated personal operation keeps its actual Cookie separately.
        $projected = 1 === ($entry['projectionVersion'] ?? null) && isset($entry['expectedProjection']);
        $personal = true === ($entry['personalSelection'] ?? false);
        $rules = (array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array());
        $names = ultracache_page_cache_cookie_policy_request_names((array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'));
        $non_variant = array_filter($names, static function ($name) use ($rules) {
            return 'variant' !== (ultracache_cookie_policy_rule_for_name($name, $rules)['action'] ?? 'shared');
        });
        if ('1' !== $version || !hash_equals(self::policy(), $policy) || !self::available()
            || '1' !== ultracache_server_value('HTTP_X_ULTRACACHE_VCL_GUEST_PUBLICATION_VERSION')
            // The native owner checks declared provider inputs separately.
            // WordPress's Apache rewrite can synthesize an empty CGI
            // HTTP_AUTHORIZATION even when no Authorization header was sent.
            || (!$personal && ($projected ? (bool) $non_variant : (isset($_SERVER['HTTP_COOKIE']) || !empty($_COOKIE))))
            || '' !== ultracache_server_value('HTTP_AUTHORIZATION')
            || '' === $canonical || '/' !== $canonical[0] || str_starts_with($canonical, '//')
            || preg_match('/[\x00-\x20\x7f#]/', $canonical)
            || explode('?', $canonical, 2)[0] !== explode('?', $entry['originalUrl'], 2)[0]
            || !preg_match('/\A[a-f0-9]{64}\z/D', $epoch)) { return false; }
        // A resolver can have issued a Private cookie absent from the original
        // request. Keep this actual owner's operation; only skip optional guest
        // compilation. Shared classification alone never proves empty inputs:
        // the native owner still checks the returned provider input recipe.
        $private = $personal && (bool) array_filter($names, static function ($name) use ($rules) {
            return 'private' === (ultracache_cookie_policy_rule_for_name($name, $rules)['action'] ?? 'shared');
        });
        return array_merge($entry, array('guest' => !$private, 'guestPolicyDigest' => $policy, 'registryEpoch' => $epoch,
            'guestCanonicalUrl' => $canonical));
    }

    /** Reuse the active URL owner; native tracking normalization stays native. */
    private static function canonical_context($route, $expected)
    {
        if ('' === ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_VERSION')
            && '' === ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_AUTHORIZATION')
            && '' === ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_CANONICAL_URL')) {
            $engine = Ultra_Cache_Engine::get_instance();
            $origin = ultracache_get_configured_site_origin();
            $actual = $engine->get_cache_path($origin . $route, array());
            $selected = $engine->get_cache_path($origin . $expected, array());
            return '' !== $actual && '' !== $selected && hash_equals($actual, $selected) ? $expected : false;
        }
        $connection = Ultra_Cache_WP::get_varnish_cli_settings();
        $uri = ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_CANONICAL_URL');
        $message = "ultracache-guest-issuer-v1\nPOST\n" . strtolower(trim(ultracache_server_value('HTTP_HOST')))
            . "\n" . ultracache_server_value('REQUEST_URI') . "\n" . $uri;
        return !empty($connection['enabled']) && 'http' === $connection['mode'] && '' !== $connection['key']
            && '1' === ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_VERSION')
            && hash_equals('v1:' . hash_hmac('sha256', $message, $connection['key']),
                ultracache_server_value('HTTP_X_ULTRACACHE_GUEST_ISSUER_AUTHORIZATION'))
            && '' !== $uri && '/' === $uri[0] && !str_starts_with($uri, '//') && !preg_match('/[\x00-\x20\x7f#]/', $uri)
            ? $uri : false;
    }

    public static function runtime_requested() { return self::$runtime_requested; }
    public static function is_issuer() { return null !== self::$issuer; }

    /** Explicit application integrations can declare conditional/consent-gated work. */
    public static function work_is_required($url, array $cookie_names, array $forms = array())
    {
        $selected = Ultra_Cache_WP::get_settings()['cookie_delivery_decisions'] ?? array();
        $required = (bool) $forms;
        foreach ($cookie_names as $name) {
            if (($selected[$name] ?? null) === 'server') { $required = true; break; }
        }
        // Observed Set-Cookie names are evidence, not a requirement. Real
        // application integrations can still declare consent/session work.
        return (bool) apply_filters('ultracache_cookie_delivery_required', $required, (string) $url);
    }

    /** Explicit integration request; ordinary pages do not enqueue this helper. */
    public static function enqueue_runtime()
    {
        if (!self::cookie_delivery_enabled() || is_admin() || self::$issuer
            || ultracache_should_bypass_logged_in_frontend_optimizations()) { return; }
        self::$runtime_requested = Ultra_Cache_Engine::get_instance()->enqueue_guest_cookie_delivery_runtime();
    }

    /** The publisher records required work, never a warming visitor's cookie values. */
    public static function decorate_source($html, $url, array $cookie_names, $runtime, $deadline, array $public_cookies, &$marker = null, array $forms = array())
    {
        if (!self::cookie_delivery_enabled() || !self::work_is_required($url, $cookie_names, $forms) || self::$issuer) { return $html; }
        if (!$runtime) { return new WP_Error('ultracache_guest_issuer_runtime', 'The publication needs its cookie delivery runtime.'); }
        $url = ultracache_normalize_cache_significant_page_url($url, Ultra_Cache_WP::get_settings());
        if ('' === $url || !ultracache_is_strict_frontend_loopback_url($url)) {
            return new WP_Error('ultracache_guest_issuer_url', 'Cookie delivery requires a valid local public URL.');
        }
        if ($forms !== Ultra_Cache_ESI_Nonces::confined_form_nonces($html, $forms)) {
            return new WP_Error('ultracache_guest_nonce_location', 'A captured public nonce is no longer confined to its supported hidden form inputs.');
        }
        return self::append_issuer($html, wp_make_link_relative($url), hash('sha256', $html), $forms, $deadline,
            ultracache_page_cache_cookie_variant_key($public_cookies), $marker, self::work_is_required($url, $cookie_names));
    }

    private static function append_issuer($html, $canonical, $generation, array $forms, $deadline, $public_cookie_digest,
        &$marker = null, $initialize_cookies = false)
    {
        $ticket = self::sign('guest-cookie-delivery', array('version' => 3, 'origin' => ultracache_get_configured_site_origin(),
            'canonicalUrl' => $canonical, 'scope' => Ultra_Cache_Public_Selection_Registration::scope(),
            'policy' => self::policy(), 'sourceGeneration' => $generation,
            'cacheGeneration' => Ultra_Cache_WP::get_warmup_generation(), 'publicCookieDigest' => $public_cookie_digest,
            'formNonces' => $forms, 'initializeCookies' => (bool) $initialize_cookies, 'expires' => (int) $deadline));
        if (is_wp_error($ticket)) { return $ticket; }
        $target = add_query_arg('ultracache_guest_cookie_delivery', $ticket, $canonical);
        $marker = '<meta name="ultracache-guest-cookie-delivery" content="' . esc_attr($target) . '"'
            . ' data-cookie-initialization="' . ($initialize_cookies ? '1' : '0') . '"'
            . ($forms ? ' data-form-nonces="' . esc_attr(wp_json_encode(array_keys($forms))) . '"' : '') . '>';
        $position = stripos($html, '</head>');
        if (false === $position) { $position = strripos($html, '</body>'); }
        if (false === $position) { $position = strlen($html); }
        return substr_replace($html, $marker, $position, 0);
    }

    private static function sign($purpose, array $value)
    {
        $json = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) { return new WP_Error('ultracache_guest_encoding', 'Guest publication could not be encoded.'); }
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        return $payload . '.' . ultracache_internal_sign($purpose, $payload);
    }

    /** Resolve signed source directives once, retaining repeated occurrence coverage. */
    public static function compile(array $selected, array $capture, array $entry, array $source_manifest = array(), array $claims = array())
    {
        if (isset($capture['snapshot']['metadata']['processing'])
            && 'done' !== ($capture['snapshot']['metadata']['processing']['state'] ?? '')) {
            return new WP_Error('ultracache_guest_processing', 'The source publication is still being optimized.');
        }
        if (!Ultra_Cache_Varnish_Public_Selection::is_guest_request() || is_user_logged_in()
            || Ultra_Cache_WooCommerce_Application_State::has_active_cart()) {
            return new WP_Error('ultracache_guest_identity', 'The selected document has visitor state.');
        }
        $prepared = array();
        foreach ($selected['renderedFragments'] as $fragment) { $prepared[$fragment['url']] = $fragment['html']; }
        $deadline = time() + $selected['publicParent']['freshRemaining'];
        $resolved = array(); $active = array(); $coverage = array(); $form_nonces = array(); $error = null;
        $subcoverage = array(); $bindings = array(); $nodes = array(); $retained = array();
        $declare_inputs = '1' === ultracache_server_value('HTTP_X_ULTRACACHE_VCL_GUEST_INPUTS_VERSION');
        $public_esi = '1' === ultracache_server_value('HTTP_X_ULTRACACHE_VCL_GUEST_PUBLIC_ESI_VERSION')
            && empty($capture['snapshot']['metadata']['server_cookie_work']);
        $public_seeding = $public_esi && Ultra_Cache_Varnish_Delivery::public_seed_is_declared();
        $public_seed_candidates = array();
        $include_pattern = '~<esi:include\s+src=([\x22\x27])(/[^\x22\x27<>]+)\1(?:\s+onerror=([\x22\x27])continue\3)?\s*/>(?:\s*<esi:remove>.*?</esi:remove>)?~is';
        $expand = null;
        $expand = static function ($html, &$contains_private, &$valid_until) use (&$expand, &$resolved, &$active, &$coverage,
            &$form_nonces, &$error, $prepared, &$subcoverage, &$bindings, &$claims, &$nodes, &$retained,
            $source_manifest, $declare_inputs, $public_esi, $include_pattern, $public_seeding, &$public_seed_candidates) {
            $contains_private = false; $valid_until = null;
            return preg_replace_callback($include_pattern,
                static function ($match) use (&$expand, &$resolved, &$active, &$coverage, &$form_nonces, &$error, $prepared,
                    &$subcoverage, &$bindings, &$claims, &$nodes, &$retained, &$contains_private, &$valid_until,
                    $source_manifest, $declare_inputs, $public_esi, $public_seeding, &$public_seed_candidates) {
                    $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $coverage[$url] = ($coverage[$url] ?? 0) + 1;
                    if (isset($resolved[$url])) {
                        // Reuse rendered bytes once, retaining every expanded child occurrence.
                        foreach ($subcoverage[$url] as $child => $count) { $coverage[$child] = ($coverage[$child] ?? 0) + $count; }
                        $contains_private = $contains_private || $nodes[$url]['private'];
                        if (null !== $nodes[$url]['until']) {
                            $valid_until = null === $valid_until ? $nodes[$url]['until'] : min($valid_until, $nodes[$url]['until']);
                        }
                        return $resolved[$url];
                    }
                    if (isset($active[$url])) { $error = new WP_Error('ultracache_guest_cycle', 'The guest fragment contains a cycle.'); return ''; }
                    $parts = wp_parse_url($url);
                    parse_str((string) ($parts['query'] ?? ''), $query);
                    if (!is_array($parts) || isset($parts['host']) || isset($parts['scheme']) || str_starts_with($url, '//')
                        || preg_match('/[\x00-\x20\x7f#]/', $url)
                        || array_diff(array_keys($query), array('ultracache_esi', 'esi_scope', 'esi_identity'))
                        || !is_string($query['ultracache_esi'] ?? null)) {
                        $error = new WP_Error('ultracache_guest_fragment_url', 'The guest fragment URL is not an issued local context.'); return '';
                    }
                    $decoded = Ultra_Cache_Varnish_ESI_Registry::instance()->decode_context_token($query['ultracache_esi']);
                    if (is_wp_error($decoded)) { $error = $decoded; return ''; }
                    if ('private' === $decoded['definition']['scope']) {
                        $decoded = Ultra_Cache_Varnish_Delivery::fragment($url);
                        if (is_wp_error($decoded)) { $error = $decoded; return ''; }
                        if ($declare_inputs) {
                            $bindings[$url] = $decoded;
                            if (!isset($claims[$url])) { $claims[$url] = Ultra_Cache_Varnish_Delivery::guest_fragment_claim($decoded, $source_manifest, $url); }
                        }
                    }
                    $active[$url] = true;
                    $rendered = Ultra_Cache_Varnish_Delivery::render_guest_fragment($decoded, $prepared[$url] ?? null);
                    if (is_wp_error($rendered)) { $error = $rendered; unset($active[$url]); return ''; }
                    if (is_array($rendered['formNonce'] ?? null)) {
                        $form_nonces[$rendered['formNonce']['nonce']] = $rendered['formNonce']['action'];
                    }
                    $before = $coverage;
                    $child_private = false; $child_until = null;
                    $output = $expand($rendered['html'], $child_private, $child_until);
                    $subcoverage[$url] = array();
                    foreach ($coverage as $child => $count) {
                        $difference = $count - ($before[$child] ?? 0);
                        if ($difference > 0) { $subcoverage[$url][$child] = $difference; }
                    }
                    unset($active[$url]);
                    $private = 'private' === $decoded['definition']['scope'] || $child_private
                        || is_array($rendered['formNonce'] ?? null)
                        || str_starts_with($decoded['definition']['id'], 'wordpress-nonce-');
                    $until = $rendered['validUntil'];
                    if (null !== $child_until) { $until = null === $until ? $child_until : min($until, $child_until); }
                    // Retain a public boundary only after checking its complete signed
                    // child closure. A public wrapper never conceals personal work.
                    if ($public_esi && !$private && 'esi' === ultracache_fragment_delivery_mode($decoded['definition'])) {
                        $retained[$url] = true;
                        if ($public_seeding && isset($rendered['publicSeed'])) { $public_seed_candidates[$url] = $rendered['publicSeed']; }
                        $output = '<esi:include src="' . esc_attr($url) . '"/>';
                        $until = null; // The existing child endpoint owns this lifetime.
                    }
                    $nodes[$url] = array('private' => $private, 'until' => $until);
                    $contains_private = $contains_private || $private;
                    if (null !== $until) { $valid_until = null === $valid_until ? $until : min($valid_until, $until); }
                    return $resolved[$url] = $output;
                }, $html);
        };
        $contains_private = false; $valid_until = null;
        $html = $expand($capture['snapshot']['body'], $contains_private, $valid_until);
        if (null !== $valid_until) { $deadline = min($deadline, $valid_until); }
        if (is_wp_error($error)) { return $error; }
        // The original document did not contain its expanded parts. Finalize
        // their image families against the complete document and its preloads
        // before publishing this reusable guest representation.
        $html = Ultra_Cache_Media_Converter::get_instance()->rewrite_html_image_urls_with_context($html,
            array('source' => 'frontend', 'url' => $capture['url'], 'public_cache_storage' => true));
        $source_marker = $capture['snapshot']['metadata']['server_cookie_delivery_marker'] ?? '';
        if (!empty($capture['snapshot']['metadata']['server_cookie_delivery'])) {
            if (!is_string($source_marker) || '' === $source_marker || substr_count($html, $source_marker) !== 1) {
                return new WP_Error('ultracache_guest_issuer_binding', 'The source cookie-delivery marker changed.');
            }
            // Retain its exact common bytes unless guest form expansion adds
            // session-dependent actions that this issuer must also refresh.
            if ($form_nonces) { $html = str_replace($source_marker, '', $html); }
        }
        $public_includes = array();
        $expanded_check = is_string($html) ? preg_replace_callback($include_pattern,
            static function ($match) use ($retained, &$public_includes) {
                $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!isset($retained[$url])) { return $match[0]; }
                $public_includes[$url] = ($public_includes[$url] ?? 0) + 1;
                return '';
            }, $html) : null;
        if (!is_string($expanded_check) || preg_match('/<\/?esi:|<!--\s*esi\b|uc-esi-nonce-v1-/i', $expanded_check)) {
            return new WP_Error('ultracache_guest_incomplete', 'The guest publication still contains unresolved ESI.');
        }
        foreach ($selected['renderedFragments'] as $fragment) {
            if (($coverage[$fragment['url']] ?? 0) !== $fragment['occurrences']) {
                return new WP_Error('ultracache_guest_coverage', 'The selected private source occurrences changed.');
            }
        }
        if (empty(Ultra_Cache_Engine::get_instance()->public_selection_eligibility()['cacheable'])) {
            return new WP_Error('ultracache_guest_page_policy', 'The application requires a private document.');
        }
        if ($form_nonces) {
            $inputs = array_fill_keys(array_keys($form_nonces), 0);
            $tags = new WP_HTML_Tag_Processor($html);
            while ($tags->next_tag()) {
                if ('INPUT' !== $tags->get_tag() || 'hidden' !== strtolower((string) $tags->get_attribute('type'))) { continue; }
                $value = $tags->get_attribute('value');
                if (is_string($value) && isset($inputs[$value])) { ++$inputs[$value]; }
            }
            foreach ($inputs as $nonce => $count) {
                if (!$count || substr_count($html, (string) $nonce) !== $count) {
                    return new WP_Error('ultracache_guest_nonce_location', 'The session-bound nonce is not confined to supported hidden form inputs.',
                        array('action' => $form_nonces[$nonce], 'inputs' => $count, 'occurrences' => substr_count($html, (string) $nonce)));
                }
            }
        }
        $deferred = !empty($form_nonces) || !empty($capture['snapshot']['metadata']['server_cookie_work']);
        if ($deferred) {
            if (!self::cookie_delivery_enabled()) {
                return new WP_Error('ultracache_guest_cookie_delivery_disabled', 'This publication requires independent cookie delivery, which is disabled.');
            }
            if (empty($capture['snapshot']['metadata']['guest_cookie_runtime'])) {
                return new WP_Error('ultracache_guest_issuer_runtime', 'The publication needs its cookie delivery runtime.');
            }
            if (empty($capture['snapshot']['metadata']['server_cookie_delivery']) || $form_nonces) {
                $marker = null;
                $html = self::append_issuer($html, $entry['guestCanonicalUrl'], $selected['publicParent']['generation'], $form_nonces, $deadline,
                    $source_manifest['context']['cookies'] ?? ultracache_page_cache_cookie_variant_key(array()), $marker,
                    !empty($capture['snapshot']['metadata']['server_cookie_initialization']));
                if (is_wp_error($html)) { return $html; }
            }
        }
        $guest_inputs = $declare_inputs ? self::guest_inputs($source_manifest, $coverage, $bindings, $claims) : null;
        $current = ultracache_page_cache_open_snapshot($capture['file']);
        if (!$current || !hash_equals($selected['publicParent']['generation'], hash('sha256', $current['body']))) {
            return new WP_Error('ultracache_guest_source_changed', 'The source publication changed during guest rendering.');
        }
        $remaining = max(0, (int) floor(min($capture['deadline'], $deadline) - microtime(true)));
        if (!$remaining) { return new WP_Error('ultracache_guest_expired', 'The selected guest publication has expired.'); }
        $generation = hash('sha256', $html);
        $manifest_value = array('version' => 1, 'url' => $capture['url'], 'scope' => $entry['scope'],
            'nativeCanonicalUrl' => $entry['guestCanonicalUrl'],
            'guestPolicy' => $entry['guestPolicyDigest'], 'sourceManifest' => $selected['manifest'],
            'sourceGeneration' => $selected['publicParent']['generation'], 'generation' => $generation,
            'coverageDigest' => ultracache_varnish_delivery_digest($coverage), 'resolvedOccurrences' => array_sum($coverage),
            'cookieDelivery' => $deferred ? 'deferred' : 'none', 'expires' => $deadline);
        $public_include_rows = array();
        foreach ($public_includes as $url => $occurrences) { $public_include_rows[] = array('url' => $url, 'occurrences' => $occurrences); }
        if ($public_include_rows) { $manifest_value['publicIncludesDigest'] = ultracache_varnish_delivery_digest($public_include_rows); }
        $public_plan = null; $public_seed_rows = array();
        if ($public_seeding && $public_includes) {
            foreach ($public_includes as $url => $occurrences) {
                $row = isset($public_seed_candidates[$url]) ? Ultra_Cache_WP::instance()
                    ->get_public_fragment_seed_row($url, $occurrences, $public_seed_candidates[$url]) : null;
                // Genuine expiry/invalidation during preparation uses the
                // existing current-render path; never grant a new deadline.
                if (!is_array($row)) { $public_seed_rows = array(); break; }
                $public_seed_rows[] = $row;
            }
            if ($public_seed_rows) {
                $plan = Ultra_Cache_Varnish_Delivery::create_fragment_batch($capture['url'], Ultra_Cache_WP::get_settings(),
                    $public_includes, array('locale' => $source_manifest['context']['locale'] ?? ultracache_varnish_esi_get_current_locale(),
                        'language' => $source_manifest['context']['language'] ?? ultracache_varnish_esi_get_current_language()), 'public');
                if (is_wp_error($plan)) { return $plan; }
                $public_plan = array('version' => 1, 'ticket' => $plan['token']);
                $manifest_value['publicFragmentPlanDigest'] = ultracache_varnish_delivery_digest($public_plan);
            }
        }
        if (is_array($guest_inputs)) { $manifest_value['guestInputsDigest'] = $guest_inputs['recipe']['digest']; }
        $manifest = self::sign('guest-publication', $manifest_value);
        if (is_wp_error($manifest)) { return $manifest; }
        $headers = array_values(array_filter($selected['headers'], static function ($line) {
            return !preg_match('/\A(?:Surrogate-Control|X-UltraCache-(?:ESI(?:-[^:]+)?|Delivery-[^:]+|Cookie-Delivery)):/i', $line);
        }));
        if ($public_include_rows) {
            // Native keeps its parent object, while downstream caches must not
            // freeze the dynamically composed browser result for the parent TTL.
            $headers = array_values(array_filter($headers, static fn($line) => !preg_match('/\A(?:Cache-Control|Expires|Pragma):/i', $line)));
            $headers[] = 'Cache-Control: private, no-store';
        }
        $result = array('policyDigest' => $entry['policyDigest'], 'wordpressPolicyDigest' => $entry['wordpressPolicyDigest'],
            'guestPolicyDigest' => $entry['guestPolicyDigest'], 'registryEpoch' => $entry['registryEpoch'], 'scope' => $entry['scope'],
            'manifest' => $manifest, 'sourceManifest' => $selected['manifest'], 'sourceGeneration' => $selected['publicParent']['generation'],
            'resolvedOccurrences' => array_sum($coverage), 'publicParent' => array('generation' => $generation,
                'bodyBase64' => base64_encode($html), 'freshRemaining' => $remaining), 'headers' => $headers,
            'cookieDelivery' => $deferred ? 'deferred' : 'none');
        if ($public_include_rows) { $result['publicIncludes'] = $public_include_rows; }
        if (is_array($public_plan)) {
            $result['publicFragmentPlan'] = $public_plan;
            $result['renderedPublicFragments'] = $public_seed_rows;
        }
        if (is_array($guest_inputs)) { $result['guestInputs'] = $guest_inputs; }
        if (1 === ($entry['projectionVersion'] ?? null)) {
            $result['resolvedPublic'] = Ultra_Cache_Public_Variants::projection(Ultra_Cache_WP::get_settings(), $entry['expectedProjection']);
            if ($result['resolvedPublic'] !== $entry['expectedProjection']) {
                return new WP_Error('ultracache_guest_projection_changed', 'The guest public projection changed during rendering.');
            }
        }
        return $result;
    }

    /** Optional input evidence: incomplete providers keep the original no-cookie guest path. */
    private static function guest_inputs(array $source_manifest, array $coverage, array $bindings, array $claims)
    {
        $required = array(); $final = array(); $guest_only=array();
        foreach ($bindings as $url => $decoded) {
            $before = $claims[$url] ?? null;
            $after = Ultra_Cache_Varnish_Delivery::guest_fragment_claim($decoded, $source_manifest, $url);
            if((is_array($before) && true===($before['guestOnly']??null)) || (is_array($after) && true===($after['guestOnly']??null))) {
                if(!is_array($before)||$before!==$after||$after['provider']!==$decoded['definition']['id']) { return null; }
                $guest_only[$url]=array('claim'=>$after,'occurrences'=>$coverage[$url]);
                continue;
            }
            if (!is_array($before) || !is_array($after)
                || $before['cache']['key'] !== $after['cache']['key'] || $before['identity'] !== $after['identity']
                || $before['inputs'] !== $after['inputs'] || $before['provider'] !== $after['provider']
                || $before['authorityNamespace'] !== $after['authorityNamespace']
                || $before['cookieWork'] !== $after['cookieWork']) { return null; }
            $required[$url] = $coverage[$url]; $final[$url] = $after;
        }
        if ($required) {
            $source_manifest['fragments'] = $required;
            $recipe = Ultra_Cache_Varnish_Private_Reuse_Recipe::build($source_manifest, $final);
        } else {
            // This is an actually empty expanded private closure, never missing claims.
            $canonical = Ultra_Cache_Varnish_Private_Reuse_Recipe::canonical(array('cookieNames' => array(),
                'cookiePrefixes' => array(), 'phpMaxInputVars' => (int) ini_get('max_input_vars')), array());
            $recipe = is_wp_error($canonical) ? $canonical : $canonical['recipe'];
        }
        if(is_wp_error($recipe)) { return null; }
        $inputs=$recipe['inputs'];$fragments=$recipe['fragments'];
        foreach($guest_only as $url=>$row) {
            $declared=$row['claim']['inputs'];
            if($inputs['phpMaxInputVars']!==$declared['phpMaxInputVars']) { return null; }
            foreach(array('cookieNames','cookiePrefixes') as $kind) {$inputs[$kind]=array_merge($inputs[$kind],$declared[$kind]);}
            $fragments[]=array('url'=>$url,'provider'=>$row['claim']['provider'],'occurrences'=>$row['occurrences']);
        }
        // canonical() accepts source descriptors; build() above has already
        // qualified ordinary private claims. Keep private reuse admission intact.
        $descriptors=array_map(static fn($row)=>array_intersect_key($row,array_flip(array('url','provider','occurrences'))),$fragments);
        $canonical=Ultra_Cache_Varnish_Private_Reuse_Recipe::canonical($inputs,$descriptors);
        return is_wp_error($canonical) ? null : array('version'=>1,
            'privateOccurrences'=>array_sum($required)+array_sum(array_column($guest_only,'occurrences')),'recipe'=>$canonical['recipe']);
    }

    /** Separate browser-owned request; never an authorization to prepare fragments. */
    public static function begin_issuer()
    {
        $ticket = ultracache_query_value('ultracache_guest_cookie_delivery');
        if ('' === $ticket) { return; }
        $origin = ultracache_get_configured_site_origin();
        $route = self::issuer_route(ultracache_server_value('REQUEST_URI'));
        $valid = self::cookie_delivery_enabled() && 'POST' === ultracache_server_value('REQUEST_METHOD')
            && hash_equals($origin, rtrim(ultracache_server_value('HTTP_ORIGIN'), '/'))
            && false !== $route && '' === ultracache_server_value('HTTP_AUTHORIZATION') && !$_POST
            && '' === file_get_contents('php://input', false, null, 0, 1)
            && preg_match('/\A([A-Za-z0-9_-]+)\.([a-f0-9]{64})\z/D', $ticket, $match)
            && ultracache_internal_verify('guest-cookie-delivery', $match[1], $match[2]);
        $value = $valid ? json_decode(base64_decode(strtr($match[1], '-_', '+/')), true) : null;
        if (!is_array($value) || 3 !== ($value['version'] ?? null) || !is_bool($value['initializeCookies'] ?? null) || !is_int($value['expires'] ?? null)
            || $value['expires'] <= time() || !hash_equals($origin, $value['origin'] ?? '')
            || !is_string($value['canonicalUrl'] ?? null) || !str_starts_with($value['canonicalUrl'], '/')
            || str_starts_with($value['canonicalUrl'], '//') || preg_match('/[\x00-\x20\x7f#\\\\]/', $value['canonicalUrl'])
            || !hash_equals($value['canonicalUrl'], (string) self::canonical_context($route, $value['canonicalUrl']))
            || !ultracache_varnish_public_scope_matches_uri($value['scope'] ?? '', $route)
            || !hash_equals(self::policy(), $value['policy'] ?? '')
            || ($value['cacheGeneration'] ?? null) !== Ultra_Cache_WP::get_warmup_generation()
            || !is_string($value['publicCookieDigest'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $value['publicCookieDigest'])
            || !hash_equals(Ultra_Cache_Public_Selection_Registration::scope(), $value['scope'] ?? '')
            || !is_string($value['sourceGeneration'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $value['sourceGeneration'])) {
            status_header(403); header('Cache-Control: private, no-store'); exit;
        }
        self::$issuer = $value;
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        // Restore the actual canonically authorized route before WP parses it. Providers retain
        // their real consent/cookie settings and normal init/template/shutdown.
        unset($_GET['ultracache_guest_cookie_delivery'], $_REQUEST['ultracache_guest_cookie_delivery']);
        $_SERVER['REQUEST_URI'] = wp_slash($route);
        $_SERVER['QUERY_STRING'] = wp_slash((string) wp_parse_url($route, PHP_URL_QUERY));
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        ob_start(array(__CLASS__, 'finish_issuer'));
        add_filter('ultracache_esi_enabled', '__return_false', PHP_INT_MAX);
        add_filter('ultracache_esi_private_enabled', '__return_false', PHP_INT_MAX);
        add_filter('template_include', array(__CLASS__, 'issuer_template'), PHP_INT_MAX);
    }

    /** Run native lifecycle issuers, not a second discarded document/cart render. */
    public static function issuer_template($template)
    {
        if (!self::$issuer) { return $template; }
        // Custom template-only providers can initialize through this explicit
        // application hook. Cookie names never select or authorize a callback.
        do_action('ultracache_cookie_delivery_initialize');
        wp_head(); wp_footer(); exit;
    }

    /** Remove exactly our one literal operation pair, preserving every other byte. */
    private static function issuer_route($uri)
    {
        $parts = explode('?', $uri, 2);
        if (count($parts) !== 2) { return false; }
        $pairs = explode('&', $parts[1]); $kept = array(); $found = 0;
        foreach ($pairs as $pair) {
            if ('ultracache_guest_cookie_delivery' === explode('=', $pair, 2)[0]) { ++$found; }
            else { $kept[] = $pair; }
        }
        if (1 !== $found) { return false; }
        return $parts[0] . ($kept ? '?' . implode('&', $kept) : '');
    }

    public static function finish_issuer($bytes, $phase)
    {
        if (!($phase & PHP_OUTPUT_HANDLER_FINAL)) { return ''; }
        $response = '';
        if (!headers_sent()) {
            foreach (array('Content-Length', 'Content-Encoding', 'ETag', 'Last-Modified') as $name) { header_remove($name); }
            if (http_response_code() >= 200 && http_response_code() < 300) {
                $forms = self::$issuer['formNonces'] ?? array(); $nonces = array();
                if (!is_user_logged_in()) {
                    foreach ($forms as $public => $action) {
                        if (is_string($action) && null !== Ultra_Cache_ESI_Nonces::scope($action)) {
                            $nonces[(string) $public] = wp_create_nonce($action);
                        }
                    }
                }
                $rules = (array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array());
                $public_values = ultracache_page_cache_public_cookie_values($rules, (array) $_COOKIE, ultracache_server_value('HTTP_COOKIE'));
                $reload = is_user_logged_in() || !hash_equals(self::$issuer['publicCookieDigest'], ultracache_page_cache_cookie_variant_key($public_values));
                $response = wp_json_encode(array('reload' => $reload, 'nonces' => $nonces,
                    'cookieNames' => ultracache_page_cache_source_cookie_names(headers_list())));
                status_header(is_string($response) ? 200 : 503); header('Content-Type: application/json; charset=UTF-8');
            }
            header('Cache-Control: private, no-store, max-age=0'); header('Surrogate-Control: no-store');
        }
        return is_string($response) ? $response : '';
    }
}

add_action('plugins_loaded', array('Ultra_Cache_Guest_Publication', 'begin_issuer'), PHP_INT_MAX - 2);
// The publication owner inserts the existing runtime only after actual selected
// server/form work is known. Cookie presence does not enqueue frontend code.
