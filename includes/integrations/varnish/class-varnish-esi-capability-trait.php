<?php
/**
 * End-to-end Varnish ESI capability verification for UltraCache.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Varnish_ESI_Capability_Trait
{
    private static $varnish_esi_commit_failed = false;
    private static $varnish_esi_probe_snapshot = null;
    private static $varnish_esi_commit_superseded = false;
    private static $varnish_esi_persist_error = '';
    private static $varnish_esi_warm_probe_attempted = false;

    /** Refresh old/missing evidence before a normal Warm renders its source. */
    public static function prepare_varnish_esi_for_warm($heartbeat = null)
    {
        $current = self::get_varnish_esi_capability_status();
        $connection = self::get_varnish_cli_settings();
        if (empty($connection['enabled']) || 'http' !== ($connection['mode'] ?? '') || empty($connection['key'])
            || empty($connection['servers']) || self::$varnish_esi_warm_probe_attempted
            || !in_array($current['status'] ?? '', array('not-tested', 'configuration-changed', 'state-write-failed'), true)) {
            return $current;
        }
        // The existing probe's snapshot/revocation CAS remains the authority.
        // A matching conclusive result is reused; incomplete observations retry
        // on a later Warm, rather than probing again for every URL in this run.
        self::$varnish_esi_warm_probe_attempted = true;
        try {
            $observed = self::run_varnish_esi_capability_probe($connection['timeout'] ?? 5,
                array('warm' => true, 'heartbeat' => $heartbeat));
            if (!empty($observed['ownershipLost'])) { return $observed; }
            self::set_varnish_esi_capability($observed);
            return self::get_varnish_esi_capability_status();
        } catch (Throwable $error) {
            self::set_varnish_esi_capability(self::varnish_probe_exception_result('esi', $error));
            return self::get_varnish_esi_capability_status();
        } finally { self::$varnish_esi_probe_snapshot = null; }
    }

    /** An incomplete observation changes history only, never capability permission. */
    private static function record_varnish_esi_observation_history(array $observation)
    {
        $unverified = $observation;
        $unverified['supported'] = $unverified['verified'] = $unverified['effective'] = false;
        $history = array(
            'lastProbeStatus' => 'observation-incomplete',
            'lastProbeMessage' => self::sanitize_varnish_string((string) ($observation['message'] ?? '')),
            'lastProbeTestedAt' => absint($observation['testedAt'] ?? time()),
            'lastProbeSteps' => is_array($observation['steps'] ?? null) ? $observation['steps'] : array(),
        );
        $mutation = ultracache_mutate_state_record(self::get_varnish_esi_capability_state_name(),
            static function ($payload) use ($history, $unverified) {
                $current = !empty($payload['capability']) && is_array($payload['capability']) ? $payload['capability'] : $unverified;
                // Merge only diagnostic fields into the latest CAS revision. A
                // concurrent revocation must never be replaced by an older proof.
                if ($history['lastProbeTestedAt'] >= (int) ($current['lastProbeTestedAt'] ?? 0)) {
                    $payload['capability'] = array_merge($current, $history);
                    $payload['updatedAt'] = time();
                }
                return $payload;
            }, 5, array());
        if (!empty($mutation['success'])) {
            $current = (array) ($mutation['state']['payload']['capability'] ?? array());
            $current['persistenceSuccess'] = true;
            return $current;
        }
        if ('storage_retired'===($mutation['reason']??'')) {
            return array('supported'=>false,'verified'=>false,'effective'=>false,'persistenceSuccess'=>false,'status'=>'storage-retired');
        }
        Ultra_Cache_Error_History::record('varnish', 'esi_probe_history_write_failed',
            self::maybe_translate('The incomplete ESI probe history could not be stored. The existing capability proof was not changed.'),
            array('stage' => 'esi_probe_history'), array(), 'varnish-esi-probe-history');
        $current = self::read_persisted_varnish_esi_capability();
        $current['persistenceSuccess'] = false;
        $current['diagnosticPersistenceFailed'] = true;
        return $current;
    }

    /** Fixed native resources hold only ownership and a failure-generation token. */
    private static function varnish_esi_fence_dir()
    {
        return ultracache_uploads_storage_dir('ultracache/varnish-state');
    }

    private static function varnish_esi_write_fence_paths()
    {
        $dir = self::varnish_esi_fence_dir();
        if ('' === $dir) { return array(); }
        $file = $dir . '/capability-fault';
        clearstatcache(true, $file);
        return file_exists($file) ? array($file) : array();
    }

    private static function varnish_esi_fence_token()
    {
        $paths = self::varnish_esi_write_fence_paths();
        if (!$paths) { return ''; }
        $token = ultracache_safe_file_get_contents($paths[0], 'esi_capability_fault');
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/D', $token)) {
            throw new RuntimeException('The native ESI capability failure signal could not be read.');
        }
        return $token;
    }

    private static function varnish_esi_fence_owner($mode)
    {
        $dir = self::varnish_esi_fence_dir();
        if ('' === $dir) { throw new RuntimeException('The ESI capability uploads path is unavailable.'); }
        if (!is_dir($dir) && !ultracache_safe_mkdir($dir, 0755, true, 'esi_capability_owner')) {
            throw new RuntimeException('The native ESI capability owner directory is unavailable.');
        }
        $handle = ultracache_filesystem_open_stream($dir . '/capability.lock', 'c+b', $cause);
        if (!is_resource($handle) && is_file($dir . '/capability.lock')) {
            $handle = ultracache_filesystem_open_stream($dir . '/capability.lock', 'rb', $cause);
        }
        if (!is_resource($handle) || !flock($handle, $mode)) {
            if (is_resource($handle)) { fclose($handle); }
            throw new RuntimeException('ESI capability ownership could not be acquired. ' . $cause);
        }
        return $handle;
    }

    /** Capture before network observation, not after a competing revocation. */
    private static function capture_varnish_esi_probe_snapshot()
    {
        $owner = null; $publication = null;
        try {
            $publication=self::acquire_varnish_esi_storage_owner();
            if (is_wp_error($publication)) { return array('success'=>false,'epoch'=>'','fault'=>false,'error'=>$publication->get_error_message()); }
            $owner = self::varnish_esi_fence_owner(LOCK_SH);
            $read = ultracache_get_state_record_checked(self::get_varnish_esi_capability_state_name(), false);
            return array('success' => !empty($read['success']),
                'epoch' => (string) ($read['state']['payload']['revocationEpoch'] ?? ''),
                'fault' => self::varnish_esi_fence_token(), 'error' => (string) ($read['error'] ?? ''));
        } catch (Throwable $error) {
            return array('success' => false, 'epoch' => '', 'fault' => false, 'error' => $error->getMessage());
        } finally {
            if (is_resource($owner)) { flock($owner, LOCK_UN); fclose($owner); }
            if (is_resource($publication)) { flock($publication,LOCK_UN);fclose($publication); }
        }
    }

    /** Reuse the existing page-publication mutex only for short state/file mutations. */
    private static function acquire_varnish_esi_storage_owner()
    {
        if (false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            return new WP_Error('ultracache_storage_retired','The ESI observation belongs to replaced storage.');
        }
        $engine=self::get_engine_instance();
        return $engine ? $engine->acquire_storage_publication_owner()
            : new WP_Error('ultracache_storage_publication_owner','Cache publication ownership is unavailable.');
    }

    private static function publish_varnish_esi_fault($token)
    {
        $file = self::varnish_esi_fence_dir() . '/capability-fault'; $stage = $file . '.stage';
        if (32 !== ultracache_safe_file_put_contents($stage, $token, LOCK_EX, 'esi_capability_fault')
            || !ultracache_safe_rename($stage, $file, 'esi_capability_fault')) {
            throw new RuntimeException('The native ESI capability failure signal could not be published.');
        }
    }

    private static function commit_varnish_esi_capability_state(array $capability, $fresh_proof = false)
    {
        $owner = null; $previous = ''; $published = false;
        try {
            $owner = self::varnish_esi_fence_owner(LOCK_EX);
            $previous = self::varnish_esi_fence_token();
            // Every SQL attempt has a fixed-size pending signal. Process death
            // after publication cannot silently restore a prior positive proof.
            self::publish_varnish_esi_fault(bin2hex(random_bytes(16))); $published = true;
            $capability['persistenceSuccess'] = true;
            if (!self::persist_varnish_esi_capability_state($capability)) {
                if (!self::$varnish_esi_commit_superseded) {
                    throw new RuntimeException(self::$varnish_esi_persist_error ?: 'The ESI capability SQL mutation failed.');
                }
                // An obsolete probe is not a new storage failure. Restore only
                // the earlier signal while still owning all commit transitions.
                if ('' === $previous) {
                    if (!ultracache_safe_unlink(self::varnish_esi_fence_dir() . '/capability-fault', 'esi_capability_superseded')) {
                        throw new RuntimeException('The superseded ESI pending signal could not be retired.');
                    }
                } else { self::publish_varnish_esi_fault($previous); }
                $capability['persistenceSuccess'] = false; $capability['probeSuperseded'] = true;
                $capability['supported'] = $capability['verified'] = $capability['effective'] = false;
                $capability['status'] = 'probe-superseded';
                return $capability;
            }
            $snapshot = self::$varnish_esi_probe_snapshot;
            $reconcile = $fresh_proof && !empty($snapshot['success']) && $snapshot['fault'] === $previous;
            if ('' === $previous || $reconcile) {
                if (!ultracache_safe_unlink(self::varnish_esi_fence_dir() . '/capability-fault', 'esi_capability_fault_complete')) {
                    throw new RuntimeException('The completed ESI capability failure signal could not be retired.');
                }
            } else { self::publish_varnish_esi_fault($previous); }
            self::$varnish_esi_commit_failed = false;
            $capability['pendingWriteFence'] = !empty(self::varnish_esi_write_fence_paths());
            return $capability;
        } catch (Throwable $error) {
            self::$varnish_esi_commit_failed = true;
            $capability['persistenceSuccess'] = false;
            $capability['durableFailureGuard'] = $published || !empty(self::varnish_esi_write_fence_paths());
            $capability['supported'] = $capability['verified'] = $capability['effective'] = false;
            $capability['privateTransportVerified'] = false;
            $capability['status'] = 'state-write-failed';
            $capability['message'] = self::maybe_translate('ESI capability could not be persisted. Runtime ESI is disabled until a fresh proof is successfully saved.');
            if (!$capability['durableFailureGuard']) {
                // If the native signal itself is unavailable, still revoke in
                // working SQL. Never leave a reusable positive merely because
                // an uploads permission/rename failure preceded the SQL attempt.
                foreach (self::varnish_private_esi_proof_fields() as $field) { $capability[$field] = false; }
                try { $capability['durableRevocation'] = self::persist_varnish_esi_capability_state($capability); }
                catch (Throwable $sql_error) {
                    $capability['durableRevocation'] = false;
                    self::$varnish_esi_persist_error = $sql_error->getMessage();
                }
            }
            Ultra_Cache_Error_History::record('varnish', 'esi_capability_write_failed', $error->getMessage(), array('stage' => 'esi_capability_commit'));
            return $capability;
        } finally { if (is_resource($owner)) { flock($owner, LOCK_UN); fclose($owner); } }
    }

    private static function varnish_private_esi_proof_fields()
    {
        return array('privateTransportVerified', 'privateSessionIsolationVerified', 'privateParentCacheVerified',
            'privateFragmentNoStoreVerified', 'privateOnerrorVerified', 'woocommerceTransportVerified',
            'extendedCookieTransportDeclared', 'adaptiveNonceIdentityDeclared', 'deliveryContinuationDeclared', 'requestSnapshotDeclared', 'privateCacheDeclared', 'privateDocumentDeclared', 'deliveryOutcomeDeclared', 'cookieDeliveryDeclared');
    }
    /**
     * Return the independent frontend timeout used by end-to-end ESI probes.
     *
     * Follow the administrator's PHP execution limit for frontend composition.
     * Zero remains unlimited through the existing HTTP execution wrapper. The
     * separate admin socket timeout does not limit origin/fragment rendering.
     *
     * @return int
     */
    private static function get_varnish_esi_probe_timeout_seconds()
    {
        return function_exists('ultracache_get_php_max_execution_time_seconds')
            ? ultracache_get_php_max_execution_time_seconds()
            : max(0, (int) ini_get('max_execution_time'));
    }

    /**
     * Return the UltraCache-owned state record for ESI capability evidence.
     *
     * @return string
     */
    private static function get_varnish_esi_capability_state_name()
    {
        return 'ultracache_state:varnish.esi_capability';
    }

    /** Canonical evidence is SQL-only; no earlier option or file is imported. */
    private static function read_persisted_varnish_esi_capability()
    {
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) { return array(); }
        $record = ultracache_get_state_record_read_only(self::get_varnish_esi_capability_state_name());
        $capability = $record['payload']['capability'] ?? array();
        return is_array($capability) ? self::sanitize_varnish_result($capability) : array();
    }

    /**
     * Persist the ESI capability in the existing UltraCache state table.
     *
     * @param array $capability Sanitized capability payload.
     * @return bool
     */
    private static function persist_varnish_esi_capability_state(array $capability)
    {
        self::$varnish_esi_commit_superseded = false; self::$varnish_esi_persist_error = '';
        $snapshot = self::$varnish_esi_probe_snapshot;
        $positive = !empty($capability['supported']) && !empty($capability['verified']);
        if ($positive && empty($snapshot['success'])) {
            self::$varnish_esi_persist_error = (string) ($snapshot['error'] ?? 'The ESI proof baseline could not be read.');
            return false;
        }
        $epoch = bin2hex(random_bytes(16));
        $fields = array_merge(array('supported', 'verified'), self::varnish_private_esi_proof_fields());
        $mutation = ultracache_mutate_state_record(self::get_varnish_esi_capability_state_name(),
            static function ($payload) use ($capability, $snapshot, $positive, $epoch, $fields) {
                $previous_epoch = (string) ($payload['revocationEpoch'] ?? '');
                if ($positive && $previous_epoch !== (string) ($snapshot['epoch'] ?? '')) {
                    self::$varnish_esi_commit_superseded = true; return null;
                }
                $revoked = !$positive || !empty($capability['privateObservationFailed']) || !empty($capability['publicObservationFailed']);
                foreach ($fields as $field) {
                    if (!empty($payload['capability'][$field]) && empty($capability[$field])) { $revoked = true; }
                }
                return array('schemaVersion' => 1, 'updatedAt' => time(), 'capability' => $capability,
                    'revocationEpoch' => $revoked ? $epoch : $previous_epoch);
            }, 5, array());
        self::$varnish_esi_persist_error = (string) ($mutation['error'] ?? $mutation['reason'] ?? '');
        if ('storage_retired'===($mutation['reason']??'')) { self::$varnish_esi_commit_superseded=true; }
        return !empty($mutation['success']);
    }

    /**
     * Return an unverified ESI capability payload.
     *
     * @param string $status  Stable status code.
     * @param string $message Human-readable message.
     * @param int    $tested_at Optional test timestamp.
     * @return array
     */
    private static function get_unverified_varnish_esi_capability($status, $message, $tested_at = 0)
    {
        $settings = self::get_dashboard_settings();
        $configured = self::is_varnish_runtime_enabled($settings);

        return array(
            'supported' => false,
            'verified' => false,
            'configured' => $configured,
            'effective' => false,
            'tested' => $tested_at > 0,
            'status' => sanitize_key((string) $status),
            'message' => self::sanitize_varnish_string((string) $message),
            'testedAt' => max(0, (int) $tested_at),
            'identityVerified' => false,
            'gzipVerified' => false,
            'brotliClientVerified' => false,
            'compositionVerified' => false,
            'hitVerified' => false,
            'fragmentCacheVerified' => false,
            'privateTransportVerified' => false,
            'privateSessionIsolationVerified' => false,
            'privateParentCacheVerified' => false,
            'privateFragmentNoStoreVerified' => false,
            'privateOnerrorVerified' => false,
            'woocommerceTransportVerified' => false,
            'extendedCookieTransportDeclared' => false,
            'adaptiveNonceIdentityDeclared' => false,
            'deliveryContinuationDeclared' => false,
            'requestSnapshotDeclared' => false,
            'privateCacheDeclared' => false,
            'privateDocumentDeclared' => false,
            'deliveryOutcomeDeclared' => false,
            'cookieDeliveryDeclared' => false,
            'woocommerceAdapterAvailable' => class_exists('WooCommerce') || defined('WC_VERSION'),
            'rawMarkupBlocked' => false,
            'fallbackRemoved' => false,
            'steps' => array(),
        );
    }

    /**
     * Persist one complete ESI capability result.
     *
     * @param array $capability Capability result.
     * @return array
     */
    protected static function set_varnish_esi_capability(array $capability)
    {
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return array('supported' => false, 'verified' => false, 'effective' => false,
                'persistenceSuccess' => false, 'status' => 'uninstall-in-progress');
        }
        $publication=self::acquire_varnish_esi_storage_owner();
        if (is_wp_error($publication)) {
            $retired='ultracache_storage_retired'===$publication->get_error_code();
            if (!$retired) { Ultra_Cache_Error_History::record('varnish','esi_capability_write_failed',$publication->get_error_message(),array('stage'=>'esi_storage_owner')); }
            return array('supported'=>false,'verified'=>false,'effective'=>false,'persistenceSuccess'=>false,
                'status'=>$retired?'storage-retired':'state-write-failed');
        }
        try {
            if (null === self::$varnish_esi_probe_snapshot) { self::$varnish_esi_probe_snapshot = self::capture_varnish_esi_probe_snapshot(); }
            return self::store_varnish_esi_capability_result($capability);
        } finally {
            self::$varnish_esi_probe_snapshot = null;
            if (is_resource($publication)) { flock($publication,LOCK_UN);fclose($publication); }
        }
    }

    private static function store_varnish_esi_capability_result(array $capability)
    {
        $capability['testedAt'] = max(0, (int) ($capability['testedAt'] ?? time()));
        $capability = self::sanitize_varnish_result($capability);
        if (!is_array($capability)) {
            $capability = array();
        }
        $capability = self::bind_varnish_capability_contracts($capability, array('esi'));
        $capability['proofExpiresAt'] = 0;
        unset($capability['proofExpired']);

        if ('observation-incomplete' === sanitize_key((string) ($capability['status'] ?? ''))
            && empty($capability['privateObservationFailed']) && empty($capability['publicObservationFailed'])) {
            return self::record_varnish_esi_observation_history($capability);
        }

        // A conclusive private failure must revoke private permission even if
        // the public observation was incomplete. Preserve the matching public
        // proof and commit the actual private revocation through the normal path.
        if ('observation-incomplete' === sanitize_key((string) ($capability['status'] ?? ''))
            && !empty($capability['privateObservationFailed']) && empty($capability['publicObservationFailed'])) {
            $current = self::read_persisted_varnish_esi_capability();
            if (!empty($current['supported'])
                && !empty($current['verified'])
                && self::varnish_capability_contracts_match($current, array('esi'))) {
                $current['proofExpiresAt'] = 0;
                $current['lastProbeStatus'] = 'observation-incomplete';
                $current['lastProbeMessage'] = self::sanitize_varnish_string((string) ($capability['message'] ?? ''));
                $current['lastProbeTestedAt'] = absint($capability['testedAt'] ?? time());
                $current['lastProbeSteps'] = is_array($capability['steps'] ?? null) ? $capability['steps'] : array();
                if (!empty($capability['privateObservationFailed'])) {
                    foreach (self::varnish_private_esi_proof_fields() as $field) { $current[$field] = false; }
                }
                $current = self::sanitize_varnish_result($current);
                return self::commit_varnish_esi_capability_state($current, false);
            }
        }

        if (!empty($capability['supported']) && !empty($capability['privateObservationIncomplete'])
            && empty($capability['privateObservationFailed'])) {
            $current = self::read_persisted_varnish_esi_capability();
            if (!empty($current['supported']) && !empty($current['verified']) && !empty($current['privateTransportVerified'])
                && self::varnish_capability_contracts_match($current, array('esi'))) {
                foreach (self::varnish_private_esi_proof_fields() as $field) { $capability[$field] = !empty($current[$field]); }
                $capability['privateProofTestedAt'] = (int) ($current['privateProofTestedAt'] ?? $current['testedAt'] ?? 0);
                $capability['status'] = 'working-private-observation-incomplete';
            }
        }
        return self::commit_varnish_esi_capability_state($capability,
            !empty($capability['supported']) && !empty($capability['verified'])
            && empty($capability['publicObservationIncomplete']) && empty($capability['privateObservationIncomplete']));
    }

    /**
     * Read the current ESI capability and bind it to the current configuration.
     *
     * @return array
     */
    public static function get_varnish_esi_capability_status()
    {
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return array('supported' => false, 'verified' => false, 'effective' => false, 'status' => 'uninstall-in-progress');
        }
        $settings = self::get_dashboard_settings();
        $configured = self::is_varnish_runtime_enabled($settings);
        if ($configured && (self::$varnish_esi_commit_failed || self::varnish_esi_write_fence_paths())) {
            return self::get_unverified_varnish_esi_capability('state-write-failed',
                self::maybe_translate('A pending or failed ESI capability write requires a fresh, successfully persisted proof.'));
        }
        $value = self::read_persisted_varnish_esi_capability();

        if (!is_array($value) || empty($value)) {
            $capability = self::get_unverified_varnish_esi_capability(
                'not-tested',
                self::maybe_translate('The next HTML Warm or Redetect Varnish Capabilities verifies end-to-end ESI processing.')
            );
            $capability['configured'] = $configured;
            return $capability;
        }

        if (!self::varnish_capability_contracts_match($value, array('esi'))) {
            $capability = self::get_unverified_varnish_esi_capability(
                'configuration-changed',
                self::maybe_translate('The ESI capability contract changed. The next HTML Warm or Redetect Varnish Capabilities renews its proof.'),
                (int) ($value['testedAt'] ?? 0)
            );
            $capability['configurationChanged'] = true;
            $capability['previousTestedAt'] = max(0, (int) ($value['testedAt'] ?? 0));
            $capability['configured'] = $configured;
            return $capability;
        }

        $tested_at = max(0, (int) ($value['testedAt'] ?? 0));

        $value['configured'] = $configured;
        $value['proofExpiresAt'] = 0;
        unset($value['proofExpired']);
        $value['woocommerceAdapterAvailable'] = class_exists('WooCommerce') || defined('WC_VERSION');
        $value['supported'] = !empty($value['supported']) && !empty($value['verified']);
        $value['effective'] = $configured && !empty($value['supported']);
        if (!$configured) {
            $value['effective'] = false;
            if (!empty($value['supported'])) {
                $value['message'] = self::maybe_translate('ESI proof is stored, but no active Varnish connection is configured. Registered fragments render inline fallback HTML.');
            }
        }

        return $value;
    }

    /**
     * Whether public ESI markup may be emitted for normal frontend pages.
     *
     * @return bool
     */
    public static function is_varnish_esi_capability_verified()
    {
        $capability = self::get_varnish_esi_capability_status();
        return !empty($capability['effective']);
    }

    /**
     * Whether verified private/session ESI transport may be emitted.
     *
     * @return bool
     */
    public static function is_varnish_private_esi_capability_verified()
    {
        $capability = self::get_varnish_esi_capability_status();
        return !empty($capability['effective'])
            && !empty($capability['privateTransportVerified'])
            && !empty($capability['privateSessionIsolationVerified'])
            && !empty($capability['privateParentCacheVerified'])
            && !empty($capability['privateFragmentNoStoreVerified'])
            && !empty($capability['privateOnerrorVerified']);
    }

    /**
     * Whether private ESI onerror=continue behavior was verified.
     *
     * @return bool
     */
    public static function is_varnish_private_esi_onerror_verified()
    {
        $capability = self::get_varnish_esi_capability_status();
        return !empty($capability['effective'])
            && !empty($capability['privateTransportVerified'])
            && !empty($capability['privateOnerrorVerified']);
    }


    /**
     * Whether the WooCommerce classic mini-cart cookie transport was verified.
     *
     * @return bool
     */
    public static function is_varnish_woocommerce_esi_capability_verified()
    {
        $capability = self::get_varnish_esi_capability_status();
        return !empty($capability['effective'])
            && !empty($capability['privateTransportVerified'])
            && !empty($capability['privateSessionIsolationVerified'])
            && !empty($capability['privateParentCacheVerified'])
            && !empty($capability['privateFragmentNoStoreVerified'])
            && !empty($capability['privateOnerrorVerified'])
            && !empty($capability['woocommerceAdapterAvailable'])
            && !empty($capability['woocommerceTransportVerified']);
    }

    /**
     * Create a short-lived signed token for an ESI capability probe endpoint.
     *
     * @param string $kind  parent or fragment.
     * @param string $nonce Probe nonce.
     * @param int    $expires Expiration timestamp.
     * @return string
     */
    protected static function create_varnish_esi_probe_token($kind, $nonce, $expires)
    {
        $kind = sanitize_key((string) $kind);
        if (!in_array($kind, array('parent', 'fragment', 'private-parent', 'private-fragment'), true)) {
            return '';
        }
        $nonce = strtolower(preg_replace('/[^a-f0-9]/', '', (string) $nonce));
        $expires = max(time() + 30, min(time() + 600, (int) $expires));
        if (32 !== strlen($nonce)) {
            return '';
        }

        $payload = array(
            'v' => 1,
            'kind' => $kind,
            'nonce' => $nonce,
            'exp' => $expires,
            'blog' => function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0,
        );
        $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || '' === $json) {
            return '';
        }

        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = ultracache_internal_sign('varnish-esi-probe', $encoded);
        return $encoded . '.' . $signature;
    }

    /**
     * Decode and verify a short-lived ESI capability probe token.
     *
     * @param string $token Signed token.
     * @param string $expected_kind Expected endpoint kind.
     * @return array|WP_Error
     */
    protected static function decode_varnish_esi_probe_token($token, $expected_kind)
    {
        $token = trim((string) $token);
        $expected_kind = sanitize_key((string) $expected_kind);
        if (!in_array($expected_kind, array('parent', 'fragment', 'private-parent', 'private-fragment'), true)) {
            return new WP_Error('ultracache_esi_probe_kind_invalid', __('The ESI probe kind is invalid.', 'ultracache'));
        }
        if ('' === $token || strlen($token) > 2048 || 1 !== preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/', $token, $matches)) {
            return new WP_Error('ultracache_esi_probe_token_invalid', __('The ESI probe token is invalid.', 'ultracache'));
        }

        $encoded = (string) $matches[1];
        if (!ultracache_internal_verify('varnish-esi-probe', $encoded, (string) $matches[2])) {
            return new WP_Error('ultracache_esi_probe_signature_invalid', __('The ESI probe signature is invalid.', 'ultracache'));
        }

        $base64 = strtr($encoded, '-_', '+/');
        $padding = strlen($base64) % 4;
        if ($padding > 0) {
            $base64 .= str_repeat('=', 4 - $padding);
        }
        $json = base64_decode($base64, true);
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($payload)
            || 1 !== (int) ($payload['v'] ?? 0)
            || $expected_kind !== (string) ($payload['kind'] ?? '')
            || (int) ($payload['exp'] ?? 0) < time()
            || (int) ($payload['exp'] ?? 0) > time() + 600
            || (function_exists('get_current_blog_id') && (int) ($payload['blog'] ?? -1) !== (int) get_current_blog_id())
            || 1 !== preg_match('/^[a-f0-9]{32}$/', (string) ($payload['nonce'] ?? ''))
        ) {
            return new WP_Error('ultracache_esi_probe_payload_invalid', __('The ESI probe payload is invalid or expired.', 'ultracache'));
        }

        return $payload;
    }

    /**
     * Build one signed same-origin probe URL.
     *
     * @param string $kind  parent or fragment.
     * @param string $nonce Probe nonce.
     * @return string
     */
    protected static function get_varnish_esi_probe_url($kind, $nonce)
    {
        $token = self::create_varnish_esi_probe_token($kind, $nonce, time() + 300);
        if ('' === $token) {
            return '';
        }

        $query_keys = array(
            'parent' => 'ultracache_esi_probe',
            'fragment' => 'ultracache_esi_probe_fragment',
            'private-parent' => 'ultracache_esi_probe_private',
            'private-fragment' => 'ultracache_esi_probe_private_fragment',
        );
        $query_key = $query_keys[$kind] ?? '';
        if ('' === $query_key) {
            return '';
        }

        $args = array($query_key => $token);
        if (0 === strpos($kind, 'private-')) {
            $args['esi_scope'] = 'private';
        }
        return esc_url_raw(add_query_arg($args, home_url('/')));
    }

    /**
     * Decode a compressed probe response when the HTTP transport did not.
     *
     * @param string $body     Raw body.
     * @param string $encoding Content-Encoding header.
     * @return array{body:string,inspectable:bool,decodeStatus:string}
     */
    private static function decode_varnish_esi_probe_body($body, $encoding)
    {
        $body = (string) $body;
        $encoding = strtolower(trim((string) $encoding));
        if ('' === $encoding || 'identity' === $encoding) {
            return array('body' => $body, 'inspectable' => true, 'decodeStatus' => 'identity');
        }

        if ('gzip' === $encoding) {
            if (false !== strpos($body, 'ULTRACACHE_ESI_')) {
                return array('body' => $body, 'inspectable' => true, 'decodeStatus' => 'transport-decoded-gzip');
            }
            if (function_exists('gzdecode')) {
                $decoded = @gzdecode($body);
                if (is_string($decoded)) {
                    return array('body' => $decoded, 'inspectable' => true, 'decodeStatus' => 'decoded-gzip');
                }
            }
            return array('body' => $body, 'inspectable' => false, 'decodeStatus' => 'gzip-decode-failed');
        }

        if ('br' === $encoding) {
            if (false !== strpos($body, 'ULTRACACHE_ESI_')) {
                return array('body' => $body, 'inspectable' => true, 'decodeStatus' => 'transport-decoded-brotli');
            }
            if (function_exists('brotli_uncompress')) {
                $decoded = @brotli_uncompress($body);
                if (is_string($decoded)) {
                    return array('body' => $decoded, 'inspectable' => true, 'decodeStatus' => 'decoded-brotli');
                }
            }
            return array('body' => $body, 'inspectable' => false, 'decodeStatus' => 'brotli-decoder-unavailable');
        }

        return array('body' => $body, 'inspectable' => false, 'decodeStatus' => 'unsupported-content-encoding');
    }

    /**
     * Run one public ESI probe request and classify the composed response.
     *
     * @param string $url      Probe parent URL.
     * @param string $step     Diagnostic step key.
     * @param int    $timeout  Request timeout.
     * @param string $encoding Accept-Encoding value.
     * @param string $nonce    Probe nonce.
     * @return array
     */
    private static function run_varnish_esi_probe_request($url, $step, $timeout, $encoding, $nonce)
    {
        $started = microtime(true);
        $response = ultracache_safe_loopback_remote_request($url, array(
            'method' => 'GET',
            'timeout' => self::get_varnish_esi_probe_timeout_seconds(),
            'redirection' => 0,
            'headers' => array(
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                'Accept-Encoding' => (string) $encoding,
            ),
            'cookies' => array(),
            'decompress' => true,
        ), 'varnish_esi_' . sanitize_key((string) $step));
        $duration_ms = (int) round((microtime(true) - $started) * 1000);

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'step' => sanitize_key((string) $step),
                'status' => 'ERROR',
                'httpCode' => 0,
                'durationMs' => $duration_ms,
                'message' => self::sanitize_varnish_string($response->get_error_message()),
                'compositionVerified' => false,
                'fragmentRendered' => false,
                'fallbackRemoved' => false,
                'rawMarkupBlocked' => false,
                'inspectable' => false,
                'headers' => array(),
            );
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        $headers = array(
            'age' => self::get_varnish_response_header($response, 'age'),
            'via' => self::get_varnish_response_header($response, 'via'),
            'server' => self::get_varnish_response_header($response, 'server'),
            'xVarnish' => self::get_varnish_response_header($response, 'x-varnish'),
            'xVarnishCache' => self::get_varnish_response_header($response, 'x-varnish-cache'),
            'xCache' => self::get_varnish_response_header($response, 'x-cache'),
            'xCacheStatus' => self::get_varnish_response_header($response, 'x-cache-status'),
            'xProxyCache' => self::get_varnish_response_header($response, 'x-proxy-cache'),
            'contentEncoding' => self::get_varnish_response_header($response, 'content-encoding'),
            'contentType' => self::get_varnish_response_header($response, 'content-type'),
        );
        $classification = self::classify_varnish_response($headers, $response_code);
        $decoded = self::decode_varnish_esi_probe_body(
            (string) wp_remote_retrieve_body($response),
            (string) $headers['contentEncoding']
        );
        $body = (string) $decoded['body'];
        $parent_marker = 'ULTRACACHE_ESI_PARENT_' . $nonce;
        $fragment_marker = 'ULTRACACHE_ESI_FRAGMENT_' . $nonce;
        $fallback_marker = 'ULTRACACHE_ESI_FALLBACK_' . $nonce;
        $fragment_render_token = '';
        if (1 === preg_match('/ULTRACACHE_ESI_RENDER_([a-f0-9]{16})/', $body, $render_matches)) {
            $fragment_render_token = (string) $render_matches[1];
        }
        $fragment_rendered = false !== strpos($body, $fragment_marker);
        $parent_rendered = false !== strpos($body, $parent_marker);
        $fallback_removed = false === strpos($body, $fallback_marker);
        $attribute = array();
        preg_match("~data-ultracache-esi-attribute='([^']*)'~", $body, $attribute);
        $attribute_composed = isset($attribute[1]) && false !== strpos($attribute[1], $fragment_marker)
            && false === stripos($attribute[1], '<esi:include');
        // Attribute support is independent of ordinary element composition.
        // An older parser may still serve all existing ESI fragments correctly.
        $ordinary_body = isset($attribute[0]) ? str_replace($attribute[0], '', $body) : $body;
        $raw_markup_blocked = false === stripos($ordinary_body, '<esi:include') && false === stripos($ordinary_body, '<esi:remove');
        $inspectable = !empty($decoded['inspectable']);
        $composition_verified = $inspectable && $parent_rendered && $fragment_rendered && $fallback_removed && $raw_markup_blocked;

        return array(
            'success' => $response_code >= 200 && $response_code < 300 && $inspectable,
            'step' => sanitize_key((string) $step),
            'status' => (string) $classification['status'],
            'httpCode' => $response_code,
            'durationMs' => $duration_ms,
            'varnishDetected' => !empty($classification['varnishDetected']),
            'confidence' => (string) $classification['confidence'],
            'evidence' => (string) $classification['evidence'],
            'message' => self::sanitize_varnish_string('HTTP ' . $response_code . ' · ' . (string) $decoded['decodeStatus']),
            'compositionVerified' => $composition_verified,
            'parentRendered' => $parent_rendered,
            'fragmentRendered' => $fragment_rendered,
            'fragmentRenderToken' => $fragment_render_token,
            'attributeCompositionVerified' => $attribute_composed,
            'fallbackRemoved' => $fallback_removed,
            'rawMarkupBlocked' => $raw_markup_blocked,
            'inspectable' => $inspectable,
            'decodeStatus' => (string) $decoded['decodeStatus'],
            'bodyBytes' => strlen($body),
            'bodySha256' => '' !== $body ? hash('sha256', $body) : '',
            'headers' => $headers,
        );
    }

    /**
     * Run one private/session ESI probe request.
     *
     * @param string $url      Probe parent URL.
     * @param string $step     Diagnostic step key.
     * @param int    $timeout  Request timeout.
     * @param string $session  Probe session identifier.
     * @param string $nonce    Probe nonce.
     * @return array
     */
    private static function run_varnish_private_esi_probe_request($url, $step, $timeout, $session, $nonce)
    {
        $started = microtime(true);
        $woocommerce_hash = substr(hash('sha256', (string) $nonce . '|' . (string) $session . '|woocommerce'), 0, 16);
        $cookie_header = 'ultracache_esi_optin=1'
            . '; esi_session=' . sanitize_key((string) $session)
            . '; woocommerce_items_in_cart=1'
            . '; woocommerce_cart_hash=' . $woocommerce_hash
            . '; wp_woocommerce_session_probe=' . sanitize_key((string) $session);
        $response = ultracache_safe_loopback_remote_request($url, array(
            'method' => 'GET',
            'timeout' => self::get_varnish_esi_probe_timeout_seconds(),
            'redirection' => 0,
            'headers' => array(
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                'Accept-Encoding' => 'gzip',
                'Cookie' => $cookie_header,
            ),
            'decompress' => true,
        ), 'varnish_esi_private_' . sanitize_key((string) $step));
        $duration_ms = (int) round((microtime(true) - $started) * 1000);

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'step' => sanitize_key((string) $step),
                'status' => 'ERROR',
                'httpCode' => 0,
                'durationMs' => $duration_ms,
                'message' => self::sanitize_varnish_string($response->get_error_message()),
                'compositionVerified' => false,
                'sessionVerified' => false,
                'onerrorVerified' => false,
                'inspectable' => false,
                'headers' => array(),
            );
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        $headers = array(
            'age' => self::get_varnish_response_header($response, 'age'),
            'via' => self::get_varnish_response_header($response, 'via'),
            'server' => self::get_varnish_response_header($response, 'server'),
            'xVarnish' => self::get_varnish_response_header($response, 'x-varnish'),
            'xCache' => self::get_varnish_response_header($response, 'x-cache'),
            'contentEncoding' => self::get_varnish_response_header($response, 'content-encoding'),
            'contentType' => self::get_varnish_response_header($response, 'content-type'),
        );
        $classification = self::classify_varnish_response($headers, $response_code);
        $decoded = self::decode_varnish_esi_probe_body(
            (string) wp_remote_retrieve_body($response),
            (string) $headers['contentEncoding']
        );
        $body = (string) $decoded['body'];
        $parent_marker = 'ULTRACACHE_ESI_PRIVATE_PARENT_' . $nonce;
        $fragment_marker = 'ULTRACACHE_ESI_PRIVATE_FRAGMENT_' . $nonce;
        $session_marker = 'ULTRACACHE_ESI_PRIVATE_SESSION_' . sanitize_key((string) $session);
        $fallback_marker = 'ULTRACACHE_ESI_PRIVATE_FALLBACK_' . $nonce;
        $tail_marker = 'ULTRACACHE_ESI_PRIVATE_TAIL_' . $nonce;
        $woocommerce_items_marker = 'ULTRACACHE_ESI_WOO_ITEMS_1';
        $woocommerce_hash_marker = 'ULTRACACHE_ESI_WOO_HASH_' . $woocommerce_hash;
        $woocommerce_session_marker = 'ULTRACACHE_ESI_WOO_SESSION_' . sanitize_key((string) $session);
        $parent_render_token = '';
        $fragment_render_token = '';
        if (1 === preg_match('/ULTRACACHE_ESI_PRIVATE_PARENT_RENDER_([a-f0-9]{16})/', $body, $matches)) {
            $parent_render_token = (string) $matches[1];
        }
        if (1 === preg_match('/ULTRACACHE_ESI_PRIVATE_RENDER_([a-f0-9]{16})/', $body, $matches)) {
            $fragment_render_token = (string) $matches[1];
        }

        $inspectable = !empty($decoded['inspectable']);
        $parent_rendered = false !== strpos($body, $parent_marker);
        $fragment_rendered = false !== strpos($body, $fragment_marker);
        $session_verified = false !== strpos($body, $session_marker);
        $fallback_removed = false === strpos($body, $fallback_marker);
        $raw_markup_blocked = false === stripos($body, '<esi:include') && false === stripos($body, '<esi:remove');
        $onerror_verified = false !== strpos($body, $tail_marker);
        $woocommerce_transport_verified = false !== strpos($body, $woocommerce_items_marker)
            && false !== strpos($body, $woocommerce_hash_marker)
            && false !== strpos($body, $woocommerce_session_marker);
        // This declaration comes from the actual composed child, whose VCL
        // strips external copies of the backend-owned transport version.
        $extended_cookie_transport = false !== strpos($body, 'ULTRACACHE_ESI_COOKIE_TRANSPORT_V2');
        $adaptive_nonce_identity = false !== strpos($body, 'ULTRACACHE_ESI_ADAPTIVE_NONCE_V1');
        $delivery_continuation = false !== strpos($body, 'ULTRACACHE_ESI_DELIVERY_CONTINUATION_V1');
        $request_snapshot = false !== strpos($body, 'ULTRACACHE_ESI_REQUEST_SNAPSHOT_V1');
        $private_cache = false !== strpos($body, 'ULTRACACHE_ESI_PRIVATE_CACHE_V1');
        $private_document = false !== strpos($body, 'ULTRACACHE_ESI_PRIVATE_DOCUMENT_V1');
        $delivery_outcome = false !== strpos($body, 'ULTRACACHE_ESI_DELIVERY_OUTCOME_V1');
        $cookie_delivery = false !== strpos($body, 'ULTRACACHE_COOKIE_DELIVERY_V1');
        $composition_verified = $inspectable
            && $parent_rendered
            && $fragment_rendered
            && $session_verified
            && $fallback_removed
            && $raw_markup_blocked
            && $onerror_verified;

        return array(
            'success' => $response_code >= 200 && $response_code < 300 && $inspectable,
            'step' => sanitize_key((string) $step),
            'status' => (string) $classification['status'],
            'httpCode' => $response_code,
            'durationMs' => $duration_ms,
            'varnishDetected' => !empty($classification['varnishDetected']),
            'message' => self::sanitize_varnish_string('HTTP ' . $response_code . ' · ' . (string) $decoded['decodeStatus']),
            'compositionVerified' => $composition_verified,
            'parentRendered' => $parent_rendered,
            'fragmentRendered' => $fragment_rendered,
            'sessionVerified' => $session_verified,
            'onerrorVerified' => $onerror_verified,
            'woocommerceTransportVerified' => $woocommerce_transport_verified,
            'extendedCookieTransportDeclared' => $extended_cookie_transport,
            'adaptiveNonceIdentityDeclared' => $adaptive_nonce_identity,
            'deliveryContinuationDeclared' => $delivery_continuation,
            'requestSnapshotDeclared' => $request_snapshot,
            'privateCacheDeclared' => $private_cache,
            'privateDocumentDeclared' => $private_document,
            'deliveryOutcomeDeclared' => $delivery_outcome,
            'cookieDeliveryDeclared' => $cookie_delivery,
            'parentRenderToken' => $parent_render_token,
            'fragmentRenderToken' => $fragment_render_token,
            'fallbackRemoved' => $fallback_removed,
            'rawMarkupBlocked' => $raw_markup_blocked,
            'inspectable' => $inspectable,
            'decodeStatus' => (string) $decoded['decodeStatus'],
            'bodyBytes' => strlen($body),
            'bodySha256' => '' !== $body ? hash('sha256', $body) : '',
            'headers' => $headers,
        );
    }

    /**
     * Retry one ESI observation only when the frontend request did not produce
     * an HTTP response. A delivered probe parent with incomplete composition is
     * conclusive behavior evidence. An error or unrelated page is inconclusive.
     *
     * @param callable $request      Zero-argument request callback.
     * @param int      $max_attempts Maximum transport attempts.
     * @return array<string,mixed>
     */
    private static function run_varnish_esi_transport_observation(callable $request, $max_attempts = 3)
    {
        $max_attempts = max(1, min(3, absint($max_attempts)));
        $attempts = array();
        $result = array();
        for ($attempt = 0; $attempt < $max_attempts; $attempt++) {
            $result = $request();
            if (!is_array($result)) {
                $result = array();
            }
            $attempts[] = $result;
            if (!empty($result['success']) || absint($result['httpCode'] ?? 0) > 0) {
                break;
            }
            if ($attempt + 1 < $max_attempts) {
                usleep(200000);
            }
        }
        $result['transportAttempts'] = $attempts;
        $result['transportAttemptCount'] = count($attempts);
        $result['transportIncomplete'] = empty($result['success'])
            && 0 === absint($result['httpCode'] ?? 0);
        // Receiving an HTTP response is not the same as observing the ESI
        // parent. Error pages and undecodable bodies say nothing about ESI.
        // A delivered parent with unprocessed ESI remains a real negative.
        $result['observationIncomplete'] = empty($result['success']) || empty($result['parentRendered']);
        if ($result['observationIncomplete']) {
            $reason = !empty($result['transportIncomplete']) ? 'request-failed'
                : (empty($result['inspectable']) ? 'unreadable-response'
                    : (empty($result['success']) ? 'http-error' : 'unexpected-response'));
            if ('unexpected-response' === $reason) {
                $result['message'] = self::sanitize_varnish_string((string) ($result['message'] ?? '')
                    . ' · ' . __('The expected ESI probe parent was not received.', 'ultracache'));
            }
            Ultra_Cache_Error_History::record('varnish', 'esi_observation_incomplete',
                (string) ($result['message'] ?? __('The ESI probe could not be observed.', 'ultracache')),
                array('stage' => (string) ($result['step'] ?? 'esi_probe'),
                    'detail' => wp_json_encode(array('reason' => $reason,
                        'httpCode' => absint($result['httpCode'] ?? 0),
                        'decodeStatus' => (string) ($result['decodeStatus'] ?? ''),
                        'attempts' => count($attempts)))));
        }

        return $result;
    }

    /**
     * Run the complete identity/gzip/Brotli-client ESI capability probe.
     *
     * @param int $timeout Request timeout.
     * @return array
     */
    protected static function run_varnish_esi_capability_probe($timeout, array $context = array())
    {
        self::$varnish_esi_probe_snapshot = self::capture_varnish_esi_probe_snapshot();
        // The admin endpoint timeout is deliberately ignored for frontend ESI composition.
        $timeout = self::get_varnish_esi_probe_timeout_seconds();
        $tested_at = time();
        $scenarios = array(
            'identity' => 'identity',
            'gzip' => 'gzip',
            'brotliClient' => 'br, gzip',
        );
        $steps = array();
        $attribute_composition_verified = true;
        $scenario_verified = array();
        $scenario_composition_verified = array();
        $hit_verified = false;
        $fragment_cache_verified = true;
        $varnish_detected = false;
        $public_observation_incomplete = false;
        $public_observation_failed = false;

        // A normal Warm needs actual proof, not a complete diagnostic retry
        // sweep while its frontend is unavailable. Retain the ordinary probe's
        // evidence rules, but defer unattempted work after the first incomplete
        // observation. A later Warm can retry through this same owner.
        $warm = !empty($context['warm']); $deferred = false; $ownership_lost = false;
        $heartbeat = $context['heartbeat'] ?? null;
        $observe = static function (callable $request, $attempts = 3) use ($warm, $heartbeat, &$deferred, &$ownership_lost) {
            $pulse = static function ($stage) use ($heartbeat, &$ownership_lost) {
                if (!is_callable($heartbeat)) { return; }
                try { $ownership_lost = $ownership_lost || false === call_user_func($heartbeat, $stage); }
                catch (Throwable $error) { $ownership_lost = true; }
            };
            if (!$deferred && !$ownership_lost) { $pulse('varnish-esi-before'); }
            if ($deferred || $ownership_lost) {
                return array('success' => false, 'httpCode' => 0, 'observationIncomplete' => true,
                    'observationDeferred' => true, 'status' => 'DEFERRED',
                    'message' => 'ESI observation was not attempted after an incomplete observation or lost Warm ownership.');
            }
            $result = self::run_varnish_esi_transport_observation($request, $warm ? 1 : $attempts);
            $pulse('varnish-esi-after');
            if ($warm && !empty($result['observationIncomplete'])) { $deferred = true; }
            return $result;
        };

        foreach ($scenarios as $scenario => $accept_encoding) {
            try {
                $nonce = bin2hex(random_bytes(16));
            } catch (Throwable $e) {
                $nonce = md5(uniqid('ultracache-esi-', true));
            }
            $url = self::get_varnish_esi_probe_url('parent', $nonce);
            if ('' === $url || !ultracache_is_trusted_loopback_url($url)) {
                $steps[$scenario] = $observe(static function () use ($scenario) {
                    return array(
                        'success' => false,
                        'step' => 'esi_' . $scenario . '_prepare',
                        'status' => 'ERROR',
                        'message' => __('The signed ESI probe URL could not be created.', 'ultracache'),
                        'compositionVerified' => false,
                    );
                }, 1);
                $scenario_verified[$scenario] = false;
                $scenario_composition_verified[$scenario] = false;
                $fragment_cache_verified = false;
                $public_observation_incomplete = true;
                continue;
            }

            $first = $observe(
                static function () use ($url, $scenario, $timeout, $accept_encoding, $nonce) {
                    return self::run_varnish_esi_probe_request(
                        $url,
                        'esi_' . $scenario . '_first',
                        $timeout,
                        $accept_encoding,
                        $nonce
                    );
                }
            );
            $second = empty($first['observationIncomplete'])
                ? $observe(
                    static function () use ($url, $scenario, $timeout, $accept_encoding, $nonce) {
                        return self::run_varnish_esi_probe_request(
                            $url,
                            'esi_' . $scenario . '_second',
                            $timeout,
                            $accept_encoding,
                            $nonce
                        );
                    }
                )
                : array();

            $public_observation_incomplete = $public_observation_incomplete
                || !empty($first['observationIncomplete'])
                || !empty($second['observationIncomplete']);
            $first_render_token = (string) ($first['fragmentRenderToken'] ?? '');
            $second_render_token = (string) ($second['fragmentRenderToken'] ?? '');
            $scenario_fragment_cache = 16 === strlen($first_render_token)
                && 16 === strlen($second_render_token)
                && hash_equals($first_render_token, $second_render_token);
            $scenario_composition = !empty($first['compositionVerified'])
                && !empty($second['compositionVerified']);
            $attribute_composition_verified = $attribute_composition_verified
                && !empty($first['attributeCompositionVerified']) && !empty($second['attributeCompositionVerified']);
            $scenario_ok = $scenario_composition && $scenario_fragment_cache;
            $scenario_incomplete = !empty($first['observationIncomplete']) || !empty($second['observationIncomplete']);
            $public_observation_failed = $public_observation_failed
                || (!$scenario_ok && !$scenario_incomplete)
                || (!empty($first) && empty($first['observationIncomplete']) && empty($first['compositionVerified']))
                || (!empty($second) && empty($second['observationIncomplete']) && empty($second['compositionVerified']));
            $scenario_hit = in_array(strtoupper((string) ($second['status'] ?? '')), array('HIT', 'STALE'), true);
            $scenario_varnish = !empty($first['varnishDetected']) || !empty($second['varnishDetected']);
            $scenario_verified[$scenario] = $scenario_ok;
            $scenario_composition_verified[$scenario] = $scenario_composition;
            $hit_verified = $hit_verified || $scenario_hit;
            $fragment_cache_verified = $fragment_cache_verified && $scenario_fragment_cache;
            $varnish_detected = $varnish_detected || $scenario_varnish;
            $steps[$scenario] = array(
                'success' => $scenario_ok,
                'compositionVerified' => $scenario_composition,
                'hitVerified' => $scenario_hit,
                'fragmentCacheVerified' => $scenario_fragment_cache,
                'varnishDetected' => $scenario_varnish,
                'first' => $first,
                'second' => $second,
            );
        }

        $identity_verified = !empty($scenario_verified['identity']);
        $gzip_verified = !empty($scenario_verified['gzip']);
        $brotli_verified = !empty($scenario_verified['brotliClient']);
        $composition_verified = !empty($scenario_composition_verified['identity'])
            && !empty($scenario_composition_verified['gzip'])
            && !empty($scenario_composition_verified['brotliClient']);
        $supported = $identity_verified && $gzip_verified && $brotli_verified
            && $composition_verified
            && $fragment_cache_verified;
        $raw_markup_blocked = $composition_verified;
        $fallback_removed = $composition_verified;

        try {
            $private_nonce = bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            $private_nonce = md5(uniqid('ultracache-esi-private-', true));
        }
        $private_url = self::get_varnish_esi_probe_url('private-parent', $private_nonce);
        $private_session_a = substr(hash('sha256', $private_nonce . '|a'), 0, 16);
        $private_session_b = substr(hash('sha256', $private_nonce . '|b'), 0, 16);
        $private_first = array();
        $private_repeat = array();
        $private_second = array();
        if ('' !== $private_url && ultracache_is_trusted_loopback_url($private_url)) {
            $private_first = $observe(
                static function () use ($private_url, $timeout, $private_session_a, $private_nonce) {
                    return self::run_varnish_private_esi_probe_request(
                        $private_url,
                        'esi_private_session_a_first',
                        $timeout,
                        $private_session_a,
                        $private_nonce
                    );
                }
            );
            $private_repeat = empty($private_first['observationIncomplete'])
                ? $observe(
                    static function () use ($private_url, $timeout, $private_session_a, $private_nonce) {
                        return self::run_varnish_private_esi_probe_request(
                            $private_url,
                            'esi_private_session_a_repeat',
                            $timeout,
                            $private_session_a,
                            $private_nonce
                        );
                    }
                )
                : array();
            $private_second = !empty($private_repeat) && empty($private_repeat['observationIncomplete'])
                ? $observe(
                    static function () use ($private_url, $timeout, $private_session_b, $private_nonce) {
                        return self::run_varnish_private_esi_probe_request(
                            $private_url,
                            'esi_private_session_b',
                            $timeout,
                            $private_session_b,
                            $private_nonce
                        );
                    }
                )
                : array();
        } else {
            $private_first = $observe(static function () {
                return array(
                    'success' => false, 'step' => 'esi_private_prepare', 'status' => 'ERROR',
                    'message' => __('The signed private ESI probe URL could not be created.', 'ultracache'),
                );
            }, 1);
        }

        $private_observation_incomplete = !empty($private_first['observationIncomplete'])
            || !empty($private_repeat['observationIncomplete']) || !empty($private_second['observationIncomplete']);
        $private_session_isolation_verified = !empty($private_first['compositionVerified'])
            && !empty($private_repeat['compositionVerified'])
            && !empty($private_second['compositionVerified'])
            && !empty($private_first['sessionVerified'])
            && !empty($private_repeat['sessionVerified'])
            && !empty($private_second['sessionVerified'])
            && (string) ($private_first['bodySha256'] ?? '') !== (string) ($private_second['bodySha256'] ?? '');
        $private_parent_cache_verified = 16 === strlen((string) ($private_first['parentRenderToken'] ?? ''))
            && 16 === strlen((string) ($private_repeat['parentRenderToken'] ?? ''))
            && 16 === strlen((string) ($private_second['parentRenderToken'] ?? ''))
            && hash_equals(
                (string) $private_first['parentRenderToken'],
                (string) $private_repeat['parentRenderToken']
            )
            && hash_equals(
                (string) $private_first['parentRenderToken'],
                (string) $private_second['parentRenderToken']
            );
        $private_fragment_no_store_verified = 16 === strlen((string) ($private_first['fragmentRenderToken'] ?? ''))
            && 16 === strlen((string) ($private_repeat['fragmentRenderToken'] ?? ''))
            && 16 === strlen((string) ($private_second['fragmentRenderToken'] ?? ''))
            && !hash_equals(
                (string) $private_first['fragmentRenderToken'],
                (string) $private_repeat['fragmentRenderToken']
            )
            && !hash_equals(
                (string) $private_repeat['fragmentRenderToken'],
                (string) $private_second['fragmentRenderToken']
            );
        $private_onerror_verified = !empty($private_first['onerrorVerified'])
            && !empty($private_repeat['onerrorVerified'])
            && !empty($private_second['onerrorVerified']);
        $woocommerce_transport_verified = !empty($private_first['woocommerceTransportVerified'])
            && !empty($private_repeat['woocommerceTransportVerified'])
            && !empty($private_second['woocommerceTransportVerified']);
        $private_transport_verified = $supported
            && $private_session_isolation_verified
            && $private_parent_cache_verified
            && $private_fragment_no_store_verified
            && $private_onerror_verified;
        $extended_cookie_transport_declared = $private_transport_verified
            && !empty($private_first['extendedCookieTransportDeclared'])
            && !empty($private_repeat['extendedCookieTransportDeclared'])
            && !empty($private_second['extendedCookieTransportDeclared']);
        $adaptive_nonce_identity_declared = $extended_cookie_transport_declared
            && !empty($private_first['adaptiveNonceIdentityDeclared'])
            && !empty($private_repeat['adaptiveNonceIdentityDeclared'])
            && !empty($private_second['adaptiveNonceIdentityDeclared']);
        $delivery_continuation_declared = $private_transport_verified
            && !empty($private_first['deliveryContinuationDeclared'])
            && !empty($private_repeat['deliveryContinuationDeclared'])
            && !empty($private_second['deliveryContinuationDeclared']);
        $request_snapshot_declared = $delivery_continuation_declared
            && !empty($private_first['requestSnapshotDeclared'])
            && !empty($private_repeat['requestSnapshotDeclared'])
            && !empty($private_second['requestSnapshotDeclared']);
        $private_cache_declared = $delivery_continuation_declared
            && !empty($private_first['privateCacheDeclared'])
            && !empty($private_repeat['privateCacheDeclared'])
            && !empty($private_second['privateCacheDeclared']);
        $private_document_declared = $delivery_continuation_declared
            && !empty($private_first['privateDocumentDeclared'])
            && !empty($private_repeat['privateDocumentDeclared'])
            && !empty($private_second['privateDocumentDeclared']);
        $delivery_outcome_declared = $delivery_continuation_declared
            && !empty($private_first['deliveryOutcomeDeclared'])
            && !empty($private_repeat['deliveryOutcomeDeclared'])
            && !empty($private_second['deliveryOutcomeDeclared']);
        $cookie_delivery_declared = $delivery_continuation_declared
            && !empty($private_first['cookieDeliveryDeclared'])
            && !empty($private_repeat['cookieDeliveryDeclared'])
            && !empty($private_second['cookieDeliveryDeclared']);
        $private_observation_failed = false;
        foreach (array($private_first, $private_repeat, $private_second) as $observation) {
            if (!empty($observation) && empty($observation['observationIncomplete'])
                && (empty($observation['success']) || empty($observation['compositionVerified'])
                    || empty($observation['sessionVerified']) || empty($observation['onerrorVerified']))) {
                $private_observation_failed = true;
            }
        }
        foreach (array(array($private_first, $private_repeat, false), array($private_first, $private_second, true)) as $pair) {
            list($a, $b, $different_session) = $pair;
            if (empty($a) || empty($b) || !empty($a['observationIncomplete']) || !empty($b['observationIncomplete'])) { continue; }
            if ((string) ($a['parentRenderToken'] ?? '') !== (string) ($b['parentRenderToken'] ?? '')
                || (string) ($a['fragmentRenderToken'] ?? '') === (string) ($b['fragmentRenderToken'] ?? '')
                || ($different_session && (string) ($a['bodySha256'] ?? '') === (string) ($b['bodySha256'] ?? ''))) {
                $private_observation_failed = true;
            }
        }
        if (!$private_observation_incomplete && !($private_session_isolation_verified && $private_parent_cache_verified
            && $private_fragment_no_store_verified && $private_onerror_verified)) { $private_observation_failed = true; }
        $steps['privateTransport'] = array(
            'success' => $private_transport_verified,
            'sessionIsolationVerified' => $private_session_isolation_verified,
            'parentCacheVerified' => $private_parent_cache_verified,
            'fragmentNoStoreVerified' => $private_fragment_no_store_verified,
            'onerrorVerified' => $private_onerror_verified,
            'woocommerceTransportVerified' => $woocommerce_transport_verified,
            'extendedCookieTransportDeclared' => $extended_cookie_transport_declared,
            'adaptiveNonceIdentityDeclared' => $adaptive_nonce_identity_declared,
            'deliveryContinuationDeclared' => $delivery_continuation_declared,
            'requestSnapshotDeclared' => $request_snapshot_declared,
            'privateCacheDeclared' => $private_cache_declared,
            'privateDocumentDeclared' => $private_document_declared,
            'deliveryOutcomeDeclared' => $delivery_outcome_declared,
            'cookieDeliveryDeclared' => $cookie_delivery_declared,
            'first' => $private_first,
            'repeat' => $private_repeat,
            'second' => $private_second,
        );
        $varnish_detected = $varnish_detected
            || !empty($private_first['varnishDetected'])
            || !empty($private_repeat['varnishDetected'])
            || !empty($private_second['varnishDetected']);

        if ($supported && $private_transport_verified && $varnish_detected && $hit_verified) {
            $status = 'working-private';
            $message = __('Varnish public ESI and private/session transport are verified, including shared parent reuse, isolated session output, non-cacheable private fragments, and onerror containment.', 'ultracache');
        } elseif ($supported && $private_transport_verified) {
            $status = 'working-private-signals-hidden';
            $message = __('Public ESI and private/session transport are verified, but Varnish or cache HIT headers are hidden.', 'ultracache');
        } elseif ($supported && $private_observation_incomplete && !$private_observation_failed) {
            $status = 'working-public-private-observation-incomplete';
            $message = __('Public ESI is verified. The private/session probe could not be completed; this is not a negative private ESI result.', 'ultracache');
        } elseif ($supported && $varnish_detected && $hit_verified) {
            $status = 'working-public-only';
            $message = __('Public Varnish ESI is verified. Private/session transport is unavailable, so private fragments continue rendering inline fallback HTML.', 'ultracache');
        } elseif ($supported) {
            $status = 'working-public-only-signals-hidden';
            $message = __('Public ESI is verified, but private/session transport is unavailable and Varnish or cache HIT headers are hidden.', 'ultracache');
        } elseif ($public_observation_incomplete && !$public_observation_failed) {
            $status = 'observation-incomplete';
            $message = __('The ESI probe could not observe the requested frontend parent responses. See the individual request errors. Previous capability results are not replaced by a missing observation.', 'ultracache');
        } elseif ($composition_verified && !$fragment_cache_verified) {
            $status = 'fragment-cache-failed';
            $message = __('ESI composition succeeded, but the public fragment was not reused from shared cache across repeated parent deliveries. UltraCache will keep rendering inline fallback HTML.', 'ultracache');
        } else {
            $status = 'not-supported';
            $message = __('Varnish did not complete the end-to-end ESI composition probe. UltraCache will keep rendering inline fallback HTML.', 'ultracache');
        }

        return array(
            'supported' => $supported,
            'verified' => $supported,
            'configured' => self::is_varnish_runtime_enabled(self::get_dashboard_settings()),
            'effective' => false,
            'tested' => true,
            'status' => $status,
            'message' => $message,
            'testedAt' => $tested_at,
            'identityVerified' => $identity_verified,
            'gzipVerified' => $gzip_verified,
            'brotliClientVerified' => $brotli_verified,
            'compositionVerified' => $composition_verified,
            'hitVerified' => $hit_verified,
            'attributeCompositionVerified' => $attribute_composition_verified,
            'fragmentCacheVerified' => $fragment_cache_verified,
            'publicObservationIncomplete' => $public_observation_incomplete,
            'publicObservationFailed' => $public_observation_failed,
            'privateObservationIncomplete' => $private_observation_incomplete,
            'privateObservationFailed' => $private_observation_failed,
            'privateTransportVerified' => $private_transport_verified,
            'privateSessionIsolationVerified' => $private_session_isolation_verified,
            'privateParentCacheVerified' => $private_parent_cache_verified,
            'privateFragmentNoStoreVerified' => $private_fragment_no_store_verified,
            'privateOnerrorVerified' => $private_onerror_verified,
            'woocommerceTransportVerified' => $woocommerce_transport_verified,
            'extendedCookieTransportDeclared' => $extended_cookie_transport_declared,
            'adaptiveNonceIdentityDeclared' => $adaptive_nonce_identity_declared,
            'deliveryContinuationDeclared' => $delivery_continuation_declared,
            'requestSnapshotDeclared' => $request_snapshot_declared,
            'privateCacheDeclared' => $private_cache_declared,
            'privateDocumentDeclared' => $private_document_declared,
            'deliveryOutcomeDeclared' => $delivery_outcome_declared,
            'cookieDeliveryDeclared' => $cookie_delivery_declared,
            'woocommerceAdapterAvailable' => class_exists('WooCommerce') || defined('WC_VERSION'),
            'varnishDetected' => $varnish_detected,
            'rawMarkupBlocked' => $raw_markup_blocked,
            'fallbackRemoved' => $fallback_removed,
            'steps' => $steps,
            'ownershipLost' => $ownership_lost,
        );
    }
}
