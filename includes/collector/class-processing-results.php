<?php
/** Durable processing results. Document and asset bytes live in files. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-processing-output-trait.php';

class Ultra_Cache_Processing_Results
{
    use Ultra_Cache_Processing_Output_Trait;
    public static function table()
    {
        global $wpdb;
        return ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_processing_results', 'processing_results');
    }

    /** Page cache purges preserve downloaded-font work in the shared SQL owner. */
    public static function purge_page_cache_results()
    {
        global $wpdb;
        $table = self::table();
        $changed = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE subsystem <> %s AND '
            . Ultra_Cache_Storage_Lifecycle::request_write_clause(), $table, 'google-fonts'));
        $failure = Ultra_Cache_Storage_Lifecycle::mutation_failure($changed, 'collector_purge_results_failed');
        if (is_wp_error($failure)) { return $failure; }
        foreach (self::relation_tables() as $relation) {
            $changed = $wpdb->query($wpdb->prepare('DELETE relation_row FROM %i relation_row WHERE NOT EXISTS '
                . '(SELECT 1 FROM %i result_row WHERE result_row.processing_key = relation_row.processing_key) AND '
                . Ultra_Cache_Storage_Lifecycle::request_write_clause(), $relation, $table));
            $failure = Ultra_Cache_Storage_Lifecycle::mutation_failure($changed, 'collector_purge_relations_failed');
            if (is_wp_error($failure)) { return $failure; }
        }
        return true;
    }

    public static function install($initialize = false)
    {
        global $wpdb;
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) { return false; }
        if (!$initialize) { return '3' === (string) get_option('ultracache_processing_results_db_version', ''); }
        if (!ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) { return false; }
        $table = self::table();
        if ('' === $table) { return false; }
        $collation = ultracache_sql_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            subsystem varchar(64) NOT NULL,
            processing_key char(64) NOT NULL,
            state varchar(16) NOT NULL DEFAULT 'queued',
            input_payload longblob NOT NULL,
            capture_version char(64) NOT NULL DEFAULT '',
            plan_key char(64) NOT NULL DEFAULT '',
            result_ref text NOT NULL,
            result_payload longblob NOT NULL,
            output_available tinyint(1) NOT NULL DEFAULT 0,
            relation_generation char(64) NOT NULL,
            dependency_count int(10) unsigned NOT NULL DEFAULT 0,
            asset_count int(10) unsigned NOT NULL DEFAULT 0,
            css_node_key char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            error_code varchar(191) NOT NULL DEFAULT '',
            error_message text NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY processing_key (processing_key),
            KEY subsystem_state (subsystem,state),
            KEY capture_version (capture_version,processing_key),
            KEY plan_key (plan_key,processing_key),
            KEY css_node_key (css_node_key,processing_key)
        ) {$collation};");
        if (''!==(string)$wpdb->last_error) { return false; }
        foreach (self::relation_tables() as $kind=>$relations) {
            $target='dependencies'===$kind ? "dependency_key char(64) NOT NULL,\nKEY dependency_key (dependency_key,processing_key,relation_generation)"
                : "group_position int(10) unsigned NOT NULL,\nasset_hash char(64) NOT NULL,\nfile_path longblob NOT NULL,\nKEY asset_hash (asset_hash,processing_key,relation_generation)";
            dbDelta("CREATE TABLE {$relations} (
                processing_key char(64) NOT NULL,
                relation_generation char(64) NOT NULL,
                position int(10) unsigned NOT NULL,
                PRIMARY KEY  (processing_key,relation_generation,position),
                {$target}
            ) {$collation};");
            if (''!==(string)$wpdb->last_error || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($relations)))!==$relations) { return false; }
        }
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table || '' !== (string) $wpdb->last_error) { return false; }
        update_option('ultracache_processing_results_db_version', '3', false);
        return '3'===(string)get_option('ultracache_processing_results_db_version','');
    }

    /** A completed result is retained; observing it again does not enqueue it again. */
    private static function register_record($subsystem, $key, array $input, $capture_version, $plan_key, array $dependencies)
    {
        global $wpdb;
        if (!self::install()) { return new WP_Error('collector_schema_failed', 'The processing results table could not be installed. ' . $wpdb->last_error); }
        $payload=self::encode_payload($input);if (is_wp_error($payload)) { return $payload; }
        $relations=self::stage_relations($key,$dependencies,array());if (is_wp_error($relations)) { return $relations; }
        // A native interruption can leave an unreachable row after its private
        // inputs were removed. A subsequent real registration supplies fresh
        // inputs/ownership; it must not reuse the retired capture or plan.
        $renew=array();
        foreach (array('subsystem','input_payload','capture_version','plan_key','relation_generation','dependency_count','created_at') as $column) {
            $renew[]=$column.'=IF(state=\'retiring\',VALUES('.$column.'),'.$column.')';
        }
        foreach (array('result_ref'=>"''",'result_payload'=>"''",'output_available'=>'0','asset_count'=>'0','css_node_key'=>"''",
            'started_at'=>'NULL','completed_at'=>'NULL','error_code'=>"''",'error_message'=>"''") as $column=>$empty) {
            $renew[]=$column.'=IF(state=\'retiring\','.$empty.','.$column.')';
        }
        // Evaluate state last: every assignment above tests the old state.
        $renew[]="state=IF(state='retiring','queued',state)";
        $written=Ultra_Cache_Storage_Lifecycle::insert_current_rows(self::table(),array(array(
            'subsystem'=>$subsystem,'processing_key'=>$key,'state'=>'queued','input_payload'=>$payload,
            'capture_version'=>$capture_version,'plan_key'=>$plan_key,'result_ref'=>'','result_payload'=>'',
            'relation_generation'=>$relations['generation'],'dependency_count'=>count($dependencies),
            'created_at'=>gmdate('Y-m-d H:i:s'),'error_message'=>'')),implode(',',$renew),'collector_registration_failed');
        if (is_wp_error($written)) { return $written; }
        return self::get($key);
    }

    public static function register_page($subsystem, $key, $version, $plan_key = '', array $dependencies = array())
    {
        return self::register_record($subsystem,$key,array(),$version,$plan_key,$dependencies);
    }

    public static function register_asset($subsystem,$key,array $input)
    {
        return self::register_record($subsystem,$key,$input,'','',array());
    }

    public static function get($key)
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT id,subsystem,processing_key,state,capture_version,plan_key,result_ref,output_available,relation_generation,dependency_count,asset_count,css_node_key,created_at,started_at,completed_at,error_code,error_message FROM %i WHERE processing_key = %s', self::table(), $key), ARRAY_A);
        return '' === (string) $wpdb->last_error ? $row : new WP_Error('collector_result_read_failed', $wpdb->last_error);
    }

    /** Read current page/work relationships, without parsing captured HTML or running workers. */
    public static function page_progress($page = 1, $per_page = 20, $export = false)
    {
        global $wpdb;
        if (!self::install() || !Ultra_Cache_WP::ensure_cache_asset_refs_table()) {
            return new WP_Error('collector_progress_schema_failed', 'The processing progress tables are unavailable. ' . $wpdb->last_error);
        }
        $page = max(1, (int) $page); $per_page = max(1, (int) $per_page);
        $refs = Ultra_Cache_WP::get_cache_asset_refs_table_name();
        $total = $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT cache_hash,page_version) FROM %i WHERE active = 1 AND asset_bucket = 'processing-result'", $refs));
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('collector_progress_read_failed', $wpdb->last_error); }
        $page = $export ? 1 : min($page, max(1, (int) ceil((int) $total / $per_page)));
        $query = $wpdb->prepare("SELECT cache_hash,page_version,MIN(cache_rel_path) AS cache_rel_path,MIN(page_url) AS page_url,MAX(id) AS latest_id FROM %i WHERE active = 1 AND asset_bucket = 'processing-result' GROUP BY cache_hash,page_version ORDER BY latest_id DESC", $refs);
        if (!$export) { $query .= $wpdb->prepare(' LIMIT %d OFFSET %d', $per_page, ($page - 1) * $per_page); }
        $pages = $wpdb->get_results($query, ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { return new WP_Error('collector_progress_read_failed', $wpdb->last_error); }
        $items = array(); $where = array(); $args = array($refs, self::table());
        foreach ($pages as $entry) {
            $id = $entry['cache_hash'] . ':' . $entry['page_version'];
            $relative = (string) $entry['cache_rel_path'];
            $root = ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR);
            $file = ultracache_normalize_filesystem_path_for_guard(trailingslashit(ULTRACACHE_CACHE_DIR) . $relative);
            if (str_contains($relative, '..') || !ultracache_normalized_path_has_dir_prefix($file, $root)
                || !preg_match('/\Aindex-[a-f0-9]{32}\.html\z/D', basename($file))) {
                return new WP_Error('collector_progress_path_failed', 'A page progress reference is outside canonical HTML cache storage.');
            }
            $publication = ultracache_page_cache_read_publication_header($file);
            $processing = $publication['processing'] ?? array();
            $served_version = (string) ($processing['version'] ?? '');
            $url = (string) $entry['page_url'];
            $metadata_error = '' === $url ? 'The captured page URL metadata is unavailable for version ' . $entry['page_version'] . '.' : '';
            $items[$id] = array('id' => $id, 'url' => esc_url_raw($url, array('http', 'https')), 'version' => $entry['page_version'],
                'metadataError' => $metadata_error,
                'variant' => 'html', 'results' => array(),
                'publication' => array('state' => $served_version === $entry['page_version'] ? (string) ($processing['state'] ?? '') : '',
                    'current' => $served_version === $entry['page_version'], 'available' => is_array($publication),
                    'publishedAt' => !empty($publication['last_modified']) ? gmdate('c', (int) $publication['last_modified']) : null));
            if (!$export) {
                $where[] = '(r.cache_hash = %s AND r.page_version = %s)';
                $args[] = $entry['cache_hash']; $args[] = $entry['page_version'];
            }
        }
        if ($items) {
            $selection = $export ? '' : ' AND (' . implode(' OR ', $where) . ')';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT r.cache_hash,r.page_version,r.piece_id,p.subsystem,p.processing_key,p.state,p.created_at,p.started_at,p.completed_at,p.error_code,p.error_message FROM %i r LEFT JOIN %i p ON p.processing_key = r.asset_basename WHERE r.active = 1 AND r.asset_bucket = 'processing-result'" . $selection . ' ORDER BY r.id',
                $args), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return new WP_Error('collector_progress_read_failed', $wpdb->last_error); }
            foreach ($rows as $row) {
                $id = $row['cache_hash'] . ':' . $row['page_version'];
                // Captures created after the page snapshot belong to the next read.
                if (!isset($items[$id])) { continue; }
                $items[$id]['results'][] = array('subsystem' => $row['subsystem'] ?: $row['piece_id'],
                    'key' => $row['processing_key'], 'state' => $row['state'] ?: 'unavailable',
                    'createdAt' => $row['created_at'] ? str_replace(' ', 'T', $row['created_at']) . 'Z' : null,
                    'startedAt' => $row['started_at'] ? str_replace(' ', 'T', $row['started_at']) . 'Z' : null,
                    'completedAt' => $row['completed_at'] ? str_replace(' ', 'T', $row['completed_at']) . 'Z' : null,
                    'errorCode' => $row['error_code'] ?: '',
                    'errorMessage' => $row['error_message'] ?: (null === $row['state'] ? 'The referenced processing record is unavailable.' : ''));
            }
        }
        return array('items' => array_values($items), 'total' => (int) $total, 'page' => $page,
            'perPage' => $export ? count($items) : $per_page, 'observedAt' => gmdate('c'));
    }

    /** Actual database ownership, with no lease or execution deadline. */
    public static function start($key)
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET state = \'running\',started_at = %s,completed_at = NULL,error_code = \'\',error_message = \'\' WHERE processing_key = %s AND state = \'queued\' AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            self::table(), gmdate('Y-m-d H:i:s'), $key
        ));
        $failure=Ultra_Cache_Storage_Lifecycle::mutation_failure($changed,'collector_start_failed');
        if (is_wp_error($failure)) { return $failure; }
        return 1 === $changed;
    }

    public static function finish($key, $result_ref, $failure = null, $dependencies = null)
    {
        global $wpdb;
        $values = array('state' => is_wp_error($failure) ? 'failed' : 'done', 'result_ref' => $result_ref,
            'completed_at' => gmdate('Y-m-d H:i:s'),
            'error_code' => is_wp_error($failure) ? $failure->get_error_code() : '',
            'error_message' => is_wp_error($failure) ? implode('; ', $failure->get_error_messages()) : '');
        if (is_array($dependencies)) {
            $relations=self::stage_relations($key,$dependencies,array());if (is_wp_error($relations)) { return $relations; }
            $values['relation_generation']=$relations['generation'];$values['dependency_count']=count($dependencies);$values['asset_count']=0;
        }
        $saved=Ultra_Cache_Storage_Lifecycle::update_current_row(self::table(),$values,array('processing_key'=>$key),'collector_completion_failed');
        if (is_wp_error($saved)) { return $saved; }
        return true;
    }

    /** Caller owns the actual output mutex; missing output/interrupted work may run again. */
    public static function queue_again($key)
    {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state = 'queued',result_ref = '',result_payload = '',output_available = 0,started_at = NULL,completed_at = NULL WHERE processing_key = %s AND " . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            self::table(), $key
        ));
        return Ultra_Cache_Storage_Lifecycle::mutation_failure($changed,'collector_requeue_failed') ?? true;
    }
}
