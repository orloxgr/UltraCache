<?php
/** Visit-driven session investigation through the existing collector worker. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_PHP_Session_Trait
{
    private array $collector_pending_session_dispatch = array();

    private function maybe_collect_unused_php_session(string $html): void
    {
        $settings = $this->get_settings();
        if (empty($settings['unused_php_session_cache_enabled']) || empty($settings['enabled'])
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $this->is_warm_raw_source_loopback_request()
            || $this->is_runtime_js_scan_request()
            || !function_exists('session_status') || session_status() !== PHP_SESSION_ACTIVE || session_module_name() !== 'files'
            || ($_SESSION ?? null) !== array() || stripos($html,'<html') === false
            || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || (defined('REST_REQUEST') && REST_REQUEST)
            || is_admin() || is_user_logged_in() || $this->get_session_bound_nonce_action($html) !== '') { return; }
        $status = (int)http_response_code();
        if ($status !== 0 && $status !== 200) { return; }
        $gate_reason = $GLOBALS['ultracache_php_session_hit_refusal'] ?? '';
        if ($gate_reason !== '' && !in_array($gate_reason,array('approval-unavailable','approval-not-current'),true)) { return; }
        $decision = $this->get_cache_eligibility_decision();
        if (empty($decision['cacheable']) && ($decision['reason'] ?? '') !== 'cookie-policy-private-central-'.session_name()) { return; }
        $other_cookies = array_values(array_diff($this->get_response_set_cookie_names(),array(session_name())));
        if ($other_cookies && ($this->get_response_cookie_cache_policy($other_cookies,$settings)['decision'] ?? '') === 'reject') { return; }
        $url = $this->get_current_request_url();
        // Validate the route without changing the current visitor's cookie or
        // eligibility decision. The controlled source rechecks final privacy.
        $previous_reason = $this->last_bypass_reason;
        try { $excluded = $this->evaluate_preload_cache_bypass($url); }
        finally { $this->last_bypass_reason = $previous_reason; }
        if ($excluded || !is_array($this->page_cache_source) || !empty($this->page_cache_source['error'])) { return; }
        $identity = $this->collector_settings_identity();
        $generation = array();
        foreach (($this->page_cache_source['entries'] ?? array()) as $path=>$handle) {
            $stat = is_resource($handle) ? fstat($handle) : null;
            $generation[$path] = is_array($stat) ? array($stat['dev'],$stat['ino']) : null;
        }
        $key = hash('sha256',serialize(array('php-session-profile-v1',$url,$identity,$generation)));
        try {
            $row = $this->with_collector_store_owner(function () use ($key,$url,$identity) {
                return Ultra_Cache_Processing_Results::register_asset('php-session-profile',$key,
                    array('version'=>$key,'url'=>$url,'settings_identity'=>$identity,
                        'source'=>$this->collector_export_source($key,$this->page_cache_source,true)));
            });
            if (is_array($row) && $row['state'] === 'queued') { $this->collector_pending_session_dispatch[$key] = true; }
        } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return;
        } catch (Throwable $failure) {
            $this->collector_record_failure('session_profile_queue_failed',$failure->getMessage(),array('url'=>$url,'stage'=>'session-profile'));
        }
    }

    private function process_queued_php_session_profile(string $key)
    {
        if (empty($this->get_settings()['unused_php_session_cache_enabled'])) { return new WP_Error('php_session_disabled','Unused PHP session investigation is disabled.'); }
        return $this->with_collector_worker_operation(function () use ($key) {
            $busy = false;
            $lock = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-result-'.$key),LOCK_EX,$busy,0,'session-profile');
            if (!is_resource($lock)) { return new WP_Error('php_session_profile_busy','The session profile already has an active owner.'); }
            $source = null;
            try {
                $row = Ultra_Cache_Processing_Results::get($key);
                if (is_wp_error($row)) { return $row; }
                if (!is_array($row) || $row['subsystem'] !== 'php-session-profile') { return new WP_Error('php_session_profile_missing','The session profile source is unavailable.'); }
                if (in_array($row['state'],array('done','failed','retiring'),true)) { return $row; }
                // Holding the real result mutex establishes that a previous
                // running owner ended; no lease/elapsed-time inference is used.
                if ($row['state'] === 'running') {
                    $queued = Ultra_Cache_Processing_Results::queue_again($key);
                    if (is_wp_error($queued)) { return $queued; }
                }
                $input = Ultra_Cache_Processing_Results::input($key);
                if (is_wp_error($input)) { return $input; }
                $source = $this->collector_import_source($input);
                $current = fn()=>!empty($this->get_settings()['unused_php_session_cache_enabled'])
                    && hash_equals($this->collector_settings_identity(),$input['settings_identity'])
                    && $this->page_cache_source_is_current($source,$this->get_cache_path($input['url']));
                if (!$current()) { throw new RuntimeException('The session profile source was invalidated.'); }
                $started = Ultra_Cache_Processing_Results::start($key);
                if (is_wp_error($started) || !$started) { return $started; }
                $invalidated = false;
                // REST's own DONOTCACHEPAGE applies to this worker transport,
                // not the target URL. Every real source GET independently
                // checks that target's DONOTCACHEPAGE/privacy/nonces.
                $result = $this->warm_url_from_source($input['url'],array('ignore_runtime_bypass'=>true,
                    '_warm_pipeline_heartbeat'=>$current),$source,$invalidated);
                if ($invalidated || empty($result['success'])) {
                    throw new RuntimeException($result['message'] ?? 'The session source did not qualify for public caching.');
                }
                return $this->collector_finish_output($key,array('groups'=>array(),'url'=>$input['url'],'cached'=>true));
            } catch (Ultra_Cache_Collector_Publication_Retired $retired) {
                return new WP_Error('collector_source_retired', $retired->getMessage());
            } catch (Throwable $failure) {
                $error = new WP_Error('php_session_profile_declined',$failure->getMessage());
                $saved = Ultra_Cache_Processing_Results::finish($key,'',$error);
                // A declined public admission is a normal origin policy; retain
                // its reason in the processing result rather than log an error
                // for every visitor to a genuinely private page.
                if (is_wp_error($saved)) { $this->collector_record_failure('session_profile_result_failed',$saved->get_error_message(),array('stage'=>'session-profile')); }
                return $error;
            } finally {
                if (is_array($source)) { $this->release_page_cache_source($source); }
                flock($lock,LOCK_UN); fclose($lock);
            }
        });
    }
}
