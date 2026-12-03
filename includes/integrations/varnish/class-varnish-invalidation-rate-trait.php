<?php
/**
 * Atomic Varnish invalidation operation-rate coordination.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_Invalidation_Rate_Trait
{
    /**
     * Return the authoritative Varnish invalidation-rate state name.
     *
     * @return string
     */
    private static function get_varnish_invalidation_rate_state_name()
    {
        return 'ultracache_state:varnish_invalidation_rate';
    }

    /**
     * Return the configured Varnish invalidation operation limit.
     *
     * @param array<string,mixed> $settings Optional settings snapshot.
     * @return int
     */
    private static function get_configured_varnish_invalidation_rate_limit(array $settings = array())
    {
        if (empty($settings) && method_exists(static::class, 'get_settings')) {
            $settings = self::get_settings();
        }

        $configured = $settings['varnish_invalidations_per_minute']
            ?? $settings['varnishInvalidationsPerMinute']
            ?? 10;

        return self::sanitize_non_negative_integer_setting($configured, 10);
    }

    /**
     * Return the default Varnish invalidation-rate payload.
     *
     * @param int $configured_limit Optional configured limit.
     * @return array<string,int>
     */
    private static function get_default_varnish_invalidation_rate_state($configured_limit = 10)
    {
        $configured_limit = self::sanitize_non_negative_integer_setting($configured_limit, 10);

        return array(
            'windowMinute' => 0,
            'claimedOperations' => 0,
            'configuredLimit' => $configured_limit,
            'effectiveLimit' => $configured_limit,
            'updatedAt' => 0,
        );
    }

    /**
     * Normalize one Varnish invalidation-rate payload.
     *
     * @param array<string,mixed> $state            State payload.
     * @param int                 $configured_limit Optional configured fallback.
     * @return array<string,int>
     */
    private static function normalize_varnish_invalidation_rate_state(array $state, $configured_limit = 10)
    {
        $state = array_merge(
            self::get_default_varnish_invalidation_rate_state($configured_limit),
            $state
        );
        $state['windowMinute'] = max(0, (int) $state['windowMinute']);
        $state['claimedOperations'] = self::sanitize_non_negative_integer_setting($state['claimedOperations'], 0);
        $state['configuredLimit'] = self::sanitize_non_negative_integer_setting($state['configuredLimit'], $configured_limit);
        $state['effectiveLimit'] = self::sanitize_non_negative_integer_setting($state['effectiveLimit'], $configured_limit);
        $state['updatedAt'] = max(0, (int) $state['updatedAt']);
        return $state;
    }

    /**
     * Read the authoritative Varnish invalidation-rate payload.
     *
     * @param bool $read_only Whether storage must be read without schema ensure.
     * @return array<string,int>
     */
    private static function get_varnish_invalidation_rate_state($read_only = false)
    {
        $configured_limit = self::get_configured_varnish_invalidation_rate_limit();
        if (!function_exists('ultracache_get_state_record')) {
            return self::normalize_varnish_invalidation_rate_state(
                array(),
                $configured_limit
            );
        }

        $record = ($read_only && function_exists('ultracache_get_state_record_read_only'))
            ? ultracache_get_state_record_read_only(self::get_varnish_invalidation_rate_state_name())
            : ultracache_get_state_record(self::get_varnish_invalidation_rate_state_name());
        if (empty($record)) {
            return self::normalize_varnish_invalidation_rate_state(
                array(),
                $configured_limit
            );
        }

        return self::normalize_varnish_invalidation_rate_state(
            (array) ($record['payload'] ?? array()),
            $configured_limit
        );
    }

    /** Read the selected rate at the actual claim, independently of an old request snapshot. */
    private static function read_current_varnish_invalidation_rate_limit()
    {
        global $wpdb;
        if (!($wpdb instanceof wpdb)) {
            return array('success' => false, 'reason' => 'settings-storage-unavailable',
                'error' => 'The saved Varnish invalidation rate storage is unavailable.');
        }
        $raw = self::read_stored_settings_value();
        $error = (string) $wpdb->last_error;
        if ('' !== $error) {
            return array('success' => false, 'reason' => 'settings-read-failed', 'error' => $error);
        }
        $settings = null === $raw ? array() : maybe_unserialize($raw);
        if (!is_array($settings)) {
            return array('success' => false, 'reason' => 'settings-invalid',
                'error' => 'The saved Varnish invalidation rate settings are not an array.');
        }
        $limit = self::parse_non_negative_integer_setting($settings['varnishInvalidationsPerMinute'] ?? 10);
        if (false === $limit) {
            return array('success' => false, 'reason' => 'settings-rate-invalid',
                'error' => 'The saved Varnish invalidation rate is not a non-negative native integer.');
        }
        return array('success' => true, 'limit' => $limit);
    }

    /** Return and record the exact failure of one requested positive rate claim. */
    private static function varnish_invalidation_rate_claim_failure(array $result, $attempt, $window, $next_at, $context, $stage)
    {
        $failure = array(
            'claimed' => false,
            'granted' => 0,
            'remaining' => null,
            'reason' => (string) ($result['reason'] ?? 'write-failed'),
            'error' => (string) ($result['error'] ?? ''),
            'window' => $window,
            'nextAt' => $next_at,
            'attempts' => $attempt,
            'context' => $context,
            'state' => isset($result['state']) && is_array($result['state']) ? $result['state'] : array(),
        );
        foreach (array('statusReadReason', 'statusReadError') as $field) {
            if (array_key_exists($field, $result)) { $failure[$field] = (string) $result[$field]; }
        }
        // Capture the operation's causes before diagnostics perform their own SQL.
        $details = array('state' => self::get_varnish_invalidation_rate_state_name(), 'stage' => $stage,
            'context' => $context, 'reason' => $failure['reason'], 'error' => $failure['error'], 'attempt' => $attempt);
        foreach (array('statusReadReason', 'statusReadError') as $field) {
            if (array_key_exists($field, $failure)) { $details[$field] = $failure[$field]; }
        }
        try {
            // Error History retains scalar stage/detail context, not arbitrary
            // keys. Keep the complete operation details in its supported field.
            $detail = wp_json_encode($details, JSON_UNESCAPED_SLASHES);
            if (!is_string($detail)) {
                $failure['historyDetailEncodingError'] = json_last_error_msg();
                $detail = 'JSON detail encoding failed: ' . $failure['historyDetailEncodingError']
                    . "\n" . var_export($details, true);
            }
            if (!class_exists('Ultra_Cache_Error_History')) {
                $failure['historyError'] = 'Error History is unavailable.';
            } elseif (!Ultra_Cache_Error_History::record('varnish_queue', 'rate_claim_failed',
                __('The Varnish invalidation operation rate claim failed.', 'ultracache') . ' '
                    . ('' !== $failure['error'] ? $failure['error'] : $failure['reason']), array('stage' => $stage, 'detail' => $detail))) {
                $failure['historyError'] = (string) Ultra_Cache_Error_History::get_record_error();
            }
        } catch (Throwable $history_error) {
            // Reporting cannot replace this cause or interrupt independent work.
            $failure['historyError'] = $history_error->getMessage();
        }
        return $failure;
    }

    /**
     * Atomically claim operations from the real-minute Varnish invalidation budget.
     *
     * Claims are conservative and are never released inside the same minute.
     * An interrupted worker may under-use one window, but overlapping workers
     * cannot exceed its committed effective limit.
     *
     * @param int    $requested_operations Maximum operations requested.
     * @param int    $now                  Optional current timestamp.
     * @param string $context              Diagnostic claim context.
     * @return array<string,mixed>
     */
    private static function claim_varnish_invalidation_rate_operations($requested_operations, $now = 0, $context = '')
    {
        $requested_operations = self::sanitize_non_negative_integer_setting($requested_operations, 0);
        $now = $now > 0 ? (int) $now : time();
        $window = (int) floor($now / MINUTE_IN_SECONDS);
        $next_at = ($window + 1) * MINUTE_IN_SECONDS;
        $context = sanitize_key((string) $context);

        if ($requested_operations < 1) {
            $snapshot = self::get_varnish_invalidation_rate_snapshot(false, $now);
            return array(
                'claimed' => false,
                'granted' => 0,
                'remaining' => (int) ($snapshot['remainingOperations'] ?? 0),
                'reason' => 'no-work-requested',
                'window' => $window,
                'nextAt' => (int) ($snapshot['nextAt'] ?? $next_at),
                'context' => $context,
                'state' => (array) ($snapshot['state'] ?? array()),
            );
        }
        if (
            !function_exists('ultracache_get_state_record_checked')
            || !function_exists('ultracache_create_state_record')
            || !function_exists('ultracache_compare_and_swap_state_record')
        ) {
            return self::varnish_invalidation_rate_claim_failure(array('reason' => 'storage-unavailable',
                'error' => 'Required coordination helpers are unavailable.'), 0, $window, $next_at, $context, 'availability');
        }

        $state_name = self::get_varnish_invalidation_rate_state_name();
        $requires_existing = false;
        for ($attempt = 1; ; $attempt++) {
            $read = ultracache_get_state_record_checked($state_name);
            if (empty($read['success'])) {
                return self::varnish_invalidation_rate_claim_failure($read, $attempt, $window, $next_at, $context, 'read');
            }
            if ($requires_existing && empty($read['found'])) {
                return self::varnish_invalidation_rate_claim_failure(array('reason' => 'missing',
                    'error' => 'The rate state was removed during this claim.'), $attempt, $window, $next_at, $context, 'read');
            }
            $record = !empty($read['found']) ? $read['state'] : array();
            $requires_existing = $requires_existing || !empty($read['found']);
            $configuration = self::read_current_varnish_invalidation_rate_limit();
            if (empty($configuration['success'])) {
                return self::varnish_invalidation_rate_claim_failure($configuration, $attempt, $window, $next_at, $context, 'configuration-read');
            }
            $configured_limit = $configuration['limit'];
            $state = empty($record)
                ? self::get_default_varnish_invalidation_rate_state($configured_limit)
                : self::normalize_varnish_invalidation_rate_state(
                    (array) ($record['payload'] ?? array()),
                    $configured_limit
                );

            if ($window > $state['windowMinute']) {
                $state['windowMinute'] = $window;
                $state['claimedOperations'] = 0;
                $state['effectiveLimit'] = $configured_limit;
            } else {
                $state['effectiveLimit'] = $configured_limit;
            }
            $state['configuredLimit'] = $configured_limit;

            $next_at = (max($window, (int) $state['windowMinute']) + 1) * MINUTE_IN_SECONDS;
            $available = max(0, $state['effectiveLimit'] - $state['claimedOperations']);
            // A worker whose clock is behind must not reopen an older budget.
            $granted = $window < $state['windowMinute'] ? 0 : min($requested_operations, $available);
            if ($granted < 1) {
                return array(
                    'claimed' => false,
                    'granted' => 0,
                    'remaining' => 0,
                    'reason' => 'minute-budget-exhausted',
                    'window' => $window,
                    'nextAt' => $next_at,
                    'attempts' => $attempt,
                    'context' => $context,
                    'state' => $state,
                );
            }

            $state['claimedOperations'] += $granted;
            $state['updatedAt'] = $now;
            $state = self::normalize_varnish_invalidation_rate_state($state, $configured_limit);
            $result = empty($record)
                ? ultracache_create_state_record($state_name, $state)
                : ultracache_compare_and_swap_state_record(
                    $state_name,
                    (int) ($record['revision'] ?? 0),
                    $state,
                    (string) ($record['incarnation'] ?? '')
                );

            if (!empty($result['success'])) {
                return array(
                    'claimed' => true,
                    'granted' => $granted,
                    'remaining' => max(0, $state['effectiveLimit'] - $state['claimedOperations']),
                    'reason' => '',
                    'window' => $window,
                    'nextAt' => $next_at,
                    'attempts' => $attempt,
                    'context' => $context,
                    'revision' => max(0, (int) ($result['state']['revision'] ?? 0)),
                    'state' => $state,
                );
            }
            if (empty($result['conflict'])) {
                return self::varnish_invalidation_rate_claim_failure($result, $attempt, $window, $next_at, $context, empty($record) ? 'create' : 'cas');
            }
            // Core verified a genuine changed row. Rebase only on a fresh
            // checked read, without recreating a row removed after this conflict.
            $requires_existing = true;
            usleep(1000);
        }
    }

    /**
     * Return a read-model snapshot for diagnostics and future worker dispatch.
     *
     * @param bool $read_only Whether storage must be read without schema ensure.
     * @param int  $now       Optional current timestamp.
     * @return array<string,mixed>
     */
    private static function get_varnish_invalidation_rate_snapshot($read_only = true, $now = 0)
    {
        $now = $now > 0 ? (int) $now : time();
        $window = (int) floor($now / MINUTE_IN_SECONDS);
        $configured_limit = self::get_configured_varnish_invalidation_rate_limit();
        $state = self::get_varnish_invalidation_rate_state($read_only);

        if ($window > $state['windowMinute']) {
            $state['windowMinute'] = $window;
            $state['claimedOperations'] = 0;
            $state['configuredLimit'] = $configured_limit;
            $state['effectiveLimit'] = $configured_limit;
        } else {
            $state['configuredLimit'] = $configured_limit;
            $state['effectiveLimit'] = $configured_limit;
        }
        $state = self::normalize_varnish_invalidation_rate_state($state, $configured_limit);
        $remaining = $window < $state['windowMinute'] ? 0 : max(0, $state['effectiveLimit'] - $state['claimedOperations']);

        return array(
            'state' => $state,
            'window' => $window,
            'nextAt' => (max($window, (int) $state['windowMinute']) + 1) * MINUTE_IN_SECONDS,
            'remainingOperations' => $remaining,
            'exhausted' => $remaining < 1,
        );
    }
}
