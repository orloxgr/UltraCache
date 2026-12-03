<?php
/** Session-only SQL reachability; no site-sized graph is materialized in PHP. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Collector_Reachability_Trait
{
    private static function graph_query($sql)
    {
        global $wpdb;
        $changed=$wpdb->query($sql);
        if (false===$changed) { throw new RuntimeException('Collector reachability SQL failed: '.$wpdb->last_error); }
        return (int)$changed;
    }

    private static function graph_rows($sql)
    {
        global $wpdb;
        $rows=$wpdb->get_results($sql,ARRAY_A);
        if (''!==(string)$wpdb->last_error) { throw new RuntimeException('Collector reachability read failed: '.$wpdb->last_error); }
        return $rows;
    }

    private static function graph_root($live,$kind,$key)
    {
        global $wpdb;
        if (''===$key) { return; }
        if (!preg_match('/\A[a-f0-9]{64}\z/D',$key)) { throw new RuntimeException('Invalid collector reachability identity.'); }
        self::graph_query($wpdb->prepare('INSERT IGNORE INTO %i (kind,node_key) VALUES (%s,%s)',$live,$kind,$key));
    }

    /** Caller owns operation EX, then CSS and metadata/publication ownership. */
    private static function collect_graph($collector,$processing,array &$counts,callable $publication,callable $source_current,callable $remove)
    {
        global $wpdb;
        $live=ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_collector_reachable','collector-retention');
        $next=ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_collector_frontier','collector-retention');
        if (''===$live||''===$next) { throw new RuntimeException('Collector reachability table identity is unavailable.'); }
        $t=Ultra_Cache_Collector_Store::tables();$results=Ultra_Cache_Processing_Results::table();
        $relations=Ultra_Cache_Processing_Results::relation_tables();
        try {
            foreach (array($live,$next) as $table) {
                self::graph_query($wpdb->prepare('CREATE TEMPORARY TABLE %i (kind varchar(8) NOT NULL,node_key char(64) NOT NULL,PRIMARY KEY (kind,node_key)) ENGINE=InnoDB ' . ultracache_sql_charset_collate(),$table));
            }
            if (!Ultra_Cache_WP::ensure_cache_asset_refs_table()) { throw new RuntimeException('Collector retention references are unavailable. '.$wpdb->last_error); }
            $refs=Ultra_Cache_WP::get_cache_asset_refs_table_name();
            foreach (array('capture'=>'page_version','result'=>'asset_basename') as $kind=>$column) {
                self::graph_query($wpdb->prepare("INSERT IGNORE INTO %i (kind,node_key) SELECT %s,{$column} FROM %i WHERE asset_bucket='processing-result' AND (active=1 OR protect_until>=%s) AND {$column}<>''",$live,$kind,$refs,current_time('mysql')));
            }
            if ($collector) {
                // One actual publication read per distinct cache path, even when
                // many generations share it. It survives a failed SQL ref write.
                $cursor='';
                do {
                    $rows=self::graph_rows($wpdb->prepare('SELECT cache_hash,MIN(cache_rel_path) AS cache_rel_path FROM %i WHERE cache_hash>%s GROUP BY cache_hash ORDER BY cache_hash LIMIT 256',$t['captures'],$cursor));
                    foreach ($rows as $row) { self::graph_root($live,'capture',$publication($row['cache_rel_path']));$cursor=$row['cache_hash']; }
                } while (count($rows)===256);
            }
            if ($processing) {
                // Local fonts remain useful without cached HTML. Their jobs and
                // completed output are owned by the optimization, not a page pin.
                self::graph_query($wpdb->prepare("INSERT IGNORE INTO %i (kind,node_key) SELECT 'result',processing_key FROM %i WHERE subsystem=%s", $live, $results, 'google-fonts'));
                // Durable queued work can exist without any cached HTML (fonts
                // with HTML cache OFF). Retain its actual, unpurged source, never
                // infer ownership or validity from an arbitrary age.
                $cursor='';
                do {
                    $join=$collector ? " LEFT JOIN {$t['captures']} c ON c.version=r.capture_version LEFT JOIN {$t['contexts']} x ON x.context_key=c.context_key" : '';
                    $fields=$collector ? ',c.source_proof,x.page_url' : '';
                    $rows=self::graph_rows($wpdb->prepare("SELECT r.processing_key,r.subsystem,r.capture_version,r.input_payload{$fields} FROM %i r{$join} WHERE r.processing_key>%s AND ((r.state IN ('queued','running') AND r.capture_version<>'') OR (r.subsystem='php-session-profile' AND r.state IN ('queued','running','done','failed'))) ORDER BY r.processing_key LIMIT 256",$results,$cursor));
                    foreach ($rows as $row) {
                        if (''!==$row['capture_version']) {
                            $source=json_decode($row['source_proof']??'',true);
                            if (!is_array($source)||empty($row['page_url'])) { throw new RuntimeException('Pending collector source metadata is unavailable.'); }
                            $input=array('version'=>$row['capture_version'],'url'=>$row['page_url'],'source'=>$source);
                        } else { $input=json_decode($row['input_payload'],true); }
                        if (!is_array($input)) { throw new RuntimeException('Pending collector input is invalid.'); }
                        if ($source_current($input)) { self::graph_root($live,'result',$row['processing_key']); }
                        $cursor=$row['processing_key'];
                    }
                } while (count($rows)===256);
            }
            $edges=array();
            if ($collector) {
                $edges[]=array('plan',"SELECT c.current_plan FROM {$live} l JOIN {$t['captures']} c ON c.version=l.node_key WHERE l.kind='capture' AND c.current_plan<>''");
                $edges[]=array('capture',"SELECT p.capture_version FROM {$live} l JOIN {$t['plans']} p ON p.plan_key=l.node_key WHERE l.kind='plan'");
                $edges[]=array('result',"SELECT j.processing_key FROM {$live} l JOIN {$t['jobs']} j ON j.plan_key=l.node_key WHERE l.kind='plan'");
            }
            if ($processing) {
                foreach (array('capture'=>'capture_version','plan'=>'plan_key') as $kind=>$column) {
                    $edges[]=array($kind,"SELECT r.{$column} FROM {$live} l JOIN {$results} r ON r.processing_key=l.node_key WHERE l.kind='result' AND r.{$column}<>''");
                }
                $edges[]=array('result',"SELECT d.dependency_key FROM {$live} l JOIN {$results} r ON r.processing_key=l.node_key JOIN {$relations['dependencies']} d ON d.processing_key=r.processing_key AND d.relation_generation=r.relation_generation WHERE l.kind='result'");
            }
            do {
                self::graph_query($wpdb->prepare('DELETE FROM %i',$next));
                foreach ($edges as $edge) {
                    self::graph_query($wpdb->prepare('INSERT IGNORE INTO %i (kind,node_key) SELECT %s,'.substr($edge[1],7),$next,$edge[0]));
                }
                $added=self::graph_query($wpdb->prepare('INSERT IGNORE INTO %i (kind,node_key) SELECT kind,node_key FROM %i',$live,$next));
            } while ($added>0);

            if ($processing) {
                $missing=self::graph_rows($wpdb->prepare("SELECT r.processing_key FROM %i l JOIN %i r ON r.processing_key=l.node_key WHERE l.kind='result' AND r.dependency_count<>(SELECT COUNT(*) FROM %i d WHERE d.processing_key=r.processing_key AND d.relation_generation=r.relation_generation) LIMIT 1",$live,$results,$relations['dependencies']));
                if ($missing) { throw new RuntimeException('Retained processing dependency relationships are incomplete.'); }
            }
            if ($collector) {
                $missing=self::graph_rows($wpdb->prepare("SELECT p.plan_key FROM %i l JOIN %i p ON p.plan_key=l.node_key WHERE l.kind='plan' AND p.job_count<>(SELECT COUNT(*) FROM %i j WHERE j.plan_key=p.plan_key) LIMIT 1",$live,$t['plans'],$t['jobs']));
                if ($missing) { throw new RuntimeException('Retained collector plan relationships are incomplete.'); }
            }

            if ($processing) {
                $done=self::collect_keys($results,'processing_key',"NOT EXISTS (SELECT 1 FROM {$live} l WHERE l.kind='result' AND l.node_key=t.processing_key)",array(),$counts,'results',static function ($keys) use ($remove,$results,$wpdb,&$counts) {
                    $holders=implode(',',array_fill(0,count($keys),'%s'));
                    $changed=self::mutate($wpdb->prepare("UPDATE %i SET state='retiring' WHERE processing_key IN ({$holders}) AND ".Ultra_Cache_Storage_Lifecycle::request_write_clause(),array_merge(array($results),$keys)),'mark_results',$counts);
                    if (is_wp_error($changed)) { return $changed; }
                    foreach ($keys as $key) { $remove('result',$key); }
                });
                if (is_wp_error($done)) { return $done; }
            }
            // Only now is deletion possible. Projection HTML may be shared by
            // multiple plans, so its hash has an explicit reverse owner index.
            if ($collector) {
                $cursor='';
                do {
                    $rows=self::graph_rows($wpdb->prepare("SELECT p.plan_key,p.processing_html_ref,p.processing_html_key FROM %i p WHERE p.plan_key>%s AND NOT EXISTS (SELECT 1 FROM %i l WHERE l.kind='plan' AND l.node_key=p.plan_key) ORDER BY p.plan_key LIMIT 256",$t['plans'],$cursor,$live));
                    if ($rows) {
                        $holders=implode(',',array_fill(0,count($rows),'%s'));
                        $owned=self::graph_rows($wpdb->prepare("SELECT p.processing_html_key FROM %i p JOIN %i l ON l.kind='plan' AND l.node_key=p.plan_key WHERE p.processing_html_key IN ({$holders}) GROUP BY p.processing_html_key",array_merge(array($t['plans'],$live),array_column($rows,'processing_html_key'))));
                        $owned=array_fill_keys(array_column($owned,'processing_html_key'),true);
                        foreach ($rows as $row) {
                            if (!isset($owned[$row['processing_html_key']])&&str_starts_with($row['processing_html_ref'],'results/')) { $remove('projection',$row['processing_html_ref']); }
                        }
                        $keys=array_column($rows,'plan_key');
                        foreach (array('jobs','plans') as $kind) {
                            $changed=self::mutate($wpdb->prepare("DELETE FROM %i WHERE plan_key IN ({$holders}) AND ".Ultra_Cache_Storage_Lifecycle::request_write_clause(),array_merge(array($t[$kind]),$keys)),'delete_'.$kind,$counts);
                            if (is_wp_error($changed)) { return $changed; }
                            $counts[$kind]=($counts[$kind]??0)+(int)$changed;
                        }
                        $cursor=(string)end($keys);
                    }
                } while (count($rows)===256);
                $done=self::collect_keys($t['captures'],'version',"NOT EXISTS (SELECT 1 FROM {$live} l WHERE l.kind='capture' AND l.node_key=t.version)",array(),$counts,'captures',static function ($keys) use ($remove) { foreach ($keys as $key) { $remove('capture',$key); } });
                if (is_wp_error($done)) { return $done; }
            }
            return true;
        } finally {
            // Session-only sets are not durable runtime state and cannot survive
            // a dead SQL connection. Never drop a permanent table by this name.
            foreach (array($next,$live) as $table) { $wpdb->query($wpdb->prepare('DROP TEMPORARY TABLE IF EXISTS %i',$table)); }
        }
    }
}
