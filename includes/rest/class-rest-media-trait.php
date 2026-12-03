<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Rest_Media_Trait
{
    public function get_media_ids(WP_REST_Request $request)
    {
        $media = $this->get_media();
        $offset = max(0, absint($request->get_param('offset')));
        $limit = max(1, min(500, absint($request->get_param('limit')) ?: 100));

        if (!$media) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media converter not available.', 'ultracache')), 503);
        }

        if (method_exists($media, 'get_media_queue_batch')) {
            $manual_discovery = rest_sanitize_boolean($request->get_param('discover_outputs'));
            $discovery_state = $request->get_param('discovery_state');
            if (is_string($discovery_state)) { $discovery_state = json_decode($discovery_state, true); }
            $discovery = $manual_discovery && !rest_sanitize_boolean($request->get_param('discovery_complete'))
                ? $media->discover_manual_media_outputs(absint($request->get_param('discovery_cursor')), $limit, is_array($discovery_state) ? $discovery_state : array())
                : array();
            // Explicit discovery supplies the inventory itself; it does not
            // need the separate generation/builder approval state as well.
            $batch = $media->get_media_queue_batch($offset, $limit, 'best', !$manual_discovery);
            if ($discovery) {
                $batch = array_merge($batch, $discovery);
                if (empty($discovery['outputDiscoveryComplete'])) { $batch['hasMore'] = true; }
                $progress = $discovery['outputDiscoveryState'] ?? array();
                $batch['queueProgressToken'] = (string) ($batch['queueProgressToken'] ?? '') . ':' . $discovery['outputDiscoveryCursor']
                    . ':' . (int) ($progress['localCursor'] ?? 0) . ':' . (int) !empty($progress['attachmentsDone']) . ':' . (int) !empty($progress['localsDone']);
            }
            return new WP_REST_Response($batch, isset($batch['success']) && !$batch['success'] ? 500 : 200);
        }

        if (method_exists($media, 'get_media_ids_batch')) {
            return new WP_REST_Response($media->get_media_ids_batch($offset, $limit), 200);
        }

        return new WP_REST_Response(array('success' => false, 'message' => __('Media queue is not available.', 'ultracache')), 503);
    }

    public function optimize_id(WP_REST_Request $request)
    {
        $attachment_id = absint($request->get_param('id'));
        if ($attachment_id <= 0) {
            return new WP_REST_Response(array('success' => false, 'message' => __('No valid media ID.', 'ultracache')), 400);
        }

        $media = $this->get_media();
        if (!$media) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media converter not available.', 'ultracache')), 500);
        }

        if (method_exists($media, 'process_queued_attachment')) {
            $result = $media->process_queued_attachment(
                $attachment_id,
                'best',
                true,
                '',
                sanitize_text_field((string) $request->get_param('manual_token')),
                rest_sanitize_boolean($request->get_param('force_regenerate'))
            );
            return new WP_REST_Response($result, $this->get_media_queue_result_http_status($result));
        }

        if (!method_exists($media, 'to_avif_by_id')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media converter not available.', 'ultracache')), 500);
        }

        $converted = (bool) $media->to_avif_by_id($attachment_id);
        return new WP_REST_Response(array('success' => true, 'converted' => $converted), 200);
    }

    public function optimize_local_asset(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media) { return new WP_REST_Response(array('success' => false, 'message' => __('Media converter not available.', 'ultracache')), 503); }
        $result = $media->process_queued_local_asset_by_id(absint($request->get_param('id')),
            sanitize_text_field((string) $request->get_param('manual_token')), rest_sanitize_boolean($request->get_param('force_regenerate')));
        return new WP_REST_Response($result, 'queue' === ($result['failureScope'] ?? '') ? 500 : $this->get_media_queue_result_http_status($result));
    }

    public function optimize_media()
    {
        $media = $this->get_media();
        if (!$media) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media converter not available.', 'ultracache')), 500);
        }

        if (method_exists($media, 'process_media_queue_batch')) {
            $result = $media->process_media_queue_batch(
                array(
                    'limit'        => 1,
                    'format'       => 'best',
                    'only_missing' => true,
                    'time_budget'  => 8,
                )
            );
            return new WP_REST_Response($result, $this->get_media_queue_result_http_status($result));
        }

        return new WP_REST_Response(array('success' => false, 'message' => __('Media queue is not available.', 'ultracache')), 503);
    }

    public function check_media_background_worker_permission(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'verify_background_generation_worker_request')) {
            return new WP_Error(
                'ultracache_media_worker_unavailable',
                __('Media background worker is unavailable.', 'ultracache'),
                array('status' => 503)
            );
        }

        $allowed = $media->verify_background_generation_worker_request(
            (string) $request->get_param('token'),
            absint($request->get_param('expires')),
            (string) $request->get_param('signature')
        );

        if (is_wp_error($allowed)) { return $allowed; }
        if ($allowed) {
            return true;
        }

        return new WP_Error(
            'ultracache_media_worker_forbidden',
            __('Invalid or expired media background worker request.', 'ultracache'),
            array('status' => 403)
        );
    }

    public function media_background_worker(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'handle_background_generation_worker')) {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'reason'  => 'worker_unavailable',
                ),
                503
            );
        }

        $token = (string) $request->get_param('token');
        // A signed worker acknowledges transport before processing. Its
        // durable queue records carry the result, independently of the
        // dispatcher's socket lifetime or the number of pending files.
        add_filter('rest_pre_serve_request', static function ($served, $response, $worker_request, $server) use ($request, $media, $token) {
            if ($worker_request !== $request || $served) { return $served; }
            ignore_user_abort(true);
            $body = wp_json_encode($server->response_to_data($response, false));
            if (!headers_sent()) {
                header('Content-Length: ' . strlen($body));
                header('Connection: close');
            }
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- REST JSON response.
            if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
            elseif (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
            else {
                while (ob_get_level() > 0) { if (!ob_end_flush()) { break; } }
                flush();
            }
            $media->handle_background_generation_worker($token);
            return true;
        }, 10, 4);
        return new WP_REST_Response(array('success' => true, 'accepted' => true, 'complete' => false), 202);
    }

    private function get_media_queue_result_http_status(array $result)
    {
        if (!empty($result['success'])) {
            return 200;
        }

        $reason = (string) ($result['reason'] ?? $result['pauseReason'] ?? '');
        if (in_array($reason, array('locked', 'already_claimed', 'background_paused', 'manual_session_active', 'manual_session_lost'), true)) {
            return 409;
        }
        if (
            in_array($reason, array('conversion_failed', 'retry_limit'), true)
            || 'failed' === (string) ($result['queueStatus'] ?? '')
            || (int) ($result['failedThisRun'] ?? 0) > 0
        ) {
            return 422;
        }

        return 500;
    }

    private function get_media_queue_format_from_request(WP_REST_Request $request)
    {
        $format = sanitize_key((string) ($request->get_param('media_format') ?: 'best'));
        return in_array($format, array('best', 'avif', 'webp', 'both'), true) ? $format : 'best';
    }

    public function media_queue_status(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_queue_status')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue is not available.', 'ultracache')), 500);
        }

        $recount_files = rest_sanitize_boolean($request->get_param('recount_files'));
        $status = $media->get_media_queue_status($this->get_media_queue_format_from_request($request));
        if ($recount_files && method_exists($media, 'recount_media_files')) {
            $status['mediaFileCounts'] = $media->recount_media_files();
        } elseif (method_exists($media, 'get_media_file_counts')) {
            $status['mediaFileCounts'] = $media->get_media_file_counts();
        }

        return new WP_REST_Response($status, 200);
    }

    public function media_queue_rebuild(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'rebuild_media_conversion_queue')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue rebuild is not available.', 'ultracache')), 500);
        }

        $limit = max(0, absint($request->get_param('limit')));
        $time_budget = max(0, min(120, absint($request->get_param('time_budget')) ?: 20));
        $reset = rest_sanitize_boolean($request->get_param('reset'));
        $generation = sanitize_text_field((string) $request->get_param('generation'));
        $result = $media->rebuild_media_conversion_queue(
            $this->get_media_queue_format_from_request($request),
            true,
            $limit,
            array(
                'reset' => $reset,
                'time_budget' => $time_budget,
                'generation' => $generation,
            )
        );

        $status = 200;
        if (!empty($result['locked'])) {
            $status = 409;
        } elseif (empty($result['success'])) {
            $status = 500;
        }

        return new WP_REST_Response($result, $status);
    }

    public function media_queue_process(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'process_media_queue_batch')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue processing is not available.', 'ultracache')), 500);
        }

        $limit = 1;
        $time_budget = max(1, min(15, absint($request->get_param('time_budget')) ?: 8));
        $result = $media->process_media_queue_batch(array(
            'limit' => $limit,
            'format' => $this->get_media_queue_format_from_request($request),
            'only_missing' => true,
            'time_budget' => $time_budget,
        ));
        return new WP_REST_Response($result, $this->get_media_queue_result_http_status($result));
    }

    private function get_media_homepage_url(WP_REST_Request $request)
    {
        $language = function_exists('ultracache_multilingual_normalize_language_code')
            ? ultracache_multilingual_normalize_language_code($request->get_param('language'))
            : trim((string) $request->get_param('language'));
        $page_url = home_url('/');
        if ('' !== $language) {
            $homes = function_exists('ultracache_multilingual_get_language_home_urls') ? ultracache_multilingual_get_language_home_urls() : array();
            $page_url = (string) ($homes[$language] ?? '');
            if ('' === $page_url) {
                return new WP_Error('media_homepage_unavailable', sprintf(__('No homepage URL is available for language %s.', 'ultracache'), $language), array('status' => 400));
            }
        }
        return $page_url;
    }

    public function media_homepage_discover(WP_REST_Request $request)
    {
        $page_url = $this->get_media_homepage_url($request);
        if (is_wp_error($page_url)) { return $page_url; }
        $result = Ultra_Cache_Engine::get_instance()->discover_frontpage_media($page_url, sanitize_text_field((string) $request->get_param('manual_token')),
            rest_sanitize_boolean($request->get_param('force_regenerate')));
        if (empty($result['success'])) {
            Ultra_Cache_Error_History::record('media_homepage', 'discovery_failed', (string) ($result['message'] ?? __('Homepage media discovery failed.', 'ultracache')), array('url' => $page_url, 'stage' => 'discovery'));
        }
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
    }

    public function media_homepage_process(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'request_homepage_media_work')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Homepage media processing is not available.', 'ultracache')), 500);
        }

        $page_url = $this->get_media_homepage_url($request);
        if (is_wp_error($page_url)) { return $page_url; }
        $result = $media->request_homepage_media_work(
            $page_url,
            sanitize_text_field((string) $request->get_param('manual_token')),
            sanitize_text_field((string) $request->get_param('work_token')),
            $request->get_param('source_keys')
        );
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 409);
    }

    public function media_manual_session_control(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'begin_manual_media_conversion_session')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Dashboard media-session control is not available.', 'ultracache')), 500);
        }

        $action = sanitize_key((string) $request->get_param('session_action'));
        $token = sanitize_text_field((string) $request->get_param('token'));
        if ('start' === $action) {
            $result = $media->begin_manual_media_conversion_session($token, sanitize_text_field((string) $request->get_param('work_id')));
        } elseif ('renew' === $action) {
            $result = $media->renew_manual_media_conversion_session($token);
        } elseif ('stop' === $action) {
            $resume_background = $request->get_param('resume_background');
            $result = $media->end_manual_media_conversion_session($token, null === $resume_background ? true : rest_sanitize_boolean($resume_background));
        } else {
            return new WP_REST_Response(array('success' => false, 'message' => __('Invalid dashboard media-session action.', 'ultracache')), 400);
        }

        if (method_exists($media, 'get_media_queue_status')) {
            $result = array_merge(
                $media->get_media_queue_status($this->get_media_queue_format_from_request($request)),
                $result
            );
        }

        $status = !empty($result['success']) ? (!empty($result['handoffPending']) ? 202 : 200) : 409;
        if ('stop' === $action && 'manual_session_lost' === (string) ($result['reason'] ?? '')) {
            $status = 200;
        }
        return new WP_REST_Response($result, $status);
    }

    public function media_background_work_control(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'set_media_background_work_paused')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media background control is not available.', 'ultracache')), 500);
        }

        $result = $media->set_media_background_work_paused(
            rest_sanitize_boolean($request->get_param('paused')),
            array(
                'actorUserId' => get_current_user_id(),
                'requestUri'  => $request->get_route(),
            )
        );
        if (method_exists($media, 'get_media_queue_status')) {
            $result = array_merge(
                $media->get_media_queue_status($this->get_media_queue_format_from_request($request)),
                $result
            );
        }

        $status = !empty($result['success']) ? 200 : (in_array($result['reason'] ?? '', array('lease_lost', 'busy', 'manual_session_lost'), true) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_conversion_test_latest(?WP_REST_Request $request = null)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_conversion_test_report')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Image conversion test is not available.', 'ultracache')), 500);
        }

        return new WP_REST_Response($media->get_media_library_conversion_test_report(), 200);
    }

    public function media_conversion_test_run(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_conversion_test')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Image conversion test is not available.', 'ultracache')), 500);
        }

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'reset_settings_cache')) {
            Ultra_Cache_WP::reset_settings_cache();
        }

        $result = $media->run_media_library_conversion_test();
        return new WP_REST_Response($result, !empty($result['success']) || !empty($result['skipped']) ? 200 :
            (in_array($result['stage'] ?? '', array('sample_discovery', 'source_copy', 'report_store'), true) ? 500 : 404));
    }

    public function media_library_replacement_status(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_workflow_status')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement status is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_workflow_status();

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }



    public function media_library_replacement_session(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'manage_media_library_replacement_session')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement session management is not available.', 'ultracache')), 500);
        }

        $result = $media->manage_media_library_replacement_session(
            (string) $request->get_param('action'),
            (string) $request->get_param('token'),
            (string) $request->get_param('activeStep')
        );
        $status = !empty($result['success']) ? 200 : (!empty($result['storageError']) ? 500 : (!empty($result['blocked']) ? 409 : 410));
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_restart(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'restart_media_library_replacement_workflow')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement restart is not available.', 'ultracache')), 500);
        }

        $result = $media->restart_media_library_replacement_workflow();
        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_recover(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'recover_media_library_replacement_do')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement recovery is not available.', 'ultracache')), 500);
        }

        $result = $media->recover_media_library_replacement_do((string) $request->get_param('mode'));
        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_readiness_status(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_readiness_status')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement readiness is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_readiness_status();
        return new WP_REST_Response($result, 200);
    }

    public function media_library_replacement_readiness_scan(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'scan_media_library_replacement_readiness_inventory')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement readiness is not available.', 'ultracache')), 500);
        }

        $result = $media->scan_media_library_replacement_readiness_inventory(array(
            'reset'       => rest_sanitize_boolean($request->get_param('reset')),
            'limit'       => absint($request->get_param('limit')),
        ));

        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }

    public function media_library_replacement_blockers(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_blockers')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement blocker decisions are not available.', 'ultracache')), 500);
        }
        $result = $media->get_media_library_replacement_blockers(array(
            'blocker_code' => (string) $request->get_param('blockerCode'),
            'limit' => absint($request->get_param('limit')),
            'offset' => absint($request->get_param('offset')),
        ));
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : (!empty($result['storageError']) ? 500 : 404));
    }

    public function media_library_replacement_blocker_decisions(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'save_media_library_replacement_blocker_decisions')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement blocker decisions are not available.', 'ultracache')), 500);
        }
        $payload = $request->get_json_params();
        $payload = is_array($payload) ? $payload : array();
        $result = $media->save_media_library_replacement_blocker_decisions(array(
            'decisions' => isset($payload['decisions']) && is_array($payload['decisions']) ? $payload['decisions'] : array(),
            'item_decisions' => isset($payload['itemDecisions']) && is_array($payload['itemDecisions']) ? $payload['itemDecisions'] : array(),
            'legacy_resolutions' => isset($payload['legacyResolutions']) && is_array($payload['legacyResolutions']) ? $payload['legacyResolutions'] : array(),
        ));
        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }

    public function media_library_replacement_prepare(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_replacement_prepare_chunk')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Prepare runner is not available.', 'ultracache')), 500);
        }

        $result = $media->run_media_library_replacement_prepare_chunk(array(
            'reset'                => rest_sanitize_boolean($request->get_param('reset')),
            'session_token'        => (string) $request->get_param('sessionToken'),
            'collision_policy'     => (string) $request->get_param('collisionPolicy'),
            'limit'                => absint($request->get_param('limit')),
        ));

        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }



    public function media_library_replacement_do(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_replacement_do_chunk')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Do runner is not available.', 'ultracache')), 500);
        }

        $result = $media->run_media_library_replacement_do_chunk(array(
            'session_token' => (string) $request->get_param('sessionToken'),
            'limit'         => absint($request->get_param('limit')),
        ));

        $status = !empty($result['success'])
            ? 200
            : (isset($result['httpStatus']) ? max(400, min(599, absint($result['httpStatus']))) : (!empty($result['blocked']) ? 409 : 500));
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_verify(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_replacement_verify_chunk')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Verify runner is not available.', 'ultracache')), 500);
        }

        $result = $media->run_media_library_replacement_verify_chunk(array(
            'session_token' => (string) $request->get_param('sessionToken'),
            'limit'         => absint($request->get_param('limit')),
        ));

        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_rollback(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_replacement_rollback_chunk')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Rollback runner is not available.', 'ultracache')), 500);
        }

        $result = $media->run_media_library_replacement_rollback_chunk(array(
            'session_token' => (string) $request->get_param('sessionToken'),
            'limit'         => absint($request->get_param('limit')),
        ));

        $status = !empty($result['success'])
            ? 200
            : (isset($result['httpStatus']) ? max(400, min(599, absint($result['httpStatus']))) : (!empty($result['blocked']) ? 409 : 500));
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_delete_confirm(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'confirm_media_library_replacement_delete')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Delete Originals confirmation is not available.', 'ultracache')), 500);
        }

        $result = $media->confirm_media_library_replacement_delete();
        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_delete(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'run_media_library_replacement_delete_chunk')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement Delete Originals runner is not available.', 'ultracache')), 500);
        }

        $result = $media->run_media_library_replacement_delete_chunk(array(
            'session_token'     => (string) $request->get_param('sessionToken'),
            'limit'             => absint($request->get_param('limit')),
            'confirmationToken' => (string) $request->get_param('confirmationToken'),
        ));

        $status = !empty($result['success']) ? 200 : (!empty($result['blocked']) ? 409 : 500);
        return new WP_REST_Response($result, $status);
    }


    public function media_library_replacement_preview(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_mapping_preview')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement preview is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_mapping_preview(array(
            'limit'  => absint($request->get_param('limit')),
            'offset' => absint($request->get_param('offset')),
        ));

        $status = (!empty($result['success']) || array_key_exists('hasPreview', (array) $result)) ? 200 : 404;
        return new WP_REST_Response($result, $status);
    }











    public function media_library_replacement_theme_css_preview(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_theme_css_replacement_preview')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement theme CSS preview is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_theme_css_replacement_preview(array(
            'limit'  => absint($request->get_param('limit')),
            'offset' => absint($request->get_param('offset')),
        ));

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 404);
    }


    public function media_library_replacement_database_preview(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_database_replacement_preview')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement database replacement preview is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_database_replacement_preview(array(
            'limit'  => absint($request->get_param('limit')),
            'offset' => absint($request->get_param('offset')),
        ));

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 404);
    }







    public function media_library_replacement_cleanup_preview(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'get_media_library_replacement_cleanup_preview')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media Library replacement cleanup preview is not available.', 'ultracache')), 500);
        }

        $result = $media->get_media_library_replacement_cleanup_preview(array(
            'limit'  => absint($request->get_param('limit')),
            'offset' => absint($request->get_param('offset')),
        ));

        return new WP_REST_Response($result, !empty($result['success']) ? 200 : (!empty($result['storageError']) ? 500 : 404));
    }



    public function media_queue_retry_failed(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'retry_failed_media_queue_items')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue retry is not available.', 'ultracache')), 500);
        }

        $result = $media->retry_failed_media_queue_items($this->get_media_queue_format_from_request($request));
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : (!empty($result['busy']) ? 409 : 500));
    }

    public function media_queue_requeue_completed_for_regeneration(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'requeue_completed_media_queue_items_for_regeneration')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue maintenance is not available.', 'ultracache')), 500);
        }

        $result = $media->requeue_completed_media_queue_items_for_regeneration($this->get_media_queue_format_from_request($request));
        return new WP_REST_Response($result, !empty($result['success']) ? 200 : 500);
    }

    public function media_queue_clear_completed(WP_REST_Request $request)
    {
        $media = $this->get_media();
        if (!$media || !method_exists($media, 'clear_completed_media_queue_items')) {
            return new WP_REST_Response(array('success' => false, 'message' => __('Media queue cleanup is not available.', 'ultracache')), 500);
        }

        return new WP_REST_Response($media->clear_completed_media_queue_items($this->get_media_queue_format_from_request($request)), 200);
    }

}
