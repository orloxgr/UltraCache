<?php
/** SQL metadata and required document bytes shared by Warm and collector. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-collector-store.php';
require_once __DIR__ . '/class-collector-gc-trait.php';

/** Expected producer cancellation, distinct from an actual storage/subsystem failure. */
class Ultra_Cache_Collector_Publication_Retired extends RuntimeException {}

trait Ultra_Cache_Processing_Storage_Trait
{
    use Ultra_Cache_Collector_GC_Trait;
    private $collector_operation_depth=0;
    private $collector_operation_source=null;

    private function require_current_collector_publication()
    {
        if (is_array($this->collector_operation_source)
            && !$this->page_cache_source_is_current($this->collector_operation_source, $this->collector_root())) {
            $error = $this->get_last_cache_write_error();
            if ('render_invalidated_by_purge' !== ($error['code'] ?? '')) {
                throw new RuntimeException($error['message'] ?? 'Collector publication authority could not be read.');
            }
            $this->page_cache_publication_retired = true;
            $this->page_cache_render_aborted_by_purge = true;
            $this->collector_pending_dispatch = array();
            $this->collector_pending_session_dispatch = array();
        }
        if ($this->page_cache_publication_retired) {
            throw new Ultra_Cache_Collector_Publication_Retired('Purge All retired this request\'s cache publication work.');
        }
    }

    /** Check existing source pins inside the short metadata/output publication owner. */
    private function require_current_collector_source(array $page)
    {
        $source = $this->collector_import_source($page);
        try {
            if ($this->page_cache_source_is_current($source, $this->get_cache_path($page['url'], $page['public_cookies'] ?? array()))) { return; }
            $error = $this->get_last_cache_write_error();
            if ('render_invalidated_by_purge' === ($error['code'] ?? '')) {
                throw new Ultra_Cache_Collector_Publication_Retired($error['message']);
            }
            throw new RuntimeException($error['message'] ?? 'The collector source could not be checked.');
        } finally { $this->release_page_cache_source($source); }
    }

    /** Shared across real work, including the source-response/consumer handoff. */
    private function with_collector_operation(callable $operation)
    {
        $this->require_current_collector_publication();
        if ($this->collector_operation_depth>0) {
            ++$this->collector_operation_depth;
            try { return $operation(); } finally { --$this->collector_operation_depth; }
        }
        $busy=false;
        $handle=$this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-storage-operation'),LOCK_SH,$busy,0,'collector-operation');
        if (!is_resource($handle)) { throw new RuntimeException($this->get_last_cache_write_error()['message']??'Collector operation ownership is unavailable.'); }
        $this->collector_operation_source=$this->capture_page_cache_source(null);
        $this->collector_operation_depth=1;
        try { return $operation(); }
        finally {
            $this->release_page_cache_source($this->collector_operation_source);
            $this->collector_operation_source=null;
            $this->collector_operation_depth=0;flock($handle,LOCK_UN);fclose($handle);
        }
    }

    private function with_collector_worker_operation(callable $operation)
    {
        try { return $this->with_collector_operation($operation); }
        catch (Ultra_Cache_Collector_Publication_Retired $retired) {
            return new WP_Error('collector_source_retired', $retired->getMessage());
        }
        catch (Throwable $failure) {
            $this->collector_record_failure('collector_operation_failed',$failure->getMessage(),array('stage'=>'operation'));
            return new WP_Error('collector_operation_failed',$failure->getMessage());
        }
    }

    /** Serialize short metadata mutations/snapshots with the native publication barrier. */
    private function with_collector_store_owner(callable $operation)
    {
        return $this->with_collector_operation(fn()=>$this->with_owned_collector_store($operation));
    }

    private function with_owned_collector_store(callable $operation)
    {
        $owner=$this->acquire_page_cache_variant_family_lock($this->collector_root().'metadata');
        if (empty($owner['acquired'])) {
            $this->require_current_collector_publication();
            throw new RuntimeException($owner['message']??'Collector metadata ownership is unavailable.');
        }
        try {
            $this->require_current_collector_publication();
            $result=$operation();
            if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
            return $result;
        } finally { $this->release_page_cache_variant_family_lock($owner); }
    }

    private function collector_root()
    {
        return trailingslashit(ULTRACACHE_CACHE_DIR) . '.collector/';
    }

    private function collector_capture($version)
    {
        return $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::get_capture($version));
    }

    private function collector_plan($version)
    {
        return $this->with_collector_store_owner(static fn()=>Ultra_Cache_Collector_Store::get_current_plan($version));
    }

    private function collector_processing_page(array $row)
    {
        return $this->with_collector_store_owner(static fn()=>''!==$row['plan_key']
            ? Ultra_Cache_Collector_Store::get_plan($row['plan_key'])
            : Ultra_Cache_Collector_Store::get_capture($row['capture_version']));
    }

    private function collector_write($relative, $contents)
    {
        $this->require_current_collector_publication();
        if (!$this->write_cache_variant_atomically($this->collector_root() . $relative, $contents, true)) {
            $failure = $this->get_last_atomic_write_error();
            throw new RuntimeException('Collector file publication failed: ' . $relative . '. ' . ($failure['message'] ?? ''));
        }
        return $relative;
    }

    private function collector_read($relative)
    {
        // References originate in our metadata, but still cannot escape this root.
        if (!is_string($relative) || !preg_match('~\A(?:pages|results)/[a-f0-9]{64}/[a-z-]+\.html\z~D', $relative)) {
            throw new RuntimeException('Invalid collector file reference.');
        }
        $bytes = $this->read_page_cache_data_file($this->collector_root() . $relative, 'collector_input');
        if (!is_string($bytes)) { throw new RuntimeException('Collector input could not be read: ' . $relative); }
        return $bytes;
    }

    /** CSS ownership precedes collector metadata ownership for cross-store reads/writes. */
    private function with_collector_output_owner(callable $operation)
    {
        return $this->with_collector_operation(fn()=>$this->with_owned_collector_output($operation));
    }

    private function with_owned_collector_output(callable $operation)
    {
        $owner=$this->acquire_page_cache_variant_family_lock($this->get_css_bundle_registry_identity());
        if (empty($owner['acquired'])) {
            $this->require_current_collector_publication();
            throw new RuntimeException($owner['message']??'CSS result ownership is unavailable.');
        }
        try { return $this->with_collector_store_owner($operation); }
        finally { $this->release_page_cache_variant_family_lock($owner); }
    }

    private function collector_result_output($key)
    {
        return $this->with_collector_output_owner(static fn()=>Ultra_Cache_Processing_Results::output($key));
    }

    private function collector_finish_output($key,array $output, ?array $page = null)
    {
        return $this->with_collector_output_owner(function () use ($key, $output, $page) {
            if (null !== $page) { $this->require_current_collector_source($page); }
            return Ultra_Cache_Processing_Results::finish_output($key,$output);
        });
    }

    private function collector_record_failure($code, $message, array $context = array())
    {
        if (false === Ultra_Cache_Storage_Lifecycle::request_write_is_current()) { return; }
        Ultra_Cache_Error_History::record('collector', $code, $message, $context);
    }

}
