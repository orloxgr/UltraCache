<?php
/** Independent provider-owned source renders; this class never approves cache HITs. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-php-session-source.php';

final class Ultra_Cache_PHP_Session_Probe
{
    /** Six ordinary GETs: native control and two observed clients, each first/repeat. */
    public static function run(string $url, string $accept, ?callable $heartbeat = null, ?callable $consume = null)
    {
        if (empty(Ultra_Cache_WP::get_dashboard_settings()['unusedPhpSessionCacheEnabled'])) {
            return self::rejected('feature-disabled', array());
        }
        if (!ultracache_is_trusted_loopback_url($url)) { return self::rejected('untrusted-target', array()); }
        $settings = Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings());
        $keys = array(); $body_hash = null; $provider = null; $identities = array();
        $source_inspection = null; $cookie_parameters = null;
        $comparison_hash=null;$raw_equal=true;$public_variations=array();
        $total_ms = 0.0;
        foreach (array('native', 'observed', 'observed') as $client => $kind) {
            $jar = array(); $first_id = null;
            foreach (array('first', 'repeat') as $visit) {
                if ($heartbeat !== null && $heartbeat('session-source-' . $client . '-' . $visit . '-before') === false) {
                    return self::rejected('owner-lost', $keys);
                }
                $row = Ultra_Cache_Collector_Store::create_session_observation($url, $settings, $kind);
                if (is_wp_error($row)) { return self::rejected('observation-create-failed', $keys); }
                $keys[] = $row['observation_key'];
                $headers = Ultra_Cache_PHP_Session_Source::request_headers($row, $accept);
                if ($jar) { $headers['Cookie'] = self::cookie_header($jar, $url); }
                $started = microtime(true);
                $response = ultracache_safe_loopback_remote_request($url, array('method' => 'GET', 'timeout' => 0,
                    'redirection' => 0, 'headers' => $headers, 'cookies' => array()), 'php_session_source');
                $total_ms += (microtime(true) - $started) * 1000;
                if ($heartbeat !== null && $heartbeat('session-source-' . $client . '-' . $visit . '-after') === false) {
                    return self::rejected('owner-lost', $keys);
                }
                if (is_wp_error($response)) { return self::rejected('source-network-failed', $keys); }
                if ((int) wp_remote_retrieve_response_code($response) !== 200) { return self::rejected('source-http-status', $keys); }
                if (strtolower((string) wp_remote_retrieve_header($response, 'x-ultracache-session-source')) !== 'observed') {
                    return self::rejected('source-contract-incomplete', $keys);
                }
                $refusal = (string) wp_remote_retrieve_header($response, 'x-ultracache-session-source-reason');
                if ($refusal !== '') {
                    return self::rejected(in_array($refusal, Ultra_Cache_PHP_Session_Source::REFUSAL_REASONS, true)
                        ? $refusal : 'source-contract-incomplete', $keys);
                }
                $html = (string) wp_remote_retrieve_body($response);
                $hash = hash('sha256', $html);
                $stored = Ultra_Cache_Collector_Store::read_session_observation($row['observation_key']);
                if (is_wp_error($stored)) { return self::rejected('observation-owner-missing', $keys); }
                $body = json_decode($stored['body_facts'], true);
                $session = json_decode($stored['session_facts'], true);
                if (!is_array($body) || !is_array($session) || ($body['bodyHash'] ?? '') !== $hash
                    || ($body['sourceKind'] ?? '') !== $kind || !empty($body['reason'])
                    || empty($body['settingsCurrent']) || !empty($body['partialOutput']) || !empty($body['headersAlreadySent'])) {
                    return self::rejected('source-evidence-incomplete', $keys);
                }
                if (!empty($body['sessionBoundNonce'])) { return self::rejected('session-bound-nonce', $keys); }
                if (!empty($body['donotcachepage'])) { return self::rejected('donotcachepage', $keys); }
                try { self::receive_cookies($jar, $response, $url); }
                catch (Throwable $failure) { return self::rejected('source-cookie-invalid', $keys); }
                if ($kind === 'observed') {
                    if (empty($body['observerInstalled']) || empty($body['nativeLimiterControlled'])) {
                        return self::rejected('native-observation-unavailable', $keys);
                    }
                    if (!empty($body['applicationPrivacy'])) { return self::rejected('application-private', $keys); }
                    $lifecycle_reason = self::native_lifecycle_rejection($session, $body);
                    if ($lifecycle_reason !== '') { return self::rejected($lifecycle_reason, $keys); }
                    $current_provider = $session['provider'];
                    if ($provider !== null && $provider !== $current_provider) { return self::rejected('provider-changed', $keys); }
                    $provider = $current_provider;
                    $inspection = $body['sourceInspection'] ?? null;
                    $parameters = $session['cookieParameters'] ?? null;
                    if (!is_array($inspection) || !$inspection || !is_array($parameters)) {
                        return self::rejected('source-attribution-incomplete', $keys);
                    }
                    if ($source_inspection !== null && $source_inspection !== $inspection) {
                        return self::rejected('source-attribution-changed', $keys);
                    }
                    if ($cookie_parameters !== null && $cookie_parameters !== $parameters) {
                        return self::rejected('provider-cookie-parameters-changed', $keys);
                    }
                    $source_inspection = $inspection; $cookie_parameters = $parameters;
                    $name = $provider['name'];
                    $decision = $body['eligibility'] ?? array();
                    if (empty($decision['cacheable']) && ($decision['reason'] ?? '') !== 'cookie-policy-private-central-' . $name) {
                        return self::rejected('request-not-public', $keys);
                    }
                    $reason = (string) ($body['storeReason'] ?? '');
                    if ($reason !== '' && $reason !== 'set-cookie:' . $name) { return self::rejected('response-not-public', $keys); }
                    if (array_diff((array)($body['responseCookieNames'] ?? array()),array($name))) {
                        return self::rejected('additional-response-cookie-issuer-required',$keys);
                    }
                    $id = self::cookie_value($jar, $url, $name);
                    if ($id === null || $id === '') { return self::rejected('provider-cookie-unavailable', $keys); }
                    if(str_contains($html,$id)){return self::rejected('session-identity-in-output',$keys);}
                    if ($first_id !== null && !hash_equals($first_id, $id)) { return self::rejected('provider-identity-changed', $keys); }
                    $first_id = $id;
                }
                $render=$body['publicRender']??null;
                if(!is_array($render)||($render['version']??null)!==1||!is_string($render['comparisonHash']??null)
                    ||!preg_match('/\A[a-f0-9]{64}\z/D',$render['comparisonHash'])||!is_array($render['variations']??null)){
                    return self::rejected('public-render-evidence-incomplete',$keys);
                }
                if($comparison_hash!==null&&!hash_equals($comparison_hash,$render['comparisonHash'])){
                    return self::rejected('independent-body-difference',$keys);
                }
                $comparison_hash=$render['comparisonHash'];
                $public_variations[$client][$visit]=$render['variations'];
                if ($body_hash !== null && !hash_equals($body_hash, $hash)) { $raw_equal=false; }
                $body_hash = $hash;
            }
            if ($kind === 'observed') { $identities[] = $first_id; }
        }
        if (hash_equals($identities[0], $identities[1])) { return self::rejected('provider-identities-not-independent', $keys); }
        if(!$raw_equal){
            require_once __DIR__.'/class-php-session-public-render.php';
            $variation_reason=Ultra_Cache_PHP_Session_Public_Render::compare($public_variations);
            if($variation_reason!==''){return self::rejected($variation_reason,$keys);}
        }
        // Only compact, non-personal observations leave this method. No cookie
        // jars, IDs or source HTML can leak into durable jobs or shared objects.
        $proof = array('admission' => 'unapproved', 'evidence' => $keys, 'bodyHash' => $body_hash,
            'comparisonHash'=>$comparison_hash,'rawBodiesEqual'=>$raw_equal,'publicVariationVerified'=>!$raw_equal,
            'publicVariationKinds'=>$raw_equal?array():array_values(array_unique(array_column($public_variations[0]['first'],'kind'))),
            'sourceInspection' => $source_inspection, 'cookieParameters' => $cookie_parameters,
            'provider' => $provider, 'independentProviderIds' => true, 'sourceRequests' => count($keys),
            'sourceElapsedMs' => round($total_ms, 3));
        if ($consume === null) { return $proof; }
        require_once __DIR__.'/class-php-session-admission.php';
        $admission = Ultra_Cache_PHP_Session_Admission::prepare($proof, $settings);
        if (is_wp_error($admission)) { return $admission; }
        $registry = $body['registryKey'] ?? '';
        if (!is_string($registry) || !preg_match('/\A[a-f0-9]{64}\z/D', $registry)) {
            return self::rejected('source-registry-unavailable', $keys);
        }
        // Source HTML remains request-local until the completed combined checks.
        // Provider cookie jars never reach the publisher.
        return $consume($html, $registry, $admission, $proof);
    }

    private static function native_lifecycle_rejection(array $facts, array $body): string
    {
        if (!empty($facts['providerChanged'])) { return 'native-provider-changed'; }
        if (!empty($facts['failed'])) { return 'native-persistence-failed'; }
        if (!empty($facts['notificationFailed'])) { return 'native-evidence-write-failed'; }
        $events = $facts['events'] ?? array();
        $operations = array_column($events, 'operation');
        if ($operations !== array('open', 'read', 'write', 'close') && $operations !== array('open', 'read', 'timestamp', 'close')) { return 'session-lifecycle-unsupported'; }
        $at_output = $body['observerOperationsAtOutput'] ?? null;
        if (!is_array($at_output) || array_slice($operations, 0, count($at_output)) !== $at_output) { return 'observer-lifecycle-incomplete'; }
        if (!empty($body['sessionActiveAtOutput']) && $at_output !== array('open', 'read')) { return 'observer-lifecycle-detached'; }
        if (empty($body['sessionActiveAtOutput']) && $at_output !== $operations) { return 'observer-lifecycle-incomplete'; }
        return ($events[1]['empty'] ?? false) === true && ($events[2]['empty'] ?? false) === true ? '' : 'session-state-not-empty';
    }

    private static function rejected(string $reason, array $keys): WP_Error
    {
        return new WP_Error('php_session_source_rejected', 'PHP session source evidence was rejected: ' . $reason . '.',
            array('reason' => $reason, 'evidence' => $keys, 'admission' => 'unapproved'));
    }

    /** Use WordPress' bundled Requests parser per field, retaining each cookie scope. */
    private static function receive_cookies(array &$jar, $response, string $url): void
    {
        $origin = new WpOrg\Requests\Iri($url);
        foreach ((array) wp_remote_retrieve_header($response, 'set-cookie') as $field) {
            $headers = new WpOrg\Requests\Response\Headers();
            $headers['Set-Cookie'] = $field;
            foreach (WpOrg\Requests\Cookie::parse_from_headers($headers, $origin) as $cookie) {
                $key = implode('|', array($cookie->name, $cookie->attributes['domain'], $cookie->attributes['path']));
                $previous = $jar[$key] ?? null;
                unset($jar[$key]);
                if (!$cookie->is_expired()) {
                    if ($previous !== null) { $cookie->flags['creation'] = $previous->flags['creation']; }
                    $jar[$key] = $cookie;
                }
            }
        }
    }

    private static function matching_cookies(array $jar, string $url): array
    {
        $origin = new WpOrg\Requests\Iri($url); $matches = array();
        foreach ($jar as $cookie) {
            $cookie->reference_time = time();
            if (!$cookie->is_expired() && $cookie->uri_matches($origin)) { $matches[] = $cookie; }
        }
        usort($matches, static fn($a, $b) => strlen($b->attributes['path']) <=> strlen($a->attributes['path']));
        return $matches;
    }

    private static function cookie_header(array $jar, string $url): string
    {
        return implode('; ', array_map(static fn($cookie) => $cookie->format_for_header(), self::matching_cookies($jar, $url)));
    }

    private static function cookie_value(array $jar, string $url, string $name): ?string
    {
        $cookies = array_values(array_filter(self::matching_cookies($jar, $url), static fn($cookie) => $cookie->name === $name));
        return count($cookies) === 1 ? $cookies[0]->value : null;
    }
}
