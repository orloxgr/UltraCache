<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Rest_Cache_Trait
{
    public function processing_progress($request)
    {
        $progress = Ultra_Cache_Processing_Results::page_progress($request->get_param('page'), $request->get_param('per_page'), rest_sanitize_boolean($request->get_param('export')));
        if (is_wp_error($progress)) { $progress->add_data(array('status' => 500)); return $progress; }
        foreach ($progress['items'] as &$item) {
            $budget = null;
            $item['url'] = ultracache_redact_sensitive_string($item['url'], 0, $budget, true);
            $item['metadataError'] = ultracache_redact_sensitive_string($item['metadataError'], 0, $budget, true);
            foreach ($item['results'] as &$result) {
                $result['errorMessage'] = ultracache_redact_sensitive_string($result['errorMessage'], 0, $budget, true);
            }
            unset($result);
        }
        unset($item);
        return new WP_REST_Response(array('success' => true, 'progress' => $progress), 200);
    }

    /** Read the source preview independently of committing settings. */
    public function crawl_scope_summary()
    {
        try {
            $summary = Ultra_Cache_WP::get_crawl_scope_summary();
            if (!empty($summary['discoveryErrorCount'])) {
                throw new RuntimeException(__('Warm-up source preview is incomplete. See Error History for the source failure.', 'ultracache'));
            }
            return new WP_REST_Response(array('success' => true, 'crawlScopeSummary' => $summary), 200);
        } catch (Throwable $error) {
            Ultra_Cache_WP::record_cache_purge_error('warm_sources', 'summary_failed', $error->getMessage(), array('stage' => 'source_preview'));
            return new WP_Error('ultracache_crawl_scope_summary_failed', $error->getMessage(), array('status' => 500));
        }
    }

    /** Lightweight cache/backend status for explicit dashboard actions. */
    public function get_stats()
    {
        return new WP_REST_Response(Ultra_Cache_WP::get_dashboard_stats_snapshot(), 200);
    }

    public function refresh_storage_diagnostics()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Storage diagnostics helper is not available.', 'ultracache')), 500);
        }

        $diagnostics = Ultra_Cache_WP::get_dashboard_diagnostics(true);
        return new WP_REST_Response(array(
            'success' => true,
            'message' => __('Storage and browser-header diagnostics refreshed.', 'ultracache'),
            'diagnostics' => $diagnostics,
        ), 200);
    }

    public function get_setup_plan()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'get_setup_plan')) {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => __('Setup planning engine is not available.', 'ultracache'),
                ),
                500
            );
        }

        return new WP_REST_Response(Ultra_Cache_WP::get_setup_plan(), 200);
    }

    public function get_setup_wizard_state()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'get_setup_wizard_state')) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Setup wizard state is not available.', 'ultracache'),
            ), 500);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'state'   => Ultra_Cache_WP::get_setup_wizard_state(),
        ), 200);
    }

    public function update_setup_wizard_state(WP_REST_Request $request)
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'update_setup_wizard_state')) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Setup wizard state is not available.', 'ultracache'),
            ), 500);
        }

        $action = sanitize_key((string) $request->get_param('action'));
        $payload = array();
        if ($request->has_param('preparationId')) {
            $payload['preparation_id'] = sanitize_text_field((string) $request->get_param('preparationId'));
        }
        if ($request->has_param('restartPreparation')) {
            $payload['restart_preparation'] = rest_sanitize_boolean($request->get_param('restartPreparation'));
        }
        if ($request->has_param('currentStep')) {
            $payload['current_step'] = sanitize_key((string) $request->get_param('currentStep'));
        }
        if ($request->has_param('completedSteps')) {
            $completed_steps = $request->get_param('completedSteps');
            $payload['completed_steps'] = is_array($completed_steps) ? $completed_steps : array();
        }
        if ($request->has_param('configurationSteps')) {
            $steps = $request->get_param('configurationSteps');
            $payload['configuration_steps'] = is_array($steps) ? $steps : array();
        }
        if ($request->has_param('configurationChoices')) {
            $choices = $request->get_param('configurationChoices');
            $payload['configuration_choices'] = is_array($choices) ? $choices : array();
        }
        if ($request->has_param('javascriptScanState')) {
            $scan_state = $request->get_param('javascriptScanState');
            $payload['javascript_scan'] = is_array($scan_state) ? $scan_state : array();
        }
        if ($request->has_param('warmCrawlerState')) {
            $crawler_state = $request->get_param('warmCrawlerState');
            $payload['warm_crawler'] = is_array($crawler_state) ? $crawler_state : array();
        }
        if ($request->has_param('lastError')) {
            $payload['last_error'] = sanitize_text_field((string) $request->get_param('lastError'));
        }
        if ($request->has_param('lastErrorPhase')) {
            $payload['last_error_phase'] = sanitize_key((string) $request->get_param('lastErrorPhase'));
        }
        foreach (array('warmScope' => 'warm_scope', 'javascriptStatus' => 'javascript_status', 'javascriptNotice' => 'javascript_notice') as $param => $field) {
            if ($request->has_param($param)) {
                $payload[$field] = (string) $request->get_param($param);
            }
        }

        $state = Ultra_Cache_WP::update_setup_wizard_state($action, $payload);
        if (is_wp_error($state)) {
            return new WP_REST_Response(array(
                'success' => false,
                'code' => $state->get_error_code(),
                'message' => $state->get_error_message(),
            ), 'ultracache_setup_wizard_write_failed' === $state->get_error_code() ? 500 : 400);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'state'   => $state,
        ), 200);
    }

    public function setup_apache_static_capability()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'run_apache_static_html_delivery_capability_probe')) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Apache Static HTML Delivery capability verification is not available.', 'ultracache'),
            ), 500);
        }

        $capability = Ultra_Cache_WP::run_apache_static_html_delivery_capability_probe();

        return new WP_REST_Response(array(
            'success' => true,
            'capability' => is_array($capability) ? $capability : array(),
        ), 200);
    }

    public function compression_capabilities()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'get_html_compression_capability_probe')) {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => __('HTML compression capability probe is not available.', 'ultracache'),
                ),
                500
            );
        }

        $capabilities = Ultra_Cache_WP::get_html_compression_capability_probe(true);

        return new WP_REST_Response(
            array(
                'success'      => true,
                'capabilities' => $capabilities,
            ),
            200
        );
    }

    /** Summarize actual layer outcomes, also after a pending native restart. */
    private function summarize_purge_all_response(array $response)
    {
        $local_ok = isset($response['localFlush']['success']) ? (bool) $response['localFlush']['success'] : !empty($response['localCacheCleared']);
        $messages = array();
        if (!$local_ok) {
            foreach ((array) ($response['localFlush']['stages'] ?? array()) as $stage => $result) {
                if (empty($result['success'])) { $messages[] = $stage . ': ' . (string) ($result['message'] ?? 'Cache operation failed.'); }
            }
        }
        $external_ok = true;
        $external_failed = false;
        $external_cleared = false;
        $response['pending'] = false;
        foreach ((array) ($response['externalFlush']['results'] ?? array()) as $layer => $result) {
            if (!empty($result['success']) && empty($result['skipped'])) { $external_cleared = true; }
            if (!empty($result['pending']) && 'opcache' === $layer) {
                $response['pending'] = true;
                $response['opcacheCompletion'] = $result['opcacheCompletion'];
            }
            if (empty($result['success'])) {
                $external_ok = false;
                if (empty($result['pending'])) { $external_failed = true; }
                $messages[] = $layer . ': ' . (string) ($result['message'] ?? 'Cache was not cleared.');
            }
        }
        if (isset($response['externalFlush'])) { $response['externalFlush']['success'] = $external_ok; }
        $response['success'] = $local_ok && $external_ok && !$response['pending'];
        $response['completed'] = !$response['pending'];
        $response['partial'] = !$response['success'] && (!empty($response['localCacheCleared']) || !empty($response['partial']) || $external_cleared);
        $response['message'] = $response['success']
            ? __('Local UltraCache cache and selected external caches were cleared.', 'ultracache')
            : (($local_ok && $response['pending'] && !$external_failed)
                ? __('Local UltraCache cache was cleared; the selected OPcache reset is still pending.', 'ultracache') . ' ' . implode(' ', $messages)
            : (($local_ok ? __('Local UltraCache cache was cleared, but external cache clearing did not complete.', 'ultracache')
                : (!empty($response['localCacheCleared'])
                    ? __('Local UltraCache cache was cleared, but the complete operation did not finish.', 'ultracache')
                    : __('Local cache clearing did not complete.', 'ultracache'))) . ' ' . implode(' ', $messages)));
        return $response;
    }

    public function purge_all($request = null)
    {
        if (!$this->check_purge_all_permission()) {
            return $this->infrastructure_forbidden_response();
        }

        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'purge_all')) {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => __('Cache engine not available.', 'ultracache'),
                ),
                500
            );
        }

        $purge_context = array('reason' => 'manual_purge', 'source' => 'rest-purge-all');
        if ($request instanceof WP_REST_Request) {
            $reason = sanitize_key((string) $request->get_param('reason'));
            if ('' !== $reason) {
                $purge_context['reason'] = $reason;
            }
            if ((bool) $request->get_param('preserveForegroundWarm')) {
                $manual_token = sanitize_text_field((string) $request->get_param('manualToken'));
                if ('' !== $manual_token) {
                    $purge_context['preserve_foreground_warm_token'] = $manual_token;
                    $purge_context['source'] = 'runtime_scan';
                }
            }
        }

        // Do not reuse a preceding operation if local cleanup returns before
        // its usual external-cache callbacks.
        Ultra_Cache_WP::reset_varnish_after_purge_all_result();
        Ultra_Cache_WP::reset_litespeed_after_purge_all_result();
        $success = (bool) $engine->purge_all($purge_context);
        $response = array('success' => $success);
        if (method_exists($engine, 'get_last_purge_all_result')) {
            $response['localFlush'] = $engine->get_last_purge_all_result();
            $response['partial'] = !empty($response['localFlush']['partial']);
        }
        $response['localCacheCleared'] = isset($response['localFlush']['cacheCleared']) ? (bool) $response['localFlush']['cacheCleared'] : $success;
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'maybe_flush_external_caches_after_purge')) {
            $response['externalFlush'] = Ultra_Cache_WP::maybe_flush_external_caches_after_purge();
        }
        $response = $this->summarize_purge_all_response($response);
        // Return the invalidation generation and recorded layer status. Full
        // statistics and diagnostics have their own read endpoints; those reads
        // must not withhold the actual cache-clearing result.
        $diagnostics = array('warmupGeneration' => 'get_warmup_generation', 'externalCaches' => 'get_external_cache_detection');
        foreach ($diagnostics as $key => $method) {
            if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', $method)) {
                continue;
            }
            try {
                // Clearing caches does not require a new server discovery probe.
                $args = 'externalCaches' === $key ? array(false, false) : array();
                $response[$key] = call_user_func_array(array('Ultra_Cache_WP', $method), $args);
            } catch (Throwable $error) {
                $response['diagnosticWarnings'][$key] = $error->getMessage();
                Ultra_Cache_WP::record_cache_purge_error('cache_purge', 'diagnostic_failed', $error->getMessage(), array('stage' => $key));
            }
        }

        return new WP_REST_Response($response, !empty($response['pending']) ? 202 : (!empty($response['success']) ? 200 : 500));
    }

    public function update_admin_theme(WP_REST_Request $request)
    {
        $theme = sanitize_key((string) $request->get_param('theme'));
        if (!in_array($theme, array('native', 'ultracache'), true)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Invalid UltraCache admin theme.', 'ultracache'),
            ), 400);
        }

        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('The current administrator could not be resolved.', 'ultracache'),
            ), 400);
        }

        $updated = update_user_meta($user_id, 'ultracache_admin_theme', $theme);
        if (false === $updated && $theme !== (string) get_user_meta($user_id, 'ultracache_admin_theme', true)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('The UltraCache admin theme could not be saved.', 'ultracache'),
            ), 500);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'theme'   => $theme,
        ), 200);
    }

    public function get_settings()
    {
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings')) {
            return new WP_REST_Response(Ultra_Cache_WP::get_dashboard_settings_for_client(), 200);
        }

        $settings = get_option(ULTRACACHE_SETTINGS_KEY, array());
        return new WP_REST_Response(is_array($settings) ? array_diff_key($settings, array_flip(array('redisPassword', 'varnishCliKey'))) : array(), 200);
    }

    private function get_explicit_settings_patch(WP_REST_Request $request, array $allowed_keys)
    {
        $patch = array();
        $body_params = $request->get_json_params();
        if (!is_array($body_params)) {
            $body_params = $request->get_body_params();
        }
        $body_params = is_array($body_params) ? $body_params : array();
        foreach ($allowed_keys as $key) {
            if (array_key_exists($key, $body_params)) {
                $patch[$key] = $body_params[$key];
            }
        }

        return $patch;
    }

    private function request_may_mutate_files(WP_REST_Request $request, array $current, array $patch = array())
    {
        $file_mutating_keys = array(
            'pageCacheEnabled',
            'objectCacheEnabled',
            'objectCacheBackend',
            'objectCacheFallbackBackend',
            'sqliteDatabaseSizeMb',
            'browserCacheRulesEnabled',
            'apacheStaticHtmlDeliveryEnabled',
            'gzipEnabled',
            'brotliEnabled',
        );

        $infrastructure_change = $this->request_may_manage_infrastructure($current, $patch);
        foreach ($file_mutating_keys as $key) {
            if (!array_key_exists($key, $patch)) {
                continue;
            }
            if ($infrastructure_change && in_array($key, array('objectCacheEnabled', 'objectCacheBackend', 'objectCacheFallbackBackend'), true)) {
                continue;
            }
            return true;
        }

        return false;
    }

    private function file_mutation_forbidden_response()
    {
        return new WP_REST_Response(
            array(
                'success' => false,
                'code'    => 'ultracache_file_mutation_forbidden',
                'message' => __('This UltraCache action changes plugin drop-ins, wp-config.php, .htaccess, or plugin activation state. It requires a full administrator with plugin activation permissions.', 'ultracache'),
            ),
            403
        );
    }

    private function infrastructure_forbidden_response()
    {
        return new WP_REST_Response(
            array(
                'success' => false,
                'code'    => 'ultracache_infrastructure_permission_denied',
                'message' => __('This infrastructure operation requires manage_options plus plugin activation or network plugin management permission.', 'ultracache'),
            ),
            403
        );
    }

    private function request_may_manage_infrastructure(array $current, array $patch)
    {
        $redis_keys = array(
            'redisHost',
            'redisPort',
            'redisUsername',
            'redisPassword',
            'clearRedisPassword',
            'validateRedisSettings',
            'redisDatabase',
            'redisPrefix',
            'redisUseTls',
            'redisPersistent',
            'redisConnectTimeoutMs',
        );
        $litespeed_keys = array(
            'liteSpeedCacheEnabled',
            'flushAllIncludeLiteSpeed',
        );
        $varnish_keys = array(
            'varnishCliEnabled',
            'configureVarnishConnection',
            'varnishConnectionConfigured',
            'varnishCliMode',
            'varnishCliServers',
            'varnishCliKey',
            'clearVarnishCliKey',
            'varnishCliTimeoutSeconds',
            'varnishInvalidationsPerMinute',
            'varnishCliMethod',
            'varnishInvalidationStrategy',
            'varnishFlushScope',
            'flushAllIncludeVarnish',
        );

        foreach (array_merge($redis_keys, $litespeed_keys, $varnish_keys) as $key) {
            if (array_key_exists($key, $patch)) {
                return true;
            }
        }

        $generic_object_cache_keys = array('objectCacheEnabled', 'objectCacheBackend', 'objectCacheFallbackBackend');
        $generic_change_requested = false;
        foreach ($generic_object_cache_keys as $key) {
            if (array_key_exists($key, $patch)) {
                $generic_change_requested = true;
                break;
            }
        }
        if (!$generic_change_requested) {
            return false;
        }

        $next = array_merge($current, $patch);
        $current_backend = strtolower((string) ($current['objectCacheBackend'] ?? 'redis'));
        $next_backend = strtolower((string) ($next['objectCacheBackend'] ?? 'redis'));

        return 'redis' === $current_backend || 'redis' === $next_backend;
    }

    public function update_settings(WP_REST_Request $request)
    {
        $id = (string) $request->get_header('X-UltraCache-Settings-Operation');
        if (!preg_match('/^ultracache_settings_[a-f0-9]{32}$/D', $id)) {
            return $this->update_settings_actual($request);
        }
        return $this->observe_direct_rest_response($id, 'settings_save', 'settings save', fn() => $this->update_settings_actual($request));
    }

    private function update_settings_actual(WP_REST_Request $request)
    {
        $allowed_keys = array_keys($this->get_settings_update_args());
        $patch = $this->get_explicit_settings_patch($request, $allowed_keys);
        $preserve_configured_infrastructure = !empty($patch['preserveConfiguredInfrastructure']);
        $runtime_js_scan_decision = isset($patch['runtimeJsScanDecision']) ? (string) $patch['runtimeJsScanDecision'] : '';
        unset($patch['preserveConfiguredInfrastructure'], $patch['runtimeJsScanDecision']);
        $raw_patch = $patch;
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'normalize_page_delivery_mode_patch')) {
            $patch = Ultra_Cache_WP::normalize_page_delivery_mode_patch($patch);
        }

        $stored = get_option(ULTRACACHE_SETTINGS_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $current = class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings')
            ? Ultra_Cache_WP::get_dashboard_settings()
            : $stored;
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'normalize_javascript_strategy_patch')) {
            $patch = Ultra_Cache_WP::normalize_javascript_strategy_patch($patch, $current);
        }
        $runtime_scan_previous_javascript_strategy = sanitize_key((string) ($current['javascriptStrategy'] ?? 'off'));
        if (!in_array($runtime_scan_previous_javascript_strategy, array('off', 'defer', 'delay'), true)) {
            $runtime_scan_previous_javascript_strategy = 'off';
        }

        if ($this->request_may_manage_infrastructure($stored, $patch) && !$this->check_infrastructure_permission($request)) {
            return $this->infrastructure_forbidden_response();
        }

        if ($this->request_may_mutate_files($request, $stored, $patch) && !$this->check_file_mutation_permission($request)) {
            return $this->file_mutation_forbidden_response();
        }

        if (!empty($patch)) {
            $current = array_merge($stored, $patch);
        }

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'persist_dashboard_settings')) {
            $response = Ultra_Cache_WP::persist_dashboard_settings(
                $current,
                array(
                    'preserveConfiguredInfrastructure' => $preserve_configured_infrastructure,
                    'patch' => $raw_patch,
                    'authorizePatch' => function (array $fresh, array $fresh_patch) use ($request) {
                        if ($this->request_may_manage_infrastructure($fresh, $fresh_patch) && !$this->check_infrastructure_permission($request)) {
                            return new WP_Error('ultracache_infrastructure_permission_denied', __('Infrastructure settings permission denied.', 'ultracache'));
                        }
                        if ($this->request_may_mutate_files($request, $fresh, $fresh_patch) && !$this->check_file_mutation_permission($request)) {
                            return new WP_Error('ultracache_file_mutation_permission_denied', __('Managed file mutation permission denied.', 'ultracache'));
                        }
                        return true;
                    },
                )
            );
            if (is_wp_error($response)) {
                $error_code = $response->get_error_code();
                $status = in_array($error_code, array('ultracache_invalid_redis_database', 'ultracache_redis_settings_validation_failed', 'ultracache_apache_static_unsupported', 'ultracache_apache_static_unverified', 'ultracache_apache_static_capability_unavailable'), true)
                    ? 400
                    : (in_array($error_code, array('ultracache_infrastructure_permission_denied', 'ultracache_file_mutation_permission_denied'), true) ? 403
                        : ('ultracache_settings_write_conflict' === $error_code ? 409 : 500));
                return new WP_REST_Response(
                    array(
                        'success' => false,
                        'code'    => $response->get_error_code(),
                        'message' => $response->get_error_message(),
                    ),
                    $status
                );
            }

            $response['patchKeys'] = array_keys($patch);

            if (method_exists($this, 'runtime_js_scan_update_policy_ownership_after_settings_save')) {
                $this->runtime_js_scan_update_policy_ownership_after_settings_save($runtime_js_scan_decision, $patch);
            }

            if (array_key_exists('javascriptStrategy', $patch)) {
                $runtime_scan_next_javascript_strategy = sanitize_key((string) $patch['javascriptStrategy']);
                if (!in_array($runtime_scan_next_javascript_strategy, array('off', 'defer', 'delay'), true)) {
                    $runtime_scan_next_javascript_strategy = 'off';
                }
                if ($runtime_scan_next_javascript_strategy !== $runtime_scan_previous_javascript_strategy) {
                    $runtime_scan_strategy_option = 'ultracache_runtime_js_scan_last_javascript_strategy';
                    $runtime_scan_dirty_option = 'ultracache_runtime_js_scan_javascript_strategy_dirty';
                    $runtime_scan_active_strategy_switch = (
                        ('defer' === $runtime_scan_previous_javascript_strategy && 'delay' === $runtime_scan_next_javascript_strategy)
                        || ('delay' === $runtime_scan_previous_javascript_strategy && 'defer' === $runtime_scan_next_javascript_strategy)
                    );
                    if ($runtime_scan_active_strategy_switch) {
                        update_option($runtime_scan_strategy_option, $runtime_scan_previous_javascript_strategy, false);
                        update_option($runtime_scan_dirty_option, '1', false);
                    } else {
                        update_option($runtime_scan_strategy_option, $runtime_scan_next_javascript_strategy, false);
                        delete_option($runtime_scan_dirty_option);
                    }
                }
            }

            if (!empty($response['settings']) && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings_for_client')) {
                $response['settings'] = Ultra_Cache_WP::get_dashboard_settings_for_client();
            }

            return new WP_REST_Response($response, isset($response['success']) && !$response['success'] ? 500 : 200);
        }

        update_option(ULTRACACHE_SETTINGS_KEY, $current);
        if (method_exists($this, 'runtime_js_scan_update_policy_ownership_after_settings_save')) {
            $this->runtime_js_scan_update_policy_ownership_after_settings_save($runtime_js_scan_decision, $patch);
        }
        if (array_key_exists('javascriptStrategy', $patch)) {
            $runtime_scan_next_javascript_strategy = sanitize_key((string) $patch['javascriptStrategy']);
            if (!in_array($runtime_scan_next_javascript_strategy, array('off', 'defer', 'delay'), true)) {
                $runtime_scan_next_javascript_strategy = 'off';
            }
            if ($runtime_scan_next_javascript_strategy !== $runtime_scan_previous_javascript_strategy) {
                $runtime_scan_strategy_option = 'ultracache_runtime_js_scan_last_javascript_strategy';
                $runtime_scan_dirty_option = 'ultracache_runtime_js_scan_javascript_strategy_dirty';
                $runtime_scan_active_strategy_switch = (
                    ('defer' === $runtime_scan_previous_javascript_strategy && 'delay' === $runtime_scan_next_javascript_strategy)
                    || ('delay' === $runtime_scan_previous_javascript_strategy && 'defer' === $runtime_scan_next_javascript_strategy)
                );
                if ($runtime_scan_active_strategy_switch) {
                    update_option($runtime_scan_strategy_option, $runtime_scan_previous_javascript_strategy, false);
                    update_option($runtime_scan_dirty_option, '1', false);
                } else {
                    update_option($runtime_scan_strategy_option, $runtime_scan_next_javascript_strategy, false);
                    delete_option($runtime_scan_dirty_option);
                }
            }
        }
        $client_settings = is_array($current) ? array_diff_key($current, array_flip(array('redisPassword', 'varnishCliKey'))) : array();
        return new WP_REST_Response(array('success' => true, 'settings' => $client_settings, 'patchKeys' => array_keys($patch)), 200);
    }


    public function delete_all_plugin_data(WP_REST_Request $request)
    {
        $confirmation = strtoupper(trim((string) $request->get_param('confirmation')));
        if ('DELETE' !== $confirmation) {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => __('Confirmation failed. Type DELETE to remove UltraCache data and deactivate the plugin.', 'ultracache'),
                ),
                400
            );
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'delete_all_plugin_data_and_deactivate')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cleanup helper not available.', 'ultracache')), 500);
        }

        $cleanup_policy = $request->get_param('cleanupPolicy');
        $result = Ultra_Cache_WP::delete_all_plugin_data_and_deactivate($cleanup_policy);
        if (is_wp_error($result)) {
            return new WP_REST_Response(array('success' => false, 'message' => $result->get_error_message()), 500);
        }

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function manual_warm_session(WP_REST_Request $request)
    {
        if (!class_exists('Ultra_Cache_WP')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Manual warm-up control is not available.', 'ultracache')), 500);
        }

        $action = sanitize_key((string) $request->get_param('action'));
        $token = sanitize_text_field((string) $request->get_param('token'));
        $job_type = sanitize_key((string) $request->get_param('jobType'));

        if ('status' === $action && method_exists('Ultra_Cache_WP', 'get_manual_warm_status')) {
            return new WP_REST_Response(array('success' => true, 'state' => Ultra_Cache_WP::get_manual_warm_status()), 200);
        }
        if ('begin' === $action && method_exists('Ultra_Cache_WP', 'begin_manual_warmup_session')) {
            $result = Ultra_Cache_WP::begin_manual_warmup_session($job_type, $token);
            if (empty($result['success'])) {
                $this->record_dashboard_warm_priority_result($result, 'session-begin-' . $job_type, '');
            }
            return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
        }
        if ('pause' === $action && method_exists('Ultra_Cache_WP', 'pause_manual_warmup_session')) {
            $result = Ultra_Cache_WP::pause_manual_warmup_session($token);
            return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
        }
        if ('cancel' === $action && method_exists('Ultra_Cache_WP', 'cancel_manual_warmup_session')) {
            $result = Ultra_Cache_WP::cancel_manual_warmup_session($token);
            return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
        }
        if ('end' === $action && method_exists('Ultra_Cache_WP', 'end_manual_warmup_session')) {
            $result = Ultra_Cache_WP::end_manual_warmup_session($token);
            return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
        }

        return new WP_REST_Response(array('success' => false, 'message' => __('Invalid manual warm-up action.', 'ultracache')), 400);
    }

    public function cron_warm_start()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'start_cron_warmup_queue')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cron warm helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::start_cron_warmup_queue('manual', false);
        return new WP_REST_Response($result, 200);
    }

    public function cron_warm_stop()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'stop_cron_warmup_queue')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cron warm helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::stop_cron_warmup_queue('manual');
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function cron_warm_tick(WP_REST_Request $request)
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'run_cron_warm_tick')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cron warm helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::run_cron_warm_tick(array(
            'invokedBy' => 'rest',
            'pagesPerMinute' => null !== $request->get_param('pagesPerMinute') ? absint($request->get_param('pagesPerMinute')) : null,
        ));
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }


    public function varnish_queue_failures(WP_REST_Request $request)
    {
        $result = Ultra_Cache_WP::get_varnish_queue_failures(array(
            'beforeId' => $request->get_param('beforeId'), 'snapshotId' => $request->get_param('snapshotId')));
        return is_wp_error($result) ? $result : rest_ensure_response(array('success' => true, 'failures' => $result));
    }

    public function varnish_discover(WP_REST_Request $request)
    {
        if (!$this->check_infrastructure_permission()) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'run_varnish_discovery')) {
            return new WP_REST_Response(array(
                'success' => false,
                'verified' => false,
                'message' => __('Varnish discovery helper is not available.', 'ultracache'),
            ), 500);
        }

        if (method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }

        $verify_candidate = rest_sanitize_boolean($request->get_param('verifyCandidate'));
        $persist_verified = null === $request->get_param('persistVerified')
            ? true
            : rest_sanitize_boolean($request->get_param('persistVerified'));
        $result = Ultra_Cache_WP::run_varnish_discovery($verify_candidate, $persist_verified);
        if (method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }
        if (method_exists('Ultra_Cache_WP', 'refresh_reverse_proxy_status')) {
            $result['reverseProxy'] = Ultra_Cache_WP::refresh_reverse_proxy_status();
        }
        return new WP_REST_Response($result, 200);
    }


    private function run_varnish_exact_url_test_response($diagnostic_enable = false)
    {
        if (!$this->check_infrastructure_permission()) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'run_varnish_basic_test')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Varnish exact URL test helper not available.', 'ultracache')), 500);
        }

        if (method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }
        $result = Ultra_Cache_WP::run_varnish_basic_test($diagnostic_enable);
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
            $result['diagnostics'] = Ultra_Cache_WP::get_dashboard_diagnostics();
        }
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings_for_client')) {
            $result['settings'] = Ultra_Cache_WP::get_dashboard_settings_for_client();
        }

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function varnish_test()
    {
        return $this->run_varnish_exact_url_test_response();
    }

    public function varnish_test_behavior(WP_REST_Request $request)
    {
        if (rest_sanitize_boolean($request->get_param('resumable'))) {
            if (!$this->check_infrastructure_permission()) { return $this->infrastructure_forbidden_response(); }
            $queued = new WP_REST_Request('POST', '/ultracache/v1/action-queue');
            $queued->set_param('action', 'varnish_test');
            $queued->set_param('params', array('diagnosticEnable' => rest_sanitize_boolean($request->get_param('diagnosticEnable'))));
            return $this->enqueue_action_job($queued);
        }
        return $this->run_varnish_exact_url_test_response(
            rest_sanitize_boolean($request->get_param('diagnosticEnable'))
        );
    }

    public function varnish_performance_snapshot()
    {
        if (!$this->check_infrastructure_permission()) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'run_varnish_performance_snapshot')) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Varnish performance measurement helper is not available.', 'ultracache'),
            ), 500);
        }

        if (method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }
        $result = Ultra_Cache_WP::run_varnish_performance_snapshot();
        if (method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
            $result['diagnostics'] = Ultra_Cache_WP::get_dashboard_diagnostics();
        }
        if (method_exists('Ultra_Cache_WP', 'get_dashboard_settings_for_client')) {
            $result['settings'] = Ultra_Cache_WP::get_dashboard_settings_for_client();
        }

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function varnish_flush_all($request = null)
    {
        if (!$this->check_varnish_flush_permission($request)) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'varnish_flush_all_current_host')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Varnish helper not available.', 'ultracache')), 500);
        }

        $scope = 'configured';
        if ($request instanceof WP_REST_Request) {
            $scope = $this->sanitize_varnish_flush_action_scope_param($request->get_param('scope'));
        }

        if ('entire-host' === $scope) {
            if (!method_exists('Ultra_Cache_WP', 'varnish_flush_entire_current_host')) {
                return new WP_REST_Response(array('success' => false, 'message' => __('Varnish entire-host flush helper not available.', 'ultracache')), 500);
            }
            $result = Ultra_Cache_WP::varnish_flush_entire_current_host();
        } else {
            $result = Ultra_Cache_WP::varnish_flush_all_current_host();
        }
        $runtime_outcome = sanitize_key((string) ($result['runtimeOutcome'] ?? ''));
        if ('partial' === $runtime_outcome) {
            $status = 207;
        } elseif ('unsupported' === $runtime_outcome) {
            $status = 409;
        } elseif (in_array($runtime_outcome, array('complete', 'degraded'), true)) {
            $status = 200;
        } else {
            $status = !empty($result['success']) ? 200 : 500;
        }

        return new WP_REST_Response($result, $status);
    }

    public function opcache_flush()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'flush_opcache')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('OPcache helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::flush_opcache(false);
        return new WP_REST_Response($result, !empty($result['pending']) ? 202 : (!empty($result['success']) ? 200 : 500));
    }

    public function apcu_flush()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'flush_apcu')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('APCu helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::flush_apcu(false);
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function external_caches_redetect()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'redetect_external_caches')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('External cache detection helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::redetect_external_caches();
        return new WP_REST_Response($result, 200);
    }

    public function litespeed_flush()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'flush_litespeed_cache')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('LiteSpeed Cache helper not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::flush_litespeed_cache();
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function object_cache_backend_test(WP_REST_Request $request)
    {
        if (!$this->check_object_cache_infrastructure_permission($request)) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'test_object_cache_backend')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Object cache backend test helper not available.', 'ultracache')), 500);
        }

        $backend = sanitize_key((string) $request->get_param('backend'));
        if (!in_array($backend, array('redis', 'apcu', 'sqlite', 'disk', 'active', 'selected'), true)) {
            $backend = 'selected';
        }

        $settings = array();
        foreach (array('redisHost', 'redisPort', 'redisUsername', 'redisPassword', 'clearRedisPassword', 'redisDatabase', 'redisPrefix', 'redisUseTls', 'redisPersistent', 'redisConnectTimeoutMs') as $key) {
            if (null !== $request->get_param($key)) {
                $settings[$key] = $request->get_param($key);
            }
        }


        $capability_probe = filter_var($request->get_param('capabilityProbe'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->get_param('skipPayloadProbe'), FILTER_VALIDATE_BOOLEAN);

        $result = Ultra_Cache_WP::test_object_cache_backend($backend, $settings);
        $result['capabilityProbe'] = (bool) $capability_probe;

        // Optimal-settings capability detection needs backend availability only. Do not mix the
        // runtime object payload probe into that decision, because the active
        // runtime backend may still be the previous setting until the new settings
        // are saved and WordPress bootstraps again. Manual backend tests keep the
        // payload probe so users can explicitly verify object payload storage.
        if (!$capability_probe && !empty($result['success']) && class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'test_runtime_object_cache_payloads')) {
            $payload_probe = Ultra_Cache_Object_Cache_Manager::test_runtime_object_cache_payloads();
            $result['payloadProbe'] = is_array($payload_probe) ? $payload_probe : array();
            if (empty($payload_probe['success'])) {
                $result['success'] = false;
                $result['message'] = !empty($payload_probe['message']) ? (string) $payload_probe['message'] : 'Object cache payload probe failed.';
            } elseif (!empty($payload_probe['message'])) {
                $result['message'] = trim((string) ($result['message'] ?? '') . ' ' . (string) $payload_probe['message']);
            }
        }
        if (!$capability_probe && empty($result['success'])) {
            Ultra_Cache_WP::report_object_cache_diagnostic_failure($result, 'backend-test');
        }
        $status = !empty($result['blocked']) ? 400 : (!empty($result['success']) ? 200 : 500);
        if ($capability_probe && empty($result['blocked'])) {
            // Optimal-settings auto-setup treats a determinate unavailable backend as a
            // normal probe result, not as a browser-level server failure.
            // Manual backend tests keep strict HTTP status semantics.
            $status = 200;
        }
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_diagnostics')) {
            $result['diagnostics'] = Ultra_Cache_WP::get_dashboard_diagnostics();
        }
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_dashboard_settings_for_client')) {
            $result['settings'] = Ultra_Cache_WP::get_dashboard_settings_for_client();
        }

        return new WP_REST_Response($result, $status);
    }

    public function object_cache_flush(?WP_REST_Request $request = null)
    {
        if (!$this->check_object_cache_infrastructure_permission($request)) {
            return $this->infrastructure_forbidden_response();
        }

        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'flush_object_cache')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Object cache helper not available.', 'ultracache')), 500);
        }

        $backend = $request instanceof WP_REST_Request ? sanitize_key((string) $request->get_param('backend')) : 'active';
        if (!in_array($backend, array('redis', 'apcu', 'sqlite', 'disk', 'active', 'selected'), true)) {
            $backend = 'active';
        }

        $result = Ultra_Cache_WP::flush_object_cache($backend);
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }


    public function cache_conflict_preflight_status(?WP_REST_Request $request = null)
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'get_cache_conflict_preflight_status')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache conflict preflight is not available.', 'ultracache')), 500);
        }

        $page_cache_requested = true;
        $object_cache_requested = false;
        if ($request instanceof WP_REST_Request) {
            if ($request->has_param('pageCacheRequested')) {
                $page_cache_requested = rest_sanitize_boolean($request->get_param('pageCacheRequested'));
            }
            if ($request->has_param('objectCacheRequested')) {
                $object_cache_requested = rest_sanitize_boolean($request->get_param('objectCacheRequested'));
            }
        }

        $result = Ultra_Cache_WP::get_cache_conflict_preflight_status($page_cache_requested, $object_cache_requested);
        return new WP_REST_Response($result, 200);
    }


    public function remove_conflicting_cache_dropins()
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'remove_conflicting_cache_dropins')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache helper cleanup is not available.', 'ultracache')), 500);
        }

        $result = Ultra_Cache_WP::remove_conflicting_cache_dropins();
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }


    public function object_cache_full_count()
    {
        $request = new WP_REST_Request('POST', '/');
        $request->set_param('action', 'object_cache_full_count');
        $request->set_param('params', array());
        return $this->enqueue_action_job($request);
    }

    private function complete_object_cache_full_count(array $object_stats)
    {
        $stats = $object_stats;
        $complete = empty($stats['objectCacheStatsPartial']);
        $stats['objectCacheStatsMeasured'] = $complete;
        $stats['objectCacheStatsState'] = $complete ? 'current' : 'partial';
        $stats['objectCacheStatsPersistent'] = true;
        $stats['objectCacheStatsPersistenceError'] = '';
        try {
            $persistence = Ultra_Cache_WP::persist_dashboard_object_stats_snapshot($stats);
        } catch (Throwable $error) {
            $persistence = array('success' => false, 'error' => $error->getMessage());
        }
        if (empty($persistence['success'])) {
            $stats['objectCacheStatsPersistent'] = false;
            $stats['objectCacheStatsPersistenceError'] = (string) ($persistence['error'] ?? $persistence['reason'] ?? 'write_failed');
            try {
                Ultra_Cache_Error_History::record('object_count', 'snapshot_persistence_failed',
                    $stats['objectCacheStatsPersistenceError'], array('stage' => 'snapshot_write', 'severity' => 'warning'));
            } catch (Throwable $error) {
                error_log('UltraCache object-count History write failed: ' . $error->getMessage());
            }
        }

        return new WP_REST_Response(array(
            'success' => true,
            'complete' => $complete,
            'message' => $complete
                ? __('Full object-cache count completed.', 'ultracache')
                : __('Object-cache count is incomplete; partial results are shown.', 'ultracache'),
            'stats' => $stats,
            'statsScope' => 'object-cache',
        ), 200);
    }


    public function get_urls(WP_REST_Request $request)
    {
        $engine = $this->get_engine();
        $offset = max(0, absint($request->get_param('offset')));
        $cursor = (string) $request->get_param('cursor');
        $limit = max(1, min(500, absint($request->get_param('limit')) ?: 100));
        $scope = sanitize_text_field((string) $request->get_param('scope'));
        $operation = sanitize_key((string) $request->get_param('operation'));
        $language = sanitize_text_field((string) $request->get_param('language'));

        if (!$engine || !method_exists($engine, 'get_crawl_urls')) {
            return new WP_REST_Response($this->paginate_complete_item_set(array(), $offset, $limit), 200);
        }

        if (method_exists($engine, 'get_crawl_urls_cursor_batch')) {
            $selection = array();
            foreach (array('warmMenuLocation', 'warmMenuDepth', 'warmFullSiteSources') as $key) {
                if ($request->has_param($key)) { $selection[$key] = (string) $request->get_param($key); }
            }
            if ($request->has_param('retrySource')) {
                $retry = json_decode((string) $request->get_param('retrySource'), true);
                if (!is_array($retry)) { return new WP_Error('warm_discovery_source_invalid', __('Invalid discovery source.', 'ultracache'), array('status' => 400)); }
                $batch = $engine->get_warm_discovery_retry_batch($retry, $cursor, $limit, $selection);
                return is_wp_error($batch) ? $batch : new WP_REST_Response($batch, 200);
            }
            return new WP_REST_Response($engine->get_crawl_urls_cursor_batch($cursor, $limit, $scope, $operation, $language, $selection ?: null), 200);
        }

        if (method_exists($engine, 'get_crawl_urls_batch')) {
            return new WP_REST_Response($engine->get_crawl_urls_batch($offset, $limit, $scope), 200);
        }

        $all_urls = (array) $engine->get_crawl_urls($scope);
        return new WP_REST_Response($this->paginate_complete_item_set($all_urls, $offset, $limit), 200);
    }

    /**
     * Attach a Varnish public refill result to a successful dashboard warm action.
     *
     * @param array  $result Warm result.
     * @param string $url    Public local URL.
     * @return array
     */
    private function maybe_refill_varnish_after_dashboard_warm(array $result, $url)
    {
        if (
            !empty($result['success'])
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'refill_varnish_after_manual_warm')
        ) {
            $result['varnishRefill'] = Ultra_Cache_WP::refill_varnish_after_manual_warm($url, $result);
            unset($result['forceRefreshDetails']);
        }

        return $result;
    }

    /**
     * Attach a LiteSpeed public refill result to a successful dashboard warm action.
     *
     * @param array  $result Warm result.
     * @param string $url    Public local URL.
     * @return array
     */
    private function maybe_refill_litespeed_after_dashboard_warm(array $result, $url)
    {
        if (
            !empty($result['success'])
            && class_exists('Ultra_Cache_WP')
            && method_exists('Ultra_Cache_WP', 'refill_litespeed_after_manual_warm')
        ) {
            $result['liteSpeedRefill'] = Ultra_Cache_WP::refill_litespeed_after_manual_warm($url, $result);
            unset($result['forceRefreshDetails']);
        }

        return $result;
    }

    /** Return whether this target may build a CSS bundle under multilingual warm policy. */
    private function multilingual_warm_allows_css_bundle_for_url($url)
    {
        return !function_exists('ultracache_multilingual_public_url_allows_warm_operation')
            || ultracache_multilingual_public_url_allows_warm_operation($url, 'css_bundle');
    }

    public function crawl_page(WP_REST_Request $request)
    {
        // Optional correlation observes this exact POST; it never approves the
        // requested page or replays it through the generic action runner.
        $id = (string) $request->get_header('X-UltraCache-Warm-Operation');
        if (!preg_match('/^ultracache_warm_[a-f0-9]{32}$/D', $id)) {
            return $this->crawl_page_actual($request);
        }
        return $this->observe_direct_rest_response($id, 'crawl_page', 'page warm', fn() => $this->crawl_page_actual($request));
    }

    private function crawl_page_actual(WP_REST_Request $request)
    {
        $url = esc_url_raw((string) $request->get_param('url'));
        if ('' === $url) {
            return new WP_REST_Response(array('success' => false, 'message' => __('No URL provided.', 'ultracache')), 400);
        }

        $manual_token = sanitize_text_field((string) $request->get_param('manualToken'));
        // The requested operation selects its stages; priority is bookkeeping.
        $manual_warm = rest_sanitize_boolean($request->get_param('manualWarm')) || '' !== $manual_token;
        $manual_heartbeat = null;
        $manual_job_type = '';
        if ('' !== $manual_token && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'renew_foreground_warmup_session')) {
            $manual_generation = 0;
            try {
                $initial_renewal = Ultra_Cache_WP::renew_foreground_warmup_session($manual_token, 'ui', 'page-pipeline-start', $url);
            } catch (Throwable $error) {
                $initial_renewal = array('success' => false, 'error' => $error->getMessage(), 'reason' => 'priority_exception');
            }
            $this->record_dashboard_warm_priority_result($initial_renewal, 'page-pipeline-start', $url);
            if (!empty($initial_renewal['success'])) {
                $manual_generation = max(0, (int) ($initial_renewal['generation'] ?? 0));
                $manual_job_type = sanitize_key((string) ($initial_renewal['state']['jobType'] ?? ''));
            }
            $manual_heartbeat = function ($stage = '') use ($manual_token, $manual_generation, $url) {
                try {
                    $manual_state = Ultra_Cache_WP::renew_foreground_warmup_session($manual_token, 'ui', $stage, $url, $manual_generation);
                } catch (Throwable $error) {
                    $manual_state = array('success' => false, 'error' => $error->getMessage(), 'reason' => 'priority_exception');
                }
                $this->record_dashboard_warm_priority_result($manual_state, $stage, $url);
                // Priority bookkeeping cannot cancel this authenticated page
                // request. Actual purge/source coordination owns publication;
                // the dashboard observes Pause before dispatching its next page.
                return true;
            };
        }

        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'warm_url') || !method_exists($engine, 'is_cacheable_local_url')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache engine not available.', 'ultracache')), 500);
        }

        if (!$engine->is_cacheable_local_url($url)) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Only local site URLs can be crawled.', 'ultracache')), 400);
        }

        $purge_target_first = rest_sanitize_boolean($request->get_param('purgeTargetFirst'));

        $build_css_bundle = (bool) $request->get_param('buildCssBundle');
        if ($build_css_bundle && !$this->multilingual_warm_allows_css_bundle_for_url($url)) {
            $build_css_bundle = false;
        }
        $warm_args = array(
            'build_css_bundle'      => $build_css_bundle,
            'force_refresh'         => $manual_warm,
            'ignore_runtime_bypass' => $manual_warm,
            'purge_target_first'    => $purge_target_first,
        );
        if ($manual_warm && !$build_css_bundle) {
            // Manual HTML-only warm buttons and multilingual CSS-policy exclusions
            // must not trigger the runner's automatic CSS bundle preparation path.
            $warm_args['skip_css_bundle'] = true;
        }

        if ($manual_warm && method_exists($engine, 'warm_page_pipeline')) {
            $warm_args['include_varnish'] = true;
            $warm_args['include_litespeed'] = true;
            $warm_args['warm_context'] = 'runtime_scan' === $manual_job_type ? 'runtime_scan' : 'manual';
            $warm_args['_queue_lease_heartbeat'] = $manual_heartbeat;
            $result = $engine->warm_page_pipeline($url, $warm_args);
        } else {
            $result = $engine->warm_url($url, $warm_args);
        }
        $status = !empty($result['ownershipLost'])
            ? 409
            : (!empty($result['success']) || !empty($result['skipped'])
                ? 200
                : 500);
        return new WP_REST_Response($result, $status);
    }

    public function inspect_url(WP_REST_Request $request)
    {
        $url = (string) $request->get_param('url');
        if ('' === trim($url)) {
            return new WP_REST_Response(array('success' => false, 'message' => __('No URL provided.', 'ultracache')), 400);
        }

        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'inspect_url')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache engine not available.', 'ultracache')), 500);
        }

        // The read-only inspector normalizes paths and reports locality itself.
        // Cache admission is a diagnostic result, not permission to inspect it.
        return new WP_REST_Response($engine->inspect_url($url), 200);
    }

    public function build_frontpage_css()
    {
        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'build_frontpage_css_bundle')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache engine not available.', 'ultracache')), 500);
        }

        $result = $engine->build_frontpage_css_bundle();
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : (!empty($result['skipped']) ? 200 : 500));
    }

    /** Priority bookkeeping does not own an already claimed dashboard action. */
    private function record_dashboard_warm_priority_result(array $result, $stage, $url)
    {
        $key = 'dashboard-warm-priority:' . hash('sha256', (string) $url);
        try {
            if (!empty($result['success'])) {
                Ultra_Cache_Error_History::resolve_key($key);
            } elseif ('ownership_mismatch' === (string) ($result['reason'] ?? '')) {
                $state = is_array($result['state'] ?? null) ? $result['state'] : array();
                Ultra_Cache_Error_History::record('warm_queue', 'foreground_priority_changed',
                    'Foreground priority changed; the already requested page continues.',
                    array('stage' => (string) $stage, 'url' => (string) $url, 'reason' => 'ownership_mismatch',
                        'detail' => wp_json_encode(array('reason' => 'ownership_mismatch', 'status' => (string) ($state['status'] ?? ''),
                            'generation' => (int) ($state['generation'] ?? 0), 'leaseExpiresAt' => (int) ($state['leaseExpiresAt'] ?? 0))), 'severity' => 'info'), array(), $key . ':changed');
            } else {
                Ultra_Cache_Error_History::record('warm_queue', 'foreground_priority_update_failed',
                    (string) (($result['error'] ?? '') ?: ($result['message'] ?? 'Dashboard warm priority update failed.')),
                    array('stage' => (string) $stage, 'url' => (string) $url, 'detail' => wp_json_encode(array('reason' => (string) ($result['reason'] ?? '')))), array(), $key);
            }
        } catch (Throwable $error) {
            error_log('UltraCache warm priority: ' . (string) (($result['error'] ?? '') ?: ($result['message'] ?? '')) . ' History: ' . $error->getMessage());
        }
    }

    private function begin_dashboard_warm_priority_session($job_type, $url, $preferred_token = '')
    {
        if (!class_exists('Ultra_Cache_WP') || !method_exists('Ultra_Cache_WP', 'begin_foreground_warmup_session')) {
            return array('success' => true, 'token' => '', 'heartbeat' => null);
        }

        try {
            $session = Ultra_Cache_WP::begin_foreground_warmup_session('ui', $job_type, $preferred_token);
        } catch (Throwable $error) {
            $session = array('success' => false, 'error' => $error->getMessage(), 'reason' => 'priority_exception');
        }
        if (empty($session['success']) || empty($session['token'])) {
            return $session;
        }

        $token = (string) $session['token'];
        $generation = max(0, (int) ($session['generation'] ?? 0));
        $url = esc_url_raw((string) $url);
        $heartbeat = function ($stage = '') use ($token, $generation, $url) {
            try {
                $renewed = Ultra_Cache_WP::renew_foreground_warmup_session($token, 'ui', $stage, $url, $generation);
            } catch (Throwable $error) {
                $renewed = array('success' => false, 'error' => $error->getMessage(), 'reason' => 'priority_exception');
            }
            $this->record_dashboard_warm_priority_result($renewed, $stage, $url);
            $this->report_warm_action_response_progress($stage);
            // The exact action worker, URL lock and publication barrier own
            // this page. A priority refresh failure or a newer foreground
            // command cannot revoke the independent work already requested.
            return true;
        };

        return array('success' => true, 'token' => $token, 'generation' => $generation, 'heartbeat' => $heartbeat);
    }

    private function end_dashboard_warm_priority_session($token)
    {
        $token = sanitize_text_field((string) $token);
        if ('' !== $token && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'end_foreground_warmup_session')) {
            Ultra_Cache_WP::end_foreground_warmup_session($token, 'ui', 'completed');
        }
    }

    private function run_dashboard_warm_pipeline_with_lock_retry($engine, $url, array $args)
    {
        do {
            $result = $engine->warm_page_pipeline($url, $args);
            if (empty($result['coalesced'])) {
                return is_array($result) ? $result : array(
                    'success' => false,
                    'message' => __('Warm pipeline returned an invalid result.', 'ultracache'),
                );
            }

            $heartbeat = $args['_queue_lease_heartbeat'] ?? null;
            if (is_callable($heartbeat)) { $heartbeat('waiting-for-page-owner'); }
            sleep(1);
        } while (true);
    }

    /** Return canonical dashboard homepage targets without guessing redirects. */
    private function get_dashboard_frontpage_warm_targets($language_code = '', $operation = 'homepage')
    {
        $language_code = function_exists('ultracache_multilingual_normalize_language_code')
            ? ultracache_multilingual_normalize_language_code($language_code)
            : trim((string) $language_code);
        $operation = sanitize_key((string) $operation);
        if (!in_array($operation, array('homepage', 'menu', 'full_site'), true)) {
            $operation = 'homepage';
        }

        if ('' !== $language_code && function_exists('ultracache_multilingual_is_active') && ultracache_multilingual_is_active()) {
            $eligible = function_exists('ultracache_multilingual_get_warm_languages')
                ? ultracache_multilingual_get_warm_languages($operation)
                : array();
            if (!in_array($language_code, array_map('strval', (array) $eligible), true)) {
                return array();
            }

            $homes = function_exists('ultracache_multilingual_get_language_home_urls')
                ? ultracache_multilingual_get_language_home_urls()
                : array();
            $target = isset($homes[$language_code]) ? trim((string) $homes[$language_code]) : '';
            if ('' === $target && function_exists('ultracache_multilingual_translate_url')) {
                $configured_home = trim((string) get_option('home'));
                if ('' !== $configured_home) {
                    $target = trim((string) ultracache_multilingual_translate_url($configured_home, $language_code));
                }
            }
            return '' !== $target ? array($target) : array();
        }

        if (function_exists('ultracache_get_frontpage_warm_targets')) {
            $targets = ultracache_get_frontpage_warm_targets($operation);
            return array_values(array_unique(array_filter(array_map('strval', (array) $targets))));
        }

        return array(home_url('/'));
    }

    /** Attach legacy fallback refills to every target result, then re-summarize. */
    private function maybe_refill_dashboard_frontpage_fallback_result(array $result, array $targets, $label)
    {
        if (!empty($result['targetResults']) && is_array($result['targetResults'])) {
            $target_results = array();
            foreach (array_values($result['targetResults']) as $index => $target_result) {
                if (!is_array($target_result)) {
                    continue;
                }
                $url = !empty($target_result['url'])
                    ? (string) $target_result['url']
                    : (string) ($targets[$index] ?? '');
                $target_result = $this->maybe_refill_varnish_after_dashboard_warm($target_result, $url);
                $target_result = $this->maybe_refill_litespeed_after_dashboard_warm($target_result, $url);
                $target_results[] = $target_result;
            }

            return function_exists('ultracache_summarize_frontpage_warm_results')
                ? ultracache_summarize_frontpage_warm_results($target_results, $label)
                : $result;
        }

        $url = !empty($result['url']) ? (string) $result['url'] : (string) ($targets[0] ?? home_url('/'));
        $result = $this->maybe_refill_varnish_after_dashboard_warm($result, $url);
        return $this->maybe_refill_litespeed_after_dashboard_warm($result, $url);
    }

    public function warm_frontpage_html(?WP_REST_Request $request = null)
    {
        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'warm_frontpage_html')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache engine not available.', 'ultracache')), 500);
        }

        $language_code = $request instanceof WP_REST_Request ? sanitize_text_field((string) $request->get_param('language')) : '';
        $policy_operation = $request instanceof WP_REST_Request ? sanitize_key((string) $request->get_param('operation')) : 'homepage';
        $targets = $this->get_dashboard_frontpage_warm_targets($language_code, $policy_operation);
        if (empty($targets)) {
            return new WP_REST_Response(array(
                'success' => true,
                'skipped' => true,
                'message' => __('No multilingual language is enabled for Warm Homepage.', 'ultracache'),
            ), 200);
        }
        $frontpage_url = (string) reset($targets);
        $priority = $this->begin_dashboard_warm_priority_session('warm', $frontpage_url);
        if (empty($priority['success'])) {
            $this->record_dashboard_warm_priority_result($priority, 'priority-start', $frontpage_url);
        }

        try {
            if (method_exists($engine, 'warm_page_pipeline')) {
                $results = array();
                foreach ($targets as $target_url) {
                    $target_result = $this->run_dashboard_warm_pipeline_with_lock_retry($engine, $target_url, array(
                        'force_refresh'          => true,
                        'ignore_runtime_bypass'  => true,
                        'skip_css_bundle'        => true,
                        'include_varnish'        => true,
                        'include_litespeed'      => true,
                        'warm_context'           => 'ui',
                        '_queue_lease_heartbeat' => $priority['heartbeat'] ?? null,
                    ));
                    $results[] = $target_result;
                    if (!empty($target_result['ownershipLost'])) {
                        break;
                    }
                }
                $result = function_exists('ultracache_summarize_frontpage_warm_results')
                    ? ultracache_summarize_frontpage_warm_results($results, 'Front page HTML warm')
                    : (isset($results[0]) ? $results[0] : array('success' => false, 'message' => __('No front page warm target was available.', 'ultracache')));
            } else {
                $result = $engine->warm_frontpage_html(array(
                    'force_refresh'         => true,
                    'ignore_runtime_bypass' => true,
                    'skip_css_bundle'       => true,
                ));
                $result = $this->maybe_refill_dashboard_frontpage_fallback_result($result, $targets, 'Front page HTML warm');
            }
        } finally {
            $this->end_dashboard_warm_priority_session($priority['token'] ?? '');
        }

        $status = !empty($result['ownershipLost']) ? 409 : (!empty($result['success']) || !empty($result['skipped']) ? 200 : 500);
        return new WP_REST_Response($result, $status);
    }

    public function warm_frontpage_html_css(?WP_REST_Request $request = null)
    {
        $engine = $this->get_engine();
        if (!$engine || !method_exists($engine, 'warm_frontpage_html_with_css')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Cache engine not available.', 'ultracache')), 500);
        }

        $language_code = $request instanceof WP_REST_Request ? sanitize_text_field((string) $request->get_param('language')) : '';
        $policy_operation = $request instanceof WP_REST_Request ? sanitize_key((string) $request->get_param('operation')) : 'homepage';
        $targets = $this->get_dashboard_frontpage_warm_targets($language_code, $policy_operation);
        if (empty($targets)) {
            return new WP_REST_Response(array(
                'success' => true,
                'skipped' => true,
                'message' => __('No multilingual language is enabled for Warm Homepage.', 'ultracache'),
            ), 200);
        }
        $frontpage_url = (string) reset($targets);
        $priority = $this->begin_dashboard_warm_priority_session('warm_css_homepage', $frontpage_url);
        if (empty($priority['success'])) {
            $this->record_dashboard_warm_priority_result($priority, 'priority-start', $frontpage_url);
        }

        try {
            if (method_exists($engine, 'warm_page_pipeline')) {
                $results = array();
                foreach ($targets as $target_url) {
                    $build_target_css = $this->multilingual_warm_allows_css_bundle_for_url($target_url);
                    $target_result = $this->run_dashboard_warm_pipeline_with_lock_retry($engine, $target_url, array(
                        'build_css_bundle'       => $build_target_css,
                        'skip_css_bundle'        => !$build_target_css,
                        'force_refresh'          => true,
                        'ignore_runtime_bypass'  => true,
                        'include_varnish'        => true,
                        'include_litespeed'      => true,
                        'warm_context'           => 'ui',
                        '_queue_lease_heartbeat' => $priority['heartbeat'] ?? null,
                    ));
                    $results[] = $target_result;
                    if (!empty($target_result['ownershipLost'])) {
                        break;
                    }
                }
                $result = function_exists('ultracache_summarize_frontpage_warm_results')
                    ? ultracache_summarize_frontpage_warm_results($results, 'Front page HTML + CSS warm')
                    : (isset($results[0]) ? $results[0] : array('success' => false, 'message' => __('No front page CSS warm target was available.', 'ultracache')));
            } else {
                $result = $engine->warm_frontpage_html_with_css(array(
                    'ignore_runtime_bypass' => true,
                ));
                $result = $this->maybe_refill_dashboard_frontpage_fallback_result($result, $targets, 'Front page HTML + CSS warm');
            }
        } finally {
            $this->end_dashboard_warm_priority_session($priority['token'] ?? '');
        }

        $status = !empty($result['ownershipLost']) ? 409 : (!empty($result['success']) || !empty($result['skipped']) ? 200 : 500);
        return new WP_REST_Response($result, $status);
    }

}
