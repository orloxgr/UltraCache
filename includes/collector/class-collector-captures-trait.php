<?php
/** Capture documents and immutable processing plans reference shared render contexts. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Collector_Captures_Trait
{
    public static function save_capture(array $page)
    {
        $context_key=self::save_context($page);
        if (is_wp_error($context_key)) { return $context_key; }
        $source=self::encode($page['source']);$subsystems=self::encode($page['subsystems']);
        if (is_wp_error($source)) { return $source; }
        if (is_wp_error($subsystems)) { return $subsystems; }
        $saved=self::insert_rows('captures',array(array('version'=>$page['version'],'context_key'=>$context_key,
            'context_identity'=>$page['context_identity'],'html_ref'=>$page['html_ref'],
            'cache_hash'=>sha1($page['cache_rel_path']),'cache_rel_path'=>$page['cache_rel_path'],
            'source_proof'=>$source,'subsystems'=>$subsystems,'build_css_bundle'=>(int)!empty($page['build_css_bundle']),
            'force_static_alias'=>(int)!empty($page['force_apache_static_alias']),'current_plan'=>'',
            'created_at'=>strtotime($page['created_at']))),'version');
        return is_wp_error($saved) ? $saved : $page['version'];
    }

    /** A plan identity contains references and ordered work, never the registry tree. */
    public static function plan_key(array $page)
    {
        $identity=self::encode(array('capture'=>$page['version'],'html'=>$page['processing_html_ref'],
            'jobs'=>$page['jobs'],'error'=>$page['collection_error']??''));
        return is_wp_error($identity) ? $identity : hash('sha256',$identity);
    }

    /** Stage the immutable plan/members before atomically selecting it on the capture. */
    public static function save_plan(array $page)
    {
        global $wpdb;
        $ready=self::install();if (is_wp_error($ready)) { return $ready; }
        $key=self::plan_key($page);if (is_wp_error($key)) { return $key; }
        $jobs=array();
        foreach ($page['jobs'] as $subsystem=>$result) {
            $jobs[]=array('plan_key'=>$key,'position'=>count($jobs),'subsystem'=>$subsystem,'processing_key'=>$result);
        }
        $saved=self::insert_rows('jobs',$jobs,'plan_key');
        if (is_wp_error($saved)) { return $saved; }
        $saved=self::insert_rows('plans',array(array('plan_key'=>$key,'capture_version'=>$page['version'],
            'processing_html_ref'=>$page['processing_html_ref'],'collection_error'=>$page['collection_error']??'',
            'processing_html_key'=>hash('sha256',$page['processing_html_ref']),
            'job_count'=>count($jobs))),'plan_key');
        if (is_wp_error($saved)) { return $saved; }
        $tables=self::tables();
        $selected=Ultra_Cache_Storage_Lifecycle::update_current_row($tables['captures'],array('current_plan'=>$key),array('version'=>$page['version']),'collector_store_select_plan');
        if (is_wp_error($selected)) { return $selected; }
        // Zero affected rows also means an idempotent selection. A missing capture
        // is different and must not leave a silently disconnected plan.
        $selected=$wpdb->get_var($wpdb->prepare('SELECT current_plan FROM %i WHERE version=%s',$tables['captures'],$page['version']));
        if (''!==(string)$wpdb->last_error) { return self::failure('read_plan_selection'); }
        return $selected===$key ? $key : self::failure('capture_missing','The capture for this processing plan is unavailable.');
    }

    private static function reconstruct_capture(array $row)
    {
        $source=json_decode($row['source_proof'],true);$subsystems=json_decode($row['subsystems'],true);
        if (!is_array($source)||!is_array($subsystems)) { return self::failure('capture_payload','The captured source metadata is invalid.'); }
        $context=self::get_context($row['context_key']);
        if (is_wp_error($context)) { return $context; }
        return $context+array('version'=>$row['version'],'context_identity'=>$row['context_identity'],
            'context_key'=>$row['context_key'],'html_ref'=>$row['html_ref'],
            'cache_rel_path'=>$row['cache_rel_path'],
            'source'=>$source,'subsystems'=>$subsystems,'build_css_bundle'=>(bool)$row['build_css_bundle'],
            'force_apache_static_alias'=>(bool)$row['force_static_alias'],'created_at'=>gmdate('c',(int)$row['created_at']),
            'processing_html_ref'=>$row['html_ref'],'jobs'=>array());
    }

    public static function get_capture($version)
    {
        global $wpdb;
        $ready=self::install();if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE version=%s',$tables['captures'],$version),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_capture'); }
        return $row ? self::reconstruct_capture($row) : self::failure('capture_missing','The captured page is unavailable.');
    }

    private static function read_plan($key,$current)
    {
        global $wpdb;
        $ready=self::install();if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $condition=$current ? 'c.version=%s AND p.plan_key=c.current_plan' : 'p.plan_key=%s';
        $row=$wpdb->get_row($wpdb->prepare('SELECT c.*,p.plan_key,p.processing_html_ref,p.collection_error,p.job_count FROM %i c INNER JOIN %i p ON p.capture_version=c.version WHERE '.$condition,
            $tables['captures'],$tables['plans'],$key),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_plan'); }
        if (!$row) { return self::failure('plan_missing','The captured processing plan is unavailable.'); }
        $page=self::reconstruct_capture($row);if (is_wp_error($page)) { return $page; }
        $jobs=$wpdb->get_results($wpdb->prepare('SELECT subsystem,processing_key FROM %i WHERE plan_key=%s ORDER BY position',$tables['jobs'],$row['plan_key']),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_jobs'); }
        foreach ($jobs as $job) { $page['jobs'][$job['subsystem']]=$job['processing_key']; }
        if (count($page['jobs'])!==(int)$row['job_count']) { return self::failure('jobs_missing','Captured processing plan members are missing.'); }
        $page['processing_html_ref']=$row['processing_html_ref'];$page['plan_key']=$row['plan_key'];
        if (''!==$row['collection_error']) { $page['collection_error']=$row['collection_error']; }
        return $page;
    }

    public static function get_plan($key) { return self::read_plan($key,false); }
    public static function get_current_plan($version) { return self::read_plan($version,true); }
}
