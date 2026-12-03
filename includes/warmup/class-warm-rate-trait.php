<?php
/**
 * Atomic shared background minute-rate coordination.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Warm_Rate_Trait
{
    /**
     * Return the authoritative shared background-rate state name.
     *
     * @return string
     */
    private static function get_warm_rate_state_name()
    {
        return 'ultracache_state:warm_rate';
    }

    /**
     * Return the default shared background-rate payload.
     *
     * @return array<string,int>
     */
    private static function get_default_warm_rate_state()
    {
        return array(
            'windowMinute' => 0,
            'claimedCount' => 0,
            'configuredLimit' => 0,
            'effectiveLimit' => 0,
            'updatedAt' => 0,
        );
    }

    /**
     * Normalize one shared background-rate payload.
     *
     * @param array<string,mixed> $state State payload.
     * @return array<string,int>
     */
    private static function normalize_warm_rate_state(array $state)
    {
        $state = array_merge(self::get_default_warm_rate_state(), $state);
        $state['windowMinute'] = max(0, (int) $state['windowMinute']);
        $state['claimedCount'] = max(0, (int) $state['claimedCount']);
        $state['configuredLimit'] = max(0, (int) $state['configuredLimit']);
        $state['effectiveLimit'] = max(0, (int) $state['effectiveLimit']);
        $state['updatedAt'] = max(0, (int) $state['updatedAt']);
        return $state;
    }

    /**
     * Return the configured central background URL limit.
     *
     * @param array<string,mixed> $settings Optional settings snapshot.
     * @return int
     */
    private static function get_configured_warm_rate_limit(array $settings = array())
    {
        if (empty($settings)) {
            $settings = method_exists(static::class, 'get_settings') ? self::get_settings() : array();
        }
        return max(0, absint($settings['cron_warm_pages_per_minute'] ?? 2));
    }

    /**
     * Resolve the per-invocation effective limit without allowing an explicit
     * tick override to exceed or resume the central configured limit.
     *
     * @param int      $configured_limit Configured central limit.
     * @param int|null $requested_limit  Optional explicit invocation limit.
     * @return int
     */
    private static function resolve_effective_warm_rate_limit($configured_limit, $requested_limit = null)
    {
        $configured_limit = max(0, absint($configured_limit));
        if ($configured_limit < 1) {
            return 0;
        }
        if (null === $requested_limit) {
            return $configured_limit;
        }
        return min($configured_limit, max(0, absint($requested_limit)));
    }

    /**
     * Read the authoritative shared background-rate payload.
     *
     * When the row does not exist yet, the current setting supplies only the
     * configuration defaults. No runtime claim is inferred or persisted.
     *
     * @param bool $read_only Whether storage must be read without schema ensure.
     * @return array<string,int>
     */
    private static function get_warm_rate_state($read_only = false)
    {
        $configured_limit = self::get_configured_warm_rate_limit();
        if (!function_exists('ultracache_get_state_record')) {
            return self::normalize_warm_rate_state(array(
                'configuredLimit' => $configured_limit,
                'effectiveLimit' => $configured_limit,
            ));
        }

        $record = ($read_only && function_exists('ultracache_get_state_record_read_only'))
            ? ultracache_get_state_record_read_only(self::get_warm_rate_state_name())
            : ultracache_get_state_record(self::get_warm_rate_state_name());
        if (empty($record)) {
            return self::normalize_warm_rate_state(array(
                'configuredLimit' => $configured_limit,
                'effectiveLimit' => $configured_limit,
            ));
        }

        return self::normalize_warm_rate_state((array) ($record['payload'] ?? array()));
    }

    /**
     * Apply the selected limit immediately without resetting consumed slots
     * in the current real-minute window.
     *
     * @param int $configured_limit Configured central limit.
     * @param int $now              Optional current timestamp.
     * @return array<string,mixed>
     */
    private static function sync_warm_rate_limit($configured_limit, $now = 0)
    {
        $configured_limit = max(0, absint($configured_limit));
        $now = $now > 0 ? (int) $now : time();
        $window = (int) floor($now / MINUTE_IN_SECONDS);
        if (!function_exists('ultracache_mutate_state_record')) {
            return array(
                'success' => false,
                'reason' => 'storage_unavailable',
                'state' => array(),
            );
        }

        return ultracache_mutate_state_record(
            self::get_warm_rate_state_name(),
            static function ($payload) use ($configured_limit, $now, $window) {
                $state = self::normalize_warm_rate_state((array) $payload);
                if ($window > $state['windowMinute']) {
                    $state['windowMinute'] = $window;
                    $state['claimedCount'] = 0;
                }
                $state['effectiveLimit'] = $configured_limit;
                $state['configuredLimit'] = $configured_limit;
                $state['updatedAt'] = $now;
                return self::normalize_warm_rate_state($state);
            },
            5,
            self::normalize_warm_rate_state(array(
                'windowMinute' => $window,
                'configuredLimit' => $configured_limit,
                'effectiveLimit' => $configured_limit,
                'updatedAt' => $now,
            ))
        );
    }

    /** Return and record the exact failure of one requested positive rate claim. */
    private static function warm_rate_claim_failure(array $result, $attempt, $window, $next_at, $context, $stage)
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
        $details = array('state' => self::get_warm_rate_state_name(), 'stage' => $stage,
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
            } elseif (!Ultra_Cache_Error_History::record('warm_queue', 'rate_claim_failed',
                __('The background URL rate claim failed.', 'ultracache') . ' '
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
     * Atomically claim URL slots from the shared real-minute background budget.
     *
     * Claims are conservative and are never released inside the same minute.
     * An interrupted worker may therefore under-use a window, but concurrent
     * workers can never exceed its committed effective limit.
     *
     * @param int    $requested_slots   Maximum slots requested by this worker.
     * @param int    $configured_limit Central configured limit.
     * @param int    $effective_limit  Effective invocation limit.
     * @param int    $now              Optional current timestamp.
     * @param string $context          Diagnostic claim context.
     * @return array<string,mixed>
     */
    private static function claim_warm_rate_slots($requested_slots, $configured_limit, $effective_limit, $now = 0, $context = '')
    {
        $requested_slots = max(0, absint($requested_slots));
        $configured_limit = max(0, absint($configured_limit));
        $effective_limit = max(0, min($configured_limit, absint($effective_limit)));
        $now = $now > 0 ? (int) $now : time();
        $window = (int) floor($now / MINUTE_IN_SECONDS);
        $next_at = ($window + 1) * MINUTE_IN_SECONDS;
        $context = sanitize_key((string) $context);

        if ($configured_limit < 1 || $effective_limit < 1) {
            self::sync_warm_rate_limit($configured_limit, $now);
            return array(
                'claimed' => false,
                'granted' => 0,
                'remaining' => 0,
                'reason' => 'background-rate-paused',
                'window' => $window,
                'nextAt' => $next_at,
                'context' => $context,
                'state' => self::get_warm_rate_state(),
            );
        }
        if ($requested_slots < 1) {
            $state = self::get_warm_rate_state();
            $remaining = $window < (int) $state['windowMinute']
                ? 0
                : ($window === (int) $state['windowMinute'] ? max(0, (int) $state['effectiveLimit'] - (int) $state['claimedCount']) : $effective_limit);
            $next_at = (max($window, (int) $state['windowMinute']) + 1) * MINUTE_IN_SECONDS;
            return array(
                'claimed' => false,
                'granted' => 0,
                'remaining' => $remaining,
                'reason' => 'no-work-requested',
                'window' => $window,
                'nextAt' => $next_at,
                'context' => $context,
                'state' => $state,
            );
        }
        if (!function_exists('ultracache_get_state_record_checked') || !function_exists('ultracache_create_state_record') || !function_exists('ultracache_compare_and_swap_state_record')) {
            return self::warm_rate_claim_failure(array('reason' => 'storage-unavailable',
                'error' => 'Required coordination helpers are unavailable.'), 0, $window, $next_at, $context, 'availability');
        }

        $state_name = self::get_warm_rate_state_name();
        $requires_existing = false;
        for ($attempt = 1; ; $attempt++) {
            $read = ultracache_get_state_record_checked($state_name);
            if (empty($read['success'])) {
                return self::warm_rate_claim_failure($read, $attempt, $window, $next_at, $context, 'read');
            }
            if ($requires_existing && empty($read['found'])) {
                return self::warm_rate_claim_failure(array('reason' => 'missing',
                    'error' => 'The rate state was removed during this claim.'), $attempt, $window, $next_at, $context, 'read');
            }
            $record = !empty($read['found']) ? $read['state'] : array();
            $requires_existing = $requires_existing || !empty($read['found']);
            $state = empty($record)
                ? self::get_default_warm_rate_state()
                : self::normalize_warm_rate_state((array) ($record['payload'] ?? array()));

            if ($window > $state['windowMinute']) {
                $state['windowMinute'] = $window;
                $state['claimedCount'] = 0;
            }
            // An invocation's smaller budget does not change the shared setting.
            // Raising that setting permits only its unconsumed slots.
            $state['effectiveLimit'] = $configured_limit;
            $state['configuredLimit'] = $configured_limit;

            $next_at = (max($window, (int) $state['windowMinute']) + 1) * MINUTE_IN_SECONDS;
            $available = max(0, $state['effectiveLimit'] - $state['claimedCount']);
            // A worker whose clock is behind must not reopen an older budget.
            $granted = $window < $state['windowMinute'] ? 0 : min($requested_slots, $effective_limit, $available);
            if ($granted < 1 && !empty($record) && $state === self::normalize_warm_rate_state((array) ($record['payload'] ?? array()))) {
                $result = array('success' => true, 'state' => $record);
            } else {
                // Setting changes still need their CAS when no slot remains.
                $state['claimedCount'] += $granted;
                $state['updatedAt'] = $now;
                $state = self::normalize_warm_rate_state($state);
                $result = empty($record)
                    ? ultracache_create_state_record($state_name, $state)
                    : ultracache_compare_and_swap_state_record(
                        $state_name,
                        (int) ($record['revision'] ?? 0),
                        $state,
                        (string) ($record['incarnation'] ?? '')
                    );
            }

            if (!empty($result['success'])) {
                return array(
                    'claimed' => $granted > 0,
                    'granted' => $granted,
                    'remaining' => $window < $state['windowMinute'] ? 0 : max(0, $state['effectiveLimit'] - $state['claimedCount']),
                    'reason' => $granted > 0 ? '' : 'minute-budget-exhausted',
                    'window' => $window,
                    'nextAt' => $next_at,
                    'attempts' => $attempt,
                    'context' => $context,
                    'revision' => max(0, (int) (($result['state']['revision'] ?? 0))),
                    'state' => $state,
                );
            }
            if (empty($result['conflict'])) {
                return self::warm_rate_claim_failure($result, $attempt, $window, $next_at, $context, empty($record) ? 'create' : 'cas');
            }
            // Core verified a genuine changed row. Rebase only on a fresh
            // checked read, without recreating a row removed after this conflict.
            $requires_existing = true;
            usleep(1000);
        }
    }

    /**
     * Project the authoritative rate payload onto the legacy status shape.
     *
     * @param array<string,mixed> $state Legacy status payload.
     * @return array<string,mixed>
     */
    private static function overlay_warm_rate_on_cron_state(array $state)
    {
        $rate = self::get_warm_rate_state();
        $state['pagesPerMinute'] = (int) $rate['configuredLimit'];
        $state['backgroundRateWindowMinute'] = (int) $rate['windowMinute'];
        $state['backgroundRateWindowClaimedAt'] = (int) ($rate['claimedCount'] > 0 ? $rate['updatedAt'] : 0);
        $state['backgroundRateWindowLimit'] = (int) $rate['effectiveLimit'];
        $state['backgroundRateWindowClaimedCount'] = (int) $rate['claimedCount'];
        $state['warmRate'] = $rate;
        return $state;
    }
}
