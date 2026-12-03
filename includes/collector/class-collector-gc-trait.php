<?php
/** Native operation ownership protects contexts in flight between source and Warm. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-collector-retention.php';

trait Ultra_Cache_Collector_GC_Trait
{
    public function cleanup_orphan_collector_metadata()
    {
        $empty=array('success'=>true,'skipped'=>true,'deleted'=>array(),'retryNeeded'=>false,'backlogLikely'=>false);
        if (''===(string)get_option('ultracache_collector_store_schema','')&&''===(string)get_option('ultracache_processing_results_db_version','')) {
            return $empty+array('reason'=>'storage_unused');
        }
        if (false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) { return $empty+array('reason'=>'storage_retired'); }
        if ($this->collector_operation_depth>0) { return array_merge($empty,array('reason'=>'active_operation','backlogLikely'=>true)); }
        $busy=false;$handle=null;$deleted=array();
        try {
            $handle=$this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-storage-operation'),LOCK_EX|LOCK_NB,$busy,0,'collector-retention');
            if (!is_resource($handle)) {
                if ($busy) { return array_merge($empty,array('reason'=>'active_operation','backlogLikely'=>true)); }
                throw new RuntimeException($this->get_last_cache_write_error()['message']??'Collector retention ownership is unavailable.');
            }
            $this->collector_operation_depth=1;
            return $this->with_collector_output_owner(function () use (&$deleted,$empty) {
                if (false===Ultra_Cache_Storage_Lifecycle::request_write_is_current()) { return $empty+array('reason'=>'storage_retired'); }
                $result=Ultra_Cache_Collector_Retention::collect_orphans(
                    fn($relative)=>$this->collector_retained_publication($relative),
                    fn($input)=>$this->collector_retained_source($input),
                    fn($kind,$key)=>$this->collector_remove_private_files($kind,$key));
                if (is_wp_error($result)) {
                    $deleted=(array)($result->get_error_data()['deleted']??array());
                    if ('ultracache_storage_retired'===$result->get_error_code()) {
                        return array_merge($empty,array('reason'=>'storage_retired','deleted'=>$deleted));
                    }
                }
                else {
                    $deleted=$result['deleted'];
                    $this->collector_sweep_unowned_private_files($deleted);
                    $this->collector_sweep_unowned_result_locks($deleted);
                    $result['deleted']=$deleted;
                }
                return $result;
            });
        } catch (Throwable $failure) {
            $this->collector_record_failure('collector_metadata_cleanup_failed',$failure->getMessage(),array('stage'=>'orphan-metadata'));
            return array('success'=>false,'skipped'=>false,'deleted'=>$deleted,'retryNeeded'=>true,'backlogLikely'=>false,'message'=>$failure->getMessage());
        } finally {
            if (is_resource($handle)) { $this->collector_operation_depth=0;flock($handle,LOCK_UN);fclose($handle); }
        }
    }

    private function collector_retained_publication($relative)
    {
        $root=ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR);
        $file=ultracache_normalize_filesystem_path_for_guard(trailingslashit(ULTRACACHE_CACHE_DIR).$relative);
        if (str_contains($relative,'..')||!ultracache_normalized_path_has_dir_prefix($file,$root)) {
            throw new RuntimeException('Collector retention publication path is outside canonical HTML storage.');
        }
        $cause='';
        // An absent publication cannot root a capture, regardless of its old
        // filename. Never open or delete an unrecognized existing payload.
        if ($this->page_cache_data_path_is_absent($file,$cause)) { return ''; }
        if (''!==$cause) { throw new RuntimeException('Collector publication could not be observed: '.$cause); }
        if (!preg_match('/\Aindex-[a-f0-9]{32}\.html\z/D',basename($file))) {
            throw new RuntimeException('Collector retention publication filename is not canonical HTML storage.');
        }
        return $this->collector_current_publication_version($file);
    }

    private function collector_retained_source(array $input)
    {
        $source=$this->collector_import_source($input);
        try {
            if ($this->page_cache_source_is_current($source,$this->collector_root())) { return true; }
            $error=$this->get_last_cache_write_error();
            if ('render_invalidated_by_purge'===($error['code']??'')) { return false; }
            throw new RuntimeException($error['message']??'Pending collector source could not be observed.');
        } finally { $this->release_page_cache_source($source); }
    }

    /** Delete private inputs/proof links only; generated public assets have their own owner. */
    private function collector_remove_private_files($kind,$key)
    {
        $projection='projection'===$kind;
        if ($projection) {
            if (!preg_match('~\Aresults/([a-f0-9]{64})/input\.html\z~D',$key,$match)) { throw new RuntimeException('Invalid collector projection retirement path.'); }
            $key=$match[1];
        } elseif (!preg_match('/\A[a-f0-9]{64}\z/D',$key)) { throw new RuntimeException('Invalid collector retirement identity.'); }
        $dir=$this->collector_root().('capture'===$kind?'pages/':'results/').$key;
        // Do not enumerate through a symlink. Removing its entry never traverses
        // or alters a target outside this private collector identity.
        if (is_link($dir)) {
            if (!$this->delete_page_cache_data_path($dir,false,'collector-retention')) { throw new RuntimeException('Collector private symlink removal failed: '.$dir); }
            return;
        }
        $entries=$this->scan_page_cache_data_directory($dir,'collector-retention',$cause);
        if (!is_array($entries)) { throw new RuntimeException('Collector private inventory failed: '.$cause); }
        if (!$entries) { return; }
        $remaining=false;
        foreach ($entries as $entry) {
            if ('.'===$entry||'..'===$entry) { continue; }
            $allowed=$projection ? preg_match('/\Ainput\.html(?:\.tmp-[a-f0-9.]+)?\z/D',$entry)
                : ('capture'===$kind ? preg_match('/\A(?:original\.html(?:\.tmp-[a-f0-9.]+)?|source-[0-9]+\.json)\z/D',$entry)
                    : ('orphan-result'===$kind ? preg_match('/\A(?:input\.html(?:\.tmp-[a-f0-9.]+)?|source-[0-9]+\.json)\z/D',$entry)
                        : preg_match('/\Asource-[0-9]+\.json\z/D',$entry)));
            if (!$allowed) { $remaining=true;continue; }
            if (!$this->delete_page_cache_data_path($dir.'/'.$entry,false,'collector-retention')) { throw new RuntimeException('Collector private file removal failed: '.$dir.'/'.$entry); }
        }
        // A result proof directory can share the namespace with an independently
        // owned projection. Only remove the directory when actually empty.
        if (!$remaining&&!$this->delete_page_cache_data_path($dir,true,'collector-retention')) { throw new RuntimeException('Collector private directory removal failed: '.$dir); }
        if ($remaining&&in_array($kind,array('capture','orphan-result'),true)) { throw new RuntimeException('Unexpected files remain in a retired collector identity: '.$dir); }
    }

    /** The exclusive operation barrier excludes result workers and enqueuers. */
    private function collector_sweep_unowned_result_locks(array &$deleted)
    {
        global $wpdb;
        $dir=rtrim($this->get_runtime_locks_dir(),'/\\');
        if (is_link($dir)||!ultracache_is_allowed_destructive_path($dir,'collector-retention')) {
            throw new RuntimeException('Collector result owner root cannot be enumerated safely: '.$dir);
        }
        if ($this->page_cache_data_path_is_absent($dir,$cause)) { return; }
        if (''!==$cause) { throw new RuntimeException('Collector result owner root observation failed: '.$cause); }
        $iterator=$this->page_cache_file_operation(static fn()=>new DirectoryIterator($dir),$cause);
        if (!$iterator instanceof DirectoryIterator) { throw new RuntimeException('Collector result owner enumeration failed: '.$cause); }
        $batch=array();
        $consume=function () use (&$batch,&$deleted,$dir,$wpdb) {
            if (!$batch) { return; }
            $holders=implode(',',array_fill(0,count($batch),'%s'));
            $owned=$wpdb->get_col($wpdb->prepare('SELECT processing_key FROM %i WHERE processing_key IN ('.$holders.')',
                array_merge(array(Ultra_Cache_Processing_Results::table()),$batch)));
            if (''!==(string)$wpdb->last_error) { throw new RuntimeException('Collector result owner lookup failed: '.$wpdb->last_error); }
            foreach (array_diff($batch,$owned) as $key) {
                if (!$this->delete_page_cache_data_path($dir.'/collector-result-'.$key.'.lock',false,'collector-retention')) {
                    throw new RuntimeException('Collector result owner removal failed: '.$key);
                }
                $deleted['orphan_result_locks']=($deleted['orphan_result_locks']??0)+1;
            }
            $batch=array();
        };
        foreach ($iterator as $entry) {
            if (!preg_match('/\Acollector-result-([a-f0-9]{64})\.lock\z/D',$entry->getFilename(),$match)) { continue; }
            $batch[]=$match[1];if (count($batch)===256) { $consume(); }
        }
        $consume();
    }

    /** Native enumeration is streaming; SQL ownership checks use bounded key batches. */
    private function collector_sweep_unowned_private_files(array &$deleted)
    {
        global $wpdb;
        $t=Ultra_Cache_Collector_Store::tables();$results=Ultra_Cache_Processing_Results::table();
        $collector=Ultra_Cache_Collector_Store::SCHEMA===(string)get_option('ultracache_collector_store_schema','');
        $processing='3'===(string)get_option('ultracache_processing_results_db_version','');
        foreach (array('pages','results') as $kind) {
            $dir=$this->collector_root().$kind;
            if (is_link($dir)||!ultracache_is_allowed_destructive_path($dir,'collector-retention')) { throw new RuntimeException('Collector private root cannot be enumerated safely: '.$dir); }
            if ($this->page_cache_data_path_is_absent($dir,$cause)) { continue; }
            if (''!==$cause) { throw new RuntimeException('Collector private root observation failed: '.$cause); }
            $iterator=$this->page_cache_file_operation(static fn()=>new DirectoryIterator($dir),$cause);
            if (!$iterator instanceof DirectoryIterator) { throw new RuntimeException('Collector private root enumeration failed: '.$cause); }
            $batch=array();
            $consume=function () use (&$batch,&$deleted,$kind,$t,$results,$collector,$processing,$wpdb) {
                if (!$batch) { return; }
                $holders=implode(',',array_fill(0,count($batch),'%s'));$owned=array();
                if ('pages'===$kind&&$collector) {
                    $owned=$wpdb->get_col($wpdb->prepare('SELECT version FROM %i WHERE version IN ('.$holders.')',array_merge(array($t['captures']),$batch)));
                    if (''!==(string)$wpdb->last_error) { throw new RuntimeException('Collector private owner lookup failed: '.$wpdb->last_error); }
                } elseif ('results'===$kind) {
                    if ($processing) {
                        $owned=$wpdb->get_col($wpdb->prepare('SELECT processing_key FROM %i WHERE processing_key IN ('.$holders.')',array_merge(array($results),$batch)));
                        if (''!==(string)$wpdb->last_error) { throw new RuntimeException('Collector result owner lookup failed: '.$wpdb->last_error); }
                    }
                    if ($collector) {
                        $projections=array();foreach ($batch as $key) { $projections[hash('sha256','results/'.$key.'/input.html')]=$key; }
                        $retained=$wpdb->get_col($wpdb->prepare('SELECT processing_html_key FROM %i WHERE processing_html_key IN ('.$holders.')',array_merge(array($t['plans']),array_keys($projections))));
                        if (''!==(string)$wpdb->last_error) { throw new RuntimeException('Collector projection owner lookup failed: '.$wpdb->last_error); }
                        foreach ($retained as $hash) { $owned[]=$projections[$hash]; }
                    }
                }
                foreach (array_diff($batch,$owned) as $key) {
                    $this->collector_remove_private_files('pages'===$kind?'capture':'orphan-result',$key);
                    $deleted['orphan_private_directories']=($deleted['orphan_private_directories']??0)+1;
                }
                $batch=array();
            };
            foreach ($iterator as $entry) {
                if ($entry->isDot()) { continue; }
                $key=$entry->getFilename();
                if (!preg_match('/\A[a-f0-9]{64}\z/D',$key)) { throw new RuntimeException('Unexpected collector private directory entry: '.$dir.'/'.$key); }
                $batch[]=$key;if (count($batch)===256) { $consume(); }
            }
            $consume();
        }
    }
}
