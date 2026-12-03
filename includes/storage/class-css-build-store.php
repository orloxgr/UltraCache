<?php
/** Indexed CSS build selections and immutable build dependencies. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_CSS_Build_Store
{
    const SCHEMA = '1';

    public static function tables()
    {
        global $wpdb;
        $tables = array();
        foreach (array('builds', 'nodes', 'parts', 'sources', 'observations', 'assets') as $kind) {
            $tables[$kind] = ultracache_validate_custom_table_name($wpdb->prefix . 'ultracache_css_' . $kind, 'css_' . $kind);
        }
        return $tables;
    }

    private static function failure($stage, $message = '')
    {
        global $wpdb;
        return new WP_Error('css_store_' . $stage, $message ?: (string) $wpdb->last_error, array('stage' => $stage));
    }

    public static function install($initialize = false)
    {
        global $wpdb;
        if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) {
            return self::failure('uninstall', 'CSS storage cannot be created during uninstall.');
        }
        if (!$initialize) {
            return self::SCHEMA === (string) get_option('ultracache_css_store_schema', '')
                ? true : self::failure('schema', 'CSS storage has not been initialized.');
        }
        $tables = self::tables();
        if (in_array('', $tables, true) || !ultracache_require_wordpress_admin_include('upgrade.php', 'dbDelta')) {
            return self::failure('schema', 'The CSS storage schema could not be initialized.');
        }
        $collation = ultracache_sql_charset_collate();
        $definitions = array(
            'builds' => "selection_key char(64) NOT NULL,
                lookup_key varbinary(191) NOT NULL,
                url_hash char(64) NOT NULL,
                page_url longblob NOT NULL,
                mode varchar(32) NOT NULL,
                input_identity char(64) NOT NULL DEFAULT '',
                settings_identity char(64) NOT NULL,
                node_key char(64) NOT NULL,
                built_at bigint(20) unsigned NOT NULL,
                html_lifetime bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (selection_key),
                KEY lookup_identity (lookup_key),
                KEY page_mode (url_hash,mode),
                KEY reusable_input (mode,input_identity,settings_identity,selection_key),
                KEY node_key (node_key),
                KEY built_at (built_at,selection_key)",
            'nodes' => "node_key char(64) NOT NULL,
                bundle_file longblob NOT NULL,
                bundle_url longblob NOT NULL,
                delayed_file longblob NOT NULL,
                delayed_url longblob NOT NULL,
                bundle_asset char(64) NOT NULL DEFAULT '',
                delayed_asset char(64) NOT NULL DEFAULT '',
                source_count bigint(20) unsigned NOT NULL DEFAULT 0,
                delayed_blocks bigint(20) unsigned NOT NULL DEFAULT 0,
                payload longblob NOT NULL,
                created_at bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (node_key),
                KEY bundle_asset (bundle_asset,node_key),
                KEY delayed_asset (delayed_asset,node_key),
                KEY created_at (created_at,node_key)",
            'parts' => "node_key char(64) NOT NULL,
                relation_kind varchar(12) NOT NULL,
                position int(10) unsigned NOT NULL,
                part_key char(64) NOT NULL,
                PRIMARY KEY  (node_key,relation_kind,position),
                KEY part_key (part_key,node_key)",
            'sources' => "node_key char(64) NOT NULL,
                source_kind varchar(8) NOT NULL,
                observation_key char(64) NOT NULL,
                source_position int(11) NOT NULL DEFAULT -1,
                fingerprint_position int(11) NOT NULL DEFAULT -1,
                PRIMARY KEY  (node_key,source_kind,source_position,fingerprint_position),
                KEY observation_key (observation_key)",
            'observations' => "observation_key char(64) NOT NULL,
                source_hash char(64) NOT NULL,
                source_url longblob NOT NULL,
                path_hash char(64) NOT NULL DEFAULT '',
                modified_at bigint(20) unsigned NOT NULL DEFAULT 0,
                byte_count bigint(20) unsigned NOT NULL DEFAULT 0,
                content_hash char(64) NOT NULL DEFAULT '',
                PRIMARY KEY  (observation_key),
                KEY source_identity (source_hash,observation_key)",
            'assets' => "asset_key char(64) NOT NULL,
                basename varbinary(255) NOT NULL,
                file_path longblob NOT NULL,
                public_url longblob NOT NULL,
                byte_count bigint(20) unsigned NOT NULL DEFAULT 0,
                retired_at bigint(20) unsigned NOT NULL DEFAULT 0,
                delete_after bigint(20) unsigned NOT NULL DEFAULT 0,
                html_lifetime bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (asset_key),
                KEY retirement (delete_after,asset_key)"
        );
        $suppressed = $wpdb->suppress_errors(true);
        try {
            foreach ($definitions as $kind => $definition) {
                dbDelta("CREATE TABLE {$tables[$kind]} (\n{$definition}\n) {$collation};");
                if ('' !== (string) $wpdb->last_error) { return self::failure('schema_' . $kind); }
                $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tables[$kind])));
                if ('' !== (string) $wpdb->last_error || $found !== $tables[$kind]) {
                    return self::failure('schema_' . $kind, (string) $wpdb->last_error ?: 'The CSS table was not created.');
                }
            }
            update_option('ultracache_css_store_schema', self::SCHEMA, false);
            if (self::SCHEMA !== (string) get_option('ultracache_css_store_schema', '')) {
                return self::failure('schema_marker', 'The CSS schema version could not be saved.');
            }
            return true;
        } finally { $wpdb->suppress_errors($suppressed); }
    }

    /** Batches bound statement size, never the number of persisted records. */
    private static function insert_rows($table, array $rows, $key)
    {
        foreach (array_chunk($rows, 256) as $batch) {
            $saved = Ultra_Cache_Storage_Lifecycle::insert_current_rows($table, $batch,
                $key . '=VALUES(' . $key . ')', 'css_store_write_' . $key);
            if (is_wp_error($saved)) { return $saved; }
        }
        return true;
    }

    /** The authority check is inside the SQL mutation, never a read/write gap. */
    private static function mutate($sql, $stage)
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        try { $changed = $wpdb->query($sql); }
        finally { $wpdb->suppress_errors($suppressed); }
        return Ultra_Cache_Storage_Lifecycle::mutation_failure($changed, 'css_store_' . $stage) ?? true;
    }

    private static function encode(array $data)
    {
        $encoded = wp_json_encode($data);
        return is_string($encoded) ? $encoded : self::failure('encode', 'The selected CSS build data could not be encoded.');
    }

    /** A source snapshot has its own ordered URL and fingerprint positions. */
    private static function source_rows($node_key, array $entry, array &$observations)
    {
        $rows = array();
        foreach (array('style' => array('sourceUrls', 'sourceFingerprints'), 'image' => array('imageSourceUrls', 'imageSourceFingerprints')) as $kind => $fields) {
            $sources = array();
            foreach ((array) ($entry[$fields[0]] ?? array()) as $position => $url) {
                $sources[(string) $url] = array('source_position' => $position);
            }
            foreach ((array) ($entry[$fields[1]] ?? array()) as $position => $fingerprint) {
                $url = (string) $fingerprint['url'];
                $sources[$url] = array_merge($sources[$url] ?? array(), array('fingerprint_position' => $position, 'fingerprint' => $fingerprint));
            }
            foreach ($sources as $url => $source) {
                $fingerprint = $source['fingerprint'] ?? array();
                $observation = array('source_hash' => hash('sha256', $url), 'source_url' => $url,
                    'path_hash' => (string) ($fingerprint['pathHash'] ?? ''), 'modified_at' => (int) ($fingerprint['mtime'] ?? 0),
                    'byte_count' => (int) ($fingerprint['bytes'] ?? 0), 'content_hash' => (string) ($fingerprint['sha256'] ?? ''));
                $encoded = self::encode($observation);
                if (is_wp_error($encoded)) { return $encoded; }
                $observation_key = hash('sha256',$encoded);
                $observations[$observation_key] = array('observation_key'=>$observation_key) + $observation;
                $rows[] = array('node_key' => $node_key, 'source_kind' => $kind,
                    'observation_key' => $observation_key, 'source_position' => $source['source_position'] ?? -1,
                    'fingerprint_position' => $source['fingerprint_position'] ?? -1);
            }
        }
        return $rows;
    }

    private static function stage_node(array $entry, array &$nodes, array &$parts, array &$sources, array &$assets, array &$descendants, array &$observations)
    {
        $children = array();
        foreach ((array) ($entry['bundles'] ?? array()) as $child) {
            $key = self::stage_node($child, $nodes, $parts, $sources, $assets, $descendants, $observations);
            if (is_wp_error($key)) { return $key; }
            $children[] = $key;
        }
        $identity = self::encode($entry);
        if (is_wp_error($identity)) { return $identity; }
        $node_key = hash('sha256', $identity);
        if (isset($nodes[$node_key])) { return $node_key; }
        $metadata = array_diff_key($entry, array_fill_keys(array('bundles', 'sourceUrls', 'sourceFingerprints', 'imageSourceUrls', 'imageSourceFingerprints',
            'bundleFile', 'bundleUrl', 'delayedFontFile', 'delayedFontUrl', 'sourceCount', 'delayedFontFaceBlocks'), true));
        $payload = self::encode($metadata);
        if (is_wp_error($payload)) { return $payload; }
        $nodes[$node_key] = array('node_key' => $node_key, 'bundle_file' => (string) ($entry['bundleFile'] ?? ''),
            'bundle_url' => (string) ($entry['bundleUrl'] ?? ''), 'delayed_file' => (string) ($entry['delayedFontFile'] ?? ''),
            'bundle_asset' => empty($entry['bundleFile']) ? '' : hash('sha256', wp_normalize_path($entry['bundleFile'])),
            'delayed_asset' => empty($entry['delayedFontFile']) ? '' : hash('sha256', wp_normalize_path($entry['delayedFontFile'])),
            'delayed_url' => (string) ($entry['delayedFontUrl'] ?? ''), 'source_count' => max(0, (int) ($entry['sourceCount'] ?? count((array) ($entry['sourceUrls'] ?? array())))),
            'delayed_blocks' => max(0, (int) ($entry['delayedFontFaceBlocks'] ?? 0)), 'payload' => $payload, 'created_at' => time());
        $descendants[$node_key] = array();
        foreach ($children as $position => $key) {
            $parts[] = array('node_key' => $node_key, 'relation_kind' => 'group', 'position' => $position, 'part_key' => $key);
            $descendants[$node_key][$key] = true;
            $descendants[$node_key] += $descendants[$key];
        }
        foreach (array_keys($descendants[$node_key]) as $position => $key) {
            $parts[] = array('node_key' => $node_key, 'relation_kind' => 'dependency', 'position' => $position, 'part_key' => $key);
        }
        $source_rows = self::source_rows($node_key, $entry, $observations);
        if (is_wp_error($source_rows)) { return $source_rows; }
        foreach ($source_rows as $row) { $sources[] = $row; }
        foreach (array('bundleFile' => 'bundleUrl', 'delayedFontFile' => 'delayedFontUrl') as $file_field => $url_field) {
            $file = (string) ($entry[$file_field] ?? '');
            if ('' === $file) { continue; }
            $asset_key = hash('sha256', wp_normalize_path($file));
            $size = is_file($file) ? ultracache_safe_filesize($file, 'css_store_asset') : 0;
            if (false === $size) { return self::failure('asset_size', 'The generated CSS asset could not be inspected.'); }
            $assets[$asset_key] = array('asset_key' => $asset_key, 'basename' => basename($file), 'file_path' => $file,
                'public_url' => (string) ($entry[$url_field] ?? ''), 'byte_count' => max(0, (int) $size),
                'retired_at' => 0, 'delete_after' => 0, 'html_lifetime' => max(0, (int) ($entry['htmlLifetimeSeconds'] ?? 0)));
        }
        return $node_key;
    }

    /** Publish one selection only after all of its immutable dependencies exist. */
    public static function publish($lookup_key, array $entry, &$node_key = null)
    {
        global $wpdb;
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $nodes = $parts = $sources = $assets = $descendants = $observations = array();
        $root = self::stage_node($entry, $nodes, $parts, $sources, $assets, $descendants, $observations);
        if (is_wp_error($root)) { return $root; }
        $tables = self::tables();
        foreach (array('observations' => array_values($observations), 'sources' => $sources, 'parts' => $parts, 'nodes' => array_values($nodes), 'assets' => array_values($assets)) as $kind => $rows) {
            $key = 'assets' === $kind ? 'asset_key' : ('observations' === $kind ? 'observation_key' : 'node_key');
            $saved = self::insert_rows($tables[$kind], $rows, $key);
            if (is_wp_error($saved)) { return $saved; }
        }
        if ($assets) {
            $keys = array_keys($assets);
            $activated = self::mutate($wpdb->prepare('UPDATE %i SET retired_at=0,delete_after=0,html_lifetime=GREATEST(html_lifetime,%d) WHERE asset_key IN (' . implode(',', array_fill(0,count($keys),'%s')) . ') AND ' . Ultra_Cache_Storage_Lifecycle::request_write_clause(),
                array_merge(array($tables['assets'],max(0,(int)($entry['htmlLifetimeSeconds']??0))),$keys)), 'activate_assets');
            if (is_wp_error($activated)) { return $activated; }
        }
        $url = (string) ($entry['normalizedUrl'] ?? '');
        $written = self::mutate($wpdb->prepare(
            'INSERT INTO %i (selection_key,lookup_key,url_hash,page_url,mode,input_identity,settings_identity,node_key,built_at,html_lifetime) SELECT %s,%s,%s,%s,%s,%s,%s,%s,%d,%d WHERE ' . Ultra_Cache_Storage_Lifecycle::request_write_clause()
            . ' ON DUPLICATE KEY UPDATE lookup_key=VALUES(lookup_key),url_hash=VALUES(url_hash),page_url=VALUES(page_url),mode=VALUES(mode),input_identity=VALUES(input_identity),settings_identity=VALUES(settings_identity),node_key=VALUES(node_key),built_at=VALUES(built_at),html_lifetime=VALUES(html_lifetime)',
            $tables['builds'], hash('sha256', $lookup_key), $lookup_key, hash('sha256', $url), $url, (string) ($entry['mode'] ?? 'safe'),
            (string) (($entry['sourceInputIdentity'] ?? '') ?: ($entry['leftover']['inputIdentity'] ?? '')), (string) ($entry['buildSettingsIdentity'] ?? ''), $root,
            max(0, (int) ($entry['time'] ?? time())), max(0, (int) ($entry['htmlLifetimeSeconds'] ?? 0))
        ), 'publish');
        if (is_wp_error($written)) { return $written; }
        $node_key=$root;
        return true;
    }

    /** Load a frontier in three queries regardless of the number of ordered groups. */
    private static function load_nodes(array $keys)
    {
        global $wpdb;
        $tables = self::tables(); $nodes = array(); $frontier = array_values(array_unique($keys));
        while ($frontier) {
            $placeholders = implode(',', array_fill(0, count($frontier), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE node_key IN (' . $placeholders . ')', array_merge(array($tables['nodes']), $frontier)), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return self::failure('read_nodes'); }
            foreach ($rows as $row) {
                $entry = json_decode($row['payload'], true);
                if (!is_array($entry)) { return self::failure('decode', 'The selected CSS build record is invalid.'); }
                $entry += array('bundleFile' => $row['bundle_file'], 'bundleUrl' => $row['bundle_url'],
                    'delayedFontFile' => $row['delayed_file'], 'delayedFontUrl' => $row['delayed_url'],
                    'sourceCount' => (int) $row['source_count'], 'delayedFontFaceBlocks' => (int) $row['delayed_blocks'],
                    'sourceUrls' => array(), 'sourceFingerprints' => array(), 'imageSourceUrls' => array(), 'imageSourceFingerprints' => array());
                $nodes[$row['node_key']] = array('entry' => $entry, 'parts' => array());
            }
            foreach ($frontier as $key) { if (!isset($nodes[$key])) { return self::failure('missing_node', 'A selected CSS dependency record is missing.'); } }
            $rows = $wpdb->get_results($wpdb->prepare('SELECT s.node_key,s.source_kind,s.source_position,s.fingerprint_position,o.observation_key,o.source_url,o.path_hash,o.modified_at,o.byte_count,o.content_hash FROM %i s LEFT JOIN %i o ON o.observation_key=s.observation_key WHERE s.node_key IN (' . $placeholders . ')', array_merge(array($tables['sources'],$tables['observations']), $frontier)), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return self::failure('read_sources'); }
            foreach ($rows as $row) {
                if (null === $row['observation_key']) { return self::failure('missing_observation','A selected CSS source observation is missing.'); }
                $url_key = 'image' === $row['source_kind'] ? 'imageSourceUrls' : 'sourceUrls';
                $fingerprint_key = 'image' === $row['source_kind'] ? 'imageSourceFingerprints' : 'sourceFingerprints';
                if ((int) $row['source_position'] >= 0) { $nodes[$row['node_key']]['entry'][$url_key][(int) $row['source_position']] = $row['source_url']; }
                if ((int) $row['fingerprint_position'] >= 0) {
                    $nodes[$row['node_key']]['entry'][$fingerprint_key][(int) $row['fingerprint_position']] = array('url' => $row['source_url'],
                        'pathHash' => $row['path_hash'], 'mtime' => (int) $row['modified_at'], 'bytes' => (int) $row['byte_count'], 'sha256' => $row['content_hash']);
                }
            }
            $rows = $wpdb->get_results($wpdb->prepare("SELECT node_key,position,part_key FROM %i WHERE relation_kind='group' AND node_key IN (" . $placeholders . ') ORDER BY node_key,position', array_merge(array($tables['parts']), $frontier)), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return self::failure('read_parts'); }
            $next = array();
            foreach ($rows as $row) {
                $nodes[$row['node_key']]['parts'][] = $row['part_key'];
                if (!isset($nodes[$row['part_key']])) { $next[$row['part_key']] = true; }
            }
            $frontier = array_keys($next);
        }
        $assemble = static function ($key, array $ancestors = array()) use (&$assemble, &$nodes) {
            if (isset($ancestors[$key])) { return self::failure('cycle', 'The selected CSS dependency graph contains a cycle.'); }
            $ancestors[$key] = true; $entry = $nodes[$key]['entry'];
            foreach (array('sourceUrls', 'sourceFingerprints', 'imageSourceUrls', 'imageSourceFingerprints') as $field) {
                ksort($entry[$field]); $entry[$field] = array_values($entry[$field]);
            }
            foreach ($nodes[$key]['parts'] as $part) {
                $child = $assemble($part, $ancestors);
                if (is_wp_error($child)) { return $child; }
                $entry['bundles'][] = $child;
            }
            return $entry;
        };
        $result = array();
        foreach ($keys as $key) {
            $result[$key] = $assemble($key);
            if (is_wp_error($result[$key])) { return $result[$key]; }
        }
        return $result;
    }

    public static function get($lookup_key)
    {
        global $wpdb;
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $tables = self::tables();
        $row = $wpdb->get_row($wpdb->prepare('SELECT lookup_key,node_key FROM %i WHERE selection_key = %s', $tables['builds'], hash('sha256', $lookup_key)), ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { return self::failure('read_selection'); }
        if (!$row) { return array(); }
        if ($row['lookup_key'] !== $lookup_key) { return self::failure('selection_identity', 'The selected CSS lookup identity does not match.'); }
        $nodes = self::load_nodes(array($row['node_key']));
        return is_wp_error($nodes) ? $nodes : $nodes[$row['node_key']];
    }

    public static function has_node($key)
    {
        global $wpdb;
        $tables=self::tables();
        $exists=$wpdb->get_var($wpdb->prepare('SELECT node_key FROM %i WHERE node_key=%s',$tables['nodes'],$key));
        return ''!==(string)$wpdb->last_error ? self::failure('read_node') : $exists===$key;
    }

    public static function get_node($key)
    {
        $nodes=self::load_nodes(array($key));
        return is_wp_error($nodes) ? $nodes : $nodes[$key];
    }

    private static function processing_table()
    {
        global $wpdb;
        return '3'===(string)get_option('ultracache_processing_results_db_version','')
            ? ultracache_validate_custom_table_name($wpdb->prefix.'ultracache_processing_results','processing_results') : '';
    }

    /** Paginate all matching leftovers; the batch size never caps the search. */
    public static function candidate_page($input, $settings, $after = '', $skip = '')
    {
        global $wpdb;
        $ready=self::install(); if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT selection_key,node_key FROM %i WHERE mode='leftover' AND input_identity=%s AND settings_identity=%s AND selection_key>%s AND selection_key<>%s ORDER BY selection_key LIMIT 64",
            $tables['builds'],$input,$settings,$after,hash('sha256',$skip)),ARRAY_A);
        if ('' !== (string)$wpdb->last_error) { return self::failure('read_candidates'); }
        $nodes=self::load_nodes(array_values(array_unique(array_column($rows,'node_key'))));
        if (is_wp_error($nodes)) { return $nodes; }
        $entries=array(); foreach ($rows as $row) { $entries[]=$nodes[$row['node_key']]; }
        return array('entries'=>$entries,'cursor'=>$rows ? end($rows)['selection_key'] : $after,'done'=>count($rows)<64);
    }

    /** Indexed ancestor closure avoids recursive site scans when finding live resources. */
    private static function selected_nodes_sql($selection = null)
    {
        global $wpdb;
        $tables=self::tables();
        $where=null===$selection ? '' : $wpdb->prepare(' WHERE (b.selection_key=%s OR b.lookup_key LIKE %s)',hash('sha256',$selection),$wpdb->esc_like($selection.':').'%');
        $sql="SELECT b.node_key,b.html_lifetime FROM {$tables['builds']} b".$where
            ." UNION ALL SELECT p.part_key AS node_key,b.html_lifetime FROM {$tables['builds']} b JOIN {$tables['parts']} p ON p.node_key=b.node_key AND p.relation_kind='dependency'".$where;
        $results=self::processing_table();
        if (null===$selection && ''!==$results) {
            $sql.=" UNION ALL SELECT r.css_node_key AS node_key,0 AS html_lifetime FROM {$results} r WHERE r.css_node_key<>''"
                ." UNION ALL SELECT p.part_key AS node_key,0 AS html_lifetime FROM {$results} r JOIN {$tables['parts']} p ON p.node_key=r.css_node_key AND p.relation_kind='dependency' WHERE r.css_node_key<>''";
        }
        return $sql;
    }

    /** Only reference metadata is read, never source trees or node payloads. */
    public static function references($selection = null)
    {
        global $wpdb;
        $ready=self::install(); if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables(); $selected=self::selected_nodes_sql($selection);
        $sql="SELECT a.asset_key,a.basename,a.file_path,MAX(s.html_lifetime) AS html_lifetime FROM ({$selected}) s JOIN {$tables['nodes']} n ON n.node_key=s.node_key JOIN {$tables['assets']} a ON a.asset_key=n.bundle_asset OR a.asset_key=n.delayed_asset GROUP BY a.asset_key,a.basename,a.file_path";
        $rows=$wpdb->get_results($sql,ARRAY_A);
        return '' !== (string)$wpdb->last_error ? self::failure('read_references') : $rows;
    }

    /** Reverse indexes answer whether these particular files are still selected elsewhere. */
    public static function active_assets(array $keys)
    {
        global $wpdb;
        if (!$keys) { return array(); }
        $tables=self::tables(); $holders=implode(',',array_fill(0,count($keys),'%s'));
        $queries=array();$values=array();
        $results=self::processing_table();
        foreach (array('bundle_asset','delayed_asset') as $column) {
            $queries[]="SELECT DISTINCT n.{$column} AS asset_key FROM {$tables['nodes']} n JOIN {$tables['builds']} b ON b.node_key=n.node_key WHERE n.{$column} IN ({$holders})";
            $queries[]="SELECT DISTINCT n.{$column} AS asset_key FROM {$tables['nodes']} n JOIN {$tables['parts']} p ON p.part_key=n.node_key AND p.relation_kind='dependency' JOIN {$tables['builds']} b ON b.node_key=p.node_key WHERE n.{$column} IN ({$holders})";
            $values=array_merge($values,$keys,$keys);
            if (''!==$results) {
                $queries[]="SELECT DISTINCT n.{$column} AS asset_key FROM {$tables['nodes']} n JOIN {$results} r ON r.css_node_key=n.node_key WHERE n.{$column} IN ({$holders})";
                $queries[]="SELECT DISTINCT n.{$column} AS asset_key FROM {$tables['nodes']} n JOIN {$tables['parts']} p ON p.part_key=n.node_key AND p.relation_kind='dependency' JOIN {$results} r ON r.css_node_key=p.node_key WHERE n.{$column} IN ({$holders})";
                $values=array_merge($values,$keys,$keys);
            }
        }
        $rows=$wpdb->get_col($wpdb->prepare(implode(' UNION ',$queries),$values));
        return '' !== (string)$wpdb->last_error ? self::failure('read_active_assets') : array_fill_keys($rows,true);
    }

    public static function forget($selection = null)
    {
        global $wpdb;
        $ready=self::install(); if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $clause = Ultra_Cache_Storage_Lifecycle::request_write_clause();
        $query=null===$selection ? $wpdb->prepare('DELETE FROM %i WHERE '.$clause,$tables['builds'])
            : $wpdb->prepare('DELETE FROM %i WHERE (selection_key=%s OR lookup_key LIKE %s) AND '.$clause,$tables['builds'],hash('sha256',$selection),$wpdb->esc_like($selection.':').'%');
        return self::mutate($query, 'forget');
    }

    /** Full purge owns publication exclusively; no asset retirement or TTL applies. */
    public static function purge()
    {
        $ready = self::install();
        return is_wp_error($ready) ? $ready : Ultra_Cache_Storage_Lifecycle::clear_cache_tables(self::tables());
    }

    public static function trim($maximum)
    {
        global $wpdb;
        if (null===$maximum) { return true; }
        if (0===(int)$maximum) { return self::forget(); }
        $tables=self::tables();
        $query=$wpdb->prepare("DELETE b FROM %i b LEFT JOIN (SELECT selection_key FROM %i ORDER BY built_at DESC,selection_key DESC LIMIT %d) kept ON kept.selection_key=b.selection_key WHERE kept.selection_key IS NULL AND ".Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            $tables['builds'],$tables['builds'],max(0,(int)$maximum));
        return self::mutate($query, 'trim');
    }

    public static function retirement($file)
    {
        global $wpdb;
        $ready=self::install(); if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $row=$wpdb->get_row($wpdb->prepare('SELECT retired_at,delete_after FROM %i WHERE asset_key=%s',$tables['assets'],hash('sha256',wp_normalize_path($file))),ARRAY_A);
        if ('' !== (string)$wpdb->last_error) { return self::failure('read_retirement'); }
        return !empty($row['retired_at']) ? array('retiredAt'=>(int)$row['retired_at'],'deleteAfter'=>(int)$row['delete_after']) : array();
    }

    /** Diagnostics inspect one directory in bounded queries, never one query per CSS file. */
    public static function retirements(array $files)
    {
        global $wpdb;
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $tables = self::tables(); $result = array();
        $keys = array_map(static fn($file) => hash('sha256',wp_normalize_path($file)),$files);
        foreach (array_chunk($keys,256) as $batch) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT asset_key,retired_at,delete_after FROM %i WHERE retired_at>0 AND asset_key IN ('
                . implode(',',array_fill(0,count($batch),'%s')).')',array_merge(array($tables['assets']),$batch)),ARRAY_A);
            if ('' !== (string)$wpdb->last_error) { return self::failure('diagnostic_retirements'); }
            foreach ($rows as $row) { $result[$row['asset_key']] = array('retiredAt'=>(int)$row['retired_at'],'deleteAfter'=>(int)$row['delete_after']); }
        }
        return $result;
    }

    public static function retire($file, $lifetime, $restart = false)
    {
        global $wpdb;
        $ready=self::install(); if (is_wp_error($ready)) { return $ready; }
        $tables=self::tables();
        $stored=$wpdb->get_var($wpdb->prepare('SELECT html_lifetime FROM %i WHERE asset_key=%s',$tables['assets'],hash('sha256',wp_normalize_path($file))));
        if ('' !== (string)$wpdb->last_error) { return self::failure('retirement_lifetime'); }
        $now=time(); $lifetime=max(0,(int)$lifetime,(int)$stored);
        if ($lifetime>PHP_INT_MAX-$now) { return self::failure('retirement_overflow','The CSS retirement timestamp exceeds this server integer range.'); }
        $size=ultracache_safe_filesize($file,'css_store_retirement');
        if (false===$size) { return self::failure('retirement_file','The CSS resource could not be inspected.'); }
        $query=$wpdb->prepare('INSERT INTO %i (asset_key,basename,file_path,public_url,byte_count,retired_at,delete_after,html_lifetime) SELECT %s,%s,%s,\'\',%d,%d,%d,%d WHERE '.Ultra_Cache_Storage_Lifecycle::request_write_clause()
            .($restart ? ' ON DUPLICATE KEY UPDATE retired_at=VALUES(retired_at),delete_after=VALUES(delete_after),html_lifetime=GREATEST(html_lifetime,VALUES(html_lifetime))'
                : ' ON DUPLICATE KEY UPDATE delete_after=IF(retired_at=0,VALUES(delete_after),delete_after),retired_at=IF(retired_at=0,VALUES(retired_at),retired_at),html_lifetime=GREATEST(html_lifetime,VALUES(html_lifetime))'),
            $tables['assets'],hash('sha256',wp_normalize_path($file)),basename($file),$file,max(0,(int)$size),$now,$now+$lifetime,$lifetime);
        return self::mutate($query, 'retire');
    }

    public static function remove_asset($file)
    {
        global $wpdb;
        $tables=self::tables();
        return self::mutate($wpdb->prepare('DELETE FROM %i WHERE asset_key=%s AND '.Ultra_Cache_Storage_Lifecycle::request_write_clause(),
            $tables['assets'],hash('sha256',wp_normalize_path($file))), 'remove_asset');
    }

    /** A selected leaf is found through primary/reverse indexes, independent of the site size. */
    private static function diagnostic_node_predicate()
    {
        $tables = self::tables();
        $selected = static function ($alias) use ($tables) {
            return "(EXISTS (SELECT 1 FROM {$tables['builds']} direct WHERE direct.node_key={$alias}.node_key)"
                . " OR EXISTS (SELECT 1 FROM {$tables['parts']} ancestor JOIN {$tables['builds']} selected ON selected.node_key=ancestor.node_key"
                . " WHERE ancestor.part_key={$alias}.node_key AND ancestor.relation_kind='dependency'))";
        };
        $leaf = static fn($alias) => "NOT EXISTS (SELECT 1 FROM {$tables['parts']} children WHERE children.node_key={$alias}.node_key AND children.relation_kind='group')";
        // Ordered wrappers repeat the first output path. Choose one selected leaf
        // per physical bundle, without regrouping the entire graph for every page.
        return $leaf('n') . ' AND ' . $selected('n')
            . " AND (n.bundle_asset='' OR NOT EXISTS (SELECT 1 FROM {$tables['nodes']} previous WHERE previous.bundle_asset=n.bundle_asset"
            . ' AND previous.node_key<n.node_key AND ' . $leaf('previous') . ' AND ' . $selected('previous') . '))';
    }

    /** SQL aggregates and bounded file metadata; no source trees or page payloads. */
    public static function diagnostics()
    {
        global $wpdb;
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $tables = self::tables();
        $predicate = self::diagnostic_node_predicate();
        $row = $wpdb->get_row("SELECT COUNT(*) AS entries,COALESCE(SUM(n.source_count),0) AS sources,"
            . "COALESCE(SUM(n.delayed_blocks),0) AS blocks,COALESCE(SUM(n.delayed_blocks>0 OR LENGTH(n.delayed_file)>0 OR LENGTH(n.delayed_url)>0),0) AS delayed_entries"
            . " FROM {$tables['nodes']} n WHERE {$predicate}", ARRAY_A);
        if ('' !== (string) $wpdb->last_error) { return self::failure('diagnostic_counts'); }
        $summary = array('exists' => true, 'readable' => true, 'entries' => (int) $row['entries'],
            'entriesWithDelayedFonts' => (int) $row['delayed_entries'], 'sourceUrls' => (int) $row['sources'],
            'sourceSamples' => array(), 'bundleUrls' => array(), 'delayedFontUrls' => array(),
            'bundleFiles' => array(), 'delayedFontFiles' => array(), 'bundleBytes' => 0, 'delayedFontBytes' => 0,
            'delayedFontFaceBlocks' => (int) $row['blocks'], 'missingBundleFiles' => 0, 'missingDelayedFontFiles' => 0,
            'delayedFontFamilies' => array(), 'storage' => 'sql');
        $cursor = '';
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT n.node_key,n.bundle_file,n.bundle_url,n.delayed_file,n.delayed_url FROM {$tables['nodes']} n"
                . " WHERE n.node_key>%s AND {$predicate} ORDER BY n.node_key LIMIT 256", $cursor), ARRAY_A);
            if ('' !== (string) $wpdb->last_error) { return self::failure('diagnostic_files'); }
            foreach ($rows as $node) {
                foreach (array('bundle' => array('bundle_file','bundle_url','bundleFiles','bundleUrls','bundleBytes','missingBundleFiles'),
                    'delayed' => array('delayed_file','delayed_url','delayedFontFiles','delayedFontUrls','delayedFontBytes','missingDelayedFontFiles')) as $fields) {
                    list($file_field,$url_field,$files_field,$urls_field,$bytes_field,$missing_field) = $fields;
                    $file = $node[$file_field]; $url = $node[$url_field];
                    if ('' !== $url && count($summary[$urls_field]) < 8 && !in_array($url,$summary[$urls_field],true)) { $summary[$urls_field][] = $url; }
                    if ('' === $file) { continue; }
                    if (count($summary[$files_field]) < 20) { $summary[$files_field][] = $file; }
                    if (!is_file($file)) { ++$summary[$missing_field]; continue; }
                    $size = ultracache_safe_filesize($file,'css_sql_diagnostics');
                    if (false === $size) { return self::failure('diagnostic_file_size','A selected CSS asset could not be inspected: '.basename($file)); }
                    $summary[$bytes_field] += max(0,(int)$size);
                }
                $cursor = $node['node_key'];
            }
            if ($rows && count($summary['sourceSamples']) < 12) {
                $keys = array_column($rows,'node_key');
                $samples = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT o.source_url FROM %i s JOIN %i o ON o.observation_key=s.observation_key WHERE s.source_kind='style' AND s.source_position>=0 AND s.node_key IN ("
                    . implode(',',array_fill(0,count($keys),'%s')).') ORDER BY o.source_url LIMIT 12',array_merge(array($tables['sources'],$tables['observations']),$keys)));
                if ('' !== (string)$wpdb->last_error) { return self::failure('diagnostic_samples'); }
                $summary['sourceSamples'] = array_slice(array_values(array_unique(array_merge($summary['sourceSamples'],$samples))),0,12);
            }
        } while (count($rows) === 256);
        return $summary;
    }

    /** Selection integrity without loading each page and all of its source fingerprints. */
    public static function selection_counts()
    {
        global $wpdb;
        $ready = self::install();
        if (is_wp_error($ready)) { return $ready; }
        $tables = self::tables();
        $total = $wpdb->get_var("SELECT COUNT(*) FROM {$tables['builds']}");
        if ('' !== (string)$wpdb->last_error) { return self::failure('selection_count'); }
        $references = self::references();
        if (is_wp_error($references)) { return $references; }
        $missing = array();
        foreach ($references as $reference) {
            if (!is_readable($reference['file_path']) || filesize($reference['file_path']) <= 0) { $missing[] = $reference['asset_key']; }
        }
        if (!$missing) { return array('entries'=>(int)$total,'validEntries'=>(int)$total); }
        $holders = implode(',',array_fill(0,count($missing),'%s'));
        $query = "SELECT COUNT(DISTINCT b.selection_key) FROM {$tables['builds']} b JOIN (SELECT node_key,node_key AS part_key FROM {$tables['nodes']}"
            . " UNION ALL SELECT node_key,part_key FROM {$tables['parts']} WHERE relation_kind='dependency') p ON p.node_key=b.node_key"
            . " JOIN {$tables['nodes']} n ON n.node_key=p.part_key WHERE n.bundle_asset IN ({$holders}) OR n.delayed_asset IN ({$holders})";
        $invalid = $wpdb->get_var($wpdb->prepare($query,array_merge($missing,$missing)));
        return '' !== (string)$wpdb->last_error ? self::failure('selection_integrity')
            : array('entries'=>(int)$total,'validEntries'=>max(0,(int)$total-(int)$invalid));
    }

    /** Caller holds the common CSS publication owner; no writer can be staging nodes. */
    public static function collect_unreferenced_nodes()
    {
        global $wpdb;
        $tables=self::tables(); $selected=self::selected_nodes_sql();
        foreach (array('sources','parts','nodes') as $kind) {
            $sql="DELETE old FROM {$tables[$kind]} old LEFT JOIN ({$selected}) live ON live.node_key=old.node_key WHERE live.node_key IS NULL AND ".Ultra_Cache_Storage_Lifecycle::request_write_clause();
            $collected=self::mutate($sql,'collect_'.$kind);
            if (is_wp_error($collected)) { return $collected; }
        }
        $sql="DELETE old FROM {$tables['observations']} old LEFT JOIN {$tables['sources']} source ON source.observation_key=old.observation_key WHERE source.observation_key IS NULL AND ".Ultra_Cache_Storage_Lifecycle::request_write_clause();
        $collected=self::mutate($sql,'collect_observations');
        if (is_wp_error($collected)) { return $collected; }
        return true;
    }
}
