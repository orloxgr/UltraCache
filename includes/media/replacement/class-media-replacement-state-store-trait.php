<?php
/** Transactional replacement progress belongs with the plugin registry, not wp_options. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Media_Replacement_State_Store_Trait
{
    private $media_replacement_state_store_ready = array();

    private function get_media_replacement_workflow_table_name()
    {
        global $wpdb;
        return ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_media_replacement_workflow_state', 'media_replacement_workflow');
    }

    /** Called under the existing schema lock, before starting any registry transaction. */
    private function initialize_media_replacement_workflow_store()
    {
        global $wpdb;
        $table = $this->get_media_replacement_workflow_table_name();
        if ('' === $table) { return false; }
        if (false === $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (state_id tinyint unsigned NOT NULL, state_value longblob NOT NULL, PRIMARY KEY (state_id)) ENGINE=InnoDB ' . ultracache_sql_charset_collate(), $table))) { return false; }
        if (!$this->media_replacement_table_has_columns($table, array('state_id', 'state_value'))) { return false; }
        if ((int) get_option(self::MEDIA_REPLACEMENT_DB_VERSION_OPTION, 0) >= 16) {
            // A missing current record is a storage failure, not permission to erase a plan.
            return null !== $wpdb->get_var($wpdb->prepare('SELECT state_value FROM %i WHERE state_id = 1', $table)) && '' === (string) $wpdb->last_error;
        }
        $legacy = get_option($this->get_media_replacement_workflow_state_option_name(), null);
        if (null === $legacy && '' === (string) get_option(self::MEDIA_REPLACEMENT_DB_VERSION_OPTION, '')) {
            $existing = $wpdb->get_var($wpdb->prepare('SELECT state_value FROM %i WHERE state_id = 1', $table));
            if (null !== $existing && '' === (string) $wpdb->last_error) { return is_array(maybe_unserialize($existing)); }
        }
        $raw = maybe_serialize(is_array($legacy) ? $legacy : array());
        // A previously failed schema-version save may have left an unpublished copy.
        // Until the version switch succeeds, refresh it from the authoritative legacy state.
        return false !== $wpdb->replace($table, array('state_id' => 1, 'state_value' => $raw), array('%d', '%s'))
            && $wpdb->get_var($wpdb->prepare('SELECT state_value FROM %i WHERE state_id = 1', $table)) === $raw;
    }

    private function finish_media_replacement_workflow_store_migration()
    {
        global $wpdb;
        $table = $this->get_media_replacement_workflow_table_name();
        $this->media_replacement_state_store_ready[$table] = true;
        // Only retire the legacy copy after its replacement and version switch are durable.
        $key = $this->get_media_replacement_workflow_state_option_name();
        $this->retire_media_replacement_legacy_option($key);
    }

    private function retire_media_replacement_legacy_option($key)
    {
        try {
            if (!ultracache_delete_option_verified($key)) { $this->record_media_replacement_state_cleanup_failure($key); }
        } catch (Throwable $error) { $this->record_media_replacement_state_cleanup_failure($key); }
    }

    private function record_media_replacement_state_cleanup_failure($key, $kind = 'option')
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('media_replacement', 'file' === $kind ? 'retired_stream_cleanup_failed' : 'legacy_state_cleanup_failed',
                    'file' === $kind ? 'Replacement state was saved, but a retired temporary CSS file could not be removed.'
                        : 'Replacement state was saved, but a retired legacy option could not be removed.', array(
                        'stage' => 'file' === $kind ? 'retired-stream-cleanup' : 'legacy-option-retirement',
                        'file' === $kind ? 'file' : 'source_identity' => $key,
                    ));
            }
        } catch (Throwable $error) { unset($error); }
    }

    private function record_media_replacement_registry_reset_failure($detail)
    {
        try {
            if (class_exists('Ultra_Cache_Error_History')) {
                Ultra_Cache_Error_History::record('media_replacement', 'registry_reset_failed',
                    'Replacement registry reset could not be completed. Review the stored plan and retry.', array('stage' => 'registry-reset', 'detail' => $detail));
            }
        } catch (Throwable $error) { unset($error); }
    }

    private function store_media_replacement_workflow_state(array $state)
    {
        global $wpdb;
        $table = $this->get_media_replacement_workflow_table_name();
        // Never run schema setup inside a real transaction. Its existing table
        // write can answer directly; a request-local setup hint is not approval.
        if (empty($this->media_replacement_state_store_ready[$table])
            && empty($this->media_replacement_transaction_active)
            && !$this->ensure_media_replacement_tables()) {
            throw new Ultra_Cache_Media_Replacement_Storage_Exception('Replacement workflow storage could not be initialized.');
        }
        $raw = maybe_serialize($state);
        if (false === $wpdb->replace($table, array('state_id' => 1, 'state_value' => $raw), array('%d', '%s'))) {
            $detail = (string) $wpdb->last_error;
            throw new Ultra_Cache_Media_Replacement_Storage_Exception(
                'Media replacement workflow state write failed. '
                . ('' !== $detail ? $detail : 'WordPress did not acknowledge the workflow state write.')
            );
        }
        // Use the actual write acknowledgment; another read cannot approve that write.
        return $state;
    }
}
