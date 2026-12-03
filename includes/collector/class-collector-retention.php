<?php
/** Indexed orphan reclamation; caller owns the actual collector operation barrier. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-collector-reachability-trait.php';

final class Ultra_Cache_Collector_Retention
{
    use Ultra_Cache_Collector_Reachability_Trait;
    private static function failure($stage,array $counts)
    {
        global $wpdb;
        return new WP_Error('collector_retention_'.$stage,$wpdb->last_error,array('deleted'=>$counts,'stage'=>$stage));
    }

    /** Durable deletes/updates use authority in the statement, not the earlier scan. */
    private static function mutate($sql,$stage,array $counts)
    {
        global $wpdb;
        $suppressed=$wpdb->suppress_errors(true);
        try { $changed=$wpdb->query($sql); }
        finally { $wpdb->suppress_errors($suppressed); }
        $failure=Ultra_Cache_Storage_Lifecycle::mutation_failure($changed,'collector_retention_'.$stage);
        if (is_wp_error($failure)) { $failure->add_data(array('deleted'=>$counts,'stage'=>$stage));return $failure; }
        return $changed;
    }

    /** Parent-key pages never load registry trees or an entire site into PHP. */
    private static function collect_keys($table,$column,$predicate,array $children,array &$counts,$label,$before_delete=null)
    {
        global $wpdb;
        $cursor='';
        do {
            $keys=$wpdb->get_col($wpdb->prepare('SELECT t.'.$column.' FROM %i t WHERE t.'.$column.'>%s AND '.$predicate.' GROUP BY t.'.$column.' ORDER BY t.'.$column.' LIMIT 256',$table,$cursor));
            if (''!==(string)$wpdb->last_error) { return self::failure('read_'.$label,$counts); }
            if (!$keys) { break; }
            if (is_callable($before_delete)) {
                $prepared=$before_delete($keys);
                if (is_wp_error($prepared)) { return $prepared; }
            }
            $holders=implode(',',array_fill(0,count($keys),'%s'));
            foreach ($children as $child_label=>$child) {
                $deleted=self::mutate($wpdb->prepare('DELETE FROM %i WHERE '.$child[1].' IN ('.$holders.') AND '.Ultra_Cache_Storage_Lifecycle::request_write_clause(),array_merge(array($child[0]),$keys)),'delete_'.$child_label,$counts);
                if (is_wp_error($deleted)) { return $deleted; }
                $counts[$child_label]=($counts[$child_label]??0)+(int)$deleted;
            }
            $deleted=self::mutate($wpdb->prepare('DELETE FROM %i WHERE '.$column.' IN ('.$holders.') AND '.Ultra_Cache_Storage_Lifecycle::request_write_clause(),array_merge(array($table),$keys)),'delete_'.$label,$counts);
            if (is_wp_error($deleted)) { return $deleted; }
            $counts[$label]=($counts[$label]??0)+(int)$deleted;$cursor=(string)end($keys);
        } while (count($keys)===256);
        return true;
    }

    private static function collect_generations($table,$results,array &$counts,$label)
    {
        global $wpdb;
        $key=$generation='';
        do {
            $rows=$wpdb->get_results($wpdb->prepare('SELECT t.processing_key,t.relation_generation FROM %i t WHERE (t.processing_key>%s OR (t.processing_key=%s AND t.relation_generation>%s))'
                .' AND NOT EXISTS (SELECT 1 FROM %i live WHERE live.processing_key=t.processing_key AND live.relation_generation=t.relation_generation)'
                .' GROUP BY t.processing_key,t.relation_generation ORDER BY t.processing_key,t.relation_generation LIMIT 256',$table,$key,$key,$generation,$results),ARRAY_A);
            if (''!==(string)$wpdb->last_error) { return self::failure('read_'.$label,$counts); }
            if (!$rows) { break; }
            $values=array($table);$where=array();
            foreach ($rows as $row) {
                $where[]='(processing_key=%s AND relation_generation=%s)';$values[]=$row['processing_key'];$values[]=$row['relation_generation'];
            }
            $deleted=self::mutate($wpdb->prepare('DELETE FROM %i WHERE ('.implode(' OR ',$where).') AND '.Ultra_Cache_Storage_Lifecycle::request_write_clause(),$values),'delete_'.$label,$counts);
            if (is_wp_error($deleted)) { return $deleted; }
            $counts[$label]=($counts[$label]??0)+(int)$deleted;
            $last=end($rows);$key=$last['processing_key'];$generation=$last['relation_generation'];
        } while (count($rows)===256);
        return true;
    }

    public static function collect_orphans(callable $publication,callable $source_current,callable $remove)
    {
        $counts=array();$collector=(string)get_option('ultracache_collector_store_schema','');
        $processing=(string)get_option('ultracache_processing_results_db_version','');
        if ((''!==$collector&&Ultra_Cache_Collector_Store::SCHEMA!==$collector)||(''!==$processing&&'3'!==$processing)) {
            return new WP_Error('collector_retention_schema','The collector storage revision is not ready for retention.');
        }
        try { $graph=self::collect_graph(''!==$collector,''!==$processing,$counts,$publication,$source_current,$remove); }
        catch (Throwable $failure) { return new WP_Error('collector_retention_graph',$failure->getMessage(),array('deleted'=>$counts,'stage'=>'graph')); }
        if (is_wp_error($graph)) { return $graph; }
        if (''!==$collector) {
            $t=Ultra_Cache_Collector_Store::tables();$results=Ultra_Cache_Processing_Results::table();
            $specs=array(
                // Private source observations are short-lived collector input,
                // not cache objects. Retire abandoned and consumed attempts.
                'session_observations'=>array('observation_key','t.created_at<' . (int) (time()-DAY_IN_SECONDS),array()),
                'plans'=>array('plan_key',"NOT EXISTS (SELECT 1 FROM {$t['captures']} owner WHERE owner.current_plan=t.plan_key)"
                    .(''!==$processing?" AND NOT EXISTS (SELECT 1 FROM {$results} result WHERE result.plan_key=t.plan_key)":''),array('jobs'=>array($t['jobs'],'plan_key'))),
                'jobs'=>array('plan_key',"NOT EXISTS (SELECT 1 FROM {$t['plans']} owner WHERE owner.plan_key=t.plan_key)",array()),
                'contexts'=>array('context_key',"NOT EXISTS (SELECT 1 FROM {$t['captures']} owner WHERE owner.context_key=t.context_key)",array()),
                'registries'=>array('registry_key',"NOT EXISTS (SELECT 1 FROM {$t['contexts']} owner WHERE owner.scripts_key=t.registry_key)"
                    ." AND NOT EXISTS (SELECT 1 FROM {$t['contexts']} owner WHERE owner.styles_key=t.registry_key)",array('members'=>array($t['members'],'registry_key'))),
                'members'=>array('registry_key',"NOT EXISTS (SELECT 1 FROM {$t['registries']} owner WHERE owner.registry_key=t.registry_key)",array()),
                'assets'=>array('asset_key',"NOT EXISTS (SELECT 1 FROM {$t['members']} owner WHERE owner.asset_key=t.asset_key)",array())
            );
            foreach ($specs as $kind=>$spec) {
                $done=self::collect_keys($t[$kind],$spec[0],$spec[1],$spec[2],$counts,$kind);
                if (is_wp_error($done)) { return $done; }
            }
        }
        if (''!==$processing) {
            foreach (Ultra_Cache_Processing_Results::relation_tables() as $kind=>$table) {
                $done=self::collect_generations($table,Ultra_Cache_Processing_Results::table(),$counts,'processing_'.$kind);
                if (is_wp_error($done)) { return $done; }
            }
        }
        return array('success'=>true,'skipped'=>false,'deleted'=>$counts,'retryNeeded'=>false,'backlogLikely'=>false);
    }
}
