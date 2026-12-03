<?php
/** Per-result payloads and immutable, indexed result/resource relationships. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__).'/storage/class-css-build-store.php';

trait Ultra_Cache_Processing_Output_Trait
{
    public static function relation_tables()
    {
        global $wpdb;
        return array('dependencies'=>ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_processing_dependencies','processing_dependencies'),
            'assets'=>ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_processing_assets','processing_assets'));
    }

    private static function encode_payload(array $payload)
    {
        $encoded=wp_json_encode($payload);
        return is_string($encoded) ? $encoded : new WP_Error('collector_payload_encoding_failed',json_last_error_msg());
    }

    private static function stage_relations($key,array $dependencies,array $assets)
    {
        global $wpdb;
        $encoded=self::encode_payload(array('dependencies'=>array_values($dependencies),'assets'=>$assets));
        if (is_wp_error($encoded)) { return $encoded; }
        $generation=hash('sha256',$encoded);$tables=self::relation_tables();
        $rows=array('dependencies'=>array(),'assets'=>array());
        foreach (array_values($dependencies) as $position=>$dependency) {
            $rows['dependencies'][]=array('processing_key'=>$key,'relation_generation'=>$generation,'position'=>$position,'dependency_key'=>$dependency);
        }
        foreach ($assets as $position=>$asset) {
            $rows['assets'][]=array('processing_key'=>$key,'relation_generation'=>$generation,'position'=>$position,
                'group_position'=>$asset['group'],'asset_hash'=>hash('sha256',wp_normalize_path($asset['file'])),'file_path'=>$asset['file']);
        }
        foreach ($rows as $kind=>$records) {
            foreach (array_chunk($records,256) as $batch) {
                $saved=Ultra_Cache_Storage_Lifecycle::insert_current_rows($tables[$kind],$batch,'processing_key=VALUES(processing_key)','collector_relationship_write_failed');
                if (is_wp_error($saved)) { return $saved; }
            }
        }
        return array('generation'=>$generation);
    }

    private static function read_relations(array $row,$kind)
    {
        global $wpdb;
        $tables=self::relation_tables();$fields='dependencies'===$kind ? 'dependency_key' : 'group_position,file_path';
        $records=$wpdb->get_results($wpdb->prepare('SELECT '.$fields.' FROM %i WHERE processing_key=%s AND relation_generation=%s ORDER BY position',
            $tables[$kind],$row['processing_key'],$row['relation_generation']),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return new WP_Error('collector_relationship_read_failed',$wpdb->last_error); }
        $expected='dependencies'===$kind ? $row['dependency_count'] : $row['asset_count'];
        return count($records)===(int)$expected ? $records : new WP_Error('collector_relationship_missing','A processing result relationship is missing.');
    }

    public static function dependencies(array $row)
    {
        $records=self::read_relations($row,'dependencies');
        return is_wp_error($records) ? $records : array_column($records,'dependency_key');
    }

    public static function input($key)
    {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare('SELECT input_payload FROM %i WHERE processing_key=%s',self::table(),$key),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return new WP_Error('collector_input_read_failed',$wpdb->last_error); }
        $input=$row ? json_decode($row['input_payload'],true) : null;
        return is_array($input) ? $input : new WP_Error('collector_input_missing','The processing input is unavailable or invalid.');
    }

    /** The actual result mutex is owned by the caller; row selection commits last. */
    public static function finish_output($key,array $output)
    {
        global $wpdb;
        $row=self::get($key);if (is_wp_error($row)) { return $row; }
        if (!$row) { return new WP_Error('collector_result_missing','The processing result is unavailable.'); }
        $dependencies=$output['result_dependencies']??self::dependencies($row);
        if (is_wp_error($dependencies)) { return $dependencies; }
        $assets=array();$group_position=0;
        if (isset($output['groups'])) { foreach ($output['groups'] as &$group) {
            if (array_key_exists('assets',$group)) {
                foreach ($group['assets'] as $file) { $assets[]=array('group'=>$group_position,'file'=>$file); }
                $group['assets']=null;
            }
            ++$group_position;
        } }
        unset($group);
        $css_node=(string)($output['css_node_key']??'');
        if (''!==$css_node) {
            $present=Ultra_Cache_CSS_Build_Store::has_node($css_node);
            if (is_wp_error($present)) { return $present; }
            if (!$present) { return new WP_Error('collector_css_node_missing','The processing result CSS node is unavailable.'); }
        }
        unset($output['result_dependencies'],$output['css_node_key']);
        $payload=self::encode_payload($output);if (is_wp_error($payload)) { return $payload; }
        $relations=self::stage_relations($key,$dependencies,$assets);if (is_wp_error($relations)) { return $relations; }
        $saved=Ultra_Cache_Storage_Lifecycle::update_current_row(self::table(),array('state'=>'done','result_ref'=>'','result_payload'=>$payload,'output_available'=>1,
            'relation_generation'=>$relations['generation'],'dependency_count'=>count($dependencies),'asset_count'=>count($assets),
            'css_node_key'=>$css_node,'completed_at'=>gmdate('Y-m-d H:i:s'),'error_code'=>'','error_message'=>''),array('processing_key'=>$key),'collector_completion_failed');
        if (is_wp_error($saved)) { return $saved; }
        return true;
    }

    public static function output($key)
    {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare('SELECT processing_key,state,result_payload,output_available,relation_generation,dependency_count,asset_count,css_node_key FROM %i WHERE processing_key=%s',self::table(),$key),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return new WP_Error('collector_output_read_failed',$wpdb->last_error); }
        if (!$row || 'done'!==$row['state'] || empty($row['output_available'])) { return new WP_Error('collector_output_missing','The processing output is unavailable.'); }
        $output=json_decode($row['result_payload'],true);
        if (!is_array($output)) { return new WP_Error('collector_output_invalid','The processing output is invalid.'); }
        $assets=self::read_relations($row,'assets');if (is_wp_error($assets)) { return $assets; }
        $dependencies=self::dependencies($row);if (is_wp_error($dependencies)) { return $dependencies; }
        $group_position=0;$groups=array();
        foreach ($assets as $asset) { $groups[(int)$asset['group_position']][]=$asset['file_path']; }
        if (isset($output['groups'])) { foreach ($output['groups'] as &$group) {
            if (array_key_exists('assets',$group)) { $group['assets']=$groups[$group_position]??array(); }
            ++$group_position;
        } }
        unset($group);
        $output['result_dependencies']=$dependencies;
        if (''!==$row['css_node_key']) {
            $node=Ultra_Cache_CSS_Build_Store::get_node($row['css_node_key']);if (is_wp_error($node)) { return $node; }
            $output['css_bundle']=array_merge($node,$output['css_bundle']??array());
        }
        return $output;
    }
}
