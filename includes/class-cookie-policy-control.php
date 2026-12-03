<?php
/** Signed panel policy transaction; no visitor-time network or policy discovery. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/core/cookie-policy-rules.php';

final class Ultra_Cache_Cookie_Policy_Control
{
    const PATH = '/wp-json/ultracache/v1/cookie-policy-control';
    const SIGNATURE = 'X-UltraCache-Cookie-Control-Signature';
    const BODY_DIGEST = 'X-UltraCache-Cookie-Control-Body-SHA256';
    const SETTING = 'cookiePolicyPanelState';
    private static $authenticated;

    private static function state()
    {
        return Ultra_Cache_WP::get_dashboard_settings()[self::SETTING] ?? ultracache_cookie_policy_empty_panel_state();
    }

    private static function digest($host, array $state)
    {
        return ultracache_cookie_policy_effective_digest($host, $state['policy']);
    }

    private static function capabilities(array $context)
    {
        $settings = Ultra_Cache_WP::get_dashboard_settings();
        $rules = ultracache_resolve_cookie_policy_rules($context['policy'] ?? self::state()['policy']);
        $native_litespeed = Ultra_Cache_WP::is_native_litespeed_html_cache_effective($settings);
        $php_variants = $native_litespeed && ultracache_page_cache_has_cookie_variants($rules);
        return array('scopedCookiePolicies' => true, 'literalCookieNames' => true,
            'cookieDefaultsMode' => 'shared-public-html',
            'bundledCookieDefaultsVersion' => ultracache_cookie_policy_defaults()['version'],
            'php' => true, 'dropin' => true,
            'apacheStatic' => !empty($settings['apacheStaticHtmlDeliveryEnabled']) ? 'ready' : 'not-selected',
            'nativeLiteSpeed' => $native_litespeed ? ($php_variants ? 'public-variants-via-php' : 'cookie-policies') : 'not-selected');
    }

    public static function permission(WP_REST_Request $request)
    {
        $secret = ultracache_get_varnish_password();
        $settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        try { $payload = json_decode($request->get_body(), true, 512, JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { $payload = null; }
        $host = is_array($payload) ? ($payload['host'] ?? null) : null;
        $id = is_array($payload) ? ($payload['requestId'] ?? null) : null;
        $expires = is_array($payload) ? ($payload['expires'] ?? null) : null;
        $site_host = strtolower((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_HOST));
        if ('' === $secret || empty($settings['varnishConnectionConfigured']) || !is_string($host) || $host !== $site_host
            || !is_string($id) || !preg_match('/\A[0-9a-f]{32}\z/', $id) || !is_int($expires) || $expires < time()) {
            return new WP_Error('cookie_control_forbidden', 'Invalid or expired cookie policy control authentication.', array('status' => 403));
        }
        $message = implode("\n", array('ultracache-cookie-control-v1', 'POST', self::PATH, $host, $id, (string) $expires,
            hash('sha256', $request->get_body())));
        $expected = 'v1=' . hash_hmac('sha256', $message, $secret);
        if (!hash_equals($expected, (string) $request->get_header(self::SIGNATURE))) {
            return new WP_Error('cookie_control_forbidden', 'Invalid or expired cookie policy control authentication.', array('status' => 403));
        }
        if (null === self::$authenticated) { self::$authenticated = new WeakMap(); }
        self::$authenticated[$request] = array('secret' => $secret, 'host' => $host, 'requestId' => $id, 'payload' => $payload);
        add_filter('rest_pre_serve_request', array(__CLASS__, 'serve'), PHP_INT_MAX, 4);
        return true;
    }

    /** Sign the exact bytes after REST response filters, then serve those same bytes. */
    public static function serve($served, $response, $request, $server)
    {
        if ($served || null === self::$authenticated || !isset(self::$authenticated[$request])) { return $served; }
        $context = self::$authenticated[$request]; unset(self::$authenticated[$request]);
        $body = wp_json_encode($server->response_to_data($response, false), JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) { return $served; }
        $digest = hash('sha256', $body);
        $message = implode("\n", array('ultracache-cookie-control-v1', 'response', (string) $response->get_status(), $context['requestId'], $digest));
        $server->send_header(self::BODY_DIGEST, $digest);
        $server->send_header(self::SIGNATURE, 'v1=' . hash_hmac('sha256', $message, $context['secret']));
        echo $body;
        return true;
    }

    private static function response(array $context, $ok, $stage, $status = 200, array $extra = array())
    {
        $data = array_merge(array('ok' => (bool) $ok, 'protocol' => 1, 'operation' => $context['payload']['operation'] ?? '',
            'requestId' => $context['requestId'], 'host' => $context['host'], 'activeDigest' => self::digest($context['host'], self::state()),
            'targetDigest' => $context['targetDigest'] ?? '', 'stage' => $stage,
            'capabilities' => self::capabilities($context), 'runtime' => self::runtime_status()), $extra);
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'private, no-store, max-age=0');
        $response->header('Surrogate-Control', 'no-store');
        $response->header('X-UltraCache-Cacheable', '0');
        return $response;
    }

    private static function read_journal($name)
    {
        $result = ultracache_get_state_record_checked($name);
        if (empty($result['success'])) { throw new RuntimeException('Cookie policy transaction storage could not be read.'); }
        return !empty($result['found']) ? $result['state'] : null;
    }

    private static function write_journal($name, $record, array $payload)
    {
        $result = null === $record ? ultracache_create_state_record($name, $payload)
            : ultracache_compare_and_swap_state_record($name, $record['revision'], $payload, $record['incarnation']);
        if (empty($result['success'])) { throw new RuntimeException('Cookie policy transaction storage could not be committed.'); }
        return $result['state'];
    }

    /** Compare executable site choices, independently of editor IDs/descriptions. */
    private static function site_choice_actions(array $choices)
    {
        $actions = array();
        foreach (ultracache_normalize_cookie_policy_choices($choices)['rules'] as $rule) {
            $actions[$rule['match']['kind'] . ':' . $rule['match']['value']] = $rule['action'];
        }
        ksort($actions, SORT_STRING);
        return $actions;
    }

    /** Retain the last actual local choice if a replacement failed before commit. */
    private static function active_local_site_choices($record, array $current)
    {
        $local = $record['payload'] ?? array();
        if (!in_array($local['phase'] ?? '', array('applying', 'applied'), true)) { return null; }
        $active = self::site_choice_actions($current['policy']['site']);
        $choices = $local['target']['policy']['site'];
        if (self::site_choice_actions($choices) === $active) { return $choices; }
        if ('applying' === $local['phase'] && isset($local['previousChoices'])
            && self::site_choice_actions($local['previousChoices']) === $active) { return $local['previousChoices']; }
        return null;
    }

    /** The existing local transaction retains ownership across identical imports. */
    private static function imported_site_choices_conflict(array $current, array $incoming)
    {
        $name = 'ultracache_state:cookie_policy:local'; $record = self::read_journal($name);
        $choices = self::active_local_site_choices($record, $current);
        $local = $record['payload'] ?? array();
        if (null === $choices) {
            // Reset or a superseding writer ended this local decision. Do not
            // let a later matching panel snapshot resurrect old ownership.
            if (in_array($local['phase'] ?? '', array('applying', 'applied'), true)) {
                $local['phase'] = 'superseded'; self::write_journal($name, $record, $local);
            }
            return false;
        }
        if (isset($local['previousChoices']) && self::site_choice_actions($local['target']['policy']['site'])
            === self::site_choice_actions($current['policy']['site'])) {
            // The option commit already selected the new choice, including an
            // explicit empty/inherited choice; the old decision has ended.
            unset($local['previousChoices']); self::write_journal($name, $record, $local);
        }
        $actions = self::site_choice_actions($choices);
        return $actions && $actions !== self::site_choice_actions($incoming['site']);
    }

    private static function apply_state(array $expected, array $target, $finish_pending = false, $panel_owns_proxy = true,
        array $local_patch = array(), ?array $expected_delivery = null)
    {
        $result = Ultra_Cache_WP::persist_dashboard_settings(array(), array('patch' => array_merge($local_patch, array(self::SETTING => $target)),
            'cookiePolicyControl' => true, 'panelOwnsVarnishInvalidation' => (bool) $panel_owns_proxy,
            'preserveConfiguredInfrastructure' => true,
            'forceHtmlDeliveryInvalidation' => (bool) $finish_pending,
            'authorizePatch' => static function ($fresh) use ($expected, $expected_delivery) {
                return ($fresh[self::SETTING] ?? ultracache_cookie_policy_empty_panel_state()) === $expected
                    && (null === $expected_delivery || ($fresh['cookieDeliveryDecisions'] ?? array()) === $expected_delivery) ? true
                    : new WP_Error('cookie_policy_concurrent_save', 'A newer cookie policy was saved; it was preserved.');
            }));
        if (is_wp_error($result)) { return $result; }
        if (self::state() !== $target) { return new WP_Error('cookie_policy_not_applied', 'The requested cookie policy was not applied.'); }
        if (empty($result['success'])) { return new WP_Error($result['code'] ?? 'cookie_policy_incomplete', $result['message'] ?? 'Cookie policy publication did not complete.'); }
        return $result;
    }

    /** Upgrade through the existing policy transaction and delivery invalidation. */
    public static function maybe_upgrade_shared_defaults()
    {
        if (!current_user_can('manage_options')) { return; }
        $runtime = null; $locked = false; $token = bin2hex(random_bytes(16));
        try {
            $name = 'ultracache_state:cookie_policy:shared-defaults';
            $record = self::read_journal($name);
            if ('applied' === ($record['payload']['phase'] ?? '')) { return; }
            $runtime = ultracache_create_native_worker_runtime();
            $locked = ultracache_acquire_lock('ultracache_cookie-policy-control', $token, 60, array('nativeRuntime' => $runtime['metadata']));
            if (!$locked) { return; }
            $record = self::read_journal($name);
            if ('applied' === ($record['payload']['phase'] ?? '')) { return; }
            Ultra_Cache_WP::reset_settings_cache(false);
            $current = self::state();
            $pending = 'applying' === ($record['payload']['phase'] ?? '')
                && $current === ($record['payload']['target'] ?? null);
            $target = $pending ? $current : ultracache_cookie_policy_shared_defaults_state($current);
            if ($target !== $current) { $target['requestId'] = 'defaults:' . bin2hex(random_bytes(16)); }
            $journal = array('phase' => 'applying', 'target' => $target);
            $record = self::write_journal($name, $record, $journal);
            // Standalone rules changed too: refresh early/static snapshots and
            // retire objects selected under the previous bundled defaults.
            $result = self::apply_state($current, $target, true, false);
            if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
            $journal['phase'] = 'applied'; self::write_journal($name, $record, $journal);
        } catch (Throwable $error) {
            Ultra_Cache_Error_History::record('cookie_policy', 'defaults_upgrade_failed', $error->getMessage(), array('stage' => 'shared-defaults-upgrade'));
        } finally {
            if ($locked) { ultracache_release_lock('ultracache_cookie-policy-control', $token); }
            if (is_array($runtime) && is_resource($runtime['stream'])) { fclose($runtime['stream']); }
        }
    }

    /** Local editor uses the same state, lock and cache publication as signed control. */
    public static function save_site_choices(array $choices, $revision, ?array $delivery_choices = null, $delivery_revision = null)
    {
        $choices = ultracache_normalize_cookie_policy_choices($choices);
        foreach ($choices['rules'] as $rule) {
            if ('automatic' === $rule['action']) { return new WP_Error('cookie_policy_action', 'Choose Shared HTML, Public variant or Private.'); }
        }
        $runtime = null; $locked = false; $token = bin2hex(random_bytes(16));
        try {
            $runtime = ultracache_create_native_worker_runtime();
            $locked = ultracache_acquire_lock('ultracache_cookie-policy-control', $token, 60, array('nativeRuntime' => $runtime['metadata']));
            if (!$locked) { return new WP_Error('cookie_policy_busy', 'Another cookie policy save is active.'); }
            Ultra_Cache_WP::reset_settings_cache(false);
            $current = self::state();
            $current_delivery = Ultra_Cache_WP::get_dashboard_settings()['cookieDeliveryDecisions'];
            if (null !== $delivery_choices && (!is_string($delivery_revision)
                || !hash_equals(hash('sha256', serialize($current_delivery)), $delivery_revision))) {
                return new WP_Error('cookie_policy_concurrent_save', 'Cookie initialization choices changed since they were opened. Refresh before saving.');
            }
            if (!is_string($revision) || !hash_equals(hash('sha256', serialize($current)), $revision)) {
                return new WP_Error('cookie_policy_concurrent_save', 'The cookie policy changed since it was opened. Refresh before saving.');
            }
            $name = 'ultracache_state:cookie_policy:local'; $record = self::read_journal($name);
            $pending = null !== $record && 'applying' === ($record['payload']['phase'] ?? '')
                && $current === ($record['payload']['target'] ?? null);
            $target = $current;
            // An earlier signed clear can retain its host. Local choices must
            // still inherit bundled defaults rather than freeze an empty import.
            if (!ultracache_cookie_policy_is_managed($current)) { $target['host'] = ''; }
            // Even an identical explicit Save is a new local writer: an older
            // panel rollback must not restore a different prior site choice.
            $target['requestId'] = 'local:' . bin2hex(random_bytes(16));
            $target['policy']['site'] = $choices;
            if (null !== $delivery_choices) {
                $review_settings = Ultra_Cache_WP::get_dashboard_settings();
                $reviewed_context = Ultra_Cache_Cookie_Policy_Editor::decision_context($review_settings);
                $review_settings[self::SETTING] = $target;
                $target_context = Ultra_Cache_Cookie_Policy_Editor::decision_context($review_settings);
                foreach ($delivery_choices as &$decision) {
                    if (hash_equals($reviewed_context, $decision['reviewedContext'])) { $decision['reviewedContext'] = $target_context; }
                }
                unset($decision);
            }
            $journal = array('phase' => 'applying', 'target' => $target);
            $previous_choices = self::active_local_site_choices($record, $current);
            if (null !== $previous_choices) { $journal['previousChoices'] = $previous_choices; }
            $record = self::write_journal($name, $record, $journal);
            $result = self::apply_state($current, $target, $pending, false,
                null === $delivery_choices ? array() : array('cookieDeliveryDecisions' => $delivery_choices),
                null === $delivery_choices ? null : $current_delivery);
            if (!is_wp_error($result)) {
                unset($journal['previousChoices']);
                $journal['phase'] = 'applied'; self::write_journal($name, $record, $journal);
            }
            return $result;
        } finally {
            if ($locked) { ultracache_release_lock('ultracache_cookie-policy-control', $token); }
            if (is_array($runtime) && is_resource($runtime['stream'])) { fclose($runtime['stream']); }
        }
    }

    /** Local diagnostics contain rule names and provenance, never visitor values or secrets. */
    public static function status()
    {
        $state = self::state();
        $host = strtolower((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_HOST));
        return array('managed' => ultracache_cookie_policy_is_managed($state),
            'sourceHost' => ultracache_cookie_policy_is_managed($state) ? $state['host'] : '',
            'activeDigest' => self::digest($host, $state),
            'runtime' => self::runtime_status(),
            'rules' => ultracache_resolve_cookie_policy_rules($state['policy']),
            'capabilities' => self::capabilities(array('policy' => $state['policy'])));
    }

    /** Runtime identity is informational; activeDigest still signs only the managed snapshot. */
    public static function runtime_status()
    {
        $state = self::state();
        $managed = ultracache_cookie_policy_is_managed($state);
        $rules = ultracache_cookie_policy_runtime_rules($state);
        $host = $managed ? $state['host'] : strtolower((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_HOST));
        return array('mode' => $managed ? 'managed-snapshot' : (!empty($state['policy']['site']['rules']) ? 'local-choices' : 'bundled-defaults'),
            'runtimeDigest' => $rules ? ultracache_cookie_policy_rules_digest($host, $rules) : '',
            'ruleCount' => count($rules), 'bundledDefaultsVersion' => ultracache_cookie_policy_defaults()['version']);
    }

    /** Explicit site-owner reset, independent of panel availability. */
    public static function reset_managed_policy()
    {
        $runtime = null; $locked = false; $token = bin2hex(random_bytes(16));
        try {
            $runtime = ultracache_create_native_worker_runtime();
            $locked = ultracache_acquire_lock('ultracache_cookie-policy-control', $token, 60, array('nativeRuntime' => $runtime['metadata']));
            if (!$locked) { return new WP_Error('cookie_policy_busy', 'Another cookie policy transaction is active.'); }
            $name = 'ultracache_state:cookie_policy:reset'; $record = self::read_journal($name);
            $journal = null === $record ? null : $record['payload']; $current = self::state();
            if (null !== $journal && 'resetting' === $journal['phase']) {
                if ($current !== $journal['before'] && $current !== $journal['target']) {
                    $journal['phase'] = 'superseded'; self::write_journal($name, $record, $journal);
                    return new WP_Error('cookie_policy_concurrent_save', 'A newer cookie policy was saved; it was preserved. Run reset again to clear that policy explicitly.');
                }
            } else {
                $target = ultracache_cookie_policy_empty_panel_state();
                // Distinct local ownership prevents a delayed panel transaction
                // from resurrecting a snapshot that existed before this reset.
                $target['requestId'] = 'reset:' . bin2hex(random_bytes(16));
                $journal = array('phase' => 'resetting', 'before' => $current, 'target' => $target,
                    'invalidate' => ultracache_cookie_policy_compiled_rules($current) !== ultracache_cookie_policy_compiled_rules($target));
                $record = self::write_journal($name, $record, $journal);
            }
            $finish_pending = $current === $journal['target'] && $journal['invalidate'];
            $result = self::apply_state($current, $journal['target'], $finish_pending, false);
            if (is_wp_error($result)) { return $result; }
            $journal['phase'] = 'reset'; self::write_journal($name, $record, $journal);
            return self::status();
        } catch (Throwable $error) {
            Ultra_Cache_Error_History::record('cookie_policy', 'reset_failed', $error->getMessage(), array('stage' => 'reset'));
            return new WP_Error('cookie_policy_reset_failed', 'Managed cookie policy reset could not complete its stored transaction.');
        } finally {
            if ($locked) { ultracache_release_lock('ultracache_cookie-policy-control', $token); }
            if (is_array($runtime) && is_resource($runtime['stream'])) { fclose($runtime['stream']); }
        }
    }

    public static function request(WP_REST_Request $request)
    {
        if (null === self::$authenticated || !isset(self::$authenticated[$request])) { return new WP_Error('cookie_control_forbidden', 'Cookie policy control authentication is required.', array('status' => 403)); }
        $context = self::$authenticated[$request]; $payload = $context['payload'];
        try {
            if (($payload['protocol'] ?? null) !== 1 || count($payload) !== 7
                || !in_array($payload['operation'] ?? null, array('status', 'prepare', 'commit', 'rollback'), true)
                || !is_string($payload['baseDigest'] ?? null)
                || ('' !== $payload['baseDigest'] && !preg_match('/\A[0-9a-f]{64}\z/', $payload['baseDigest']))) {
                throw new InvalidArgumentException('Unsupported cookie policy control request.');
            }
            $policy = ultracache_normalize_cookie_policy_snapshot($payload['policy'] ?? null);
            $context['policy'] = $policy;
            $context['targetDigest'] = ultracache_cookie_policy_effective_digest($context['host'], $policy);
        } catch (InvalidArgumentException $error) { return self::response($context, false, 'validation', 400, array('message' => $error->getMessage())); }
        $runtime = null; $locked = false; $token = bin2hex(random_bytes(16));
        try {
            // The existing native owner protects work past the bookkeeping TTL.
            // A real concurrent owner is reported; no worker waits occupying FPM.
            $runtime = ultracache_create_native_worker_runtime();
            $locked = ultracache_acquire_lock('ultracache_cookie-policy-control', $token, 60, array('nativeRuntime' => $runtime['metadata']));
            if (!$locked) { return self::response($context, false, 'busy', 409); }
            $current = self::state(); $active = self::digest($context['host'], $current); $operation = $payload['operation'];
            if ('status' === $operation) { return self::response($context, true, 'status'); }
            if (in_array($operation, array('prepare', 'commit'), true)
                && self::imported_site_choices_conflict($current, $policy)) {
                return self::response($context, false, 'local-choice-conflict', 409, array(
                    'code' => 'cookie_policy_local_choices_conflict',
                    'message' => 'WordPress-local cookie choices were preserved. Align the panel site choices or explicitly restore inherited choices in WordPress before synchronizing.'));
            }
            $name = 'ultracache_state:cookie_policy:' . $context['requestId']; $record = self::read_journal($name);
            $journal = null === $record ? null : $record['payload'];
            if (null !== $journal && ($journal['host'] !== $context['host'] || $journal['baseDigest'] !== $payload['baseDigest']
                || $journal['targetDigest'] !== $context['targetDigest'] || $journal['policy'] !== $policy)) { return self::response($context, false, 'transaction-conflict', 409); }
            if ('prepare' === $operation) {
                if ($active !== $payload['baseDigest']) { return self::response($context, false, 'base-conflict', 409); }
                if (null === $journal) {
                    $journal = array('host' => $context['host'], 'baseDigest' => $active, 'targetDigest' => $context['targetDigest'],
                        'before' => $current, 'policy' => $policy, 'phase' => 'prepared');
                    self::write_journal($name, null, $journal);
                } elseif ('prepared' !== $journal['phase']) { return self::response($context, false, 'transaction-closed', 409); }
                return self::response($context, true, 'prepared');
            }
            if ('rollback' === $operation) {
                if (null !== $journal && 'rolled-back' === $journal['phase']) {
                    $rollback_state = $journal['rollbackState'];
                    if ($current !== $journal['before'] && 'not-applied' !== $rollback_state) { $rollback_state = 'superseded'; }
                    return self::response($context, true, 'rolled-back', 200, array('rollbackState' => $rollback_state));
                }
                if (null === $journal) {
                    // Cancellation can precede a delayed prepare. Record it
                    // without modifying another writer's current policy.
                    $journal = array('host' => $context['host'], 'baseDigest' => $payload['baseDigest'], 'targetDigest' => $context['targetDigest'],
                        'before' => $current, 'policy' => $policy, 'phase' => 'prepared');
                    $rollback_state = 'not-applied';
                } elseif (($current['requestId'] ?? '') === $context['requestId'] && $active === $context['targetDigest']) {
                    $journal['phase'] = 'rolling-back'; $record = self::write_journal($name, $record, $journal);
                    $result = self::apply_state($current, $journal['before']);
                    if (is_wp_error($result)) { return self::response($context, false, 'rollback', 500, array('code' => $result->get_error_code())); }
                    $rollback_state = 'restored';
                } elseif ($current === $journal['before']) {
                    if ('rolling-back' === $journal['phase']) {
                        $result = self::apply_state($current, $current, $journal['targetDigest'] !== $journal['baseDigest']);
                        if (is_wp_error($result)) { return self::response($context, false, 'rollback', 500, array('code' => $result->get_error_code())); }
                        $rollback_state = 'restored';
                    } else { $rollback_state = $journal['rollbackState'] ?? 'not-applied'; }
                } else {
                    // Abort closes this transaction, not the newer writer's.
                    // The signed actual digest identifies what remains active.
                    $rollback_state = 'prepared' === $journal['phase'] || 'not-applied' === ($journal['rollbackState'] ?? '')
                        ? 'not-applied' : 'superseded';
                }
                $journal['phase'] = 'rolled-back'; $journal['rollbackState'] = $rollback_state;
                self::write_journal($name, $record, $journal);
                return self::response($context, true, 'rolled-back', 200, array('rollbackState' => $rollback_state));
            }
            if (null === $journal || !in_array($journal['phase'], array('prepared', 'committing', 'committed'), true)) {
                return self::response($context, false, 'not-prepared', 409);
            }
            if (($current['requestId'] ?? '') === $context['requestId'] && $active === $context['targetDigest']) {
                // A lost reply can follow an option commit but precede cache
                // retirement. Only the durable committed phase proves both.
                if ('committed' !== $journal['phase']) {
                    $result = self::apply_state($current, $current, true);
                    if (is_wp_error($result)) { return self::response($context, false, 'commit', 500, array('code' => $result->get_error_code())); }
                    $journal['phase'] = 'committed'; self::write_journal($name, $record, $journal);
                }
                return self::response($context, true, 'committed');
            }
            if ('committed' === $journal['phase'] || $active !== $payload['baseDigest'] || $current !== $journal['before']) { return self::response($context, false, 'base-conflict', 409); }
            $has_rules = !empty($journal['policy']['central']['rules']) || !empty($journal['policy']['site']['rules']);
            $target = array('requestId' => $context['requestId'], 'host' => $has_rules ? $context['host'] : '', 'policy' => $journal['policy']);
            $journal['phase'] = 'committing'; $record = self::write_journal($name, $record, $journal);
            $result = self::apply_state($current, $target);
            if (is_wp_error($result)) { return self::response($context, false, 'commit', 500, array('code' => $result->get_error_code())); }
            $journal['phase'] = 'committed'; self::write_journal($name, $record, $journal);
            return self::response($context, true, 'committed');
        } catch (Throwable $error) {
            try { Ultra_Cache_Error_History::record('cookie_policy', 'control_failed', $error->getMessage(), array('stage' => 'storage')); }
            catch (Throwable $diagnostic_error) { /* Preserve the original mutation failure. */ }
            return self::response($context, false, 'storage', 500, array('message' => 'Cookie policy control could not complete its stored transaction.'));
        } finally {
            if ($locked) { ultracache_release_lock('ultracache_cookie-policy-control', $token); }
            if (is_array($runtime) && is_resource($runtime['stream'])) { fclose($runtime['stream']); }
        }
    }
}
