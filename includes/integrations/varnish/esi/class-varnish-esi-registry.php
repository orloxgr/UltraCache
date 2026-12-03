<?php
/**
 * Registered public/private Varnish ESI fragments and signed context handling.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__, 3) . '/core/esi-cookie-functions.php';
require_once dirname(__DIR__, 3) . '/core/esi-context-functions.php';
require_once dirname(__DIR__, 3) . '/core/esi-render-functions.php';

final class Ultra_Cache_Varnish_ESI_Registry
{
    /** Legacy constant; active defaults resolve the current HTML Fresh TTL. */
    const DEFAULT_PUBLIC_TTL = 86400;

    public static function default_public_ttl()
    {
        return ultracache_esi_default_public_ttl();
    }
    /** @var Ultra_Cache_Varnish_ESI_Registry|null */
    private static $instance = null;

    /** @var array<string,array<string,mixed>> */
    private $fragments = array();

    /** @var bool */
    private $template_buffer_decision_observed = false;

    /** @var bool */
    private $template_buffer_started = false;

    /** @var array<int,string> */
    private $fragment_ids_at_template_buffer_decision = array();

    /** @var array<string,array<string,mixed>> */
    private $fragment_registration_metadata = array();

    /**
     * Return the singleton registry.
     *
     * @return Ultra_Cache_Varnish_ESI_Registry
     */
    public static function instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Register one ESI fragment.
     *
     * @param string $fragment_id Stable fragment identifier.
     * @param array  $args        Fragment definition.
     * @return bool|WP_Error
     */
    public function register($fragment_id, array $args)
    {
        $fragment_id = $this->normalize_fragment_id($fragment_id);
        if ('' === $fragment_id) {
            return new WP_Error('ultracache_esi_invalid_fragment_id', __('The ESI fragment ID is invalid.', 'ultracache'));
        }
        if (isset($this->fragments[$fragment_id])) {
            return new WP_Error('ultracache_esi_fragment_already_registered', __('The ESI fragment ID is already registered.', 'ultracache'));
        }

        $renderer = $args['renderer'] ?? null;
        if (!is_callable($renderer)) {
            return new WP_Error('ultracache_esi_invalid_renderer', __('The ESI fragment renderer must be callable.', 'ultracache'));
        }
        $scope = strtolower(trim((string) ($args['scope'] ?? 'public')));
        if (!in_array($scope, array('public', 'private'), true)) {
            return new WP_Error('ultracache_esi_scope_not_supported', __('The ESI fragment scope must be public or private.', 'ultracache'));
        }

        $cookie_names = $this->normalize_cookie_identifiers((array) ($args['cookie_names'] ?? array()), false);
        $cookie_prefixes = $this->normalize_cookie_identifiers((array) ($args['cookie_prefixes'] ?? array()), true);
        if ('private' === $scope && empty($cookie_names) && empty($cookie_prefixes)) {
            return new WP_Error('ultracache_esi_private_cookie_allowlist_required', __('Private ESI fragments require at least one allowed cookie name or prefix.', 'ultracache'));
        }
        if ('public' === $scope) {
            $cookie_names = array();
            $cookie_prefixes = array();
        }

        $context_keys = ultracache_esi_normalize_context_keys((array) ($args['context_keys'] ?? array()));

        $fallback = $args['fallback'] ?? ('private' === $scope ? '' : $renderer);
        if ('private' === $scope && !is_string($fallback)) {
            return new WP_Error(
                'ultracache_esi_private_fallback_must_be_static',
                __('Private ESI fragment fallback must be static HTML.', 'ultracache')
            );
        }
        if (!is_callable($fallback) && !is_string($fallback)) {
            return new WP_Error('ultracache_esi_invalid_fallback', __('The ESI fragment fallback must be callable or a string.', 'ultracache'));
        }

        $definition = array(
            'id'                      => $fragment_id,
            'label'                   => sanitize_text_field((string) ($args['label'] ?? str_replace('-', ' ', $fragment_id))),
            // Renderer contract for a complete cookie-free guest publication.
            // This does not change the fragment's normal public/private scope.
            'guest_public'            => true === ($args['guest_public'] ?? false),
            'guest_inputs'            => is_callable($args['guest_inputs'] ?? null) ? $args['guest_inputs'] : null,
            'scope'                   => $scope,
            'scope_source'            => ($args['scope_source'] ?? '') === 'provider-declaration'
                || (array_key_exists('scope', $args) && empty($args['auto_discovered'])) ? 'provider-declaration' : 'registry-default',
            'ttl_source'              => array_key_exists('ttl', $args) ? 'provider-declaration' : 'registry-default',
            'declared_ttl'            => max(0, (int) ($args['ttl'] ?? ('public' === $scope ? self::default_public_ttl() : 0))),
            'ttl'                     => 'public' === $scope || is_callable($args['cache_claim'] ?? null)
                ? max(0, (int) ($args['ttl'] ?? ('public' === $scope ? self::default_public_ttl() : 0))) : 0,
            'cache_claim'             => 'private' === $scope && is_callable($args['cache_claim'] ?? null) ? $args['cache_claim'] : null,
            'renderer'                => $renderer,
            'fallback'                => $fallback,
            'context_keys'            => array_values($context_keys),
            'cookie_names'            => $cookie_names,
            'cookie_prefixes'         => $cookie_prefixes,
            'max_output_bytes'        => max(0, (int) ($args['max_output_bytes'] ?? 0)),
            'max_render_ms'            => max(0, (int) ($args['max_render_ms'] ?? 0)),
            'max_context_bytes'       => max(0, (int) ($args['max_context_bytes'] ?? 0)),
            'max_context_value_bytes' => max(0, (int) ($args['max_context_value_bytes'] ?? 0)),
            'max_cookie_header_bytes' => max(0, (int) ($args['max_cookie_header_bytes'] ?? 0)),
            'max_cookie_value_bytes' => max(0, (int) ($args['max_cookie_value_bytes'] ?? 0)),
            'max_cookie_count' => max(0, (int) ($args['max_cookie_count'] ?? 0)),
            'needs_main_query'         => !array_key_exists('needs_main_query', $args) || (bool) $args['needs_main_query'],
        );

        $filtered = apply_filters('ultracache_esi_fragment_definition', $definition, $fragment_id, $args);
        if (!is_array($filtered) || !isset($filtered['renderer']) || !is_callable($filtered['renderer'])) {
            return new WP_Error('ultracache_esi_invalid_filtered_definition', __('The filtered ESI fragment definition is invalid.', 'ultracache'));
        }

        $filtered['id'] = $fragment_id;
        $filtered['label'] = sanitize_text_field($filtered['label'] ?? $definition['label']);
        $filtered['delivery_modes'] = array_values(array_intersect(array('native', 'esi', 'ajax'),
            (array) ($args['delivery_modes'] ?? array('native', 'esi'))));
        $filtered['delivery_selectable'] = array_key_exists('delivery_modes', $args);
        $filtered['default_delivery'] = in_array($args['default_delivery'] ?? '', $filtered['delivery_modes'], true)
            ? $args['default_delivery'] : 'esi';
        $filtered['native_parts'] = (array) ($args['native_parts'] ?? array());
        $filtered['auto_discovered'] = !empty($args['auto_discovered']);
        $filtered['scope_source'] = $definition['scope_source'];
        $filtered['ttl_source'] = $definition['ttl_source'];
        if ((int) ($filtered['ttl'] ?? $definition['ttl']) !== $definition['ttl']) { $filtered['ttl_source'] = 'definition-filter'; }
        $filtered['requires_full_request_context'] = !empty($args['requires_full_request_context']);
        $filtered['scope'] = $scope;
        $filtered['cache_claim'] = 'private' === $scope && is_callable($filtered['cache_claim'] ?? null) ? $filtered['cache_claim'] : null;
        $filtered['ttl'] = 'public' === $scope || $filtered['cache_claim'] !== null
            ? max(0, (int) ($filtered['ttl'] ?? $definition['ttl']))
            : 0;
        if ('private' === $scope && $filtered['cache_claim'] === null) {
            // Existing native reuse needs a provider claim. Report that
            // constraint instead of attributing the effective zero to a TTL
            // requested by the operator or to the delivery mode.
            $filtered['ttl_source'] = 'private-claim-unavailable';
        }
        $filtered['context_keys'] = ultracache_esi_normalize_context_keys((array) ($filtered['context_keys'] ?? array()));
        $filtered['fallback'] = $filtered['fallback'] ?? $definition['fallback'];
        if ('private' === $scope && !is_string($filtered['fallback'])) {
            return new WP_Error(
                'ultracache_esi_private_fallback_must_be_static',
                __('Private ESI fragment fallback must be static HTML.', 'ultracache')
            );
        }
        if (!is_callable($filtered['fallback']) && !is_string($filtered['fallback'])) {
            return new WP_Error('ultracache_esi_invalid_filtered_fallback', __('The filtered ESI fragment fallback is invalid.', 'ultracache'));
        }
        $filtered['max_output_bytes'] = max(0, (int) ($filtered['max_output_bytes'] ?? $definition['max_output_bytes']));
        $filtered['max_render_ms'] = max(0, (int) ($filtered['max_render_ms'] ?? $definition['max_render_ms']));
        $filtered['max_context_bytes'] = max(0, (int) ($filtered['max_context_bytes'] ?? $definition['max_context_bytes']));
        $filtered['max_context_value_bytes'] = max(0, (int) ($filtered['max_context_value_bytes'] ?? $definition['max_context_value_bytes']));
        foreach (array('max_cookie_header_bytes', 'max_cookie_value_bytes', 'max_cookie_count') as $limit) {
            $filtered[$limit] = max(0, (int) ($filtered[$limit] ?? $definition[$limit]));
        }
        $filtered['needs_main_query'] = !array_key_exists('needs_main_query', $filtered)
            ? (bool) $definition['needs_main_query']
            : (bool) $filtered['needs_main_query'];
        $filtered['cookie_names'] = 'private' === $scope
            ? $this->normalize_cookie_identifiers((array) ($filtered['cookie_names'] ?? $definition['cookie_names']), false)
            : array();
        $filtered['cookie_prefixes'] = 'private' === $scope
            ? $this->normalize_cookie_identifiers((array) ($filtered['cookie_prefixes'] ?? $definition['cookie_prefixes']), true)
            : array();
        if ('private' === $scope && empty($filtered['cookie_names']) && empty($filtered['cookie_prefixes'])) {
            return new WP_Error('ultracache_esi_private_cookie_allowlist_required', __('Private ESI fragments require at least one allowed cookie name or prefix.', 'ultracache'));
        }
        $this->fragments[$fragment_id] = $filtered;
        $this->fragment_registration_metadata[$fragment_id] = array(
            'hook' => function_exists('current_filter') ? sanitize_key((string) current_filter()) : '',
            'init_started' => function_exists('did_action') && did_action('init') > 0,
            'after_template_buffer_decision' => $this->template_buffer_decision_observed,
        );

        return true;
    }


    /**
     * Whether at least one ESI fragment is registered for this request.
     *
     * @return bool
     */
    public function has_fragments()
    {
        return !empty($this->fragments);
    }

    /**
     * Return the number of registered ESI fragments.
     *
     * @return int
     */
    public function get_fragment_count()
    {
        return count($this->fragments);
    }

    /**
     * Snapshot registry state at the first template-buffer decision.
     *
     * Later registrations remain supported in this release; they are recorded
     * only so selective buffering can be designed from real request evidence.
     *
     * @return array<string,mixed>
     */
    public function note_template_buffer_decision()
    {
        if (!$this->template_buffer_decision_observed) {
            $this->template_buffer_decision_observed = true;
            $this->fragment_ids_at_template_buffer_decision = array_keys($this->fragments);
        }

        return $this->get_template_buffer_diagnostics();
    }

    /**
     * Record that WordPress successfully started the template buffer.
     *
     * @return void
     */
    public function note_template_buffer_started()
    {
        $this->template_buffer_started = true;
    }

    /**
     * Whether the WordPress template-enhancement buffer started.
     *
     * @return bool
     */
    public function template_buffer_started()
    {
        return $this->template_buffer_started;
    }

    /**
     * Whether a fragment was registered after the buffer decision snapshot.
     *
     * @param string $fragment_id Fragment ID.
     * @return bool
     */
    public function fragment_registered_after_template_buffer_decision($fragment_id)
    {
        $fragment_id = $this->normalize_fragment_id($fragment_id);
        return '' !== $fragment_id
            && !empty($this->fragment_registration_metadata[$fragment_id]['after_template_buffer_decision']);
    }

    /**
     * Return bounded callback-free template-buffer diagnostics.
     *
     * @return array<string,mixed>
     */
    public function get_template_buffer_diagnostics()
    {
        $fragment_ids = array_keys($this->fragments);
        $late_fragment_ids = array();
        if ($this->template_buffer_decision_observed) {
            foreach ($this->fragment_registration_metadata as $fragment_id => $metadata) {
                if (!empty($metadata['after_template_buffer_decision'])) {
                    $late_fragment_ids[] = (string) $fragment_id;
                }
            }
        }
        $registration_hooks = array();
        $late_registration_hooks = array();
        $registered_after_init_started_count = 0;
        foreach ($this->fragment_registration_metadata as $fragment_id => $metadata) {
            if (!empty($metadata['init_started'])) {
                $registered_after_init_started_count++;
            }
            $hook = sanitize_key((string) ($metadata['hook'] ?? ''));
            if ('' !== $hook) {
                $registration_hooks[$hook] = $hook;
                if (in_array($fragment_id, $late_fragment_ids, true)) {
                    $late_registration_hooks[$hook] = $hook;
                }
            }
        }

        return array(
            'has_fragments' => !empty($fragment_ids),
            'fragment_count' => count($fragment_ids),
            'fragment_ids' => array_slice($fragment_ids, 0, 32),
            'decision_observed' => $this->template_buffer_decision_observed,
            'template_buffer_started' => $this->template_buffer_started,
            'fragment_count_at_decision' => count($this->fragment_ids_at_template_buffer_decision),
            'late_fragment_count' => count($late_fragment_ids),
            'late_fragment_ids' => array_slice($late_fragment_ids, 0, 32),
            'registered_after_init_started_count' => $registered_after_init_started_count,
            'registration_hooks' => array_slice(array_values($registration_hooks), 0, 16),
            'late_registration_hooks' => array_slice(array_values($late_registration_hooks), 0, 16),
        );
    }

    /**
     * Return a registered fragment definition.
     *
     * @param string $fragment_id Fragment ID.
     * @return array<string,mixed>|null
     */
    public function get($fragment_id)
    {
        $fragment_id = $this->normalize_fragment_id($fragment_id);
        $definition = $this->fragments[$fragment_id] ?? null;
        if ($definition) { $definition = $this->apply_operator_policy($definition); }
        if ($definition && function_exists('ultracache_fragment_caching_enabled') && !ultracache_fragment_caching_enabled()) {
            $definition['ttl'] = 0;
            $definition['ttl_source'] = 'fragment-cache-disabled';
        }
        if ($definition) {
            // Custom registered fragments use the media owner too, even when
            // their provider has not made delivery operator-selectable.
            $definition['policy_identity'] = hash('sha256', wp_json_encode(array($definition['scope'], $definition['ttl'],
                Ultra_Cache_WP::get_fragment_media_policy_identity(Ultra_Cache_WP::get_dashboard_settings()))));
        }
        return $definition;
    }

    /** One effective policy for source, endpoint, cache identity and operator summaries. */
    private function apply_operator_policy(array $definition)
    {
        if (empty($definition['delivery_selectable'])) { return $definition; }
        $settings = class_exists('Ultra_Cache_WP') ? Ultra_Cache_WP::get_settings() : array();
        $id = $definition['id']; $definition['declared_scope'] = $definition['scope'];
        $definition['declared_ttl'] = $definition['declared_ttl'] ?? $definition['ttl'];
        $scope = $settings['fragment_scopes'][$id] ?? $definition['scope'];
        if (isset($settings['fragment_scopes'][$id])) { $definition['scope_source'] = 'operator'; }
        $definition['scope'] = $scope;
        if ($scope !== $definition['declared_scope']) {
            if ($scope === 'private') {
                // Operator-selected privacy uses the existing whole-request
                // continuation, never a guessed child-cookie allowlist.
                $definition['requires_full_request_context'] = true;
                $definition['cookie_names'] = array(LOGGED_IN_COOKIE);
                $definition['cookie_prefixes'] = array();
                $definition['fallback'] = '';
                $definition['cache_claim'] = array('Ultra_Cache_Varnish_Delivery', 'operator_private_cache_claim');
            } else {
                $definition['cookie_names'] = $definition['cookie_prefixes'] = array();
                $definition['cache_claim'] = null;
            }
        }
        if (array_key_exists($id, $settings['fragment_lifetimes'] ?? array())) {
            $definition['ttl'] = $settings['fragment_lifetimes'][$id]; $definition['ttl_source'] = 'operator';
        } elseif (isset($settings['fragment_lifetime'])) {
            $definition['ttl'] = $settings['fragment_lifetime']; $definition['ttl_source'] = $settings['fragment_lifetime_source'] ?? 'global';
        }
        return $definition;
    }

    private function component_summary(array $definition)
    {
        $effective = $this->apply_operator_policy($definition);
        $configured_ttl = $effective['ttl'];
        if (!ultracache_fragment_caching_enabled()) { $effective['ttl'] = 0; $effective['ttl_source'] = 'fragment-cache-disabled'; }
        return array('id' => $definition['id'], 'label' => $definition['label'], 'scope' => $effective['scope'],
            'scopeSource' => $effective['scope_source'], 'declaredScope' => $definition['scope'],
            'declaredScopeSource' => $definition['scope_source'], 'declaredTtl' => $definition['declared_ttl'] ?? $definition['ttl'],
            'ttl' => $effective['ttl'], 'ttlSource' => $effective['ttl_source'],
            'configuredTtl' => $configured_ttl,
            'baseTtl' => $definition['ttl'],
            'privateCacheClaim' => $effective['scope'] !== 'private' || is_callable($effective['cache_claim'] ?? null),
            'providerCacheClaim' => is_callable($definition['cache_claim'] ?? null),
            'cookieNames' => array_values((array) ($effective['cookie_names'] ?? array())),
            'cookiePrefixes' => array_values((array) ($effective['cookie_prefixes'] ?? array())),
            'requiresFullRequestContext' => !empty($effective['requires_full_request_context']),
            'evidenceStatus' => empty($definition['auto_discovered']) ? 'declared' : 'unexamined',
            'modes' => $definition['delivery_modes'], 'defaultMode' => $definition['default_delivery']);
    }

    /** Only registered component identities and labels enter the operator's choices. */
    public function get_component_summaries()
    {
        $summaries = array();
        foreach ($this->fragments as $id => $definition) {
            if (empty($definition['delivery_selectable'])) { continue; }
            $summaries[] = $this->component_summary($definition);
        }
        if (class_exists('Ultra_Cache_ESI_WordPress_Parts')) {
            foreach (Ultra_Cache_ESI_WordPress_Parts::discover() as $part) {
                if (isset($this->fragments[$part['id']])) { continue; }
                $summaries[] = $this->component_summary(array_merge($part['declaration'], array('id' => $part['id'], 'label' => $part['label'],
                    'ttl' => $part['declaration']['scope'] === 'private' ? 0 : self::default_public_ttl(), 'declared_ttl' => self::default_public_ttl(),
                    'ttl_source' => 'registry-default', 'auto_discovered' => true, 'delivery_selectable' => true,
                    'delivery_modes' => array('native', 'esi', 'ajax'), 'default_delivery' => 'native')));
            }
        }
        return $summaries;
    }

    /** Specialized providers own their native boundary; discovery must not wrap it twice. */
    public function native_part_component($kind, $name)
    {
        foreach ($this->fragments as $id => $definition) {
            if (in_array($name, (array) ($definition['native_parts'][$kind] ?? array()), true)) { return $id; }
        }
        return null;
    }

    /**
     * Normalize declared context data and enforce only explicitly configured limits.
     *
     * @param array $definition Fragment definition.
     * @param array $context    Requested context.
     * @return array<string,int|string|bool>|WP_Error
     */
    public function normalize_context(array $definition, array $context)
    {
        return ultracache_esi_normalize_context('varnish', $definition, $context);
    }

    /**
     * Build a deterministic signed token for a fragment request.
     *
     * @param string $fragment_id Fragment ID.
     * @param array  $context     Fragment context.
     * @return string|WP_Error
     */
    public function create_context_token($fragment_id, array $context = array())
    {
        $definition = $this->get($fragment_id);
        if (null === $definition) {
            return new WP_Error('ultracache_esi_fragment_not_registered', __('The ESI fragment is not registered.', 'ultracache'));
        }

        $context = $this->normalize_context($definition, $context);
        if (is_wp_error($context)) {
            return $context;
        }

        $payload = array(
            'v'   => 1,
            'id'  => (string) $definition['id'],
            'ctx' => $context,
            'pol' => $definition['policy_identity'] ?? '',
            'loc' => function_exists('ultracache_varnish_esi_get_current_locale')
                ? ultracache_varnish_esi_get_current_locale()
                : (function_exists('get_locale') ? (string) get_locale() : 'en_US'),
            'lng' => function_exists('ultracache_varnish_esi_get_current_language')
                ? ultracache_varnish_esi_get_current_language()
                : '',
        );
        if ($definition['scope'] === 'public' && !empty($definition['delivery_selectable'])) {
            $settings = Ultra_Cache_WP::get_settings();
            $payload['pub'] = $definition['public_cookie_values'] ?? ultracache_page_cache_public_cookie_values(
                (array) ($settings['cookie_policy_rules'] ?? array()), (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'));
        }
        $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || '' === $json) {
            return new WP_Error('ultracache_esi_context_encode_failed', __('The ESI fragment context could not be encoded.', 'ultracache'));
        }

        $encoded = $this->base64url_encode($json);
        $signature = ultracache_internal_sign('esi-context', $encoded);
        $token = $encoded . '.' . $signature;


        return $token;
    }

    /**
     * Decode and verify one signed fragment token.
     *
     * @param string $token Signed token.
     * @return array{definition:array<string,mixed>,context:array<string,int|string|bool>}|WP_Error
     */
    public function decode_context_token($token)
    {
        $token = trim((string) $token);
        if ('' === $token || 1 !== preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/', $token, $matches)) {
            return new WP_Error('ultracache_esi_context_token_invalid', __('The ESI fragment token is invalid.', 'ultracache'));
        }

        $encoded = (string) $matches[1];
        $provided_signature = (string) $matches[2];
        if (!ultracache_internal_verify('esi-context', $encoded, $provided_signature)) {
            return new WP_Error('ultracache_esi_context_signature_invalid', __('The ESI fragment signature is invalid.', 'ultracache'));
        }

        $json = $this->base64url_decode($encoded);
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($payload) || 1 !== (int) ($payload['v'] ?? 0)) {
            return new WP_Error('ultracache_esi_context_payload_invalid', __('The ESI fragment payload is invalid.', 'ultracache'));
        }

        $fragment_id = $this->normalize_fragment_id($payload['id'] ?? '');
        $definition = $this->get($fragment_id);
        if (null === $definition) {
            return new WP_Error('ultracache_esi_fragment_not_registered', __('The ESI fragment is not registered.', 'ultracache'));
        }

        if (isset($payload['pol']) && !hash_equals($definition['policy_identity'] ?? '', (string) $payload['pol'])) {
            return new WP_Error('ultracache_esi_policy_changed', 'The fragment policy changed. Rebuild its parent HTML.');
        }
        if (!isset($payload['pol']) && in_array($definition['scope_source'] ?? '', array('operator'), true)) {
            return new WP_Error('ultracache_esi_policy_changed', 'The fragment policy changed. Rebuild its parent HTML.');
        }
        if (isset($payload['pub'])) {
            if (!is_array($payload['pub']) || false === ultracache_page_cache_public_cookie_header($payload['pub'])) {
                return new WP_Error('ultracache_esi_public_context_invalid', 'The public fragment context is invalid.');
            }
            $projected = ultracache_page_cache_reproject_public_cookies($payload['pub'], Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array());
            if ($projected !== $payload['pub']) { return new WP_Error('ultracache_esi_public_context_changed', 'The public cookie policy changed.'); }
            $definition['public_cookie_values'] = $payload['pub'];
        }

        $context = is_array($payload['ctx'] ?? null) ? $payload['ctx'] : array();
        $context = $this->normalize_context($definition, $context);
        if (is_wp_error($context)) {
            return $context;
        }

        $locale = preg_replace('/[^A-Za-z0-9_@.-]/', '', (string) ($payload['loc'] ?? ''));
        if (!is_string($locale) || strlen($locale) < 2 || strlen($locale) > 32) {
            $locale = function_exists('ultracache_varnish_esi_get_current_locale')
                ? ultracache_varnish_esi_get_current_locale()
                : (function_exists('get_locale') ? (string) get_locale() : 'en_US');
        }

        $language = function_exists('ultracache_wpml_normalize_language_code')
            ? ultracache_wpml_normalize_language_code($payload['lng'] ?? '')
            : strtolower(trim((string) ($payload['lng'] ?? '')));

        return array(
            'definition' => $definition,
            'context'    => $context,
            'locale'     => $locale,
            'language'   => $language,
        );
    }


    /**
     * Return a stable hash for one normalized fragment context.
     *
     * @param string $fragment_id Fragment ID.
     * @param array  $context     Fragment context.
     * @return string
     */
    public function get_context_hash($fragment_id, array $context = array())
    {
        $definition = $this->get($fragment_id);
        if (null === $definition) {
            return '';
        }

        $context = $this->normalize_context($definition, $context);
        if (is_wp_error($context)) {
            return '';
        }

        $payload = wp_json_encode(
            array(
                'id' => (string) $definition['id'],
                'ctx' => $context,
                'policy' => $definition['policy_identity'] ?? '',
                'publicCookies' => $definition['public_cookie_values'] ?? ('public' === $definition['scope'] && !empty($definition['delivery_selectable'])
                    ? ultracache_page_cache_public_cookie_values((array) (Ultra_Cache_WP::get_settings()['cookie_policy_rules'] ?? array()),
                        (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE')) : array()),
                'loc' => function_exists('ultracache_varnish_esi_get_current_locale')
                    ? ultracache_varnish_esi_get_current_locale()
                    : (function_exists('get_locale') ? (string) get_locale() : 'en_US'),
                'lng' => function_exists('ultracache_varnish_esi_get_current_language')
                    ? ultracache_varnish_esi_get_current_language()
                    : '',
            ),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        return is_string($payload) ? substr(hash('sha256', $payload), 0, 16) : '';
    }

    /**
     * Return a callback-free fragment definition summary.
     *
     * @param string $fragment_id Fragment ID.
     * @return array<string,mixed>|null
     */
    public function get_definition_summary($fragment_id)
    {
        $definition = $this->get($fragment_id);
        if (null === $definition) {
            return null;
        }

        return array(
            'id' => (string) $definition['id'],
            'scope' => (string) ($definition['scope'] ?? 'public'),
            'ttl' => absint($definition['ttl'] ?? 0),
            'contextKeys' => array_values((array) ($definition['context_keys'] ?? array())),
            'cookieNames' => array_values((array) ($definition['cookie_names'] ?? array())),
            'cookiePrefixes' => array_values((array) ($definition['cookie_prefixes'] ?? array())),
            'maxContextBytes' => absint($definition['max_context_bytes'] ?? 0),
            'maxContextValueBytes' => absint($definition['max_context_value_bytes'] ?? 0),
            'maxOutputBytes' => absint($definition['max_output_bytes'] ?? 0),
            'maxRenderMs' => absint($definition['max_render_ms'] ?? 0),
            'maxCookieHeaderBytes' => absint($definition['max_cookie_header_bytes'] ?? 0),
            'maxCookieValueBytes' => absint($definition['max_cookie_value_bytes'] ?? 0),
            'maxCookieCount' => absint($definition['max_cookie_count'] ?? 0),
            'needsMainQuery' => !empty($definition['needs_main_query']),
            'privateTransportDeclared' => 'private' === (string) ($definition['scope'] ?? '')
                && function_exists('ultracache_varnish_esi_private_definition_transport_is_declared')
                && ultracache_varnish_esi_private_definition_transport_is_declared($definition),
        );
    }

    /**
     * Render a fragment callback or fallback with explicitly configured output/time policy.
     *
     * @param array  $definition Fragment definition.
     * @param array  $context    Normalized context.
     * @param string $mode       renderer or fallback.
     * @return string|WP_Error
     */
    public function render(array $definition, array $context, $mode = 'renderer')
    {
        return ultracache_esi_render_fragment('varnish', $definition, $context, $mode);
    }

    /**
     * Return only cookies explicitly allowed by a private fragment definition.
     *
     * The filtered HTTP Cookie header remains in raw wire format, while the
     * cookie map mirrors PHP's single rawurldecode() value handling and token-name
     * normalization. Duplicate/normalized names keep the first PHP value.
     *
     * @param array  $definition   Fragment definition.
     * @param string $cookie_header Raw Cookie request header.
     * @return array{header:string,cookies:array<string,string>,count:int,wireCount:int}|WP_Error
     */
    public function filter_cookie_header(array $definition, $cookie_header)
    {
        return ultracache_esi_filter_private_cookie_header('varnish', $definition, $cookie_header);
    }

    /**
     * Normalize exact cookie names or cookie-name prefixes.
     *
     * @param array $values Cookie identifiers.
     * @param bool  $prefix Whether identifiers are prefixes.
     * @return array<int,string>
     */
    private function normalize_cookie_identifiers(array $values, $prefix)
    {
        unset($prefix);
        return ultracache_esi_normalize_cookie_identifiers($values);
    }

    /**
     * Normalize a fragment ID.
     *
     * @param mixed $fragment_id Fragment ID.
     * @return string
     */
    private function normalize_fragment_id($fragment_id)
    {
        $fragment_id = sanitize_key((string) $fragment_id);
        if ('' === $fragment_id || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $fragment_id)) {
            return '';
        }

        return $fragment_id;
    }

    /**
     * Base64url encode bytes.
     *
     * @param string $value Bytes.
     * @return string
     */
    private function base64url_encode($value)
    {
        return rtrim(strtr(base64_encode((string) $value), '+/', '-_'), '=');
    }

    /**
     * Base64url decode bytes.
     *
     * @param string $value Encoded value.
     * @return string|false
     */
    private function base64url_decode($value)
    {
        $value = strtr((string) $value, '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        return base64_decode($value, true);
    }
}
