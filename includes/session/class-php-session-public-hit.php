<?php
/** Native provider work in the same early PHP request; no WordPress or SQL. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-native-files-session-gate.php';

final class Ultra_Cache_PHP_Session_Public_Hit
{
    /** Every caller must validate URL/method/private-cookie policy before this. */
    public static function prepare(array $approval, string $settings_identity, array $cookies, string $wire): array
    {
        if (($approval['version'] ?? null) !== 1 || !is_string($approval['settings_identity'] ?? null)
            || $settings_identity === '' || !hash_equals($settings_identity, $approval['settings_identity'])
            || !is_array($approval['provider'] ?? null) || !is_array($approval['cookie_parameters'] ?? null)) {
            return array('reason'=>'approval-not-current');
        }
        $name = $approval['provider']['name'] ?? '';
        if (!is_string($name) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_-]*\z/D',$name)
            || !function_exists('session_status') || session_status() !== PHP_SESSION_NONE || session_id() !== ''
            || session_module_name() !== 'files' || session_name() !== $name) { return array('reason'=>'provider-unobserved'); }
        // The current provider must still consume this cookie in the observed
        // way, for existing identities as well as for a newly created session.
        // A live PHP configuration change does not change our settings epoch.
        if (session_get_cookie_params() !== $approval['cookie_parameters']
            || !(bool)ini_get('session.use_cookies') || !(bool)ini_get('session.use_only_cookies')
            || (bool)ini_get('session.use_trans_sid')) { return array('reason'=>'provider-cookie-configuration-changed'); }
        $values = array();
        foreach (explode(';',$wire) as $pair) {
            $equals = strpos($pair,'=');
            if ($equals !== false && trim(substr($pair,0,$equals)) === $name) { $values[] = substr($pair,$equals+1); }
        }
        if (count($values) > 1 || (isset($cookies[$name]) && (!is_string($cookies[$name])
            || count($values) !== 1 || $values[0] !== $cookies[$name]))) { return array('reason'=>'identity-unobserved'); }
        if ($values) {
            if (!isset($cookies[$name])) { return array('reason'=>'identity-unobserved'); }
            $state = Ultra_Cache_Native_Files_Session_Gate::acquire($cookies[$name],$approval['provider']);
            if (!isset($state['guard'])) { return $state; }
            $reason = $state['guard']->prepare_delivery();
            if ($reason !== 'empty-live-state-only') { $state['guard']->release(); return array('reason'=>$reason); }
            // Keep the native writer excluded until response completion.
            return array('reason'=>'approved-current-empty-session','guard'=>$state['guard']);
        }
        $provider = Ultra_Cache_Native_Files_Session_Provider::describe((string)session_save_path(),session_name());
        if ($provider === null || Ultra_Cache_Native_Files_Session_Provider::fingerprint($provider) !== $approval['provider']
            || headers_sent()) { return array('reason'=>'provider-cookie-configuration-changed'); }
        // Create IDs/cookies only through the real native provider, after every
        // cache read/freshness check. No captured visitor's Set-Cookie is replayed.
        $limiter = session_cache_limiter();
        set_error_handler(static fn()=>true);
        try { session_cache_limiter(''); $started = session_start(); }
        finally { restore_error_handler(); }
        if (!$started || session_status() !== PHP_SESSION_ACTIVE || $_SESSION !== array()) {
            if (session_status() !== PHP_SESSION_ACTIVE) { session_cache_limiter($limiter); }
            // A failed native startup remains an origin request and private.
            if (!headers_sent()) { header('Cache-Control: private, no-store'); header('Surrogate-Control: no-store'); }
            return array('reason'=>'native-start-not-empty');
        }
        // Native request shutdown persists the newly created empty session and
        // releases its lock. No full WordPress bootstrap or helper is needed.
        return array('reason'=>'approved-new-native-session');
    }
}
