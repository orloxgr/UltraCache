<?php
/** Authenticated, non-publishing source render for the existing collector. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-php-files-session-observer.php';
require_once __DIR__ . '/class-php-session-source-inspector.php';
require_once dirname(__DIR__) . '/collector/class-collector-store.php';

final class Ultra_Cache_PHP_Session_Source
{
    public const REFUSAL_REASONS = array('evidence-sink-unavailable', 'evidence-write-failed',
        'session-started-before-observation', 'native-files-provider-unavailable', 'native-limiter-not-controlled');
    private Closure $sink;
    private Ultra_Cache_PHP_Files_Session_Observer|false $observer = false;
    private string $reason = '';
    private bool $partial = false;
    private string $settings_identity = '';
    private string $kind = 'observed';
    private ?Ultra_Cache_PHP_Session_Public_Render $public_render = null;

    /** Bound to this single attempt, exact target/Accept and frontend generation. */
    public static function request_headers(array $row, string $accept): array
    {
        $payload = implode('|', array('php-session-source-v1', $row['observation_key'], $row['owner_key'],
            $row['settings_identity'], $row['source_kind'], self::target($row['page_url']), $accept));
        $mac = hash_hmac('sha256', $payload, ultracache_runtime_control_secret());
        return array('X-UltraCache-Internal-Request' => '1', 'X-UltraCache-Warm' => '1',
            'Cache-Control' => 'no-store',
            'X-UltraCache-Warm-Source' => 'raw-v1', 'X-UltraCache-Force-Refresh' => '1',
            'X-UltraCache-Runtime-Token' => ultracache_create_runtime_control_token(), 'Accept' => $accept,
            'X-UltraCache-Session-Source-Kind' => $row['source_kind'],
            'X-UltraCache-Session-Source' => implode(':', array('v1', $row['observation_key'], $row['owner_key'], $row['settings_identity'], $mac)));
    }

    private static function target(string $url): string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
            throw new RuntimeException('The private session source target is invalid.');
        }
        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** No observer, SQL read or cache-policy change follows from an untrusted flag. */
    public static function bootstrap(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || ($_SERVER['HTTP_X_ULTRACACHE_WARM_SOURCE'] ?? '') !== 'raw-v1'
            || !ultracache_is_authenticated_internal_request('warm')) { return; }
        $token = (string) ($_SERVER['HTTP_X_ULTRACACHE_SESSION_SOURCE'] ?? '');
        if (!preg_match('/\Av1:([a-f0-9]{64}):([a-f0-9]{64}):([a-f0-9]{64}):([a-f0-9]{64})\z/D', $token, $parts)) { return; }
        $target = strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')) . (string) ($_SERVER['REQUEST_URI'] ?? '');
        $kind = (string) ($_SERVER['HTTP_X_ULTRACACHE_SESSION_SOURCE_KIND'] ?? '');
        if (!in_array($kind, array('native', 'observed'), true)) { return; }
        $payload = implode('|', array('php-session-source-v1', $parts[1], $parts[2], $parts[3], $kind, $target, (string) ($_SERVER['HTTP_ACCEPT'] ?? '')));
        $secret = ultracache_runtime_control_secret();
        if ($secret === '' || !hash_equals(hash_hmac('sha256', $payload, $secret), $parts[4])) { return; }
        // OFF also fences a previously issued, otherwise valid source token.
        // Check before loading its SQL observation or installing a handler.
        if (empty(Ultra_Cache_WP::get_dashboard_settings()['unusedPhpSessionCacheEnabled'])) { return; }
        $row = Ultra_Cache_Collector_Store::read_session_observation($parts[1]);
        if (is_wp_error($row) || !hash_equals($row['owner_key'], $parts[2])
            || !hash_equals($row['settings_identity'], $parts[3]) || $row['source_kind'] !== $kind || self::target($row['page_url']) !== $target) { return; }
        $identity = Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings());
        if (!hash_equals($identity, $row['settings_identity'])) { return; }
        $claimed = Ultra_Cache_Collector_Store::claim_session_observation($row);
        if (is_wp_error($claimed)) { return; }
        $source = new self();
        $source->settings_identity = $row['settings_identity'];
        $source->kind = $kind;
        $GLOBALS['ultracache_php_session_source'] = $source;
        require_once __DIR__.'/class-php-session-public-render.php';
        $source->public_render = new Ultra_Cache_PHP_Session_Public_Render();
        // Our outer buffer records the final received representation, after all
        // later theme/plugin buffers. No provider cookie is removed or copied.
        ob_start(array($source, 'output'));
        try { $source->sink = Ultra_Cache_Collector_Store::prepare_session_observation_sink($row); }
        catch (Throwable $failure) {
            $source->reason = 'evidence-sink-unavailable';
            error_log('UltraCache private PHP-session source sink could not be prepared.');
            return;
        }
        // The native control uses the same private, untransformed source path,
        // but preserves the real handler and PHP cache limiter unchanged.
        if ($kind === 'native') { return; }
        if (headers_sent() || session_status() !== PHP_SESSION_NONE || session_id() !== '') {
            $source->reason = 'session-started-before-observation';
            return;
        }
        $source->observer = Ultra_Cache_PHP_Files_Session_Observer::install(static function (array $facts) use ($source): void {
            // Provider paths/caller paths are not needed in persistent lifecycle
            // facts. In particular, dynamic paths must not retain a session ID.
            $provider = Ultra_Cache_Native_Files_Session_Provider::fingerprint($facts['provider']);
            $sources = array();
            foreach ($facts['startSources'] as $caller) { $sources[] = array('sourceHash' => hash('sha256', $caller['file']), 'line' => $caller['line']); }
            $facts['provider'] = $provider; $facts['startSources'] = $sources;
            ($source->sink)('session_facts', $facts);
        });
        if ($source->observer === false) { $source->reason = 'native-files-provider-unavailable'; return; }
        // Own only PHP's automatic limiter before session_start. Genuine
        // application calls to header()/nocache_headers() remain observable.
        session_cache_limiter('');
        if (session_cache_limiter() !== '') { $source->reason = 'native-limiter-not-controlled'; }
    }

    public function output(string $html, int $phase): string
    {
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) { $this->partial = true; }
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0 && isset($this->sink)) {
            try {
                $engine = Ultra_Cache_Engine::get_instance();
                $facts = $engine->php_session_source_policy($html);
                $facts['bodyHash'] = hash('sha256', $html);
                $facts['publicRender'] = $this->public_render->facts($html);
                $facts['reason'] = $this->reason;
                $facts['sourceKind'] = $this->kind;
                $facts['partialOutput'] = $this->partial || (bool) ($phase & PHP_OUTPUT_HANDLER_CLEAN);
                $facts['headersAlreadySent'] = headers_sent();
                $facts['observerInstalled'] = $this->observer !== false;
                $facts['nativeLimiterControlled'] = $this->observer !== false && session_cache_limiter() === '';
                $facts['sessionActiveAtOutput'] = session_status() === PHP_SESSION_ACTIVE;
                $facts['nativeSessionPresent'] = $facts['sessionActiveAtOutput'] || session_id() !== '';
                $facts['observerOperationsAtOutput'] = $this->observer === false ? array()
                    : array_column($this->observer->evidence()['events'], 'operation');
                $facts['sourceInspection'] = array();
                if ($this->observer !== false) {
                    $observed = $this->observer->evidence();
                    foreach ($observed['startSources'] as $caller) {
                        $facts['sourceInspection'][] = Ultra_Cache_PHP_Session_Source_Inspector::inspect_file(
                            $caller['file'], $caller['line'], $observed['provider']['name']);
                    }
                }
                $facts['registryKey'] = $engine->php_session_source_registry($html);
                if (is_wp_error($facts['registryKey'])) { throw new RuntimeException('The private source registry could not be captured.'); }
                $facts['settingsCurrent'] = hash_equals($this->settings_identity,
                    Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings()));
                ($this->sink)('body_facts', $facts);
                if ($this->observer === false || !$this->observer->evidence()['events']) {
                    ($this->sink)('session_facts', array('events' => array(), 'reason' => $this->reason ?: ($this->kind === 'native' ? 'native-control' : 'session-not-started')));
                }
            } catch (Throwable $failure) {
                $this->reason = 'evidence-write-failed';
                // Native shutdown callbacks must not recurse through WP hooks.
                error_log('UltraCache private PHP-session source evidence failed.');
            }
        }
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, max-age=0, must-revalidate');
            header('Surrogate-Control: no-store');
            header('X-UltraCache-Session-Source: observed');
            header('X-UltraCache-Warm-Body-Contract: raw-v1');
            header('X-Ultra-Cache-Force-Refresh: wp-engine');
            if (isset($facts['registryKey']) && is_string($facts['registryKey'])) { header('X-UltraCache-Warm-Registry: '.$facts['registryKey']); }
            if ($this->reason !== '') { header('X-UltraCache-Session-Source-Reason: ' . $this->reason); }
        }
        return $html;
    }
}
