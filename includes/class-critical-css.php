<?php
/** Viewport-scoped homepage Critical CSS. Generation runs in the admin browser. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Critical_CSS
{
    const OPTION = 'ultracache_critical_css_candidate_v1';

    private static $source_output_buffer_active = false;

    /** The validated source request already owns its single full-CSS finalization. */
    public static function has_source_output_buffer()
    {
        return self::$source_output_buffer_active;
    }

    /** ASCII JSON survives legacy option-table encodings without corrupting PHP string lengths. */
    private static function decode_record($value)
    {
        if (!is_string($value)) { return array(); }
        $value = json_decode($value, true);
        return is_array($value) ? $value : array();
    }

    private static function candidate()
    {
        $preview = class_exists('Ultra_Cache_Part_Delivery_Preview', false) ? Ultra_Cache_Part_Delivery_Preview::current() : null;
        $staged = ($preview['kind'] ?? '') === 'frontend' && ($preview['mode'] ?? '') === 'critical-async' && !empty($preview['stagedCriticalId'])
            ? Ultra_Cache_Rest_API::get_instance()->frontend_staged_critical_candidate($preview) : null;
        if (!empty($preview['stagedCriticalId'])) {
            $candidate = is_array($staged) ? $staged + array('_comparisonId' => $preview['stagedCriticalId']) : array();
        } else { $candidate = self::decode_record(get_option(self::OPTION, array())); }
        if (isset($candidate['parts']) && is_array($candidate['parts'])) {
            $candidate['css'] = implode("\n", array_column(array_merge($candidate['parts'], $candidate['runtime'] ?? array()), 'css'));
        }
        return $candidate;
    }

    private static function job($id, $snapshot = null)
    {
        if (!is_array($snapshot) || !is_string($snapshot['data'] ?? null) || !is_string($snapshot['mac'] ?? null)
            || !hash_equals(hash_hmac('sha256', 'ultracache-critical-css-snapshot-v1:' . get_current_blog_id() . ':' . $snapshot['data'], wp_salt('auth')), $snapshot['mac'])) {
            return new WP_Error('critical_css_snapshot_integrity', __('The original scan snapshot could not be verified. Full CSS is unchanged.', 'ultracache'), array('status' => 400));
        }
        $job = self::decode_record($snapshot['data']);
        if (($job['id'] ?? null) !== $id) {
            return new WP_Error('critical_css_snapshot_integrity', __('The original scan snapshot does not belong to this scan. Full CSS is unchanged.', 'ultracache'), array('status' => 400));
        }
        if (!defined('ULTRACACHE_STORAGE_INCARNATION') || ($job['storageIncarnation']??'')!==ULTRACACHE_STORAGE_INCARNATION) {
            return self::storage_changed();
        }
        return $job;
    }

    private static function storage_changed()
    {
        return new WP_Error('critical_css_storage_changed',__('This scan belongs to storage that was reset. Run Autodetect again. Full CSS is unchanged.','ultracache'),array('status'=>409));
    }

    private static function inline_css($css)
    {
        // Escape the HTML raw-text terminator as CSS, preserving its string value.
        return preg_replace_callback('~</style~i', static fn($m) => '\\3c ' . substr($m[0], 1), $css);
    }

    private static function replace_import_urls($css, array $urls)
    {
        $replacements = array();
        foreach ($urls as $token => $url) {
            $replacements[wp_json_encode($token, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)] = wp_json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return strtr($css, $replacements);
    }

    private static function import_graph($value)
    {
        if (!is_array($value)) { return array(); }
        foreach ($value as $node) {
            if (!is_array($node) || !is_string($node['token'] ?? null) || 0 !== strpos($node['token'], 'ultracache-critical-import:')
                || !is_string($node['css'] ?? null) || !is_string($node['originalUrl'] ?? null)) {
                return new WP_Error('critical_css_import_invalid', __('An imported stylesheet record was incomplete. Retry Autodetect.', 'ultracache'), array('status' => 400));
            }
        }
        return $value;
    }

    /** Publish one immutable CSS body; failure belongs to this actual resource. */
    private static function write_import($css, $original_url)
    {
        $name = 'critical-import-' . hash('sha256', $css) . '.css';
        $file = ultracache_generated_asset_dir('css-bundles', $name);
        $stage = '';
        if (!is_file($file) || !is_readable($file)) {
            $tmp = $file . '.tmp-' . wp_generate_password(12, false);
            if (!is_dir(dirname($file)) && !ultracache_safe_mkdir(dirname($file), 0755, true, 'critical-css-import')) { $stage = 'mkdir'; }
            elseif (strlen($css) !== ultracache_safe_file_put_contents($tmp, $css, LOCK_EX, 'critical-css-import')) { $stage = 'write'; }
            elseif (!ultracache_safe_rename($tmp, $file, 'critical-css-import')) { $stage = 'publish'; }
            if ('' !== $stage) {
                ultracache_safe_unlink($tmp, 'critical-css-import');
                $message = 'Could not ' . $stage . ' imported Critical CSS; the native import is retained.';
                Ultra_Cache_Error_History::record('critical_css', 'import_write_failed', $message, array('stage' => $stage, 'file' => $file, 'source' => $original_url));
                return array('url' => $original_url, 'warning' => $message . ' ' . $original_url);
            }
        }
        return array('url' => ultracache_generated_asset_url('css-bundles', $name), 'bytes' => strlen($css));
    }

    /** Descendants are serialized first by the browser, with no freshness approval. */
    private static function materialize_imports(array $candidate)
    {
        if (empty($candidate['importGraph'])) { return $candidate; }
        $urls = array(); $bytes = array(); $warnings = array();
        foreach ($candidate['importGraph'] as $node) {
            $css = self::replace_import_urls($node['css'], $urls);
            $published = self::write_import($css, $node['originalUrl']);
            $urls[$node['token']] = $published['url'];
            if (isset($published['bytes'])) { $bytes[$published['url']] = $published['bytes']; }
            if (isset($published['warning'])) { $warnings[] = $published['warning']; }
        }
        foreach (array('templates' => 'parts', 'runtimeTemplates' => 'runtime') as $from => $to) {
            $candidate[$to] = array();
            foreach ((array) ($candidate[$from] ?? array()) as $part) {
                $part['css'] = self::inline_css(self::replace_import_urls($part['css'], $urls));
                $part['resources'] = array_values(array_unique(array_map(static fn($token) => $urls[$token], (array) ($part['imports'] ?? array()))));
                $candidate[$to][] = $part;
            }
        }
        $candidate['importBytes'] = array_sum($bytes);
        if ($warnings) { $candidate['report']['warnings'] = array_merge((array) ($candidate['report']['warnings'] ?? array()), $warnings); }
        return $candidate;
    }

    private static function settings()
    {
        return Ultra_Cache_WP::get_dashboard_settings();
    }

    private static function url_origin($url)
    {
        $parts = wp_parse_url($url);
        if (!isset($parts['scheme'], $parts['host'])) { return ''; }
        $scheme = strtolower($parts['scheme']); $port = $parts['port'] ?? null;
        if (('http' === $scheme && 80 === $port) || ('https' === $scheme && 443 === $port)) { $port = null; }
        return $scheme . '://' . strtolower($parts['host']) . (null !== $port ? ':' . $port : '');
    }

    /** Resolve relative resources against the original public document. */
    private static function document_base($html)
    {
        $tag = new WP_HTML_Tag_Processor($html);
        while ($tag->next_tag('BASE')) {
            $href = $tag->get_attribute('href');
            if (null !== $href) { return WP_Http::make_absolute_url(is_string($href) ? $href : '', home_url('/')); }
        }
        return home_url('/');
    }

    private static function preserve_document_base($html, $frame_url)
    {
        $home = home_url('/');
        if (self::url_origin($home) === self::url_origin($frame_url)
            && wp_parse_url($home, PHP_URL_PATH) === wp_parse_url($frame_url, PHP_URL_PATH)) { return $html; }
        $base = self::document_base($html);
        $tag = new WP_HTML_Tag_Processor($html);
        while ($tag->next_tag('BASE')) {
            if (null !== $tag->get_attribute('href')) {
                $tag->set_attribute('href', $base);
                return $tag->get_updated_html();
            }
        }
        return preg_replace_callback('~<head\b[^>]*>~i', static function ($match) use ($base) {
            return $match[0] . '<base href="' . esc_url($base) . '">';
        }, $html, 1);
    }

    /** Verified frames observe actual application requests and CSS, without a deadline. */
    private static function frame_stylesheet_observer()
    {
        $source = file_get_contents(ULTRACACHE_PATH . 'assets/js/frontend-observation.js');
        if (!is_string($source) || '' === $source) {
            Ultra_Cache_Error_History::record('critical_css', 'frame_observer_source', 'The packaged comparison observer could not be read.', array('stage' => 'frame-observer-source'));
            return '';
        }
        $script = 'window.ultracacheFrontendObservationConfig={enabled:true};' . "\n" . $source;
        return wp_get_inline_script_tag($script, array('id' => 'ultracache-critical-frame-stylesheets', 'data-no-defer' => '1', 'data-no-optimize' => '1'));
    }

    public static function status()
    {
        $candidate = self::candidate();
        $report = $candidate['report'] ?? null;
        if (is_array($report) && empty(self::settings()['criticalCssDebugEnabled'])) { unset($report['trace']); }
        return array(
            'success' => true, 'homepage' => home_url('/'),
            'status' => isset($candidate['parts']) ? 'ready' : 'missing',
            'generatedAt' => $candidate['generatedAt'] ?? '', 'bytes' => strlen($candidate['css'] ?? '') + (int) ($candidate['importBytes'] ?? 0),
            'previewAvailable' => !empty($candidate['baseline']['html']),
            'report' => $report,
        );
    }

    /** Public homepage captured without cookies by the admin browser; no server loopback dependency. */
    private static function prepare($html)
    {
        $url = home_url('/');
        if (!is_string($html) || false === stripos($html, '</head>') || false === stripos($html, '</body>')) {
            return new WP_Error('critical_css_source', __('The public homepage did not return a complete HTML page. Check access and redirects.', 'ultracache'), array('status' => 400));
        }
        $inventory = self::inventory($html);
        $id = wp_generate_password(32, false, false);
        $job = array('id' => $id, 'owner' => get_current_user_id(), 'html' => $html, 'inventory' => $inventory,
            'storageIncarnation'=>ULTRACACHE_STORAGE_INCARNATION);
        $encoded = wp_json_encode($job);
        if (!is_string($encoded)) {
            return new WP_Error('critical_css_snapshot_encoding', __('The original homepage scan snapshot could not be encoded. Full CSS is unchanged.', 'ultracache'), array('status' => 500));
        }
        // This is the required immutable resource, not a cache approval record.
        // Keep it with the active browser scan; authenticate its exact original
        // HTML/inventory, blog and owner when rendering or storing, without a TTL.
        $snapshot = array('data' => $encoded, 'mac' => hash_hmac('sha256', 'ultracache-critical-css-snapshot-v1:' . get_current_blog_id() . ':' . $encoded, wp_salt('auth')));
        return array('success' => true, 'job' => $id, 'snapshot' => $snapshot, 'frame' => self::frame_url($id, 'baseline'), 'homepage' => $url);
    }

    public static function request(WP_REST_Request $request)
    {
        $action = $request->get_param('action');
        if ('read-stylesheet' === $action) {
            // This admin-only action reads a public CSS response, not
            // the administrator's authenticated page or its credentials.
            $url = $request->get_param('url');
            $url = is_string($url) ? $url : '';
            $args = array('method' => 'GET', 'cookies' => array(), 'headers' => array('Accept' => 'text/css,*/*;q=0.1'),
                'timeout' => ultracache_get_php_max_execution_time_seconds());
            $agent = $request->get_header('user-agent');
            if (is_string($agent) && '' !== $agent) { $args['user-agent'] = $agent; }
            $response = ultracache_wordpress_http_request_with_execution_timeout($url, $args, false, true);
            if (is_wp_error($response)) {
                return new WP_Error('critical_css_stylesheet_request', $url . ': ' . $response->get_error_message(), array('status' => 502));
            }
            $code = wp_remote_retrieve_response_code($response);
            if ($code < 200 || $code >= 300) {
                return new WP_Error('critical_css_stylesheet_http', $url . ': HTTP ' . $code . ' ' . wp_remote_retrieve_response_message($response), array('status' => 502));
            }
            $native = isset($response['http_response']) && $response['http_response'] instanceof WP_HTTP_Requests_Response
                ? $response['http_response']->get_response_object() : null;
            return array('success' => true, 'css' => wp_remote_retrieve_body($response), 'url' => $native->url ?? $url);
        }
        if ('source' === $action) {
            $id = wp_generate_password(32, false, false);
            // A public anonymous homepage variant needs no owner registry.
            // The id correlates the actual full-CSS response, not an approval.
            return array('success' => true, 'source' => $id, 'url' => add_query_arg('ultracache_critical_css_source', $id, home_url('/')));
        }
        if ('prepare' === $action && $request->get_param('source')) {
            $source = (string) $request->get_param('source');
            if (!preg_match('/^[a-zA-Z0-9]{32}$/', $source)
                || false === strpos((string) $request->get_param('html'), '<meta name="ultracache-critical-source" content="' . $source . '">')) {
                return new WP_Error('critical_css_source_unverified', __('The fresh full-CSS baseline could not be verified. Retry Autodetect.', 'ultracache'), array('status' => 409));
            }
        }
        if ('prepare' === $action) { return self::prepare($request->get_param('html')); }
        if ('preview' === $action) {
            $candidate = self::candidate();
            if (!isset($candidate['parts'])) {
                return new WP_Error('critical_css_missing', __('Run Autodetect to create a candidate before opening Preview.', 'ultracache'), array('status' => 400));
            }
            if (empty($candidate['baseline']['html']) || !isset($candidate['baseline']['inventory']['items'])) {
                return new WP_Error('critical_css_baseline_missing', __('This older candidate has no saved comparison baseline. Run Autodetect once to save it.', 'ultracache'), array('status' => 400));
            }
            // The saved candidate already owns its full comparison snapshot.
            // Read it directly; cache eviction and a session TTL cannot expire it.
            $id = 'saved';
            $prepared = array('success' => true, 'job' => $id, 'frames' => array(), 'viewport' => array(
                'width' => $candidate['report']['width'] ?? 1350, 'height' => $candidate['report']['height'] ?? 940));
            foreach (array('baseline', 'critical-only', 'async') as $mode) { $prepared['frames'][$mode] = self::frame_url($id, $mode); }
            return $prepared;
        }
        if ('store' !== $action) { return new WP_Error('critical_css_action', __('Unknown Critical CSS action.', 'ultracache'), array('status' => 400)); }
        $id = $request->get_param('job');
        $job = is_string($id) && preg_match('/^[a-zA-Z0-9]{32}$/', $id) ? self::job($id, $request->get_param('snapshot')) : array();
        if (is_wp_error($job)) { return $job; }
        if (!$job || (int) $job['owner'] !== get_current_user_id()) {
            $reason = !$job ? 'snapshot-unavailable' : 'owner-changed';
            return new WP_Error('critical_css_expired', __('The scan snapshot is unavailable. Run Autodetect again.', 'ultracache') . ' (' . $reason . ')', array('status' => 409));
        }
        $parts = $request->get_param('parts');
        $report = $request->get_param('report');
        $sources = $request->get_param('sources');
        if (!is_array($parts) || !is_array($report) || !is_array($sources)) {
            return new WP_Error('critical_css_invalid', __('Critical CSS was empty or incomplete, or cannot be embedded as a style block. Full CSS is unchanged.', 'ultracache'), array('status' => 400));
        }
        foreach ((array) ($report['sources'] ?? array()) as $source) {
            if (isset($source['tree']) && !self::valid_tree_path($source['tree'])) {
                return new WP_Error('critical_css_invalid', 'A stylesheet tree was incomplete.', array('status' => 400));
            }
        }
        $css = ''; $seen = array();
        foreach ($parts as $part) {
            $index = is_array($part) ? ($part['source'] ?? null) : null;
            if (!is_int($index) || !isset($job['inventory']['items'][$index]) || isset($seen[$index])
                || !is_string($part['css'] ?? null)) {
                return new WP_Error('critical_css_invalid', __('Critical CSS source parts were incomplete. Reload this page and run Autodetect again. Full CSS is unchanged.', 'ultracache'), array('status' => 400));
            }
            $seen[$index] = true;
            $css .= ('' === $css ? '' : "\n") . $part['css'];
        }
        $eligible = array();
        foreach ($job['inventory']['items'] as $item) {
            if (($report['scriptRelease'] ?? '') !== 'interaction-pending' && empty($report['continuingApplicationRequests']) && 'link' === $item['kind'] && $item['eligible'] && isset($seen[$item['index']]) && in_array((string) $item['index'], array_map('strval', $sources), true)) { $eligible[] = $item['index']; }
        }
        // Diagnostic traces are never persisted while this feature's debug is off.
        if (empty(self::settings()['criticalCssDebugEnabled'])) { unset($report['trace']); }
        $styles = array();
        foreach ((array) $request->get_param('styles') as $style) {
            $index = is_array($style) ? ($style['source'] ?? null) : null;
            if (!is_int($index) || !isset($job['inventory']['items'][$index]) || !is_string($style['css'] ?? null)) {
                return new WP_Error('critical_css_snapshot_invalid', __('A comparison stylesheet was incomplete. Retry Autodetect.', 'ultracache'), array('status' => 400));
            }
            $styles[$index] = $style['css'];
        }
        $runtime = $request->get_param('runtime') ?? array();
        if (!is_array($runtime)) { return new WP_Error('critical_css_runtime_invalid', 'Runtime stylesheet records were incomplete.', array('status' => 400)); }
        foreach ($runtime as $part) {
            if (!is_array($part) || !is_string($part['css'] ?? null) || !is_string($part['fullCss'] ?? null)
                || !is_string($part['kind'] ?? null) || !is_string($part['id'] ?? null) || !is_string($part['url'] ?? null)
                || !is_int($part['ordinal'] ?? null) || $part['ordinal'] < 0
                || (isset($part['before']) && !isset($job['inventory']['items'][$part['before']]))) {
                return new WP_Error('critical_css_runtime_invalid', 'A runtime stylesheet record was incomplete.', array('status' => 400));
            }
            if (isset($part['tree']) && !self::valid_tree_path($part['tree'])) {
                return new WP_Error('critical_css_runtime_invalid', 'A runtime stylesheet tree was incomplete.', array('status' => 400));
            }
        }
        $imports = self::import_graph($request->get_param('imports'));
        $snapshot_imports = self::import_graph($request->get_param('snapshotImports'));
        if (is_wp_error($imports)) { return $imports; }
        if (is_wp_error($snapshot_imports)) { return $snapshot_imports; }
        $delivery_runtime = ($report['scriptRelease'] ?? '') === 'interaction-pending' || !empty($report['continuingApplicationRequests']) ? array() : $runtime;
        $candidate = array('parts' => $parts, 'report' => $report, 'eligible' => $eligible, 'signature' => $job['inventory']['signature'],
            'templates' => $parts, 'importGraph' => $imports, 'runtime' => $delivery_runtime, 'runtimeTemplates' => $delivery_runtime,
            'baseline' => array('html' => $job['html'], 'inventory' => $job['inventory'], 'styles' => $styles, 'imports' => $snapshot_imports, 'runtime' => $runtime),
            'generatedAt' => gmdate('c'));
        $owner=Ultra_Cache_Engine::get_instance()->acquire_storage_publication_owner();
        if (is_wp_error($owner)) {
            return 'ultracache_storage_retired'===$owner->get_error_code()?self::storage_changed():$owner;
        }
        try {
            if (null !== $request->get_param('comparisonJobId') || null !== $request->get_param('comparisonMeasurementId')) {
                return Ultra_Cache_Rest_API::get_instance()->stage_frontend_critical_candidate($request,
                    self::prepare_comparison_candidate($candidate));
            }
            $stored=self::store_candidate($candidate);
            if(is_wp_error($stored)){return $stored;}
            $status = self::status();
            if (!empty(self::settings()['criticalCssEnabled'])) {
                // Saving an enabled candidate changes the homepage HTML we serve.
                // Invalidate that HTML through the ordinary URL purge lifecycle;
                // generated bundles and the saved comparison remain intact.
                try {
                    $success = Ultra_Cache_Engine::get_instance()->purge_page_cache_url_only(home_url('/'), 'critical-css-refresh');
                    $refresh = array('success' => (bool) $success);
                    if (!$success) {
                        $refresh['message'] = __('The homepage HTML cache could not be cleared. Check the accompanying cache or filesystem entry in Error History.', 'ultracache');
                    }
                } catch (\Throwable $error) {
                    $refresh = array('success' => false, 'message' => $error->getMessage());
                }
                if (!$refresh['success']) {
                    Ultra_Cache_Error_History::record('critical_css', 'homepage_refresh_failed', $refresh['message'], array('url' => home_url('/'), 'candidateSaved' => true));
                }
                // A failed cache refresh does not undo the completed generation.
                $status['cacheRefresh'] = $refresh;
            }
            return $status;
        } finally { if(is_resource($owner)){flock($owner,LOCK_UN);fclose($owner);} }
    }

    /** Keep the explicit saved configuration, guarded inside its actual SQL write. */
    private static function store_candidate(array $candidate, $expected_revision = null, $desired_revision = null)
    {
        global $wpdb;
        $before = get_option(self::OPTION, null);
        if (null !== $expected_revision && !hash_equals((string) $expected_revision, hash('sha256', serialize($before)))) {
            return new WP_Error('critical_css_comparison_changed', 'The saved Critical CSS draft changed. The comparison did not replace it.', array('status' => 409));
        }
        $candidate = self::prepare_comparison_candidate($candidate);
        $encoded = wp_json_encode($candidate);
        if (!is_string($encoded)) {
            return new WP_Error('critical_css_encoding', __('Critical CSS could not be encoded for storage. Full CSS is unchanged.', 'ultracache'), array('status' => 500));
        }
        if (null !== $desired_revision && !hash_equals((string) $desired_revision, hash('sha256', serialize($encoded)))) {
            return new WP_Error('critical_css_comparison_assets_changed', 'The Critical CSS resources changed after the comparison. The saved draft was retained.', array('status' => 409));
        }
        $suppressed=$wpdb->suppress_errors(true);
        try {
            if (null === $expected_revision) {
                $changed=$wpdb->query($wpdb->prepare('INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s WHERE '
                    .Ultra_Cache_Storage_Lifecycle::request_write_clause().' ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload=VALUES(autoload)',
                    $wpdb->options,self::OPTION,$encoded,'no'));
            } elseif (null === $before) {
                $changed=$wpdb->query($wpdb->prepare('INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s WHERE '
                    .Ultra_Cache_Storage_Lifecycle::request_write_clause().' ON DUPLICATE KEY UPDATE option_name=option_name',
                    $wpdb->options,self::OPTION,$encoded,'no'));
            } else {
                $changed=$wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=BINARY %s AND '
                    .Ultra_Cache_Storage_Lifecycle::request_write_clause(), $wpdb->options,$encoded,'no',self::OPTION,maybe_serialize($before)));
            }
        }
        finally { $wpdb->suppress_errors($suppressed); }
        $failure=Ultra_Cache_Storage_Lifecycle::mutation_failure($changed,'critical_css_save');
        if(is_wp_error($failure)){
            return 'ultracache_storage_retired'===$failure->get_error_code()?self::storage_changed()
                :new WP_Error('critical_css_save',__('Critical CSS could not be saved. Full CSS is unchanged.','ultracache'),array('status'=>500,'detail'=>$failure->get_error_message()));
        }
        ultracache_invalidate_coordination_option_cache(self::OPTION);
        if (null !== $expected_revision && get_option(self::OPTION, null) !== $encoded) {
            return new WP_Error('critical_css_comparison_changed', 'The saved Critical CSS draft changed during publication. The comparison did not replace it.', array('status' => 409));
        }
        return true;
    }

    /** Use the same native normalization for staged and saved candidates. */
    public static function prepare_comparison_candidate(array $candidate)
    {
        unset($candidate['_comparisonId']);
        $candidate = self::materialize_imports($candidate);
        foreach ($candidate['parts'] as &$part) { $part['css'] = self::inline_css($part['css']); } unset($part);
        return $candidate;
    }

    /** Publish only against the exact draft used by the comparison. */
    public static function publish_comparison_candidate(?array $candidate, $expected_revision, $desired_revision = null)
    {
        if (null===$candidate && null!==$desired_revision && !hash_equals((string)$desired_revision,hash('sha256',serialize(null)))) {
            return new WP_Error('critical_css_comparison_assets_changed','The requested Critical CSS restoration changed. The saved draft was retained.',array('status'=>409));
        }
        return Ultra_Cache_Storage_Lifecycle::with_current_configuration(static function () use ($candidate, $expected_revision, $desired_revision) {
            $owner=Ultra_Cache_Engine::get_instance()->acquire_storage_publication_owner();
            if (is_wp_error($owner)) { return $owner; }
            try {
                $saved=null === $candidate ? self::remove_comparison_candidate($expected_revision) : self::store_candidate($candidate,$expected_revision,$desired_revision);
                return is_wp_error($saved) ? $saved : array('success'=>true,
                    'revision'=>hash('sha256',serialize(get_option(self::OPTION,null))));
            } finally { if(is_resource($owner)){flock($owner,LOCK_UN);fclose($owner);} }
        });
    }

    /** Restore a previously missing draft without deleting another writer's record. */
    private static function remove_comparison_candidate($expected_revision)
    {
        global $wpdb;
        $before=get_option(self::OPTION,null);
        if (!hash_equals((string)$expected_revision,hash('sha256',serialize($before)))) {
            return new WP_Error('critical_css_comparison_changed','The saved Critical CSS draft changed. The comparison did not remove it.',array('status'=>409));
        }
        if (null === $before) { return true; }
        $suppressed=$wpdb->suppress_errors(true);
        try { $changed=$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s AND '
            .Ultra_Cache_Storage_Lifecycle::request_write_clause(),$wpdb->options,self::OPTION,maybe_serialize($before))); }
        finally { $wpdb->suppress_errors($suppressed); }
        $failure=Ultra_Cache_Storage_Lifecycle::mutation_failure($changed,'critical_css_restore');
        if (is_wp_error($failure)) { return $failure; }
        ultracache_invalidate_coordination_option_cache(self::OPTION);
        return null === get_option(self::OPTION,null) ? true : new WP_Error('critical_css_comparison_changed',
            'The saved Critical CSS draft changed during restoration. The comparison did not remove it.',array('status'=>409));
    }

    private static function frame_url($id, $mode)
    {
        // This is an admin comparison, so use the authenticated admin endpoint,
        // including its cookie path and HTTPS policy. Public relative resources
        // keep their original base through preserve_document_base().
        return add_query_arg(array('action' => 'ultracache_critical_css_frame', 'ultracache_critical_css_frame' => $id, 'uc_critical_mode' => $mode), admin_url('admin-post.php'));
    }

    public static function prepare_frame_request()
    {
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        add_action('admin_post_ultracache_critical_css_frame', array(__CLASS__, 'render_frame'));
        add_action('admin_post_nopriv_ultracache_critical_css_frame', array(__CLASS__, 'render_frame'));
        // Existing Autodetect URLs may still use the public template endpoint.
        add_action('template_redirect', array(__CLASS__, 'render_frame'), -20000);
    }

    /** An anonymous public homepage baseline; shared cache and settings remain untouched. */
    public static function prepare_source_request()
    {
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        add_action('template_redirect', static function () {
            $id = isset($_GET['ultracache_critical_css_source']) && is_string($_GET['ultracache_critical_css_source']) ? wp_unslash($_GET['ultracache_critical_css_source']) : '';
            $valid_id = preg_match('/^[a-zA-Z0-9]{32}$/', $id);
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0');
            header('X-Robots-Tag: noindex, nofollow');
            header('Referrer-Policy: no-referrer');
            if (!$valid_id || is_user_logged_in()
                || untrailingslashit((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) !== untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH))) {
                status_header(403); echo 'Critical CSS baseline request is unavailable.'; exit;
            }
            // This source is strictly anonymous public HTML, fetched
            // with credentials omitted. It needs no additional origin registry.
            // Private REST/frame access and ordinary site CORS are unchanged.
            header('Access-Control-Allow-Origin: *');
            self::$source_output_buffer_active = true;
            ob_start(static function ($html) use ($id) {
                $html = Ultra_Cache_Engine::get_instance()->critical_css_baseline_output($html);
                return preg_replace_callback('~<head\b[^>]*>~i', static function ($match) use ($id) {
                    return $match[0] . '<meta name="ultracache-critical-source" content="' . esc_attr($id) . '">';
                }, $html, 1);
            });
        }, -20000);
    }

    public static function render_frame()
    {
        $id = isset($_GET['ultracache_critical_css_frame']) && is_string($_GET['ultracache_critical_css_frame']) ? wp_unslash($_GET['ultracache_critical_css_frame']) : '';
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $anonymous_capture = false; $job = null;
        if (!current_user_can('manage_options')) {
            // Autodetect renders the exact signed public snapshot in an anonymous
            // browser partition. Its frontend scripts must not inherit admin cookies.
            // This grants only snapshot rendering, never settings or stored-draft access.
            $snapshot = isset($_POST['ultracache_critical_css_snapshot']) && is_string($_POST['ultracache_critical_css_snapshot'])
                ? json_decode(wp_unslash($_POST['ultracache_critical_css_snapshot']), true) : null;
            $job = preg_match('/^[a-zA-Z0-9]{32}$/', $id) ? self::job($id, $snapshot) : array();
            if (is_wp_error($job)) {
                status_header((int) ($job->get_error_data()['status'] ?? 400));
                echo '<!doctype html><html><body><p>' . esc_html($job->get_error_message()) . '</p></body></html>'; exit;
            }
            if (is_user_logged_in() || !$job || !user_can((int) ($job['owner'] ?? 0), 'manage_options')
                || ($_GET['uc_critical_mode'] ?? 'baseline') !== 'baseline'
                || isset($_GET['uc_critical_source']) || isset($_GET['uc_critical_import'])) {
                status_header(403);
                echo '<!doctype html><html><body><p>' . esc_html__('Sign in to WordPress as an administrator to view this Critical CSS comparison.', 'ultracache') . '</p></body></html>'; exit;
            }
            $anonymous_capture = true;
        }
        if ('saved' === $id) {
            $candidate = self::candidate();
            $job = $candidate['baseline'] ?? array();
            $job['candidate'] = array_intersect_key($candidate, array_flip(array('parts', 'eligible', 'templates', 'importGraph', 'runtime', 'runtimeTemplates', 'report')));
            if (empty($job['html']) || !isset($job['inventory']['items'])) {
                status_header(404);
                echo '<!doctype html><html><body><p>' . esc_html__('No saved comparison is available. Run Autodetect to create one.', 'ultracache') . '</p></body></html>';
                exit;
            }
        } else {
            $snapshot = isset($_POST['ultracache_critical_css_snapshot']) && is_string($_POST['ultracache_critical_css_snapshot'])
                ? json_decode(wp_unslash($_POST['ultracache_critical_css_snapshot']), true) : null;
            $job = $anonymous_capture ? $job : (preg_match('/^[a-zA-Z0-9]{32}$/', $id) ? self::job($id, $snapshot) : array());
            if (is_wp_error($job)) {
                status_header(400);
                echo '<!doctype html><html><body><p>' . esc_html($job->get_error_message()) . '</p></body></html>';
                exit;
            }
            if (!$job || (!$anonymous_capture && (int) $job['owner'] !== get_current_user_id())) {
                status_header(404);
                echo '<!doctype html><html><body><p>' . esc_html__('The Autodetect scan snapshot is unavailable. Start Autodetect again.', 'ultracache') . '</p></body></html>';
                exit;
            }
        }
        $import_urls = array();
        foreach ((array) ($job['imports'] ?? array()) as $index => $node) {
            $import_urls[$node['token']] = add_query_arg('uc_critical_import', $index, self::frame_url($id, 'baseline'));
        }
        if (isset($_GET['uc_critical_import'])) {
            $index = (string) $_GET['uc_critical_import'];
            if (!ctype_digit($index) || !isset($job['imports'][(int) $index])) { status_header(404); exit; }
            header('Content-Type: text/css; charset=UTF-8');
            echo self::replace_import_urls($job['imports'][(int) $index]['css'], $import_urls);
            exit;
        }
        foreach ((array) ($job['styles'] ?? array()) as $index => $css) { $job['styles'][$index] = self::replace_import_urls($css, $import_urls); }
        if (isset($_GET['uc_critical_source'])) {
            $index = (string) $_GET['uc_critical_source'];
            if (!ctype_digit($index) || !isset($job['styles'][(int) $index])) { status_header(404); exit; }
            header('Content-Type: text/css; charset=UTF-8');
            echo $job['styles'][(int) $index];
            exit;
        }
        foreach ((array) ($job['runtime'] ?? array()) as $index => $part) { $job['runtime'][$index]['fullCss'] = self::replace_import_urls($part['fullCss'], $import_urls); }
        header('Content-Type: text/html; charset=UTF-8');
        if ($anonymous_capture) { header('X-UltraCache-Critical-Anonymous: 1'); }
        $mode = isset($_GET['uc_critical_mode']) && is_string($_GET['uc_critical_mode']) ? sanitize_key(wp_unslash($_GET['uc_critical_mode'])) : 'baseline';
        $html = $job['html'];
        if (!empty($job['styles'])) {
            $changes = array();
            foreach ($job['inventory']['items'] as $item) {
                if (!isset($job['styles'][$item['index']])) { continue; }
                if ('style' === $item['kind']) {
                    $end = stripos($html, '</style', $item['offset'] + strlen($item['raw']));
                    $close = false !== $end ? strpos($html, '>', $end) : false;
                    if (false !== $close) {
                        $changes[] = array($item['offset'], $close + 1 - $item['offset'], $item['raw'] . self::inline_css($job['styles'][$item['index']]) . '</style>');
                    }
                    continue;
                }
                $tag = new WP_HTML_Tag_Processor($item['raw']); $tag->next_tag();
                $tag->set_attribute('href', add_query_arg('uc_critical_source', $item['index'], self::frame_url($id, 'baseline')));
                $integrity = $tag->get_attribute('integrity');
                if (is_string($integrity)) {
                    $tag->set_attribute('integrity', preg_replace_callback('/\b(sha256|sha384|sha512)-\S+/i', static function ($match) use ($job, $item) {
                        $algorithm = strtolower($match[1]);
                        return $algorithm . '-' . base64_encode(hash($algorithm, $job['styles'][$item['index']], true));
                    }, $integrity));
                }
                $changes[] = array($item['offset'], strlen($item['raw']), $tag->get_updated_html());
            }
            $html = self::replace($html, $changes);
            $inventory = self::inventory($html);
            foreach ($inventory['items'] as $index => &$item) {
                $item['eligible'] = $job['inventory']['items'][$index]['eligible'];
                $item['verified'] = $job['inventory']['items'][$index]['verified'];
            }
            unset($item);
            $job['inventory'] = $inventory;
        }
        if (in_array($mode, array('critical-only', 'async'), true)) {
            $candidate = self::materialize_imports($job['candidate'] ?? self::candidate());
            foreach ((array) ($candidate['runtime'] ?? array()) as $index => $part) {
                $candidate['runtime'][$index]['fullCss'] = $job['runtime'][$index]['fullCss'] ?? $part['fullCss'];
            }
            $html = self::rewrite($html, $candidate, $job['inventory'], 'critical-only' === $mode, true, true);
        } else {
            $replacements = array();
            foreach ($job['inventory']['items'] as $item) {
                $tag = new WP_HTML_Tag_Processor($item['raw'] . ('style' === $item['kind'] ? '</style>' : '')); $tag->next_tag();
                $tag->set_attribute('data-uc-critical-source', (string) $item['index']);
                $tag->set_attribute('data-uc-critical-scope', $item['scope'] ?? '');
                $tag->set_attribute('data-uc-critical-verified', $item['verified'] ? '1' : '0');
                $updated = $tag->get_updated_html();
                if ('style' === $item['kind']) { $updated = substr($updated, 0, -strlen('</style>')); }
                $replacements[] = array($item['offset'], strlen($item['raw']), $updated);
            }
            $html = self::replace($html, $replacements);
            if (!empty($job['runtime'])) { $html = self::runtime_markup($html, $job['runtime'], true, false, true, self::coverage($job['candidate'] ?? array())); }
        }
        // An admin-origin frame stays readable by the initiating browser. Its
        // relative URLs still belong to the original public homepage/base.
        $html = self::preserve_document_base($html, self::frame_url($id, $mode));
        $html = preg_replace_callback('~<head\b[^>]*>~i', static function ($match) use ($id) { return $match[0] . self::frame_stylesheet_observer() . '<meta name="ultracache-critical-frame" content="' . esc_attr($id) . '">'; }, $html, 1);
        $html = self::tree_markup($html, true);
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Public homepage snapshot, admin-only frame.
        exit;
    }

    /** A serialized native path must remain an ordered list of host coordinates. */
    private static function valid_tree_path($path)
    {
        if (!is_array($path) || !array_is_list($path)) { return false; }
        foreach ($path as $step) {
            if (!is_array($step) || !is_string($step['tag'] ?? null) || !is_string($step['id'] ?? null)
                || !is_int($step['ordinal'] ?? null) || $step['ordinal'] < 0) { return false; }
        }
        return true;
    }

    /** Actual tree references, including closed roots, without changing authored owners. */
    private static function tree_markup($html, $observe_dynamic = false)
    {
        if (false !== strpos($html, 'id="ultracache-critical-tree-loader"')) { return $html; }
        $markers = self::shadow_markers($html);
        if (!$observe_dynamic && !$markers) { return $html; }
        $html = self::replace($html, $markers);
        $script = <<<'JS'
(function(){
var key=Symbol.for("ultracache.critical.shadowRoots"), roots=document[key];
if(roots)return;roots=new WeakMap();roots.scopes=new Map();roots.usedSources=new WeakMap();Object.defineProperty(document,key,{value:roots});
roots.matches=function(root,path){for(var i=path.length-1;i>=0;i--){var step=path[i],host=root.host;if(!host||host.localName!==step.tag)return false;var outer=host.getRootNode();if(step.id){if(host.id!==step.id)return false;}else if(Array.from(outer.querySelectorAll("*")).filter(function(node){return node.localName===step.tag;}).indexOf(host)!==step.ordinal)return false;root=outer;}return root===document;};
function remember(root,scope){if(!root||!root.host)return;roots.set(root.host,root);if(scope!==undefined)roots.scopes.set(scope,root);document.dispatchEvent(new CustomEvent("ultracache-critical-shadow",{detail:root}));}
document.addEventListener("DOMContentLoaded",function(){roots.scopes.clear();},{once:true});
if(__UC_DYNAMIC__){var attach=Element.prototype.attachShadow;
Element.prototype.attachShadow=function(){var root=Reflect.apply(attach,this,arguments);remember(root);return root;};}
if(!customElements.get("ultracache-critical-tree"))customElements.define("ultracache-critical-tree",class extends HTMLElement{connectedCallback(){remember(this.getRootNode(),this.getAttribute("data-uc-critical-tree"));this.remove();}});
})();
JS;
        $script = str_replace('__UC_DYNAMIC__', $observe_dynamic ? 'true' : 'false', $script);
        $loader = wp_get_inline_script_tag($script, array('id' => 'ultracache-critical-tree-loader', 'data-no-defer' => '1', 'data-no-optimize' => '1'));
        return preg_replace_callback('~<head\b[^>]*>~i', static fn($match) => $match[0] . $loader, $html, 1);
    }

    /** Only declarative shadow templates are live; ordinary templates stay inert. */
    private static function shadow_markers($html, $scope = '')
    {
        $tags = ultracache_scan_raw_html_tags($html, array('template')); $changes = array(); $shadow = 0;
        foreach ($tags as $position => $raw) {
            if ($raw['closing']) { continue; }
            $tag = new WP_HTML_Tag_Processor($raw['raw']); $tag->next_tag();
            $close = $tags[$position + 1] ?? null;
            if (!in_array(strtolower((string) $tag->get_attribute('shadowrootmode')), array('open', 'closed'), true)
                || !$close || !$close['closing']) { continue; }
            $tree = ('' === $scope ? 'shadow:' : $scope . '/') . $shadow++;
            $changes[] = array($raw['end'], 0, '<ultracache-critical-tree hidden data-uc-critical-tree="' . esc_attr($tree) . '"></ultracache-critical-tree>');
            $inner = substr($html, $raw['end'], $close['offset'] - $raw['end']);
            foreach (self::shadow_markers($inner, $tree) as $change) { $change[0] += $raw['end']; $changes[] = $change; }
        }
        return $changes;
    }

    /**
     * Source tags in the live declarative shadow trees owned by this feature.
     * Ordinary template contents stay inert in the shared HTML scanner.
     * Byte offsets still address the original captured document.
     */
    private static function stylesheet_tags($html, $scope = '')
    {
        $tags = ultracache_scan_raw_html_tags($html, array('link', 'style', 'template'));
        $sources = array(); $shadow = 0;
        foreach ($tags as $position => $raw) {
            if ($raw['closing']) { continue; }
            if ('template' !== $raw['name']) {
                $raw['scope'] = $scope; $sources[] = $raw;
                continue;
            }
            $tag = new WP_HTML_Tag_Processor($raw['raw']); $tag->next_tag();
            $mode = strtolower((string) $tag->get_attribute('shadowrootmode'));
            // The common scanner emits each balanced outer template's close
            // immediately after its opening, without exposing inert children.
            $close = $tags[$position + 1] ?? null;
            if (!in_array($mode, array('open', 'closed'), true) || !$close
                || 'template' !== $close['name'] || !$close['closing']) { continue; }
            $tree = ('' === $scope ? 'shadow:' : $scope . '/') . $shadow++;
            $inner = substr($html, $raw['end'], $close['offset'] - $raw['end']);
            foreach (self::stylesheet_tags($inner, $tree) as $source) {
                $source['offset'] += $raw['end']; $source['end'] += $raw['end'];
                $sources[] = $source;
            }
        }
        usort($sources, static fn($left, $right) => $left['offset'] <=> $right['offset']);
        return $sources;
    }

    /** Source order and local file content hashes; only called by scans/previews/cache builds. */
    private static function inventory($html)
    {
        $settings = self::settings(); $items = array(); $fingerprint = array(); $base = self::document_base($html);
        $keep = preg_split('/\R/', (string) ($settings['criticalCssKeepBlockingList'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach (self::stylesheet_tags($html) as $raw) {
            if ($raw['closing']) { continue; }
            $tag = new WP_HTML_Tag_Processor($raw['raw'] . ('style' === $raw['name'] ? '</style>' : '')); $tag->next_tag();
            $href = (string) $tag->get_attribute('href');
            if ('link' === $raw['name'] && (!preg_match('/(?:^|\s)stylesheet(?:\s|$)/i', (string) $tag->get_attribute('rel')) || '' === $href)) { continue; }
            $url = '' !== $href ? WP_Http::make_absolute_url($href, $base) : '';
            $media = (string) $tag->get_attribute('media'); $id = (string) $tag->get_attribute('id');
            // Our async LINK delivery uses print while fetching. The source
            // still owns its authored target media when binding Critical CSS,
            // including after the user switches away from standalone async.
            if ('1' === (string) $tag->get_attribute('data-ultracache-async-css') && null !== $tag->get_attribute('data-ultracache-target-media')) {
                $media = (string) $tag->get_attribute('data-ultracache-target-media');
            }
            $eligible = 'link' === $raw['name'] && null === $tag->get_attribute('disabled');
            foreach ($keep as $pattern) { if ('' !== trim($pattern) && (false !== stripos($url, trim($pattern)) || false !== stripos($id, trim($pattern)))) { $eligible = false; } }
            $content = '';
            if ('style' === $raw['name']) {
                $end = stripos($html, '</style', $raw['end']);
                $content = false !== $end ? substr($html, $raw['end'], $end - $raw['end']) : '';
            } else {
                $path = rawurldecode((string) wp_parse_url($url, PHP_URL_PATH));
                foreach (array(array(content_url('/'), WP_CONTENT_DIR), array(site_url('/'), ABSPATH)) as $mapping) {
                    if (wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url($mapping[0], PHP_URL_HOST)) { continue; }
                    $prefix = trailingslashit((string) wp_parse_url($mapping[0], PHP_URL_PATH));
                    if (0 !== strpos($path, $prefix) || '.css' !== strtolower(substr($path, -4))) { continue; }
                    $file = realpath(trailingslashit($mapping[1]) . substr($path, strlen($prefix)));
                    $root = realpath($mapping[1]);
                    if ($file && $root && 0 === strpos(wp_normalize_path($file), trailingslashit(wp_normalize_path($root))) && is_file($file) && is_readable($file)) {
                        $content = (string) md5_file($file); break;
                    }
                }
            }
            $verified = 'style' === $raw['name'] || '' !== $content;
            $index = count($items);
            $items[] = array('index' => $index, 'kind' => $raw['name'], 'url' => $url, 'id' => $id, 'media' => $media,
                'contentHash' => $verified ? hash('sha256', $content) : '', 'scope' => $raw['scope'],
                'raw' => $raw['raw'], 'offset' => $raw['offset'], 'eligible' => $eligible, 'verified' => $verified);
            $fingerprint[] = array($raw['name'], $url, $id, $media, $eligible, hash('sha256', $content), $raw['scope']);
        }
        return array('items' => $items, 'signature' => hash('sha256', wp_json_encode($fingerprint)));
    }

    private static function replace($html, $changes)
    {
        usort($changes, static function ($a, $b) { return $b[0] <=> $a[0]; });
        foreach ($changes as $change) { $html = substr_replace($html, $change[2], $change[0], $change[1]); }
        return $html;
    }

    /** A saved viewport controls coverage; changing settings cannot widen an old draft. */
    private static function coverage(array $candidate)
    {
        $width = (int) ($candidate['report']['width'] ?? 1350);
        return $width > 0 && $width < 1025 ? '(max-width:1024px)' : '(min-width:1025px)';
    }

    /** Keep conditional CSS parser-created without rewriting its media grammar. */
    private static function parser_markup($desktop, $mobile, $index, $coverage = '(min-width:1025px)')
    {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
        return wp_get_inline_script_tag('document.write(matchMedia(' . wp_json_encode($coverage, $flags) . ').matches?' . wp_json_encode($desktop, $flags) . ':' . wp_json_encode($mobile, $flags) . ');',
            array('id' => 'ultracache-critical-css-emitter-' . $index, 'data-uc-critical-emitter' => '1', 'data-no-defer' => '1', 'data-no-optimize' => '1'));
    }

    /** Resource identity locates an extracted part; it does not approve a page. */
    private static function source_keys(array $item)
    {
        $kind = $item['kind'] ?? 'link';
        $media = trim((string) ($item['media'] ?? ''));
        if ('' === $media) { $media = 'all'; }
        $scope = (string) ($item['scope'] ?? '');
        $prefix = $kind . '|' . ('' === $scope ? '' : $scope . '|') . $media . '|';
        $url = (string) ($item['url'] ?? '');
        $id = (string) ($item['id'] ?? '');
        if ('' === $id && !empty($item['raw'])) {
            $tag = new WP_HTML_Tag_Processor($item['raw']);
            if ($tag->next_tag()) { $id = (string) $tag->get_attribute('id'); }
        }
        $base = '' !== $url ? preg_replace('~/[^/]*$~', '/', strtok($url, '?#')) : home_url('/');
        return array(
            'url' => '' !== $url ? $prefix . preg_replace('/#.*$/', '', remove_query_arg('ver', $url)) : '',
            'id' => '' !== $id ? $prefix . $id : '',
            'content' => !empty($item['contentHash']) ? $prefix . $base . '|' . $item['contentHash'] : '',
        );
    }

    /** Keep each part beside its actual current source, not its old list offset. */
    private static function bind_candidate(array $candidate, array $inventory)
    {
        $sources = $candidate['baseline']['inventory']['items'] ?? array();
        $parts = array(); $keys = array(); $source_hashes = array();
        foreach ($candidate['parts'] as $part) { $parts[$part['source']] = $part; }
        foreach ($sources as $source) {
            $keys[$source['index']] = self::source_keys($source);
            $source_hashes[$source['index']] = (string) ($source['contentHash'] ?? '');
        }
        $current = array(); $current_hashes = array();
        foreach ($inventory['items'] as $item) {
            $current[$item['index']] = self::source_keys($item);
            $current_hashes[$item['index']] = (string) ($item['contentHash'] ?? '');
        }
        $matched = array(); $used = array();
        // Resolve strong identities across the whole list before using another
        // identity, so a moved source cannot consume an earlier part by position.
        foreach (array('url', 'id', 'content') as $type) {
            $queues = array();
            foreach ($keys as $index => $identity) {
                if (!isset($used[$index]) && '' !== $identity[$type]) { $queues[$identity[$type]][] = $index; }
            }
            foreach ($current as $index => $identity) {
                if (isset($matched[$index]) || '' === $identity[$type] || empty($queues[$identity[$type]])) { continue; }
                foreach ($queues[$identity[$type]] as $position => $source) {
                    // The same handle/URL can now contain different CSS, or a
                    // bundle can have been rebuilt after Purge All. Keep that
                    // current full source instead of injecting its old subset.
                    if ($source_hashes[$source] !== $current_hashes[$index]
                        || $keys[$source]['url'] !== $identity['url']) { continue; }
                    unset($queues[$identity[$type]][$position]);
                    $used[$source] = true; $matched[$index] = $source; break;
                }
            }
        }
        $mapped = array('parts' => array(), 'eligible' => array(), 'report' => $candidate['report'] ?? array());
        foreach ($inventory['items'] as $item) {
            $index = $item['index'];
            if (!isset($matched[$index]) || !isset($parts[$matched[$index]])) { continue; }
            $mapped['parts'][] = array_merge($parts[$matched[$index]], array('source' => $index));
            // Current explicit blocking/media choices apply immediately. A new
            // resource with no extracted part keeps its normal full delivery.
            if ($item['eligible'] && ($candidate['report']['scriptRelease'] ?? '') !== 'interaction-pending' && empty($candidate['report']['continuingApplicationRequests'])) { $mapped['eligible'][] = $index; }
        }
        // A declarative root's list position locates its parser marker only.
        // The actual native host path owns the resource match.
        $tree_paths = array();
        foreach ((array) ($candidate['report']['sources'] ?? array()) as $source) {
            if (is_int($source['index'] ?? null) && !empty($source['tree'])) { $tree_paths[$source['index']] = $source['tree']; }
        }
        $mapped['shadow'] = array();
        foreach ($sources as $source) {
            if (empty($source['scope']) || !isset($parts[$source['index']], $tree_paths[$source['index']])) { continue; }
            $mapped['shadow'][] = array('source' => $source, 'tree' => $tree_paths[$source['index']], 'part' => $parts[$source['index']],
                'eligible' => in_array($source['index'], $candidate['eligible'], true));
        }
        $mapped['runtime'] = array();
        $old_to_current = array_flip($matched);
        foreach ((array) ($candidate['runtime'] ?? array()) as $part) {
            $before = $part['before'] ?? null; $part['before'] = null;
            if (null !== $before) {
                foreach ($sources as $source) {
                    if ($source['index'] === $before && !empty($source['scope'])) { $part['before'] = $before; break; }
                    if ($source['index'] >= $before && empty($source['scope']) && isset($old_to_current[$source['index']])) { $part['before'] = $old_to_current[$source['index']]; break; }
                }
            }
            $mapped['runtime'][] = $part;
        }
        return $mapped;
    }

    /** Place captured runtime CSS at its native cascade slot, then hand over per producer. */
    private static function runtime_markup($html, array $runtime, $snapshot = false, $hold = false, $baseline = false, $coverage = '(min-width:1025px)')
    {
        // An inactive runtime source contributed no critical rules. Its real
        // producer still owns later activation; do not give the snapshot
        // controller that source and repeatedly disable it after user actions.
        $runtime = array_values(array_filter($runtime, static fn($part) => empty($part['disabled'])));
        if (!$runtime) { return $html; }
        $positions = array(); $tail = stripos($html, '</head>');
        if (false === $tail) { $tail = 0; }
        foreach (ultracache_scan_raw_html_tags($html, array('link', 'style', 'script')) as $raw) {
            if ($raw['closing']) { continue; }
            $tag = new WP_HTML_Tag_Processor($raw['raw'] . ('style' === $raw['name'] ? '</style>' : '')); $tag->next_tag();
            $index = $tag->get_attribute('data-uc-critical-part') ?? $tag->get_attribute('data-uc-critical-anchor') ?? $tag->get_attribute('data-uc-critical-source');
            if (null === $index && 'script' === $raw['name'] && preg_match('/^ultracache-critical-css-emitter-(\d+)$/', (string) $tag->get_attribute('id'), $m)) { $index = $m[1]; }
            if (null !== $index && !isset($positions[$index])) { $positions[$index] = $raw['offset']; }
            // A final runtime source can be after body/footer CSS as well as head CSS.
            if (null !== $index) {
                $end = $raw['end'];
                if (in_array($raw['name'], array('style', 'script'), true)) {
                    $close = stripos($html, '</' . $raw['name'], $end);
                    if (false !== $close) { $end = strpos($html, '>', $close) + 1; }
                }
                $tail = max($tail, $end);
            }
        }
        $groups = array(); $config = array();
        foreach ($runtime as $index => $part) {
            $before = $part['before'] ?? null;
            $offset = null !== $before && isset($positions[$before]) ? $positions[$before] : $tail;
            $css = self::inline_css($baseline ? $part['fullCss'] : $part['css']);
            $media = !empty($part['disabled']) ? 'not all' : ($part['media'] ?: 'all');
            $style = '<style data-ultracache-critical-css="1" data-uc-critical-runtime="' . $index . '" data-uc-critical-media="' . esc_attr($media) . '" media="' . esc_attr($media) . '">' . $css . '</style>';
            // Native parser insertion preserves @import first-paint behavior and
            // leaves the authored mobile/no-JavaScript page unmodified.
            if (empty($part['tree']) && 'adopted' !== $part['kind'] && (!$baseline || empty($part['nativeOpaque']))) {
                $groups[$offset] = ($groups[$offset] ?? '') . self::parser_markup($style, '', 'runtime-' . $index, $coverage);
            }
            foreach ((array) ($part['resources'] ?? array()) as $url) {
                $groups[$offset] = ($groups[$offset] ?? '') . '<meta name="ultracache-critical-resource" content="' . esc_url($url) . '">';
            }
            $config[] = array('tree' => $part['tree'] ?? array(), 'id' => $part['id'], 'url' => $part['url'], 'kind' => $part['kind'], 'before' => $before,
                'ordinal' => $part['ordinal'], 'nativeOpaque' => !empty($part['nativeOpaque']), 'hasRules' => '' !== trim($part['fullCss']), 'hasImports' => !empty($part['hasImports']),
                'css' => ('adopted' === $part['kind'] || !empty($part['tree'])) ? ($baseline ? $part['fullCss'] : $part['css']) : null,
                'media' => ('adopted' === $part['kind'] || !empty($part['tree'])) ? $media : null,
                'fullCss' => $snapshot ? $part['fullCss'] : null);
        }
        $changes = array();
        foreach ($groups as $offset => $markup) { $changes[] = array($offset, 0, $markup); }
        $html = self::replace($html, $changes);
        $script = file_get_contents(ULTRACACHE_PATH . 'includes/runtime/critical-css-runtime.js');
        $config = array('sources' => $config, 'snapshot' => (bool) $snapshot, 'hold' => (bool) $hold, 'baseline' => (bool) $baseline, 'coverage' => $coverage);
        $loader = wp_get_inline_script_tag(str_replace('__UC_RUNTIME_CONFIG__', wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), $script),
            array('id' => 'ultracache-critical-runtime-loader', 'data-no-defer' => '1', 'data-no-optimize' => '1'));
        $html = self::tree_markup($html, (bool) array_filter($runtime, static fn($part) => !empty($part['tree'])));
        return preg_replace_callback('~<head\b[^>]*>~i', static fn($m) => $m[0] . $loader, $html, 1);
    }

    /** Match captured shadow parts in the native parser's actual host tree. */
    private static function shadow_source_markup($original, array $item, array $candidate, $async)
    {
        $identity = self::source_keys(array_merge($item, array('scope' => ''))); $choices = array(); $references = array();
        foreach ($candidate['shadow'] as $entry) {
            $keys = self::source_keys(array_merge($entry['source'], array('scope' => '')));
            $matches = false;
            foreach (array('url', 'id', 'content') as $key) { if ('' !== $identity[$key] && $identity[$key] === $keys[$key]) { $matches = true; break; } }
            if (!$matches) { continue; }
            $source = $item; $source['offset'] = 0; $source['scope'] = '';
            $source['runtimeAnchor'] = $entry['source']['index']; $source['capturedSource'] = $entry['source']['index'];
            $part = array_merge($entry['part'], array('source' => $item['index']));
            $fragment = array('parts' => array($part), 'eligible' => $entry['eligible'] ? array($item['index']) : array(), 'runtime' => $candidate['runtime'] ?? array(), 'report' => $candidate['report'] ?? array());
            $markup = self::rewrite($original, $fragment, array('items' => array($source)), false, $async, false, true);
            $choices[] = array('tree' => $entry['tree'], 'source' => $entry['source']['index'], 'markup' => $markup);
            // Parser-emitted resources still belong to ordinary cache asset lifetime tracking.
            foreach ($part['resources'] ?? array() as $url) { $references[$url] = true; }
        }
        if (!$choices) { return $original; }
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $script = '(function(){var state=document[Symbol.for("ultracache.critical.shadowRoots")],root=state.scopes.get(' . wp_json_encode($item['scope'], $flags) . '),used=state.usedSources.get(root);if(!used){used=new Set();state.usedSources.set(root,used);}var choices=' . wp_json_encode($choices, $flags) . ',choice=choices.find(function(entry){return !used.has(entry.source)&&state.matches(root,entry.tree);});if(choice)used.add(choice.source);document.write(choice?choice.markup:' . wp_json_encode($original, $flags) . ');})();';
        $markup = '';
        foreach ($references as $url => $_) { $markup .= '<meta name="ultracache-critical-resource" content="' . esc_url($url) . '">'; }
        return $markup . wp_get_inline_script_tag($script, array('data-uc-critical-emitter' => '1', 'data-no-defer' => '1', 'data-no-optimize' => '1')) . '<noscript>' . $original . '</noscript>';
    }

    private static function rewrite($html, $candidate, $inventory, $hold = false, $async = true, $snapshot = false, $source_only = false)
    {
        $changes = array(); $parts = array(); $first = true; $references = array();
        $coverage = self::coverage($candidate);
        $fallback_coverage = '(max-width:1024px)' === $coverage ? '(min-width:1025px)' : '(max-width:1024px)';
        foreach ($candidate['parts'] as $part) { $parts[$part['source']] = $part; }
        if (!$parts && empty($candidate['runtime']) && empty($candidate['shadow'])) { return $html; }
        // Bootstrap before the first stylesheet, so it never adds a parser wait
        // behind a blocking CSS request. Observe only the initial HTML parse.
        $script = <<<'JS'
(function(){
var hold=__UC_HOLD__,seen=new WeakSet(),seenTrees=new WeakSet(),trees=[];
function pair(f){
    if(seen.has(f))return;
    var c=f.getRootNode().querySelector('[data-uc-critical-part="'+f.getAttribute("data-uc-critical-owner")+'"]');
    if(!c)return;
    seen.add(f);
    var d=f.hasAttribute("data-uc-critical-full"),desktop=matchMedia(__UC_COVERAGE__);
    var original=c.getAttribute("data-uc-critical-media")||"all",update=null,disabled=f.disabled;
    if(d){
        update=function(){c.media=desktop.matches?original:"not all";if(hold&&f.sheet)f.sheet.disabled=desktop.matches?true:disabled;};desktop.addEventListener("change",update);update();
    }
    function restoreMedia(){var media=f.getAttribute("data-uc-critical-original-media");f.media=media===null?original:media;}
    function withhold(){if(f.sheet)f.sheet.disabled=true;}
    function ready(){
        if(hold&&d&&desktop.matches){withhold();restoreMedia();return;}
        if(update)desktop.removeEventListener("change",update);c.remove();if(d)restoreMedia();
    }
    f.addEventListener("load",ready,{once:true,capture:true});
    // Critical-only preview still runs authored load handlers. Withhold the
    // full sheet before and after those handlers, rather than deleting them or
    // allowing an authored media/disabled assignment to bypass this preview.
    if(hold&&d)f.addEventListener("load",function(){if(desktop.matches)withhold();},{once:true});
}
function watchTree(root){
    if(seenTrees.has(root))return;seenTrees.add(root);trees.push(root);
    observer.observe(root,{childList:true,subtree:true});root.addEventListener("load",loaded,true);scan(root);
}
function scan(n){
    if(n.nodeType===1&&n.hasAttribute("data-uc-critical-owner"))pair(n);
    var registered=document[Symbol.for("ultracache.critical.shadowRoots")],child=n.shadowRoot||(registered&&registered.get(n));if(child)watchTree(child);
    if(n.querySelectorAll){
        n.querySelectorAll("[data-uc-critical-owner]").forEach(pair);
        n.querySelectorAll("*").forEach(function(node){var child=node.shadowRoot||(registered&&registered.get(node));if(child)watchTree(child);});
    }
}
function loaded(e){if(e.target.hasAttribute&&e.target.hasAttribute("data-uc-critical-owner"))pair(e.target);}
function shadowCreated(event){if(event.detail&&event.detail.host)watchTree(event.detail);else scan(document);}
var observer=new MutationObserver(function(records){records.forEach(function(r){r.addedNodes.forEach(scan);});});
document.addEventListener("ultracache-critical-shadow",shadowCreated);
watchTree(document);
document.addEventListener("DOMContentLoaded",function(){scan(document);observer.disconnect();trees.forEach(function(root){root.removeEventListener("load",loaded,true);});document.removeEventListener("ultracache-critical-shadow",shadowCreated);},{once:true});
})();
JS;
        $loader = $source_only || (!$parts && empty($candidate['shadow'])) ? '' : wp_get_inline_script_tag(str_replace(array('__UC_HOLD__', '__UC_COVERAGE__'), array($hold ? 'true' : 'false', wp_json_encode($coverage)), $script), array('id' => 'ultracache-critical-css-loader', 'data-no-defer' => '1', 'data-no-optimize' => '1'));
        foreach ($inventory['items'] as $item) {
            $style = ''; $active_style = ''; $resource_links = '';
            $original = $item['raw'];
            // The inventory records a style's opening tag. Preserve its complete
            // raw-text element when adding source ownership metadata.
            if ('style' === $item['kind']) {
                $close = stripos($html, '</style', $item['offset'] + strlen($original));
                $end = false !== $close ? strpos($html, '>', $close) : false;
                if (false !== $end) { $original = substr($html, $item['offset'], $end + 1 - $item['offset']); }
            }
            if (!$source_only && !$snapshot && !empty($item['scope']) && !empty($candidate['shadow'])) {
                $markup = self::shadow_source_markup($original, $item, $candidate, $async);
                $changes[] = array($item['offset'], strlen($original), $loader . $markup); $loader = ''; continue;
            }
            if (isset($parts[$item['index']])) {
                foreach ((array) ($parts[$item['index']]['resources'] ?? array()) as $url) {
                    if (isset($references[$url])) { continue; } $references[$url] = true;
                    // All descendants stay visible to the ordinary HTML asset
                    // reference/TTL lifecycle. Preload only active async parts.
                    $resource_links .= $async && in_array($item['index'], $candidate['eligible'], true)
                        ? '<link rel="preload" as="style" media="' . esc_attr($coverage) . '" href="' . esc_url($url) . '">'
                        : '<meta name="ultracache-critical-resource" content="' . esc_url($url) . '">';
                }
                // Inert without JavaScript: the original full CSS (or its
                // noscript link) then owns the cascade, including anonymous layers.
                $media = $parts[$item['index']]['media'] ?? ($item['media'] ?? 'all');
                $open = '<style' . ($first ? ' id="ultracache-critical-css"' : '') . ' data-ultracache-critical-css="1" data-uc-critical-part="' . (int) $item['index'] . '" data-uc-critical-media="' . esc_attr($media) . '"';
                $body = '>' . $parts[$item['index']]['css'] . '</style>';
                $style = $open . ' media="not all"' . $body;
                $active_style = $open . ' media="' . esc_attr($media) . '"' . $body;
                $first = false;
            }
            $full = $original;
            if (isset($item['capturedSource'])) {
                $owner = new WP_HTML_Tag_Processor($full); $owner->next_tag(); $owner->set_attribute('data-uc-critical-captured-source', (string) $item['capturedSource']); $full = $owner->get_updated_html();
            }
            if (!empty($candidate['runtime'])) {
                $anchor = new WP_HTML_Tag_Processor($full); $anchor->next_tag(); $anchor->set_attribute('data-uc-critical-anchor', (string) ($item['runtimeAnchor'] ?? $item['index'])); $full = $anchor->get_updated_html();
            }
            if ('' !== $style) {
                $tag = new WP_HTML_Tag_Processor($full); $tag->next_tag();
                $tag->set_attribute('data-uc-critical-owner', (string) $item['index']);
                $full = $tag->get_updated_html();
            }
            if ($async && isset($parts[$item['index']]) && $item['eligible'] && in_array($item['index'], $candidate['eligible'], true)) {
                $tag = new WP_HTML_Tag_Processor($full); $tag->next_tag();
                $tag->set_attribute('data-uc-critical-full', '1');
                $tag->set_attribute('data-uc-critical-original-media', $item['media']);
                if ($snapshot && $hold && 'link' === $item['kind']) {
                    // The saved critical-only comparison still runs real CSSOM
                    // consumers. Preserve the authored link's native load/parser
                    // dependency; the load listeners withhold its full sheet
                    // before paint, without replacing the owner or its rule API.
                    $full = $tag->get_updated_html();
                    if (!empty($parts[$item['index']]['hasImports'])) {
                        $style = self::parser_markup($active_style, $style, $item['index'], $coverage);
                    }
                } elseif (!in_array(strtolower(trim($item['media'])), array('', 'all'), true)) {
                    // The browser evaluates the authored media list, including
                    // negation and media types. Do not concatenate a new query
                    // onto it or activate it as "all". Mobile/no-JS receive the
                    // original full stylesheet once, at its parser position.
                    $mobile = $tag->get_updated_html();
                    $tag->set_attribute('media', 'not all');
                    $full = self::parser_markup($active_style . $tag->get_updated_html(), $mobile, $item['index'], $coverage) . '<noscript>' . $original . '</noscript>';
                    $style = '';
                } else {
                    $tag->set_attribute('media', $fallback_coverage);
                    $fallback = new WP_HTML_Tag_Processor($original); $fallback->next_tag();
                    $fallback->set_attribute('media', $coverage);
                    $full = $tag->get_updated_html() . '<noscript>' . $fallback->get_updated_html() . '</noscript>';
                    if (!empty($parts[$item['index']]['hasImports'])) {
                        // Parser-created imported critical CSS blocks first paint
                        // until its native CSS dependencies have loaded.
                        $style = self::parser_markup($active_style, $style, $item['index'], $coverage);
                    }
                }
            }
            if ('' !== $loader || '' !== $style || $full !== $original) {
                $changes[] = array($item['offset'], strlen($original), $loader . $resource_links . $style . $full);
            }
            $loader = '';
        }
        $html = self::replace($html, $changes);
        if ($source_only) { return $html; }
        // Holding the static remainder is a preview of its delivery choice.
        // Runtime CSS is never deferred by that choice: its native producer
        // still loads the complete sheet in production. Preserve that handover
        // in previews instead of indefinitely disabling application-owned CSS.
        return !empty($candidate['runtime']) ? self::runtime_markup($html, $candidate['runtime'], $snapshot, false, false, $coverage) : self::tree_markup($html);
    }

    public static function apply($html, $url)
    {
        $settings = self::settings();
        if (class_exists('Ultra_Cache_Part_Delivery_Preview', false)) {
            $preview = Ultra_Cache_Part_Delivery_Preview::current();
            if (($preview['kind'] ?? '') === 'frontend'
                && remove_query_arg(Ultra_Cache_Part_Delivery_Preview::QUERY, $url) === $preview['url']) { $url = $preview['url']; }
        }
        if (empty($settings['criticalCssEnabled']) || untrailingslashit($url) !== untrailingslashit(home_url('/'))
            || false !== strpos($html, 'id="ultracache-critical-css"') || false !== strpos($html, 'id="ultracache-critical-css-loader"') || false !== strpos($html, 'id="ultracache-critical-runtime-loader"')) { return $html; }
        foreach (preg_split('/\R/', (string) ($settings['criticalCssExcludedUrls'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $pattern) {
            if ('' !== trim($pattern) && false !== stripos($url, trim($pattern))) { return $html; }
        }
        $candidate = self::materialize_imports(self::candidate());
        if (empty($candidate['parts']) && empty($candidate['runtime'])) { return $html; }
        $inventory = self::inventory($html);
        // This may run in a background worker or an authenticated Warm request.
        // Its new helpers belong to the captured document's CSP, not that request.
        $nonce = ''; $tags = new WP_HTML_Tag_Processor($html);
        while ($tags->next_tag('SCRIPT')) {
            $nonce = (string) $tags->get_attribute('nonce');
            if ('' !== $nonce) { break; }
        }
        $attributes = static function ($attributes) use ($nonce) { $attributes['nonce'] = $nonce; return $attributes; };
        if ('' !== $nonce) { add_filter('wp_inline_script_attributes', $attributes, PHP_INT_MAX); }
        try {
            $async = !empty($settings['criticalCssAsyncEnabled']);
            $bound = self::bind_candidate($candidate, $inventory);
            if (!$async) {
                // Full static stylesheets still own native blocking delivery.
                // Their extracted copies would remain inert until removal;
                // only captured runtime CSS needs preparation in this mode.
                $bound['parts'] = array();
                $bound['shadow'] = array();
            }
            $rewritten = self::rewrite($html, $bound, $inventory, false, $async);
            if (!empty($candidate['_comparisonId']) && (!empty($bound['parts']) || !empty($bound['runtime']))) {
                $marker = '<meta name="ultracache-critical-comparison" content="' . esc_attr($candidate['_comparisonId']) . '">';
                $rewritten = preg_replace_callback('~</head\s*>~i', static fn($match) => $marker . $match[0], $rewritten, 1);
            }
            return $rewritten;
        } finally {
            if ('' !== $nonce) { remove_filter('wp_inline_script_attributes', $attributes, PHP_INT_MAX); }
        }
    }
}
