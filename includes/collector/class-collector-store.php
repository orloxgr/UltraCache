<?php
/** Immutable render contexts and shared native WordPress dependency registries. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-collector-captures-trait.php';
require_once __DIR__.'/class-collector-session-observations-trait.php';

final class Ultra_Cache_Collector_Store
{
    use Ultra_Cache_Collector_Captures_Trait;
    use Ultra_Cache_Collector_Session_Observations_Trait;
    const SCHEMA = '5';

    public static function tables()
    {
        global $wpdb;
        $tables = array();
        foreach (array('contexts','registries','assets','members','captures','plans','jobs','session_observations') as $kind) {
            $tables[$kind] = ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_collector_'.$kind,'collector_'.$kind);
        }
        return $tables;
    }

    /** Clear page captures/work; font optimization has its own source lifetime. */
    public static function purge()
    {
        $cleared = Ultra_Cache_Storage_Lifecycle::clear_cache_tables(array_values(self::tables()));
        $processing = Ultra_Cache_Processing_Results::purge_page_cache_results();
        $failures = array();
        foreach (array($cleared, $processing) as $result) {
            if (is_wp_error($result)) { $failures[] = $result->get_error_message(); }
        }
        return $failures ? new WP_Error('collector_cache_purge_failed', implode('; ', $failures)) : true;
    }

    private static function failure($stage,$message = '')
    {
        global $wpdb;
        return new WP_Error('collector_store_'.$stage,$message ?: (string)$wpdb->last_error,array('stage'=>$stage));
    }

    public static function install($initialize = false)
    {
        global $wpdb;
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return self::failure('uninstall','Collector storage cannot be created during uninstall.');
        }
        if (!$initialize) {
            return self::SCHEMA===(string)get_option('ultracache_collector_store_schema','')
                ? true : self::failure('schema','Collector storage has not been initialized.');
        }
        $tables=self::tables();
        if (in_array('',$tables,true) || !ultracache_require_wordpress_admin_include('upgrade.php','dbDelta')) {
            return self::failure('schema','Collector storage could not be initialized.');
        }
        $definitions=array(
            'session_observations'=>"observation_key char(64) NOT NULL,
                owner_key char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                page_url longblob NOT NULL,
                settings_identity char(64) NOT NULL,
                source_kind varchar(12) NOT NULL,
                source_state varchar(16) NOT NULL,
                body_facts longblob NOT NULL,
                session_facts longblob NOT NULL,
                created_at bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (observation_key),
                KEY page_context (url_hash,settings_identity,observation_key),
                KEY created_at (created_at,observation_key)",
            'contexts'=>"context_key char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                page_url longblob NOT NULL,
                settings_identity char(64) NOT NULL,
                capture_id varbinary(64) NOT NULL,
                scripts_key char(64) NOT NULL,
                styles_key char(64) NOT NULL,
                payload longblob NOT NULL,
                created_at bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (context_key),
                KEY page_context (url_hash,settings_identity,context_key),
                KEY scripts_key (scripts_key),
                KEY styles_key (styles_key),
                KEY created_at (created_at,context_key)",
            'registries'=>"registry_key char(64) NOT NULL,
                registry_kind varchar(8) NOT NULL,
                member_count int(10) unsigned NOT NULL,
                payload longblob NOT NULL,
                PRIMARY KEY  (registry_key)",
            'assets'=>"asset_key char(64) NOT NULL,
                handle longblob NOT NULL,
                source_hash char(64) NOT NULL,
                source_url longblob NOT NULL,
                payload longblob NOT NULL,
                PRIMARY KEY  (asset_key),
                KEY source_hash (source_hash,asset_key)",
            'members'=>"registry_key char(64) NOT NULL,
                position int(10) unsigned NOT NULL,
                asset_key char(64) NOT NULL,
                PRIMARY KEY  (registry_key,position),
                KEY asset_key (asset_key,registry_key)",
            'captures'=>"version char(64) NOT NULL,
                context_key char(64) NOT NULL,
                context_identity char(64) NOT NULL,
                html_ref longblob NOT NULL,
                cache_hash char(40) NOT NULL,
                cache_rel_path longblob NOT NULL,
                source_proof longblob NOT NULL,
                subsystems longblob NOT NULL,
                build_css_bundle tinyint(1) NOT NULL,
                force_static_alias tinyint(1) NOT NULL,
                current_plan char(64) NOT NULL DEFAULT '',
                created_at bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (version),
                KEY context_key (context_key,version),
                KEY current_plan (current_plan),
                KEY cache_hash (cache_hash,version),
                KEY created_at (created_at,version)",
            'plans'=>"plan_key char(64) NOT NULL,
                capture_version char(64) NOT NULL,
                processing_html_ref longblob NOT NULL,
                processing_html_key char(64) NOT NULL,
                collection_error longblob NOT NULL,
                job_count int(10) unsigned NOT NULL,
                PRIMARY KEY  (plan_key),
                KEY capture_version (capture_version,plan_key),
                KEY processing_html_key (processing_html_key,plan_key)",
            'jobs'=>"plan_key char(64) NOT NULL,
                position int(10) unsigned NOT NULL,
                subsystem varchar(64) NOT NULL,
                processing_key char(64) NOT NULL,
                PRIMARY KEY  (plan_key,position),
                KEY processing_key (processing_key,plan_key)"
        );
        $suppressed=$wpdb->suppress_errors(true);
        try {
            $collation=ultracache_sql_charset_collate();
            foreach ($definitions as $kind=>$definition) {
                dbDelta("CREATE TABLE {$tables[$kind]} (\n{$definition}\n) {$collation};");
                if (''!==(string)$wpdb->last_error) { return self::failure('schema_'.$kind); }
                $found=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($tables[$kind])));
                if (''!==(string)$wpdb->last_error || $found!==$tables[$kind]) {
                    return self::failure('schema_'.$kind,(string)$wpdb->last_error ?: 'The collector table was not created.');
                }
            }
            // dbDelta preserves removed columns. Retire the obsolete codec input
            // inside this activation/schema owner, before accepting new captures.
            $obsolete = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $tables['captures'], 'accept_header'));
            if ('' !== (string) $wpdb->last_error) { return self::failure('schema_capture_columns'); }
            if (null !== $obsolete && false === $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN accept_header', $tables['captures']))) {
                return self::failure('schema_capture_columns');
            }
            update_option('ultracache_collector_store_schema',self::SCHEMA,false);
            if (self::SCHEMA!==(string)get_option('ultracache_collector_store_schema','')) { return self::failure('schema_marker','The collector schema marker could not be saved.'); }
            return true;
        } finally { $wpdb->suppress_errors($suppressed); }
    }

    private static function encode(array $value)
    {
        // ASCII payloads preserve arbitrary UTF-8 values on older database collations.
        $encoded=wp_json_encode($value);
        return is_string($encoded) ? $encoded : self::failure('encode',json_last_error_msg());
    }

    private static function insert_rows($kind,array $rows,$key)
    {
        global $wpdb;
        $tables=self::tables();
        foreach (array_chunk($rows,256) as $batch) {
            $saved=Ultra_Cache_Storage_Lifecycle::insert_current_rows($tables[$kind],$batch,$key.'=VALUES('.$key.')','collector_store_write_'.$kind);
            if (is_wp_error($saved)) { return $saved; }
        }
        return true;
    }

    private static function stage_registry($kind,array $registry,array &$registries,array &$assets,array &$members)
    {
        $metadata=array_intersect_key($registry,array_fill_keys(array('queue','done','groups'),true));ksort($metadata);
        $payload=self::encode($metadata);
        if (is_wp_error($payload)) { return $payload; }
        $member_keys=array();
        foreach ((array)($registry['registered']??array()) as $handle=>$asset) {
            ksort($asset);
            $asset_payload=self::encode($asset);
            if (is_wp_error($asset_payload)) { return $asset_payload; }
            $asset_key=hash('sha256',$asset_payload);
            $url=is_string($asset['src']??null) ? $asset['src'] : '';
            $assets[$asset_key]=array('asset_key'=>$asset_key,'handle'=>(string)$handle,'source_hash'=>hash('sha256',$url),'source_url'=>$url,'payload'=>$asset_payload);
            $member_keys[]=$asset_key;
        }
        $identity=self::encode(array('kind'=>$kind,'metadata'=>$metadata,'assets'=>$member_keys));
        if (is_wp_error($identity)) { return $identity; }
        $key=hash('sha256',$identity);
        if (isset($registries[$key])) { return $key; }
        $registries[$key]=array('registry_key'=>$key,'registry_kind'=>$kind,'member_count'=>count($member_keys),'payload'=>$payload);
        foreach ($member_keys as $position=>$asset_key) { $members[]=array('registry_key'=>$key,'position'=>$position,'asset_key'=>$asset_key); }
        return $key;
    }

    /** A context references its exact shared registries; no registry tree is copied into it. */
    public static function save_context(array $context)
    {
        $ready=self::install();if (is_wp_error($ready)) { return $ready; }
        $registries=$assets=$members=array();
        $scripts=self::stage_registry('scripts',(array)$context['scripts'],$registries,$assets,$members);
        if (is_wp_error($scripts)) { return $scripts; }
        $styles=self::stage_registry('styles',(array)$context['styles'],$registries,$assets,$members);
        if (is_wp_error($styles)) { return $styles; }
        $metadata=array_intersect_key($context,array_fill_keys(array('locale','language','cookie_vary_owned','public_cookies','esi_provenance','source_cookie_names','source_form_nonces','guest_cookie_runtime','response_headers','litespeed_tags','php_session_public'),true));
        ksort($metadata);
        $payload=self::encode($metadata);if (is_wp_error($payload)) { return $payload; }
        $identity=self::encode(array('url'=>$context['url'],'settings_identity'=>$context['settings_identity'],'capture_id'=>$context['capture_id'],
            'scripts_key'=>$scripts,'styles_key'=>$styles,'metadata'=>$metadata));
        if (is_wp_error($identity)) { return $identity; }
        $key=hash('sha256',$identity);
        foreach (array('assets'=>array_values($assets),'members'=>$members,'registries'=>array_values($registries)) as $kind=>$rows) {
            $saved=self::insert_rows($kind,$rows,'assets'===$kind ? 'asset_key' : 'registry_key');
            if (is_wp_error($saved)) { return $saved; }
        }
        $saved=self::insert_rows('contexts',array(array('context_key'=>$key,'url_hash'=>hash('sha256',$context['url']),
            'page_url'=>$context['url'],'settings_identity'=>$context['settings_identity'],'capture_id'=>$context['capture_id'],
            'scripts_key'=>$scripts,'styles_key'=>$styles,'payload'=>$payload,'created_at'=>time())),'context_key');
        return is_wp_error($saved) ? $saved : $key;
    }

    /** Both registries and all of their members are reconstructed in two queries, not per asset. */
    private static function read_registries(array $keys)
    {
        global $wpdb;
        $keys=array_values(array_unique($keys));$tables=self::tables();$holders=implode(',',array_fill(0,count($keys),'%s'));
        $rows=$wpdb->get_results($wpdb->prepare('SELECT registry_key,member_count,payload FROM %i WHERE registry_key IN ('.$holders.')',array_merge(array($tables['registries']),$keys)),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_registries'); }
        $registries=$counts=array();
        foreach ($rows as $row) {
            $registry=json_decode($row['payload'],true);
            if (!is_array($registry)) { return self::failure('registry_payload','A captured dependency registry is invalid.'); }
            $registry['registered']=array();$registries[$row['registry_key']]=$registry;$counts[$row['registry_key']]=(int)$row['member_count'];
        }
        foreach ($keys as $key) { if (!isset($registries[$key])) { return self::failure('registry_missing','A captured dependency registry is missing.'); } }
        $rows=$wpdb->get_results($wpdb->prepare('SELECT m.registry_key,a.asset_key,a.payload FROM %i m LEFT JOIN %i a ON a.asset_key=m.asset_key WHERE m.registry_key IN ('.$holders.') ORDER BY m.registry_key,m.position',array_merge(array($tables['members'],$tables['assets']),$keys)),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_members'); }
        foreach ($rows as $row) {
            if (null===$row['asset_key']) { return self::failure('asset_missing','A captured dependency asset is missing.'); }
            $asset=json_decode($row['payload'],true);
            if (!is_array($asset) || !isset($asset['handle'])) { return self::failure('asset_payload','A captured dependency asset is invalid.'); }
            $registries[$row['registry_key']]['registered'][$asset['handle']]=$asset;
        }
        foreach ($registries as $key=>$registry) {
            if (count($registry['registered'])!==$counts[$key]) { return self::failure('members_missing','Captured dependency registry members are missing.'); }
        }
        return $registries;
    }

    public static function get_context($key)
    {
        global $wpdb;
        $ready=self::install();if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE context_key=%s',$tables['contexts'],$key),ARRAY_A);
        if (''!==(string)$wpdb->last_error) { return self::failure('read_context'); }
        if (!$row) { return self::failure('context_missing','The captured render context is unavailable.'); }
        $context=json_decode($row['payload'],true);
        if (!is_array($context)) { return self::failure('context_payload','The captured render context is invalid.'); }
        $registries=self::read_registries(array($row['scripts_key'],$row['styles_key']));
        if (is_wp_error($registries)) { return $registries; }
        return $context+array('url'=>$row['page_url'],'settings_identity'=>$row['settings_identity'],'capture_id'=>$row['capture_id'],
            'scripts'=>$registries[$row['scripts_key']],'styles'=>$registries[$row['styles_key']]);
    }
}
