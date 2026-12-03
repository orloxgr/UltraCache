<?php
/**
 * Fresh-install setup wizard state.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Setup_Wizard_Trait
{
    private static function get_setup_wizard_option_key()
    {
        return 'ultracache_setup_wizard_state_v1';
    }

    private static function get_setup_wizard_default_state()
    {
        return array(
            'status'          => 'not_required',
            'current_step'    => '',
            'completed_steps' => array(),
            'configuration_steps' => array(),
            'configuration_choices' => array(),
            'last_error'      => '',
            'last_error_phase' => '',
            'warm_scope'       => 'homepage',
            'javascript_status' => 'not_run',
            'javascript_notice' => '',
            'javascript_scan' => array(),
            'warm_crawler' => array(),
            'preparation_id' => '',
            'updated_at'      => '',
        );
    }

    public static function initialize_setup_wizard_for_fresh_install()
    {
        $key = self::get_setup_wizard_option_key();
        if (false !== get_option($key, false)) {
            return self::get_setup_wizard_state();
        }

        $state = array(
            'status'          => 'pending',
            'current_step'    => 'welcome',
            'completed_steps' => array(),
            'last_error'      => '',
            'last_error_phase' => '',
            'updated_at'      => current_time('mysql', true),
        );

        add_option('ultracache_setup_wizard_state_v1', $state, '', false);
        return self::get_setup_wizard_state();
    }

    public static function get_setup_wizard_state()
    {
        $stored = get_option(self::get_setup_wizard_option_key(), false);
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (!is_array($stored)) {
            return self::with_setup_wizard_revision(self::get_setup_wizard_default_state());
        }

        $allowed_statuses = array('pending', 'in_progress', 'completed');
        $allowed_steps = array('welcome', 'analyze', 'configure', 'prepare', 'javascript', 'verify', 'done');

        $status = isset($stored['status']) ? sanitize_key((string) $stored['status']) : 'pending';
        if (!in_array($status, $allowed_statuses, true)) {
            $status = 'pending';
        }

        $current_step = isset($stored['current_step']) ? sanitize_key((string) $stored['current_step']) : 'welcome';
        if (!in_array($current_step, $allowed_steps, true)) {
            $current_step = 'welcome';
        }

        $completed = array();
        foreach ((array) ($stored['completed_steps'] ?? array()) as $step) {
            $step = sanitize_key((string) $step);
            if (in_array($step, array_merge($allowed_steps, array('prepare_initial')), true) && !in_array($step, $completed, true)) {
                $completed[] = $step;
            }
        }

        $state = array(
            'status'          => $status,
            'current_step'    => $current_step,
            'completed_steps' => $completed,
            'configuration_steps' => self::sanitize_setup_configuration_steps($stored['configuration_steps'] ?? array()),
            'configuration_choices' => self::sanitize_setup_configuration_choices($stored['configuration_choices'] ?? array()),
            'last_error'      => sanitize_text_field((string) ($stored['last_error'] ?? '')),
            'last_error_phase' => sanitize_key((string) ($stored['last_error_phase'] ?? '')),
            'warm_scope'       => in_array($stored['warm_scope'] ?? '', array('homepage', 'homepage_menu', 'full_site'), true) ? $stored['warm_scope'] : '',
            'javascript_status' => in_array($stored['javascript_status'] ?? '', array('not_run', 'verified', 'warning', 'unavailable'), true) ? $stored['javascript_status'] : 'not_run',
            'javascript_notice' => wp_html_excerpt(sanitize_text_field((string) ($stored['javascript_notice'] ?? '')), 2000, ''),
            'javascript_scan' => is_array($stored['javascript_scan'] ?? null) ? $stored['javascript_scan'] : array(),
            'warm_crawler' => is_array($stored['warm_crawler'] ?? null) ? $stored['warm_crawler'] : array(),
            'preparation_id' => sanitize_text_field((string) ($stored['preparation_id'] ?? '')),
            'updated_at'      => sanitize_text_field((string) ($stored['updated_at'] ?? '')),
        );
        return self::with_setup_wizard_revision($state);
    }

    private static function with_setup_wizard_revision(array $state)
    {
        // Identify the exact durable snapshot without copying its scan sources
        // into browser continuation storage. Timestamps alone can share a second.
        $state['revision'] = hash('sha256', wp_json_encode($state));
        return $state;
    }

    private static function sanitize_setup_configuration_steps($steps)
    {
        $result = array();
        foreach (array('settings', 'page_delivery', 'varnish', 'warm_scope', 'compression', 'object_cache', 'media', 'query_allowlist', 'fonts', 'integrations', 'cookie_analysis', 'part_analysis', 'frontend_optimization') as $phase) {
            $step = is_array($steps) ? ($steps[$phase] ?? null) : null;
            if (is_array($step) && in_array($step['state'] ?? '', array('complete', 'warning'), true)) {
                $result[$phase] = array('state' => $step['state'], 'message' => sanitize_text_field((string) ($step['message'] ?? '')));
                if (in_array($phase, array('cookie_analysis', 'part_analysis', 'frontend_optimization'), true)) {
                    $result[$phase]['context'] = preg_match('/\A[a-f0-9]{64}\z/D', (string) ($step['context'] ?? '')) ? $step['context'] : '';
                    $result[$phase]['jobId'] = preg_match('/\A(?:cs|ps)[0-9]+_[a-f0-9]{32}\z/D', (string) ($step['jobId'] ?? '')) ? $step['jobId'] : '';
                }
            }
        }
        return $result;
    }

    private static function sanitize_setup_configuration_choices($choices)
    {
        $result = array();
        foreach (array('javascriptStrategyChoice' => array('user_experience', 'speed'),
            'objectCacheBackend' => array('external', 'redis', 'apcu', 'sqlite', 'disk'),
            'serviceScreen' => array('choices', 'object-cache', 'varnish', 'litespeed')) as $key => $allowed) {
            if (is_array($choices) && in_array($choices[$key] ?? '', $allowed, true)) { $result[$key] = $choices[$key]; }
        }
        foreach (array('varnishEnabled', 'liteSpeedEnabled', 'setupObjectCache', 'setupVarnish', 'setupLiteSpeed', 'compareFrontend') as $key) {
            if (is_array($choices) && isset($choices[$key]) && is_bool($choices[$key])) { $result[$key] = $choices[$key]; }
        }
        return $result;
    }

    public static function update_setup_wizard_state($action, array $payload = array())
    {
        $current = self::get_setup_wizard_state();
        $action = sanitize_key((string) $action);
        if (('not_required' === $current['status'] && !in_array($action, array('start', 'complete'), true)) || ('completed' === $current['status'] && 'complete' === $action)) {
            return $current;
        }

        $state = $current;
        $requested_preparation_id = sanitize_text_field((string) ($payload['preparation_id'] ?? ''));

        $identified_start = 'start' === $action && '' !== $requested_preparation_id;
        if ('start' === $action) {
            // A selected new command resets once. Later checkpoints, including a
            // late initial Start response, must not reset the same command.
            if (!$identified_start || $requested_preparation_id !== $current['preparation_id'] || 'pending' === $current['status']) {
                $state = self::get_setup_wizard_default_state();
                $state['status'] = 'in_progress';
                $state['current_step'] = 'analyze';
                $state['preparation_id'] = $identified_start ? $requested_preparation_id : wp_generate_uuid4();
            }
        }
        if ('progress' === $action || $identified_start) {
            $allowed_steps = array('analyze', 'configure', 'prepare', 'javascript', 'verify');
            $requested_step = sanitize_key((string) ($payload['current_step'] ?? ''));
            if (in_array($requested_step, $allowed_steps, true)) {
                $state['status'] = 'in_progress';
                $state['current_step'] = $requested_step;
            }

            if (isset($payload['completed_steps']) && is_array($payload['completed_steps'])) {
                $completed = array();
                foreach ($payload['completed_steps'] as $step) {
                    $step = sanitize_key((string) $step);
                    if (in_array($step, array('analyze', 'configure', 'prepare_initial', 'prepare', 'javascript'), true) && !in_array($step, $completed, true)) {
                        $completed[] = $step;
                    }
                }
                $state['completed_steps'] = $completed;
            }
            if (array_key_exists('last_error', $payload)) {
                $state['last_error'] = sanitize_text_field((string) $payload['last_error']);
                if ('' === $state['last_error']) {
                    $state['last_error_phase'] = '';
                }
            }
            if (array_key_exists('last_error_phase', $payload)) {
                $state['last_error_phase'] = sanitize_key((string) $payload['last_error_phase']);
            }
        } elseif ('fail' === $action) {
            $state['status'] = 'in_progress';
            $requested_step = sanitize_key((string) ($payload['current_step'] ?? 'configure'));
            $state['current_step'] = in_array($requested_step, array('configure', 'prepare', 'javascript', 'verify'), true) ? $requested_step : 'configure';
            $state['last_error'] = sanitize_text_field((string) ($payload['last_error'] ?? ''));
            $state['last_error_phase'] = sanitize_key((string) ($payload['last_error_phase'] ?? ''));
        } elseif ('complete' === $action) {
            if ('in_progress' !== $current['status'] || 'verify' !== $current['current_step']) {
                return new WP_Error('ultracache_setup_wizard_not_ready', __('Complete the setup steps and save the final settings before finishing.', 'ultracache'));
            }
            $state['status'] = 'completed';
            $state['current_step'] = 'done';
            $state['completed_steps'] = array_values(array_unique(array_merge($current['completed_steps'], array('verify'))));
            $state['last_error'] = '';
            $state['last_error_phase'] = '';
        } elseif ('start' !== $action) {
            return new WP_Error('ultracache_setup_wizard_action_invalid', 'Invalid setup wizard action.');
        }

        if (in_array($action, array('progress', 'fail'), true) || $identified_start) {
            // A supplied command ID survives a lost progress acknowledgement. Older callers
            // without an ID retain the existing server-generated restart behavior.
            $next_preparation_id = $requested_preparation_id;
            if ('' === $next_preparation_id) {
                $next_preparation_id = empty($state['preparation_id']) || !empty($payload['restart_preparation'])
                    ? wp_generate_uuid4() : $state['preparation_id'];
            }
            if ($next_preparation_id !== $state['preparation_id']) {
                $state['preparation_id'] = $next_preparation_id;
                $state['javascript_scan'] = array();
                $state['warm_crawler'] = array();
            }
            if (isset($payload['warm_scope']) && in_array($payload['warm_scope'], array('homepage', 'homepage_menu', 'full_site'), true)) {
                $state['warm_scope'] = $payload['warm_scope'];
            }
            if (isset($payload['javascript_status']) && in_array($payload['javascript_status'], array('not_run', 'verified', 'warning', 'unavailable'), true)) {
                $state['javascript_status'] = $payload['javascript_status'];
            }
            if (array_key_exists('javascript_notice', $payload)) {
                $state['javascript_notice'] = wp_html_excerpt(sanitize_text_field((string) $payload['javascript_notice']), 2000, '');
            }
            if (isset($payload['javascript_scan']) && is_array($payload['javascript_scan'])) {
                $state['javascript_scan'] = $payload['javascript_scan'];
            }
            if (isset($payload['warm_crawler']) && is_array($payload['warm_crawler'])) {
                $state['warm_crawler'] = $payload['warm_crawler'];
            }
            if (isset($payload['configuration_steps']) && is_array($payload['configuration_steps'])) {
                $state['configuration_steps'] = self::sanitize_setup_configuration_steps($payload['configuration_steps']);
            }
            if (isset($payload['configuration_choices']) && is_array($payload['configuration_choices'])) {
                $state['configuration_choices'] = self::sanitize_setup_configuration_choices($payload['configuration_choices']);
            }
        }
        $state['updated_at'] = current_time('mysql', true);
        // Browser source text can contain characters a legacy options table
        // cannot represent. JSON's escaped Unicode preserves those strings
        // without changing serialized byte lengths during database conversion.
        unset($state['revision']);
        $stored = wp_json_encode($state);
        if (false === $stored) {
            return new WP_Error('ultracache_setup_wizard_write_failed', __('Setup wizard state could not be saved. Please retry.', 'ultracache'));
        }
        update_option(self::get_setup_wizard_option_key(), $stored, false);
        if ($stored !== get_option(self::get_setup_wizard_option_key(), false)) {
            return new WP_Error('ultracache_setup_wizard_write_failed', __('Setup wizard state could not be saved. Please retry.', 'ultracache'));
        }
        return self::get_setup_wizard_state();
    }

    public static function handle_setup_work_after_purge_all($payload)
    {
        $state = self::get_setup_wizard_state();
        if ('in_progress' !== ($state['status'] ?? '') || empty($state['preparation_id'])) { return; }
        $stages = is_array($payload) ? ($payload['localFlush']['stages'] ?? array()) : array();
        if (empty($stages['html']['success']) && empty($stages['css_manifest']['success'])) { return; }
        try {
            if (!empty($state['warm_crawler']) || in_array('prepare', $state['completed_steps'], true)) {
                $saved = self::update_setup_wizard_state('progress', array('warm_crawler' => array(),
                    'completed_steps' => array_values(array_diff($state['completed_steps'], array('prepare')))));
                if (is_wp_error($saved)) { throw new RuntimeException($saved->get_error_message()); }
            }
            Ultra_Cache_Rest_API::get_instance()->mark_preparation_cache_outputs_cleared($state['preparation_id']);
        } catch (Throwable $error) {
            // This is progress bookkeeping after a real purge. It must not
            // interrupt the remaining cache layers or callbacks.
            Ultra_Cache_Error_History::record('dashboard_job', 'work_output_tracking_failed', $error->getMessage(), array('stage' => 'after_purge_all'));
        }
    }
}
