<?php
/** Stop existing warm work without installing storage, resuming work or building status. */
if (!defined('ABSPATH')) { exit; }

function ultracache_lifecycle_existing_table($basename, callable $operation, array &$failures)
{
    global $wpdb;
    $table = $wpdb->prefix . $basename;
    return ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table, $operation) {
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_cleanup_storage_read_failed', $wpdb->last_error); }
        // Absence already satisfies shutdown. Never recreate a removed resource.
        return $existing === $table ? $operation($table) : true;
    }, $table, 'background-storage', $failures);
}

function ultracache_lifecycle_stop_warm_work($reason, array &$failures, array &$removed_urls)
{
    global $wpdb;
    ultracache_lifecycle_existing_table('ultracache_locks', static function ($table) use ($wpdb, $reason, &$failures) {
        foreach (array('warm_decision', 'warm_plan') as $kind) {
            $name = 'ultracache_state:' . $kind;
            ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table, $name, $kind, $reason) {
                // Destructive cleanup addresses these two owned names even
                // before the new coordination layout has been initialized.
                $row = $wpdb->get_row($wpdb->prepare('SELECT payload FROM %i WHERE lock_name=%s', $table, $name), ARRAY_A);
                if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_cleanup_intent_read_failed', $wpdb->last_error); }
                if (!$row) { return true; }
                $payload = json_decode((string) $row['payload'], true);
                if (!is_array($payload)) { $payload = array(); }
                $now = time();
                if ('warm_decision' === $kind) {
                    $payload['foregroundStatus'] = 'cancelled'; $payload['foregroundToken'] = '';
                    $payload['foregroundLeaseExpiresAt'] = 0; $payload['foregroundHeartbeatAt'] = $now;
                    $payload['foregroundCurrentUrl'] = ''; $payload['foregroundCurrentStage'] = '';
                    $payload['cronStatus'] = 'released'; $payload['cronToken'] = '';
                    $payload['cronLeaseExpiresAt'] = 0; $payload['cronHeartbeatAt'] = $now;
                    $payload['cronCurrentUrl'] = ''; $payload['cronCurrentStage'] = '';
                    $payload['decisionGeneration'] = (int) ($payload['decisionGeneration'] ?? 0) + 1;
                    $payload['lastDecisionReason'] = sanitize_key((string) $reason);
                } else {
                    if ('active' !== ($payload['status'] ?? '')) { return true; }
                    $payload['status'] = 'stopped'; $payload['updatedAt'] = $now; $payload['completedAt'] = $now;
                    $payload['lastMessage'] = 'Full-site warm plan stopped: ' . sanitize_text_field((string) $reason);
                }
                // The selected stop wins here. Increment the existing revision so
                // an already-running worker cannot commit an older plan/decision.
                $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET payload=%s, revision=revision+1, updated_at=%d WHERE lock_name=%s', $table, wp_json_encode($payload), $now, $name));
                return false === $updated ? new WP_Error('ultracache_cleanup_intent_write_failed', $wpdb->last_error) : true;
            }, $name, 'background-intent-stop', $failures);
        }
        return true;
    }, $failures);

    ultracache_lifecycle_existing_table('ultracache_cron_warm_queue', static function ($table) use ($wpdb, &$failures, &$removed_urls) {
        // Keep the existing ordinary-stop semantics: processing claims and
        // targeted/provider work remain stored; their execution owner is stopped.
        $where = $wpdb->prepare("status<>%s AND job_type NOT IN (%s,%s) AND NOT (job_type=%s AND source_context<>%s)", 'processing', 'varnish_invalidate', 'litespeed_invalidate', 'page_warm', '');
        ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $table, $where, &$removed_urls) {
            $removed_urls = (array) $wpdb->get_col($wpdb->prepare('SELECT url FROM %i WHERE ', $table) . $where);
            return '' !== (string) $wpdb->last_error ? new WP_Error('ultracache_cleanup_queue_read_failed', $wpdb->last_error) : true;
        }, $table, 'background-hint-inventory', $failures);
        // A failed auxiliary hint inventory cannot veto the selected DELETE.
        ultracache_lifecycle_cleanup_query($wpdb->prepare('DELETE FROM %i WHERE ', $table) . $where, $table, 'background-queue-delete', $failures);
        return true;
    }, $failures);

    ultracache_lifecycle_cleanup_attempt(static function () use ($wpdb, $reason) {
        $name = ULTRACACHE_CRON_WARM_STATE_KEY;
        $row = $wpdb->get_row($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $name), ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('ultracache_cleanup_cron_state_read_failed', $wpdb->last_error); }
        if (!$row) { return true; }
        $state = maybe_unserialize($row['option_value']);
        if (!is_array($state)) { $state = array(); }
        $state['active'] = false; $state['stopped'] = true; $state['completed'] = false;
        $state['stopReason'] = sanitize_key((string) $reason); $state['finishedAt'] = time(); $state['updatedAt'] = time();
        $state['lastMessage'] = 'Cron warm up stopped.'; $state['lastError'] = '';
        try {
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s', $wpdb->options, maybe_serialize($state), $name));
            return false === $updated ? new WP_Error('ultracache_cleanup_cron_state_write_failed', $wpdb->last_error) : true;
        } finally {
            foreach (array($name, 'alloptions', 'notoptions') as $key) { wp_cache_delete($key, 'options'); }
        }
    }, ULTRACACHE_CRON_WARM_STATE_KEY, 'background-cron-state-stop', $failures);
}
