<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Frontend_Assets_Trait
{
    /** Keep managed PICTURE sources aligned with later application image changes. */
    public function enqueue_media_picture_runtime()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) { return false; }
        if (empty($this->get_settings()['media_optimization_enabled'])) { return false; }
        return $this->ultracache_enqueue_frontend_js_helper('ultracache-media-picture-runtime', 'media-picture-runtime.js', array(), false);
    }

    /** Existing runtime bundle/lane owner also owns the post-load issuer helper. */
    public function enqueue_guest_cookie_delivery_runtime()
    {
        if (empty($this->get_settings()['independent_cookie_delivery_enabled'])) { return false; }
        // The same publisher-issued marker works with standalone static/PHP
        // delivery and proxies. Without that marker the helper makes no call.
        return $this->ultracache_enqueue_frontend_js_helper('ultracache-guest-cookie-delivery', 'guest-cookie-delivery.js', array(), false);
    }

    /**
     * Normalize a plugin-owned frontend JavaScript asset path.
     *
     * The staged reviewer-cleanup migration moves UltraCache runtime helpers from
     * raw inline script output into files under assets/js/ and loads them through
     * WordPress enqueue APIs. This helper keeps those handles/URLs centralized.
     *
     * @param string $relative_path Relative path below assets/js/.
     * @return string
     */
    protected function ultracache_normalize_frontend_js_asset_path($relative_path)
    {
        $relative_path = str_replace('\\', '/', (string) $relative_path);
        $relative_path = ltrim($relative_path, '/');
        $parts = array();

        foreach (explode('/', $relative_path) as $part) {
            $part = trim((string) $part);
            if ('' === $part || '.' === $part || '..' === $part) {
                continue;
            }
            $parts[] = sanitize_file_name($part);
        }

        return implode('/', $parts);
    }

    /**
     * Return the URL for a plugin-owned frontend JavaScript helper asset.
     *
     * @param string $relative_path Relative path below assets/js/.
     * @return string
     */
    protected function ultracache_frontend_js_asset_url($relative_path)
    {
        $relative_path = $this->ultracache_normalize_frontend_js_asset_path($relative_path);
        if ('' === $relative_path) {
            return '';
        }

        return ultracache_plugin_url('assets/js/' . $relative_path);
    }

    /**
     * Register a plugin-owned frontend JavaScript helper through WordPress APIs.
     *
     * @param string        $handle        Script handle.
     * @param string        $relative_path Relative path below assets/js/.
     * @param array<string> $dependencies  Script dependencies.
     * @param bool          $in_footer     Whether to load in the footer.
     * @return bool
     */
    protected function ultracache_register_frontend_js_helper($handle, $relative_path, $dependencies = array(), $in_footer = false)
    {
        $handle = sanitize_key((string) $handle);

        $runtime_module = method_exists($this, 'ultracache_get_frontend_runtime_module')
            ? $this->ultracache_get_frontend_runtime_module($handle)
            : array();
        if (!empty($runtime_module)) {
            /*
             * 3.12.05: runtime modules no longer register one network asset each.
             * Registration only reserves the module source for its lane bundle;
             * execution is requested separately by ultracache_enqueue_frontend_js_helper().
             */
            return method_exists($this, 'ultracache_include_frontend_runtime_module')
                ? !empty($this->ultracache_include_frontend_runtime_module($handle, false))
                : false;
        }

        $src = $this->ultracache_frontend_js_asset_url($relative_path);
        if ('' === $handle || '' === $src) {
            return false;
        }

        wp_register_script(
            $handle,
            $src,
            is_array($dependencies) ? array_values(array_filter(array_map('sanitize_key', $dependencies))) : array(),
            ULTRACACHE_VERSION,
            array('in_footer' => (bool) $in_footer)
        );

        return true;
    }

    /**
     * Request one plugin-owned frontend helper.
     *
     * 3.12.05 keeps feature/settings ownership at the existing call sites, but
     * runtime modules are collected into one generated asset per execution lane.
     * Their declared external dependencies are still enqueued through WordPress.
     */
    protected function ultracache_enqueue_frontend_js_helper($handle, $relative_path, $dependencies = array(), $in_footer = false)
    {
        $handle = sanitize_key((string) $handle);
        if ('ultracache-frontend-error-reporter' === $handle
            && !ultracache_debug_enabled($this->get_settings())) { return false; }
        $runtime_module = method_exists($this, 'ultracache_get_frontend_runtime_module')
            ? $this->ultracache_get_frontend_runtime_module($handle)
            : array();

        if (!empty($runtime_module)) {
            $runtime_module = $this->ultracache_request_frontend_runtime_module($handle);
            if (empty($runtime_module)) {
                return false;
            }
            foreach ((array) ($runtime_module['dependencies'] ?? array()) as $dependency) {
                $dependency = sanitize_key((string) $dependency);
                if ('' !== $dependency) {
                    wp_enqueue_script($dependency);
                }
            }
            return true;
        }

        if (!$this->ultracache_register_frontend_js_helper($handle, $relative_path, $dependencies, $in_footer)) {
            return false;
        }

        wp_enqueue_script($handle);
        return true;
    }

    /**
     * Attach sanitized configuration data to a runtime module or standalone helper.
     *
     * Runtime-module configs are held until the lane bundle is finalized so the
     * same globals remain available before the bundled module executes.
     */
    protected function ultracache_add_frontend_js_helper_data($handle, $global_name, array $data)
    {
        $handle = sanitize_key((string) $handle);
        $global_name = preg_replace('/[^A-Za-z0-9_$]/', '', (string) $global_name);

        $runtime_module = method_exists($this, 'ultracache_get_frontend_runtime_module')
            ? $this->ultracache_get_frontend_runtime_module($handle)
            : array();
        if (!empty($runtime_module)) {
            return $this->ultracache_store_frontend_runtime_module_config($handle, $global_name, $data);
        }

        if ('' === $handle || '' === $global_name || !wp_script_is($handle, 'registered')) {
            return false;
        }

        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (!is_string($json) || '' === $json) {
            return false;
        }

        wp_add_inline_script($handle, 'window.' . $global_name . ' = ' . $json . ';', 'before');
        return true;
    }

    /** Store WordPress script metadata on the eventual lane bundle. */
    protected function ultracache_add_frontend_js_helper_script_data($handle, $key, $value)
    {
        $handle = sanitize_key((string) $handle);
        $runtime_module = method_exists($this, 'ultracache_get_frontend_runtime_module')
            ? $this->ultracache_get_frontend_runtime_module($handle)
            : array();
        if (!empty($runtime_module)) {
            return $this->ultracache_store_frontend_runtime_module_script_data($handle, $key, $value);
        }
        return function_exists('wp_script_add_data') && wp_script_is($handle, 'registered')
            ? (bool) wp_script_add_data($handle, (string) $key, $value)
            : false;
    }

    /**
     * Reserve one lane handle in the WordPress queue at first-module time.
     *
     * The source is intentionally empty until the final module-set is known.
     * Finalization mutates only this UltraCache-owned registration with the
     * content-addressed generated URL, preserving parser/defer queue position.
     */
    private function ultracache_ensure_frontend_runtime_bundle_placeholder($lane)
    {
        $bundle = $this->ultracache_get_frontend_runtime_bundle_by_lane($lane);
        $handle = sanitize_key((string) ($bundle['handle'] ?? ''));
        if ('' === $handle || !function_exists('wp_register_script') || !function_exists('wp_enqueue_script')) {
            return false;
        }
        if (!wp_script_is($handle, 'registered')) {
            wp_register_script($handle, '', array(), ULTRACACHE_VERSION, array('in_footer' => false));
        }
        if (!wp_script_is($handle, 'enqueued')) {
            wp_enqueue_script($handle);
        }
        return true;
    }

    /** Return the generated runtime-bundle directory. */
    private function ultracache_frontend_runtime_bundle_dir()
    {
        return function_exists('ultracache_uploads_storage_dir')
            ? trailingslashit(ultracache_uploads_storage_dir('ultracache/js-bundles'))
            : '';
    }

    /** Return the public URL for one generated runtime-bundle file. */
    private function ultracache_frontend_runtime_bundle_url($filename)
    {
        return function_exists('ultracache_uploads_storage_url')
            ? ultracache_uploads_storage_url('ultracache/js-bundles/' . sanitize_file_name((string) $filename))
            : '';
    }

    /** Build the shared activation runtime embedded in every generated lane bundle. */
    private function ultracache_frontend_runtime_bundle_prelude()
    {
        return <<<'JS'
(function(window,document){
'use strict';
var factories=window.__ultracacheRuntimeModuleFactories=window.__ultracacheRuntimeModuleFactories||Object.create(null);
var executed=window.__ultracacheRuntimeModuleExecuted=window.__ultracacheRuntimeModuleExecuted||Object.create(null);
var queue=window.__ultracacheRuntimeModuleActivationQueue=window.__ultracacheRuntimeModuleActivationQueue||[];
var states=window.__ultracacheRuntimeModuleState=window.__ultracacheRuntimeModuleState||Object.create(null);
var prerequisites=window.__ultracacheRuntimeModulePrerequisites=window.__ultracacheRuntimeModulePrerequisites||Object.create(null);
if(typeof window.__ultracacheActivateRuntimeModule!=='function'){
window.__ultracacheActivateRuntimeModule=function(id,retryFailed){
id=String(id||'');
if(!id){return false;}
if(executed[id]){return true;}
var state=states[id];
if(state&&(state.phase==='running'||(state.phase==='failed'&&retryFailed!==true))){return false;}
var factory=factories[id];
if(typeof factory!=='function'){
if(queue.indexOf(id)===-1){queue.push(id);}
return false;
}
state=states[id]={phase:'running',attempts:state?state.attempts+1:1,error:''};
var required=prerequisites[id]||[];
for(var i=0;i<required.length;i++){
if(!window.__ultracacheActivateRuntimeModule(required[i],retryFailed)){
state.phase='waiting';
if(queue.indexOf(id)===-1){queue.push(id);}
return false;
}
}
try{factory();}catch(error){state.phase='failed';state.error=String(error&&error.message||error);window.setTimeout(function(){throw error;},0);return false;}
state.phase='completed';
executed[id]=1;
return true;
};
}
JS;
    }

    /** Build the activation footer for one generated lane bundle. */
    private function ultracache_frontend_runtime_bundle_postlude()
    {
        return <<<'JS'
if(typeof autoModules!=='undefined'&&Array.isArray(autoModules)){autoModules.forEach(function(id){if(id){window.__ultracacheActivateRuntimeModule(id);}});}
var current=document.currentScript;
var raw=current&&typeof current.getAttribute==='function'?String(current.getAttribute('data-ultracache-modules')||''):'';
if(raw){raw.split(',').forEach(function(id){if(id){window.__ultracacheActivateRuntimeModule(id);}});}
if(queue.length){var pending=queue.slice();queue.length=0;pending.forEach(function(id){window.__ultracacheActivateRuntimeModule(id);});}
}(window,document));
JS;
    }

    /**
     * Build/reuse one content-addressed bundle containing only current-request modules.
     *
     * @param string   $lane       native|defer|delay.
     * @param string[] $module_ids Included factory ids.
     * @param array|null $activation_module_ids Explicit activations when earlier packets already supply factories.
     * @return array{path?:string,url?:string,hash?:string,filename?:string}
     */
    private function ultracache_build_frontend_runtime_bundle_asset($lane, array $module_ids, $activation_module_ids = null)
    {
        $lane = strtolower(trim((string) $lane));
        $module_ids = array_values(array_unique(array_filter(array_map('sanitize_key', $module_ids))));
        sort($module_ids, SORT_STRING);
        if (!in_array($lane, array('native', 'defer', 'delay'), true) || (empty($module_ids) && null === $activation_module_ids)) {
            return array();
        }

        $dir = $this->ultracache_frontend_runtime_bundle_dir();
        $definitions = $this->ultracache_frontend_runtime_module_definitions();
        $activation_module_ids = null === $activation_module_ids
            ? array_values(array_intersect($module_ids, $this->ultracache_get_frontend_runtime_auto_module_ids($lane)))
            : array_values(array_unique(array_filter(array_map('sanitize_key', (array) $activation_module_ids))));
        sort($activation_module_ids, SORT_STRING);
        foreach ($activation_module_ids as $module_id) {
            if (empty($definitions[$module_id]) || $lane !== (string) ($definitions[$module_id]['lane'] ?? '')) { return array(); }
        }

        // Prebuilt assets need no Node/minifier on the WordPress server. A stale,
        // missing or damaged build falls back to the maintained source below.
        $min_dir = defined('ULTRACACHE_PATH') ? trailingslashit(ULTRACACHE_PATH) . 'assets/js/min/' : '';
        $manifest = '' !== $min_dir && is_readable($min_dir . 'manifest.json') && function_exists('ultracache_guarded_asset_file_get_contents')
            ? json_decode((string) ultracache_guarded_asset_file_get_contents($min_dir . 'manifest.json', 'json', 'runtime_bundle_manifest', true), true)
            : array();
        $payload = $this->ultracache_frontend_runtime_bundle_prelude();
        foreach ($module_ids as $module_id) {
            if (empty($definitions[$module_id]) || $lane !== (string) ($definitions[$module_id]['lane'] ?? '')) {
                return array();
            }
            $asset = sanitize_file_name((string) ($definitions[$module_id]['asset'] ?? ''));
            if ('' === $asset || !defined('ULTRACACHE_PATH')) {
                return array();
            }
            $source_path = trailingslashit(ULTRACACHE_PATH) . 'assets/js/' . $asset;
            $source = function_exists('ultracache_guarded_asset_file_get_contents')
                ? ultracache_guarded_asset_file_get_contents($source_path, 'js', 'runtime_bundle_source_' . $lane, true)
                : false;
            if (!is_string($source) || '' === trim($source)) {
                return array();
            }
            $source = str_replace("\r\n", "\n", $source);
            $entry = isset($manifest['version']) && 1 === $manifest['version'] && isset($manifest['assets'][$asset])
                ? $manifest['assets'][$asset] : array();
            if (isset($entry['source'], $entry['minified']) && hash('sha256', $source) === $entry['source']) {
                $compact = ultracache_guarded_asset_file_get_contents($min_dir . $asset, 'js', 'runtime_bundle_compact_' . $lane, true);
                $compact = is_string($compact) ? str_replace("\r\n", "\n", $compact) : '';
                if ('' !== $compact && hash('sha256', $compact) === $entry['minified']) {
                    $source = $compact;
                }
            }
            if (function_exists('ultracache_strip_source_mapping_url_comments')) {
                $source = ultracache_strip_source_mapping_url_comments($source);
            }
            $payload .= "\n/* UltraCache runtime module: " . $module_id . " */\n";
            $payload .= 'prerequisites[' . wp_json_encode($module_id) . ']=' . wp_json_encode(array_values((array) ($definitions[$module_id]['runtime_dependencies'] ?? array()))) . ";\n";
            $payload .= 'factories[' . wp_json_encode($module_id) . "]=function(){\n" . $source . "\n};\n";
        }
        $payload .= "\nvar autoModules=" . wp_json_encode($activation_module_ids) . ";\n";
        $payload .= $this->ultracache_frontend_runtime_bundle_postlude();
        if ("\n" !== substr($payload, -1)) {
            $payload .= "\n";
        }

        // Address the actual delivered code and activation set, so rebuilt or
        // fallback sources cannot reuse an older bundle under the same version.
        $fingerprint = 'runtime-bundle-v2|' . (defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : '') . '|' . $lane . '|' . $payload;
        $hash = substr(hash('sha256', $fingerprint), 0, 24);
        $filename = 'runtime-' . $lane . '-' . $hash . '.js';
        $url = $this->ultracache_frontend_runtime_bundle_url($filename);
        if ('' === $dir || '' === $url) {
            return array();
        }
        $file = $dir . $filename;
        $existing = is_file($file) ? ultracache_guarded_asset_file_get_contents($file, 'js', 'runtime_bundle_verify_' . $lane, true) : false;
        if (is_string($existing) && hash_equals(hash('sha256', $payload), hash('sha256', $existing))) {
            return array('path' => $file, 'url' => $url, 'hash' => $hash, 'filename' => $filename, 'modules' => $module_ids);
        }

        if (!is_dir($dir) && function_exists('wp_mkdir_p')) {
            wp_mkdir_p($dir);
        }
        if (!is_dir($dir)) {
            return array();
        }
        $index = $dir . 'index.php';
        if (!is_file($index) && function_exists('ultracache_safe_file_put_contents')) {
            ultracache_safe_file_put_contents($index, "<?php\n// Silence is golden.\n", 0, 'runtime_js_bundle_index');
        }
        if (!function_exists('ultracache_safe_publish_asset')
            || !ultracache_safe_publish_asset($file, $payload, 'runtime_js_bundle_asset')) {
            return array();
        }
        return array('path' => $file, 'url' => $url, 'hash' => $hash, 'filename' => $filename, 'modules' => $module_ids);
    }

    /** Read the factory/activation inventory from an actual plugin-generated asset. */
    private function ultracache_frontend_runtime_asset_inventory($source_url, $lane, $document_url = null)
    {
        $parts = wp_parse_url((string) $source_url);
        $filename = basename((string) ($parts['path'] ?? ''));
        if (!preg_match('/^runtime-' . preg_quote($lane, '/') . '-([a-f0-9]{24})\.js$/D', $filename, $match)) { return array(); }
        $base_url = preg_split('/[?#]/', (string) $source_url, 2)[0];
        if (str_starts_with($base_url, '/') && !str_starts_with($base_url, '//')) {
            if (false === $document_url) { return array(); }
            $base_url = WP_Http::make_absolute_url($base_url, $document_url ?: home_url('/'));
        }
        if ($base_url !== $this->ultracache_frontend_runtime_bundle_url($filename)) { return array(); }
        $source = ultracache_guarded_asset_file_get_contents($this->ultracache_frontend_runtime_bundle_dir() . $filename, 'js', 'runtime_bundle_inventory', true);
        if (!is_string($source) || !hash_equals($match[1], substr(hash('sha256', 'runtime-bundle-v2|' . ULTRACACHE_VERSION . '|' . $lane . '|' . $source), 0, 24))) { return array(); }
        // This is the compiler's own envelope, not an interpretation of authored JavaScript.
        if (!str_starts_with($source, $this->ultracache_frontend_runtime_bundle_prelude())
            || !str_ends_with($source, $this->ultracache_frontend_runtime_bundle_postlude() . "\n")) { return array(); }
        preg_match_all('~\n/\* UltraCache runtime module: ([a-z0-9_-]+) \*/\n~', $source, $factories);
        $activation_start = strrpos($source, "\nvar autoModules=");
        if (false === $activation_start || !preg_match('/\A\nvar autoModules=(\[[^\n]*\]);\n/', substr($source, $activation_start), $activation)) { return array(); }
        $modules = array_values(array_unique($factories[1]));
        $auto = json_decode($activation[1], true);
        if (!is_array($auto)) { return array(); }
        $definitions = $this->ultracache_frontend_runtime_module_definitions();
        foreach (array_merge($modules, $auto) as $module_id) {
            if (!is_string($module_id) || empty($definitions[$module_id]) || $lane !== $definitions[$module_id]['lane']) { return array(); }
        }
        return array('modules' => $modules, 'auto' => $auto);
    }

    /**
     * Keep each packet's activation/config position, without retransmitting factories
     * already supplied by an earlier ordered packet. The original render and workers
     * are independent; only their final document has the actual execution order.
     */
    private function ultracache_compact_composed_runtime_bundles($html, $document_url = '')
    {
        if (!is_string($html) || false === strpos($html, 'data-ultracache-runtime-bundle') || !class_exists('WP_HTML_Tag_Processor')) { return $html; }
        if (!function_exists('ultracache_scan_raw_html_tags')) { require_once __DIR__ . '/../core/html-tag-scanner-functions.php'; }
        $document_url = $document_url ?: home_url('/');
        $relative_base = $document_url; $base_seen = false;
        $document_origin = WP_Http::make_absolute_url('/', $document_url);
        $blocking = array(); $deferred = array(); $inventories = array(); $edits = array();
        foreach (ultracache_scan_raw_html_tags($html, array('script', 'base')) as $token) {
            if ($token['closing']) { continue; }
            if ('base' === $token['name']) {
                $base = new WP_HTML_Tag_Processor($token['raw']);
                if (!$base_seen && $base->next_tag('BASE') && null !== $base->get_attribute('href')) {
                    $base_seen = true;
                    $base_url = WP_Http::make_absolute_url((string) $base->get_attribute('href'), $document_url);
                    // A foreign base may be accepted or rejected by native CSP.
                    // Neither outcome authorizes assuming a root-relative asset
                    // came from our storage origin. Absolute assets stay eligible.
                    if (WP_Http::make_absolute_url('/', $base_url) !== $document_origin) { $relative_base = false; }
                }
                continue;
            }
            // The native parser needs a complete SCRIPT raw-text element before
            // exposing its opening tag. The sentinel closer is never published.
            $processor = new WP_HTML_Tag_Processor($token['raw'] . '</script>');
            if (!$processor->next_tag('SCRIPT')) { continue; }
            $lane = $processor->get_attribute('data-ultracache-runtime-bundle');
            $src = $processor->get_attribute('src');
            $type = strtolower(trim((string) $processor->get_attribute('type')));
            if (!in_array($lane, array('native', 'defer'), true) || !is_string($src) || '' === $src
                || !in_array($type, array('', 'text/javascript', 'application/javascript'), true)
                || null !== $processor->get_attribute('async') || null !== $processor->get_attribute('nomodule')
                || null !== $processor->get_attribute('integrity')) { continue; }
            $is_deferred = null !== $processor->get_attribute('defer');
            $inventory_key = $lane . '|' . wp_json_encode($relative_base) . '|' . $src;
            if (!array_key_exists($inventory_key, $inventories)) { $inventories[$inventory_key] = $this->ultracache_frontend_runtime_asset_inventory($src, $lane, $relative_base); }
            $inventory = $inventories[$inventory_key];
            if (!$inventory) { continue; }
            // Deferred packets cannot supply factories to a parser-blocking script.
            // CSP/CORS or referrer-dependent delivery may accept the later
            // packet while rejecting an earlier one. Preserve these boundaries.
            $context = wp_json_encode(array(
                'nonce' => $processor->get_attribute('nonce'),
                'crossorigin' => $processor->get_attribute('crossorigin'),
                'referrerpolicy' => $processor->get_attribute('referrerpolicy'),
            ));
            $available = $blocking[$context] ?? array();
            if ($is_deferred) { $available += $deferred[$context] ?? array(); }
            $remaining = array_values(array_diff($inventory['modules'], array_keys($available)));
            if (count($remaining) < count($inventory['modules'])) {
                $asset = $this->ultracache_build_frontend_runtime_bundle_asset($lane, $remaining, $inventory['auto']);
                if (!empty($asset['url'])) {
                    $parts = wp_parse_url($src);
                    $url = $asset['url'];
                    if (!isset($parts['scheme']) && !isset($parts['host']) && str_starts_with($src, '/')) {
                        $url = (string) wp_parse_url($url, PHP_URL_PATH);
                    }
                    $url .= (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
                    $processor->set_attribute('src', $url);
                    $edits[] = array('offset' => $token['offset'], 'length' => strlen($token['raw']), 'html' => substr($processor->get_updated_html(), 0, -strlen('</script>')));
                }
            }
            foreach ($inventory['modules'] as $module_id) {
                if ($is_deferred) { $deferred[$context][$module_id] = true; } else { $blocking[$context][$module_id] = true; }
            }
        }
        foreach (array_reverse($edits) as $edit) { $html = substr_replace($html, $edit['html'], $edit['offset'], $edit['length']); }
        return $html;
    }

    /** Queue one dependency-bound module activation after its declared dependency. */
    private function ultracache_schedule_frontend_runtime_dependency_activation($module_id, array $module)
    {
        $dependencies = array_values(array_filter(array_map('sanitize_key', (array) ($module['dependencies'] ?? array()))));
        if (empty($dependencies)) {
            return;
        }
        $dependency = (string) end($dependencies);
        if ('' === $dependency || !function_exists('wp_add_inline_script')) {
            return;
        }
        wp_enqueue_script($dependency);
        $code = '(function(w){var i=' . wp_json_encode((string) $module_id) . ';if(typeof w.__ultracacheActivateRuntimeModule==="function"){w.__ultracacheActivateRuntimeModule(i);}else{var q=w.__ultracacheRuntimeModuleActivationQueue=w.__ultracacheRuntimeModuleActivationQueue||[];if(q.indexOf(i)===-1){q.push(i);}}})(window);';
        wp_add_inline_script($dependency, $code, 'after');
    }

    /** Apply all stored module configs/metadata to one finalized bundle handle. */
    private function ultracache_apply_frontend_runtime_bundle_data($lane, $bundle_handle, array $module_ids)
    {
        $definitions = $this->ultracache_frontend_runtime_module_definitions();
        foreach ($module_ids as $module_id) {
            foreach ((array) ($this->ultracache_frontend_runtime_module_configs[$module_id] ?? array()) as $config) {
                $global_name = preg_replace('/[^A-Za-z0-9_$]/', '', (string) ($config['global'] ?? ''));
                $json = wp_json_encode((array) ($config['data'] ?? array()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                if ('' !== $global_name && is_string($json) && '' !== $json) {
                    wp_add_inline_script($bundle_handle, 'window.' . $global_name . ' = ' . $json . ';', 'before');
                }
            }
            foreach ((array) ($this->ultracache_frontend_runtime_module_script_data[$module_id] ?? array()) as $key => $value) {
                if ('strategy' === (string) $key) {
                    continue; // Lane strategy is owned by the bundle definition.
                }
                if (function_exists('wp_script_add_data')) {
                    wp_script_add_data($bundle_handle, (string) $key, $value);
                }
            }
            if (!empty($this->ultracache_frontend_runtime_requested_modules[$module_id]) && !empty($definitions[$module_id]['dependencies'])) {
                $this->ultracache_schedule_frontend_runtime_dependency_activation($module_id, $definitions[$module_id]);
            }
        }
    }

    /**
     * Persist finalized module metadata on the actual WordPress bundle registration.
     *
     * Generated bundles self-activate from their compile-time requested module set.
     * The external-tag module list remains useful for diagnostics and as a compatibility
     * fallback, but it is no longer the execution authority.
     */
    private function ultracache_store_frontend_runtime_bundle_activation_metadata($lane, $bundle_handle)
    {
        $lane = strtolower(trim((string) $lane));
        $bundle_handle = sanitize_key((string) $bundle_handle);
        $modules = $this->ultracache_get_frontend_runtime_auto_module_ids($lane);

        if ('' === $bundle_handle || !function_exists('wp_scripts')) {
            return $modules;
        }

        $wp_scripts = wp_scripts();
        if (!is_object($wp_scripts) || empty($wp_scripts->registered[$bundle_handle]) || !is_object($wp_scripts->registered[$bundle_handle])) {
            return $modules;
        }

        if (!isset($wp_scripts->registered[$bundle_handle]->extra) || !is_array($wp_scripts->registered[$bundle_handle]->extra)) {
            $wp_scripts->registered[$bundle_handle]->extra = array();
        }
        $wp_scripts->registered[$bundle_handle]->extra['ultracache_runtime_lane'] = $lane;
        $wp_scripts->registered[$bundle_handle]->extra['ultracache_runtime_modules'] = $modules;

        return $modules;
    }

    /** Fallback to the pre-3.12.05 standalone module delivery if bundle generation fails. */
    private function ultracache_enqueue_frontend_runtime_lane_fallback($lane, array $module_ids)
    {
        $bundle = $this->ultracache_get_frontend_runtime_bundle_by_lane($lane);
        $bundle_handle = sanitize_key((string) ($bundle['handle'] ?? ''));
        $fallback_handles = array();
        $definitions = $this->ultracache_frontend_runtime_module_definitions();
        foreach ($module_ids as $module_id) {
            if (empty($this->ultracache_frontend_runtime_requested_modules[$module_id]) || empty($definitions[$module_id])) {
                continue;
            }
            $module = $definitions[$module_id];
            $handle = (string) ($module['handle'] ?? '');
            $src = $this->ultracache_frontend_js_asset_url((string) ($module['asset'] ?? ''));
            if ('' === $handle || '' === $src) {
                continue;
            }
            wp_register_script($handle, $src, (array) ($module['dependencies'] ?? array()), ULTRACACHE_VERSION, array('in_footer' => !empty($module['in_footer'])));
            foreach ((array) ($this->ultracache_frontend_runtime_module_configs[$module_id] ?? array()) as $config) {
                $global_name = preg_replace('/[^A-Za-z0-9_$]/', '', (string) ($config['global'] ?? ''));
                $json = wp_json_encode((array) ($config['data'] ?? array()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                if ('' !== $global_name && is_string($json) && '' !== $json) {
                    wp_add_inline_script($handle, 'window.' . $global_name . ' = ' . $json . ';', 'before');
                }
            }
            foreach ((array) ($this->ultracache_frontend_runtime_module_script_data[$module_id] ?? array()) as $key => $value) {
                if (function_exists('wp_script_add_data')) {
                    wp_script_add_data($handle, (string) $key, $value);
                }
            }
            if ('defer' === $lane && function_exists('wp_script_add_data')) {
                $this->ultracache_add_frontend_js_helper_script_data($handle, 'strategy', 'defer');
            }
            wp_enqueue_script($handle);
            $fallback_handles[] = $handle;
        }
        // Keep the original queue anchor. WordPress resolves these dependencies
        // at its reserved position, before scripts enqueued after early capture.
        // Dequeuing and re-appending standalone helpers would install capture late.
        $scripts = function_exists('wp_scripts') ? wp_scripts() : null;
        if ('' !== $bundle_handle && is_object($scripts) && isset($scripts->registered[$bundle_handle])) {
            $scripts->registered[$bundle_handle]->src = false;
            $scripts->registered[$bundle_handle]->deps = array_values(array_unique(array_merge(
                $this->ultracache_frontend_runtime_bundle_dependencies($lane),
                $fallback_handles
            )));
        }
    }

    /** Return already-finalized predecessor bundle handles for strict lane order. */
    private function ultracache_frontend_runtime_bundle_dependencies($lane)
    {
        $lane = strtolower(trim((string) $lane));
        if ('defer' === $lane && !empty($this->ultracache_frontend_runtime_bundle_assets['native']['handle'])) {
            return array((string) $this->ultracache_frontend_runtime_bundle_assets['native']['handle']);
        }
        if ('delay' === $lane) {
            if (!empty($this->ultracache_frontend_runtime_bundle_assets['defer']['handle'])) {
                return array((string) $this->ultracache_frontend_runtime_bundle_assets['defer']['handle']);
            }
            if (!empty($this->ultracache_frontend_runtime_bundle_assets['native']['handle'])) {
                return array((string) $this->ultracache_frontend_runtime_bundle_assets['native']['handle']);
            }
        }
        return array();
    }

    /**
     * Finalize at most one generated network asset per NATIVE / DEFER / DELAY lane.
     *
     * This runs after feature enqueue callbacks have declared their modules, so
     * no inactive helper source is copied into the current request bundle.
     */
    public function ultracache_finalize_frontend_runtime_bundles()
    {
        // Each feature decides whether to request its modules. An authenticated
        // admin worker can compile a captured anonymous page; suppressing its
        // packets would leave transformed public markup without its runtimes.
        // Ordinary dashboard requests still never publish frontend packets.
        if (is_admin() && empty($GLOBALS['ultracache_anonymous_public_cache_transform'])) {
            return;
        }
        foreach (array('native', 'defer', 'delay') as $lane) {
            $module_ids = $this->ultracache_get_frontend_runtime_included_module_ids($lane);
            if (empty($module_ids)) {
                continue;
            }
            $bundle = $this->ultracache_get_frontend_runtime_bundle_by_lane($lane);
            $asset = $this->ultracache_build_frontend_runtime_bundle_asset($lane, $module_ids);
            if (empty($bundle['handle']) || empty($asset['url'])) {
                $this->ultracache_enqueue_frontend_runtime_lane_fallback($lane, $module_ids);
                continue;
            }
            $bundle_handle = sanitize_key((string) $bundle['handle']);
            $this->ultracache_ensure_frontend_runtime_bundle_placeholder($lane);
            $wp_scripts = function_exists('wp_scripts') ? wp_scripts() : null;
            if (is_object($wp_scripts) && !empty($wp_scripts->registered[$bundle_handle]) && is_object($wp_scripts->registered[$bundle_handle])) {
                $wp_scripts->registered[$bundle_handle]->src = (string) $asset['url'];
                $wp_scripts->registered[$bundle_handle]->ver = ULTRACACHE_VERSION;
                $wp_scripts->registered[$bundle_handle]->deps = $this->ultracache_frontend_runtime_bundle_dependencies($lane);
            } else {
                wp_register_script(
                    $bundle_handle,
                    (string) $asset['url'],
                    $this->ultracache_frontend_runtime_bundle_dependencies($lane),
                    ULTRACACHE_VERSION,
                    array('in_footer' => false)
                );
                wp_enqueue_script($bundle_handle);
            }
            if ('defer' === $lane && function_exists('wp_script_add_data')) {
                wp_script_add_data($bundle_handle, 'strategy', 'defer');
            }
            $activation_modules = $this->ultracache_store_frontend_runtime_bundle_activation_metadata($lane, $bundle_handle);
            $this->ultracache_apply_frontend_runtime_bundle_data($lane, $bundle_handle, $module_ids);
            wp_enqueue_script($bundle_handle);
            $asset['handle'] = $bundle_handle;
            $asset['modules'] = $module_ids;
            $asset['activationModules'] = $activation_modules;
            $this->ultracache_frontend_runtime_bundle_assets[$lane] = $asset;
        }
    }

    /** Ensure a required dependency-free module is delivered even without wp_head/footer. */
    private function ultracache_ensure_frontend_runtime_module_in_html($html, $handle, &$delivered = null)
    {
        $delivered = false;
        $module = $this->ultracache_get_frontend_runtime_module($handle);
        if (empty($module['id']) || !empty($module['dependencies']) || !empty($module['runtime_dependencies'])) { return $html; }
        $id = $module['id']; $lane = $module['lane'];
        $standalone = $this->ultracache_frontend_js_asset_url($module['asset']);
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('SCRIPT')) {
            $src = $processor->get_attribute('src');
            if (!is_string($src) || !in_array($processor->get_attribute('type'), array(null, '', 'text/javascript', 'application/javascript'), true)) { continue; }
            if (preg_split('/[?#]/', $src, 2)[0] === $standalone) { $delivered = true; return $html; }
            if ($processor->get_attribute('data-ultracache-runtime-bundle') !== $lane) { continue; }
            $inventory = $this->ultracache_frontend_runtime_asset_inventory($src, $lane);
            if (in_array($id, $inventory['auto'] ?? array(), true)) { $delivered = true; return $html; }
        }
        // Reuse the registry's compiler and declared lane, not another loader.
        $asset = $this->ultracache_build_frontend_runtime_bundle_asset($lane, array($id), array($id));
        $attributes = array('src' => $asset['url'] ?? $standalone,
            'data-ultracache-runtime-activation' => $id);
        if (empty($attributes['src'])) { return $html; }
        if ('defer' === $lane) { $attributes['defer'] = true; }
        if (!empty($asset['url'])) {
            $attributes['data-ultracache-runtime-bundle'] = $lane;
            $attributes['data-ultracache-modules'] = $id;
        }
        $markup = wp_get_script_tag($attributes);
        $delivered = true;
        $position = strripos($html, '</body>');
        return false === $position ? $html . $markup : substr_replace($html, $markup, $position, 0);
    }

    /**
     * Activate an included factory, or load the module's standalone source when
     * first needed after the lane bundle has already been printed.
     */
    protected function ultracache_render_frontend_runtime_module_activation($handle)
    {
        $module = $this->ultracache_get_frontend_runtime_module($handle);
        if (empty($module['id'])) {
            return '';
        }
        $module_id = (string) $module['id'];
        $lane = (string) ($module['lane'] ?? 'native');
        if (in_array($module_id, (array) ($this->ultracache_frontend_runtime_bundle_assets[$lane]['modules'] ?? array()), true)) {
            $code = '(function(w){var i=' . wp_json_encode($module_id) . ';if(typeof w.__ultracacheActivateRuntimeModule==="function"){w.__ultracacheActivateRuntimeModule(i);}else{var q=w.__ultracacheRuntimeModuleActivationQueue=w.__ultracacheRuntimeModuleActivationQueue||[];if(q.indexOf(i)===-1){q.push(i);}}})(window);';
            if (function_exists('wp_get_inline_script_tag')) {
                return wp_get_inline_script_tag($code, array('data-ultracache-runtime-activation' => $module_id));
            }
            return '<script data-ultracache-runtime-activation="' . esc_attr($module_id) . '">' . $code . '</script>';
        }

        $src = $this->ultracache_frontend_js_asset_url((string) ($module['asset'] ?? ''));
        if ('' === $src) {
            return '';
        }
        if (function_exists('wp_get_script_tag')) {
            return wp_get_script_tag(array('src' => $src, 'data-ultracache-runtime-activation' => $module_id));
        }
        return '<script src="' . esc_url($src) . '" data-ultracache-runtime-activation="' . esc_attr($module_id) . '"></script>';
    }



    /**
     * Enqueue the external async CSS activation runtime when this request can emit
     * UltraCache-managed non-blocking stylesheet links.
     *
     * @return void
     */
    public function enqueue_async_css_runtime_helper()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }

        $settings = $this->get_settings();
        $runtime_required = !empty($settings['async_css'])
            || !empty($settings['async_external_css'])
            || !empty($settings['aggressive_async_css'])
            || !empty($settings['font_mix_css_bundle_async'])
            || !empty($settings['delay_icon_fonts'])
            || !empty($settings['async_css_include_list']);

        $handle = 'ultracache-async-css-runtime';

        if (!$runtime_required) {
            // Auto mode loads its existing helper only after a real final-HTML
            // match. Reserving a factory here already adds a network runtime.
            return;
        }

        $this->ultracache_enqueue_frontend_js_helper('ultracache-stylesheet-load-state', 'stylesheet-load-state.js', array(), false);
        $this->ultracache_enqueue_frontend_js_helper($handle, 'async-css-runtime.js', array(), false);
        // Both modules start independently. Reporter failure is not a CSS dependency.
        try {
            $reporter = 'ultracache-frontend-error-reporter';
            if ($this->ultracache_enqueue_frontend_js_helper($reporter, 'frontend-error-reporter.js', array(), false)) {
                $this->ultracache_add_frontend_js_helper_data($reporter, 'ultracacheFrontendErrorReporterConfig', Ultra_Cache_Frontend_Error_Reporter::config());
            }
        } catch (Throwable $error) { $this->ultracache_record_css_reporter_preparation_failure('enqueue', $error); }
    }

    protected function ultracache_record_css_reporter_preparation_failure($stage, Throwable $error)
    {
        try {
            $saved = Ultra_Cache_Error_History::record('frontend_css', 'reporter_prepare_failed', $error->getMessage(),
                array('stage'=>'reporter-' . $stage, 'source_kind'=>'server-reported', 'source_identity'=>'frontend-error-reporter'));
            if (!$saved) { error_log('UltraCache CSS reporter preparation failed: ' . $error->getMessage()); }
        } catch (Throwable $logging_error) {
            // A failing diagnostic channel cannot replace the selected CSS output.
            try { error_log('UltraCache CSS reporter preparation failed: ' . $error->getMessage()); } catch (Throwable $ignored) {}
        }
    }

    /** Report-only transport for an actual final-HTML async match after head output. */
    protected function ultracache_render_late_frontend_error_reporter()
    {
        if (!ultracache_debug_enabled($this->get_settings())) { return ''; }
        if ($this->ultracache_is_frontend_runtime_module_requested('ultracache-frontend-error-reporter')) {
            return '';
        }
        $json = wp_json_encode(Ultra_Cache_Frontend_Error_Reporter::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (!is_string($json)) { return ''; }
        $config = wp_get_inline_script_tag('window.ultracacheFrontendErrorReporterConfig=' . $json . ';', array('id'=>'ultracache-frontend-error-reporter-config'));
        $transport = wp_get_script_tag(array(
            'src'=>add_query_arg('ver', ULTRACACHE_VERSION, $this->ultracache_frontend_js_asset_url('frontend-error-reporter.js')),
            'async'=>true, 'data-ultracache-runtime-activation'=>'frontend-error-reporter',
        ));
        return $config . $transport;
    }

    /**
     * Enqueue the runtime JavaScript scan collector through WordPress-native script APIs.
     *
     * The collector is active only for verified runtime-scan requests. It must be
     * printed in the document head before other optimized scripts so it can catch
     * early errors, but it is still loaded through wp_enqueue_scripts,
     * wp_register_script(), wp_enqueue_script(), and wp_add_inline_script().
     *
     * @return void
     */
    /**
     * Enqueue the strict viewport-based third-party iframe activation runtime.
     *
     * @return void
     */
    public function enqueue_lazy_third_party_iframe_runtime_helper()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }

        $settings = $this->get_settings();
        if (empty($settings['lazy_load_third_party_iframes']) || $this->should_skip_lazy_third_party_iframes_for_request()) {
            return;
        }

        $handle = 'ultracache-lazy-third-party-iframes';
        $this->ultracache_enqueue_frontend_js_helper(
            $handle,
            'lazy-third-party-iframes.js',
            array(),
            false
        );
    }


    /** Parser-early diagnostics share the registered native diagnostic path. */
    private function enqueue_standalone_diagnostic_helper($handle, $asset, $global, array $data)
    {
        $module = $this->ultracache_get_frontend_runtime_module($handle);
        if (empty($module['diagnostic_only']) || ($module['lane'] ?? '') !== 'native'
            || !preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $global)) { return false; }
        $src = $this->ultracache_frontend_js_asset_url($asset);
        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if ('' === $src || !is_string($json) || '' === $json) { return false; }
        if (wp_script_is($handle, 'registered')) { wp_deregister_script($handle); }
        if (!wp_register_script($handle, $src, array(), ULTRACACHE_VERSION, array('in_footer' => false))) { return false; }
        if (!wp_add_inline_script($handle, 'window.' . $global . '=' . $json . ';', 'before')) { return false; }
        wp_enqueue_script($handle);
        return true;
    }

    public function enqueue_runtime_js_scan_collector()
    {
        if (is_admin()) {
            return;
        }

        $preview = class_exists('Ultra_Cache_Part_Delivery_Preview', false) ? Ultra_Cache_Part_Delivery_Preview::current() : null;
        if (($preview['kind'] ?? '') === 'frontend') {
            $this->enqueue_standalone_diagnostic_helper('ultracache-frontend-observation', 'frontend-observation.js',
                'ultracacheFrontendObservationConfig', array('enabled' => true));
            return;
        }

        $data = $this->get_runtime_js_scan_request_data();
        if (false === $data || !is_array($data)) {
            return;
        }

        $scan_id = isset($data['scan_id']) ? (string) $data['scan_id'] : '';
        $scan_context = 'anonymous';
        if ('' === $scan_id) {
            return;
        }

        /*
         * Runtime Scan is the diagnostic bootstrap for the JavaScript runtime
         * itself. Keep its collector standalone so scanner availability never
         * depends on runtime-bundle generation, activation metadata, or module
         * factory execution. The registered handle remains known to the central
         * router as a native diagnostic module, so normal JS optimization must
         * not defer or delay it.
         */
        $handle = 'ultracache-runtime-js-scan-collector';
        if (!$this->enqueue_standalone_diagnostic_helper($handle, 'runtime-js-scan-collector.js', 'ultracacheRuntimeJsScanConfig',
            array('scanId' => $scan_id, 'scanContext' => $scan_context))) { return; }
        wp_enqueue_script('ultracache-runtime-js-functional-checks',
            $this->ultracache_frontend_js_asset_url('runtime-js-functional-checks.js'), array($handle), ULTRACACHE_VERSION, false);
    }

    /**
     * Enqueue the MailerLite lazy nonce helper with WordPress-native script APIs.
     *
     * This helper intentionally uses wp_enqueue_scripts + wp_register_script(),
     * wp_enqueue_script(), and wp_add_inline_script() only. It does not inject
     * script tags through the HTML output rewrite pipeline.
     *
     * @return void
     */
    public function enqueue_mailerlite_lazy_nonce_helper()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }

        $settings = $this->get_settings();
        if (empty($settings['lazy_mailerlite_nonce'])) {
            return;
        }

        $handle = 'ultracache-mailerlite-lazy-nonce';
        if (!$this->ultracache_enqueue_frontend_js_helper($handle, 'mailerlite-lazy-nonce.js', array(), false)) {
            return;
        }

        $this->ultracache_add_frontend_js_helper_data($handle, 'ultracacheMailerLiteLazyNonceConfig', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
        ));
    }

    private function should_skip_woocommerce_cart_fragments_empty_cart_control()
    {
        if ((function_exists('is_user_logged_in') && is_user_logged_in()) || (function_exists('wp_doing_ajax') && wp_doing_ajax()) || (defined('REST_REQUEST') && REST_REQUEST)) {
            return true;
        }

        foreach (array('is_cart', 'is_checkout', 'is_account_page') as $conditional) {
            if (function_exists($conditional) && call_user_func($conditional)) {
                return true;
            }
        }

        $cookie_names = array();
        if (isset($_COOKIE) && is_array($_COOKIE)) {
            $cookie_names = array_keys($_COOKIE);
        }

        foreach ($cookie_names as $cookie_name) {
            $cookie_name = strtolower(trim((string) $cookie_name));
            if (in_array($cookie_name, array('woocommerce_items_in_cart', 'woocommerce_cart_hash'), true)
                || 0 === strpos($cookie_name, 'wp_woocommerce_session_')) {
                return true;
            }
        }

        return false;
    }

    private function should_skip_woocommerce_cart_fragments_delay()
    {
        return $this->should_skip_woocommerce_cart_fragments_empty_cart_control();
    }

    public function filter_woocommerce_cart_fragments_script_data($script_data, $handle)
    {
        if ('wc-cart-fragments' !== (string) $handle) {
            return $script_data;
        }

        if (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) {
            return $script_data;
        }

        if ($this->woocommerce_async_cart_enabled() && $this->woocommerce_async_cart_parent_approved()) {
            // This actually separated cart uses the common loader's native
            // mutation events. Keep third-party handles/dependencies intact,
            // while Woo's own script-data filter disables duplicate polling.
            return null;
        }

        if ((method_exists($this, 'is_woocommerce_varnish_esi_mini_cart_rendered_for_request')
                && $this->is_woocommerce_varnish_esi_mini_cart_rendered_for_request())
            || (method_exists($this, 'is_woocommerce_litespeed_esi_mini_cart_rendered_for_request')
                && $this->is_woocommerce_litespeed_esi_mini_cart_rendered_for_request())) {
            return $script_data;
        }

        if (is_admin()) {
            return $script_data;
        }

        $settings = $this->get_settings();
        if (empty($settings['woocommerce_cart_fragments_suppress_empty'])) {
            return $script_data;
        }

        if ($this->should_skip_woocommerce_cart_fragments_empty_cart_control()) {
            return $script_data;
        }

        return null;
    }

    private function get_woocommerce_cart_fragments_delay_ms(array $settings)
    {
        $timing = isset($settings['woocommerce_cart_fragments_delay_timing']) ? strtolower(trim((string) $settings['woocommerce_cart_fragments_delay_timing'])) : 'delayed-js';
        if ('delayed-js' === $timing) {
            $seconds = isset($settings['delayed_local_js_auto_start_seconds']) ? (float) $settings['delayed_local_js_auto_start_seconds'] : 0.05;
        } else {
            $seconds = (float) $timing;
        }

        $seconds = max(0.05, min(5.0, $seconds));
        return (int) round(1000 * $seconds);
    }

    private function get_delayed_js_autostart_event_names(array $settings)
    {
        $events = array();
        if (!empty($settings['delayed_js_autostart_mousemove'])) {
            $events[] = 'mousemove';
        }
        if (!empty($settings['delayed_js_autostart_click'])) {
            $events[] = 'click';
        }
        if (!empty($settings['delayed_js_autostart_touch_pointer'])) {
            $events[] = 'touchstart';
            $events[] = 'pointerdown';
        }
        if (!empty($settings['delayed_js_autostart_keyboard'])) {
            $events[] = 'keydown';
        }

        return array_values(array_unique(array_map('sanitize_key', $events)));
    }

    private function get_delayed_js_notification_event_names(array $settings)
    {
        $events = $this->get_delayed_js_autostart_event_names($settings);
        // Native pointer presses can produce a later click; clicks and editing keys
        // can emit input/change as part of the
        // same activation. These notifications are not new load triggers.
        if (in_array('pointerdown', $events, true)) {
            $events[] = 'click';
        }
        if (in_array('click', $events, true) || in_array('keydown', $events, true)) {
            $events = array_merge($events, array('input', 'change'));
        }
        if (in_array('keydown', $events, true)) {
            $events = array_merge($events, array('keypress', 'beforeinput', 'keyup'));
        }
        return array_values(array_unique($events));
    }

    public function enqueue_woocommerce_cart_fragments_delay_helper()
    {
        if (is_admin() || (function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations())) {
            return;
        }
        if ($this->woocommerce_async_cart_enabled()) { return; }

        if (!class_exists('WooCommerce') && !defined('WC_VERSION') && !function_exists('WC')) {
            return;
        }

        $settings = $this->get_settings();
        if (empty($settings['woocommerce_cart_fragments_delay'])
            || $this->should_skip_woocommerce_cart_fragments_delay()
            || (method_exists($this, 'is_woocommerce_varnish_esi_mini_cart_rendered_for_request')
                && $this->is_woocommerce_varnish_esi_mini_cart_rendered_for_request())
            || (method_exists($this, 'is_woocommerce_litespeed_esi_mini_cart_rendered_for_request')
                && $this->is_woocommerce_litespeed_esi_mini_cart_rendered_for_request())) {
            return;
        }

        $handle = 'ultracache-woocommerce-cart-fragments-delay';
        if (!$this->ultracache_enqueue_frontend_js_helper($handle, 'woocommerce-cart-fragments-delay.js', array('jquery'), false)) {
            return;
        }

        $woocommerce_delay_timing = isset($settings['woocommerce_cart_fragments_delay_timing']) ? strtolower(trim((string) $settings['woocommerce_cart_fragments_delay_timing'])) : 'delayed-js';
        $woocommerce_auto_timer_enabled = !('delayed-js' === $woocommerce_delay_timing && 'infinite' === (string) ($settings['delayed_local_js_auto_start'] ?? 'custom'));

        $this->ultracache_add_frontend_js_helper_data($handle, 'ultracacheWooCartFragmentsDelayConfig', array(
            'cartUrl'          => function_exists('wc_get_cart_url') ? wc_get_cart_url() : '',
            'checkoutUrl'      => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : '',
            'autoEvents'       => $this->get_delayed_js_autostart_event_names($settings),
            'autoAfterLoad'    => !empty($settings['delayed_js_autostart_after_load']),
            'autoTimerEnabled' => $woocommerce_auto_timer_enabled,
            'autoDelayMs'      => $this->get_woocommerce_cart_fragments_delay_ms($settings),
            'skipCartCookies'  => true,
        ));
    }

}
