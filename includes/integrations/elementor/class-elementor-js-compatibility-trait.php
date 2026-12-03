<?php
/**
 * Adaptive Elementor JavaScript compatibility analysis.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/core/class-js-source-block-trait.php';

trait Ultra_Cache_Engine_Elementor_JS_Compatibility_Trait
{
    use Ultra_Cache_JS_Source_Block_Trait;
    /** Complete Bokifa's shared Swiper provider graph before script routing. */
    public function complete_elementor_theme_script_dependencies()
    {
        if (!class_exists('Bokifa_Elementor', false) || !function_exists('wp_scripts')) {
            return;
        }
        $scripts = wp_scripts();
        $base = $scripts->registered['bokifa-elementor-frontend'] ?? null;
        if (!$base) {
            return;
        }
        // The shared class extends Elementor's SwiperBase and uses jQuery.
        $base->deps = array_values(array_unique(array_merge((array) $base->deps, array('jquery', 'elementor-frontend-modules'))));
        // These native widget handlers instantiate bokifaSwiperBase, but the
        // theme declares only jquery + elementor-frontend for their scripts.
        foreach (array('banner-carousel', 'brand', 'dokan-store', 'iconbox-list',
            'image-carousel', 'posts-grid', 'product-authors', 'product-categories',
            'product-genres', 'products', 'team-box', 'testimonial', 'text-carousel', 'timeline') as $widget) {
            $consumer = $scripts->registered['bokifa-elementor-' . $widget] ?? null;
            if ($consumer) {
                $consumer->deps = array_values(array_unique(array_merge((array) $consumer->deps, array('bokifa-elementor-frontend'))));
            }
        }
    }

    /**
     * Build a version/install signature for the persistent Elementor knowledge map.
     *
     * The signature intentionally follows the installed Elementor ecosystem rather
     * than a hard-coded UltraCache compatibility table. Relevant plugin main-file
     * mtimes are included so addon upgrades invalidate the map even when a runtime
     * version constant is unavailable.
     *
     * @return string
     */
    private function get_elementor_js_compatibility_signature()
    {
        $parts = array(
            // Bump when the compatibility evidence model changes so stale
            // positive classifications cannot keep scripts on the DCL path.
            'policy=2',
            'elementor=' . (defined('ELEMENTOR_VERSION') ? (string) ELEMENTOR_VERSION : 'none'),
            'elementor-pro=' . (defined('ELEMENTOR_PRO_VERSION') ? (string) ELEMENTOR_PRO_VERSION : 'none'),
        );

        $active_plugins = (array) get_option('active_plugins', array());
        if (function_exists('is_multisite') && is_multisite()) {
            $active_plugins = array_merge(
                $active_plugins,
                array_keys((array) get_site_option('active_sitewide_plugins', array()))
            );
        }
        $active_plugins = array_values(array_unique(array_map('strval', $active_plugins)));
        sort($active_plugins, SORT_STRING);

        $plugins_root = function_exists('ultracache_plugins_root_dir') ? ultracache_plugins_root_dir() : '';
        $plugins_root = is_string($plugins_root) ? trailingslashit(wp_normalize_path($plugins_root)) : '';

        foreach ($active_plugins as $plugin_file) {
            $plugin_file = wp_normalize_path((string) $plugin_file);
            $plugin_lc = strtolower($plugin_file);
            if (false === strpos($plugin_lc, 'elementor')
                && false === strpos($plugin_lc, 'header-footer')
                && false === strpos($plugin_lc, '/hfe')) {
                continue;
            }

            $mtime = 0;
            if ('' !== $plugins_root) {
                $candidate = $plugins_root . ltrim($plugin_file, '/');
                $candidate_mtime = function_exists('ultracache_safe_filemtime') ? ultracache_safe_filemtime($candidate, 'elementor_compatibility_signature') : false;
                if (false !== $candidate_mtime) {
                    $mtime = (int) $candidate_mtime;
                }
            }
            $parts[] = $plugin_file . '@' . $mtime;
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Load the persistent knowledge map for the current Elementor installation.
     *
     * @return array<string,mixed>
     */
    private function get_elementor_js_compatibility_knowledge()
    {
        $signature = $this->get_elementor_js_compatibility_signature();
        $knowledge = get_option('ultracache_elementor_js_compatibility_knowledge', array());
        if (!is_array($knowledge) || (string) ($knowledge['signature'] ?? '') !== $signature) {
            return array(
                'signature' => $signature,
                'widgets' => array(),
                'scripts' => array(),
                'updatedAt' => 0,
            );
        }

        $knowledge['widgets'] = isset($knowledge['widgets']) && is_array($knowledge['widgets']) ? $knowledge['widgets'] : array();
        $knowledge['scripts'] = isset($knowledge['scripts']) && is_array($knowledge['scripts']) ? $knowledge['scripts'] : array();
        return $knowledge;
    }

    /**
     * Persist updated Elementor compatibility knowledge through WordPress options.
     *
     * @param array<string,mixed> $knowledge Knowledge map.
     * @return void
     */
    private function save_elementor_js_compatibility_knowledge(array $knowledge)
    {
        $knowledge['updatedAt'] = time();
        update_option('ultracache_elementor_js_compatibility_knowledge', $knowledge, false);
    }

    /**
     * Normalize one Elementor widget identifier.
     *
     * @param string $widget Widget identifier.
     * @return string
     */
    private function normalize_elementor_compatibility_widget_name($widget)
    {
        $widget = strtolower(trim((string) $widget));
        if (false !== strpos($widget, '.')) {
            $widget = (string) strtok($widget, '.');
        }
        return sanitize_key($widget);
    }

    /**
     * Discover the actual Elementor widget types rendered in one HTML response.
     *
     * @param string $html Frontend HTML.
     * @return array<int,string>
     */
    private function collect_rendered_elementor_compatibility_widgets($html)
    {
        $html = is_string($html) ? $html : '';
        if ('' === $html || false === stripos($html, 'elementor')) {
            return array();
        }

        $widgets = array();
        $processor = new WP_HTML_Tag_Processor($html);
        $template_depth = 0;
        while ($processor->next_tag(array('tag_closers' => 'visit'))) {
            // Template contents are inert source, not rendered widget instances.
            // Use native tag/raw-text handling and the actual nested boundaries.
            if ('TEMPLATE' === $processor->get_tag()) {
                $template_depth = $processor->is_tag_closer() ? max(0, $template_depth - 1) : $template_depth + 1;
                continue;
            }
            if ($template_depth > 0 || $processor->is_tag_closer()) { continue; }
            $raw_widget = $processor->get_attribute('data-widget_type');
            if (is_string($raw_widget)) {
                $widget = $this->normalize_elementor_compatibility_widget_name($raw_widget);
                if ('' !== $widget) {
                    $widgets[$widget] = true;
                }
            }

            $classes = $processor->get_attribute('class');
            if (!is_string($classes)) { continue; }
            foreach (preg_split('/[\t\n\f\r ]+/', $classes, -1, PREG_SPLIT_NO_EMPTY) as $class) {
                if (!preg_match('/^elementor-widget-([a-z0-9_-]+)$/i', $class, $matches)) { continue; }
                $widget = $this->normalize_elementor_compatibility_widget_name($matches[1]);
                if ('' !== $widget) {
                    $widgets[$widget] = true;
                }
            }
        }

        return array_keys($widgets);
    }

    /**
     * Return live script dependencies declared by rendered Elementor widgets.
     *
     * This uses Elementor's supported widget contract instead of reproducing its
     * dependency lists inside UltraCache.
     *
     * @param array<int,string> $widgets Rendered widget names.
     * @return array<string,array<int,string>>
     */
    private function collect_live_elementor_widget_script_dependencies(array $widgets)
    {
        $result = array();
        if (empty($widgets) || !class_exists('Elementor\\Plugin') || !method_exists('Elementor\\Plugin', 'instance')) {
            return $result;
        }

        try {
            $elementor = \Elementor\Plugin::instance();
        } catch (Throwable $throwable) {
            return $result;
        }

        if (!is_object($elementor)
            || !isset($elementor->widgets_manager)
            || !is_object($elementor->widgets_manager)
            || !method_exists($elementor->widgets_manager, 'get_widget_types')) {
            return $result;
        }

        foreach ($widgets as $widget_name) {
            $widget_name = $this->normalize_elementor_compatibility_widget_name($widget_name);
            if ('' === $widget_name) {
                continue;
            }

            try {
                $widget = $elementor->widgets_manager->get_widget_types($widget_name);
            } catch (Throwable $throwable) {
                $widget = null;
            }

            if (!is_object($widget) || !method_exists($widget, 'get_script_depends')) {
                continue;
            }

            try {
                $dependencies = $widget->get_script_depends();
            } catch (Throwable $throwable) {
                $dependencies = array();
            }

            if (!is_array($dependencies)) {
                continue;
            }

            foreach ($dependencies as $dependency) {
                $dependency = sanitize_key((string) $dependency);
                if ('' !== $dependency) {
                    $result[$widget_name][$dependency] = true;
                }
            }
        }

        foreach ($result as $widget_name => $dependencies) {
            $result[$widget_name] = array_keys($dependencies);
        }

        return $result;
    }

    /**
     * Return whether a local JavaScript source contains immediate user-interaction
     * binding evidence. These are deliberately event-binding patterns rather than
     * broad words such as menu, frontend, or widget.
     *
     * @param string $content JavaScript source.
     * @return bool
     */
    private function elementor_compatibility_source_has_interaction_evidence($content)
    {
        $content = is_string($content) ? $content : '';
        if ('' === $content) {
            return false;
        }

        $events = '(?:click|dblclick|mousedown|mouseup|pointerdown|pointerup|touchstart|touchend|keydown|keyup|keypress|submit|change|input|focus|blur)';
        // jQuery on/one accept space-separated events and namespaces. An
        // interaction can follow a custom/non-interactive event in that list.
        $event_token = '[^\s"\'`$]+';
        $event_list = '\s*(?:' . $event_token . '\s+)*' . $events . '(?:\.' . $event_token . ')?(?:\s+' . $event_token . ')*\s*';
        $patterns = array(
            // Minified Elementor chunks also use static template literals.
            '/\.(?:on|one)\s*\(\s*`' . $event_list . '`/i',
            '/addEventListener\s*\(\s*`' . $events . '`/i',
            '/\.(?:on|one)\s*\(\s*["\']' . $event_list . '["\']/i',
            '/addEventListener\s*\(\s*["\']' . $events . '["\']/i',
            '/\bon(?:click|dblclick|mousedown|mouseup|pointerdown|pointerup|touchstart|touchend|keydown|keyup|keypress|submit|change|input|focus|blur)\s*=/i',
        );

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        // Object-form bindings belong to their actual argument, not a byte
        // window that can stop before a later key or borrow a neighboring map.
        $trivia = '(?:\s|\/\*[\s\S]*?\*\/|\/\/[^\r\n]*(?:\r?\n|$))*';
        if (preg_match_all('/\.(?:on|one)\s*\(' . $trivia . '\{/i', $content, $maps, PREG_OFFSET_CAPTURE)) {
            $key_pattern = '/\G(?:["\']' . $event_list . '["\']|' . $events . ')\s*:/i';
            foreach ($maps[0] as $map) {
                $open = $map[1] + strrpos($map[0], '{');
                $found = false;
                $property_start = true;
                $parens = 0;
                $brackets = 0;
                $on_code = static function ($position, $depth) use ($content, $key_pattern, &$found, &$property_start, &$parens, &$brackets) {
                    if ($found || 1 !== $depth) { return; }
                    $char = $content[$position];
                    if ($property_start && 0 === $parens && 0 === $brackets && !ctype_space($char)) {
                        if (preg_match($key_pattern, $content, $unused, 0, $position)) { $found = true; return; }
                        $property_start = false;
                    }
                    if ('(' === $char) { $parens++; }
                    elseif (')' === $char) { $parens--; }
                    elseif ('[' === $char) { $brackets++; }
                    elseif (']' === $char) { $brackets--; }
                    elseif (',' === $char && 0 === $parens && 0 === $brackets) { $property_start = true; }
                };
                $object = $this->runtime_js_scan_extract_js_brace_block_lexical($content, $open, strlen($content) - $open, $on_code);
                if ('' !== $object && $found) { return true; }
            }
        }
        return false;
    }

    /**
     * Map Elementor element_ready hooks to interaction evidence found only in
     * that hook's local source segment. This avoids treating one interaction
     * listener elsewhere in a shared bootstrap as evidence for every widget in
     * the file.
     *
     * @param string $content JavaScript source.
     * @return array<string,array{interactive:bool,evidence:string}>
     */
    private function collect_elementor_compatibility_element_ready_widget_map($content)
    {
        $content = is_string($content) ? $content : '';
        if ('' === $content) {
            return array();
        }

        if (!preg_match_all(
            '#frontend/element_ready/([a-z0-9_-]+)\.default#i',
            $content,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        )) {
            return array();
        }

        $result = array();
        $match_count = count($matches);
        $content_length = strlen($content);

        foreach ($matches as $index => $match) {
            $widget = $this->normalize_elementor_compatibility_widget_name((string) ($match[1][0] ?? ''));
            $start = isset($match[0][1]) ? max(0, (int) $match[0][1]) : 0;
            if ('' === $widget) {
                continue;
            }

            $next_start = $content_length;
            if (($index + 1) < $match_count && isset($matches[$index + 1][0][1])) {
                $next_start = max($start, (int) $matches[$index + 1][0][1]);
            }

            // The next widget hook, rather than a byte budget, owns this boundary.
            $segment_length = max(0, $next_start - $start);
            $segment = substr($content, $start, $segment_length);
            $interactive = $this->elementor_compatibility_source_has_interaction_evidence($segment);

            if (!isset($result[$widget]) || $interactive) {
                $result[$widget] = array(
                    'interactive' => $interactive,
                    'evidence' => $interactive ? 'element-ready-local-interaction' : 'element-ready',
                );
            }
        }

        return $result;
    }


    /**
     * Resolve an Elementor webpack source-comment module path to the installed
     * plugin filesystem. Elementor Pro's generated elements-handlers source keeps
     * module paths such as ../modules/nav-menu/... which are rooted at the plugin.
     *
     * @param string $bootstrap_path Local bootstrap file.
     * @param string $module_path    Webpack module path.
     * @return string
     */
    private function resolve_elementor_compatibility_module_path($bootstrap_path, $module_path)
    {
        $plugins_root = function_exists('ultracache_plugins_root_dir') ? ultracache_plugins_root_dir() : '';
        $plugins_root = is_string($plugins_root) ? trailingslashit(wp_normalize_path($plugins_root)) : '';
        $bootstrap_path = wp_normalize_path((string) $bootstrap_path);
        $module_path = wp_normalize_path((string) $module_path);
        if ('' === $plugins_root || '' === $bootstrap_path || '' === $module_path || 0 !== strpos($bootstrap_path, $plugins_root)) {
            return '';
        }

        $relative_bootstrap = ltrim(substr($bootstrap_path, strlen($plugins_root)), '/');
        $segments = explode('/', $relative_bootstrap);
        $plugin_slug = sanitize_key((string) ($segments[0] ?? ''));
        if ('' === $plugin_slug) {
            return '';
        }

        while (0 === strpos($module_path, '../')) {
            $module_path = substr($module_path, 3);
        }
        $module_path = ltrim($module_path, '/');
        if ('' === $module_path) {
            return '';
        }

        $candidate = wp_normalize_path($plugins_root . $plugin_slug . '/' . $module_path);
        $candidate_size = function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($candidate, 'elementor_compatibility_module_probe') : false;
        if (false === $candidate_size) {
            return '';
        }

        return $candidate;
    }

    /**
     * Resolve one or more Elementor webpack chunk bundle files from the directory
     * that contains the registered bootstrap asset.
     *
     * @param string            $bootstrap_path Local bootstrap path.
     * @param array<int,string> $chunk_names    Webpack chunk names.
     * @return array<int,string>
     */
    private function resolve_elementor_compatibility_chunk_bundle_paths($bootstrap_path, array $chunk_names, $named_chunks = false)
    {
        $bootstrap_path = wp_normalize_path((string) $bootstrap_path);
        $directory = trailingslashit(wp_normalize_path(dirname($bootstrap_path)));
        if ('' === $bootstrap_path || '' === $directory) {
            return array();
        }

        $filesystem = function_exists('ultracache_get_wp_filesystem') ? ultracache_get_wp_filesystem() : false;
        $entries = !$named_chunks && $filesystem && method_exists($filesystem, 'dirlist')
            ? $filesystem->dirlist($directory, false, false) : array();
        $entries = is_array($entries) ? $entries : array();

        $resolved = array();
        foreach ($chunk_names as $chunk_name) {
            $chunk_name = trim((string) $chunk_name);
            if ('' === $chunk_name) {
                continue;
            }
            // Current Elementor loads named chunks from assets/js/chunks.
            // A chunk key is one filename component, never a filesystem path.
            if ($named_chunks) {
                if (!preg_match('/^[a-z0-9_-]+$/i', $chunk_name)) { continue; }
                foreach (array('.js', '.min.js') as $suffix) {
                    $candidate = $directory . 'chunks/' . $chunk_name . $suffix;
                    $size = function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($candidate, 'elementor_compatibility_chunk_probe') : false;
                    if (false !== $size && (int) $size > 0) {
                        $resolved[wp_normalize_path($candidate)] = true;
                        continue 2;
                    }
                }
                continue;
            }
            $quoted = preg_quote($chunk_name, '/');
            $preferred = '';
            $fallback = '';
            foreach ($entries as $entry_name => $entry) {
                $entry_name = (string) $entry_name;
                if (1 !== preg_match('/^' . $quoted . '\.[a-f0-9]+\.bundle(?:\.min)?\.js$/i', $entry_name)) {
                    continue;
                }
                $candidate = $directory . $entry_name;
                $candidate_size = function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($candidate, 'elementor_compatibility_chunk_probe') : false;
                if (false === $candidate_size) {
                    continue;
                }
                if (false === stripos($entry_name, '.min.js')) {
                    $preferred = $candidate;
                    break;
                }
                if ('' === $fallback) {
                    $fallback = $candidate;
                }
            }
            $selected = '' !== $preferred ? $preferred : $fallback;
            if ('' !== $selected) {
                $resolved[wp_normalize_path($selected)] = true;
            }
        }

        return array_keys($resolved);
    }

    /**
     * Inspect one Elementor widget-handler mapping through either the original
     * module source (when shipped), a webpack bundle, or a named loader chunk.
     *
     * @param string $widget        Widget name.
     * @param string $module        Source module path or native loader chunk key.
     * @param string $segment       Bootstrap source segment for this mapping.
     * @param string $analysis_path Local bootstrap path.
     * @return array{interactive:bool,evidence:string,chunkSrcPaths?:array<int,string>}
     */
    private function analyze_elementor_compatibility_handler_mapping($widget, $module, $segment, $analysis_path)
    {
        $widget = $this->normalize_elementor_compatibility_widget_name($widget);
        $module = trim((string) $module);
        $segment = (string) $segment;
        $analysis_path = wp_normalize_path((string) $analysis_path);
        if ('' === $widget || '' === $module || '' === $analysis_path) {
            return array('interactive' => false, 'evidence' => 'handler-mapping');
        }

        $named_chunks = false === strpos($module, '/');
        $handler_path = !$named_chunks ? $this->resolve_elementor_compatibility_module_path($analysis_path, $module) : '';
        $interactive = false;
        $handler_size = '' !== $handler_path && function_exists('ultracache_safe_filesize')
            ? ultracache_safe_filesize($handler_path, 'elementor_compatibility_handler_probe')
            : false;
        if (false !== $handler_size) {
            $handler_source = ultracache_guarded_asset_file_get_contents($handler_path, 'js', 'elementor_js_handler_compatibility_scan', true);
            $interactive = is_string($handler_source) && $this->elementor_compatibility_source_has_interaction_evidence($handler_source);
        }

        $chunk_names = array();
        if ($named_chunks) { $chunk_names[$module] = true; }
        if (!$named_chunks && preg_match_all('/__webpack_require__\.e\([\s\S]{0,260}?["\']([^"\']+)["\']\)/i', $segment, $chunk_matches)) {
            foreach ((array) ($chunk_matches[1] ?? array()) as $chunk_name) {
                $chunk_name = trim((string) $chunk_name);
                if ('' !== $chunk_name) { $chunk_names[$chunk_name] = true; }
            }
        }
        $chunk_src_paths = array();
        foreach ($this->resolve_elementor_compatibility_chunk_bundle_paths($analysis_path, array_keys($chunk_names), $named_chunks) as $bundle_path) {
            if (!$interactive) {
                $bundle_source = ultracache_guarded_asset_file_get_contents($bundle_path, 'js', 'elementor_js_chunk_compatibility_scan', true);
                $interactive = is_string($bundle_source) && $this->elementor_compatibility_source_has_interaction_evidence($bundle_source);
            }
            // Source analysis prefers readable siblings; the native loader can
            // serve either installed variant of this exact required chunk.
            $variants = array($bundle_path);
            if (!preg_match('/\.min\.js$/i', $bundle_path)) {
                $minified = (string) preg_replace('/\.js$/i', '.min.js', $bundle_path);
                if (false !== ultracache_safe_filesize($minified, 'elementor_compatibility_chunk_variant')) { $variants[] = $minified; }
            }
            foreach ($variants as $variant) {
                $path = (string) wp_parse_url(ultracache_public_url_from_local_path($variant), PHP_URL_PATH);
                if ('' !== $path) { $chunk_src_paths[strtolower($path)] = true; }
            }
        }

        return array(
            'interactive' => $interactive,
            'evidence' => $interactive ? 'handler-mapping+interaction-binding' : 'handler-mapping',
            'chunkSrcPaths' => array_keys($chunk_src_paths),
        );
    }

    /**
     * Analyze one registered Elementor-ecosystem script and cache the result by
     * local-file fingerprint.
     *
     * @param string               $handle    Registered handle.
     * @param object               $registered WP script dependency object.
     * @param array<string,mixed>  $knowledge       Persistent knowledge map.
     * @param bool                 $force_candidate Treat a live widget dependency or Elementor-dependent addon as a scan candidate.
     * @return array<string,mixed>
     */
    private function analyze_elementor_compatibility_registered_script($handle, $registered, array &$knowledge, $force_candidate = false)
    {
        $handle = sanitize_key((string) $handle);
        $src = is_object($registered) && isset($registered->src) ? (string) $registered->src : '';
        if ('' === $handle || '' === $src) {
            return array();
        }

        $absolute_src = $this->absolutize_public_resource_url($src, home_url('/'));
        if ('' === $absolute_src) {
            $absolute_src = $src;
        }

        $src_probe = strtolower($absolute_src . ' ' . $handle);
        $default_candidate = (bool) $force_candidate
            || false !== strpos($src_probe, 'elementor')
            || false !== strpos($src_probe, 'header-footer')
            || false !== strpos($src_probe, 'hfe-');
        $is_candidate = (bool) apply_filters('ultracache_elementor_compatibility_script_scan_candidate', $default_candidate, $handle, $absolute_src);
        if (!$is_candidate) {
            return array();
        }

        $local_path = $this->resolve_local_path_from_public_url($absolute_src);
        if ('' === $local_path) {
            return array();
        }

        $size_value = function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($local_path, 'elementor_compatibility_script_probe') : false;
        $mtime_value = function_exists('ultracache_safe_filemtime') ? ultracache_safe_filemtime($local_path, 'elementor_compatibility_script_probe') : false;
        if (false === $size_value || false === $mtime_value) {
            return array();
        }
        $size = (int) $size_value;
        $mtime = (int) $mtime_value;
        if ($size < 1) {
            return array();
        }

        // Prefer the distributable unminified sibling for deterministic source
        // analysis when it exists. Elementor/Pro ship these alongside the served
        // .min.js assets, preserving attachHandler module paths and readable event
        // bindings without changing what the visitor downloads.
        $analysis_path = $local_path;
        if (preg_match('/\.min\.js$/i', $local_path)) {
            $unminified = (string) preg_replace('/\.min\.js$/i', '.js', $local_path);
            $unminified_size = '' !== $unminified && function_exists('ultracache_safe_filesize')
                ? ultracache_safe_filesize($unminified, 'elementor_compatibility_unminified_probe')
                : false;
            $unminified_mtime = false !== $unminified_size
                ? ultracache_safe_filemtime($unminified, 'elementor_compatibility_unminified_freshness') : false;
            if (false !== $unminified_size && (int) $unminified_size > 0
                && false !== $unminified_mtime && (int) $unminified_mtime >= $mtime && is_readable($unminified)) {
                $analysis_path = $unminified;
            }
        }

        $analysis_size = (int) (function_exists('ultracache_safe_filesize') ? ultracache_safe_filesize($analysis_path, 'elementor_compatibility_analysis_probe') : 0);
        $analysis_mtime = (int) (function_exists('ultracache_safe_filemtime') ? ultracache_safe_filemtime($analysis_path, 'elementor_compatibility_analysis_probe') : 0);
        $cache_key = hash('sha256', $handle . '|' . wp_normalize_path($local_path));
        $fingerprint = '11|' . $mtime . ':' . $size . '|' . hash('sha256', wp_normalize_path($analysis_path)) . '|' . $analysis_mtime . ':' . $analysis_size;
        if (isset($knowledge['scripts'][$cache_key])
            && is_array($knowledge['scripts'][$cache_key])
            && (string) ($knowledge['scripts'][$cache_key]['fingerprint'] ?? '') === $fingerprint) {
            return $knowledge['scripts'][$cache_key];
        }

        $content = ultracache_guarded_asset_file_get_contents($analysis_path, 'js', 'elementor_js_compatibility_scan', true);
        if ((!is_string($content) || '' === $content || strlen($content) !== $analysis_size) && $analysis_path !== $local_path) {
            // A preferred sibling is optional evidence. A failed/short read must
            // not erase analysis of the actual nonempty asset served to visitors.
            $analysis_path = $local_path;
            $analysis_size = $size;
            $analysis_mtime = $mtime;
            $fingerprint = '11|' . $mtime . ':' . $size . '|' . hash('sha256', wp_normalize_path($analysis_path)) . '|' . $analysis_mtime . ':' . $analysis_size;
            $content = ultracache_guarded_asset_file_get_contents($analysis_path, 'js', 'elementor_js_compatibility_scan', true);
        }
        if (!is_string($content) || '' === $content || strlen($content) !== $analysis_size) {
            return array();
        }

        $widget_map = array();

        /*
         * Shared bootstrap files often register many element_ready widgets.
         * Interaction evidence is therefore scoped to each hook's local source
         * segment instead of promoting every widget because the file contains
         * one unrelated click/pointer/key binding somewhere else.
         */
        foreach ($this->collect_elementor_compatibility_element_ready_widget_map($content) as $widget => $mapping) {
            $widget_map[$widget] = $mapping;
        }

        if (preg_match_all('/attachHandler\(\s*["\']([^"\']+)["\']\s*,/i', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $match) {
                $widget = $this->normalize_elementor_compatibility_widget_name((string) ($match[1][0] ?? ''));
                $module = '';
                $open = $match[0][1] + strpos($match[0][0], '(');
                // The registration owns this complete call. A late module path
                // is valid; a literal in the next registration is not evidence.
                $on_code = static function ($position) use ($content, &$module) {
                    if ('' === $module && in_array($content[$position], array('"', "'"), true)
                        && preg_match('/\G["\'](\.\.\/modules\/[^"\']+\.js)["\']/i', $content, $path, 0, $position)) {
                        $module = (string) $path[1];
                    }
                };
                $segment = $this->runtime_js_scan_extract_js_brace_block_lexical($content, $open, strlen($content) - $open, $on_code);
                if ('' === $widget || '' === $module || '' === $segment) {
                    continue;
                }

                $mapping = $this->analyze_elementor_compatibility_handler_mapping(
                    $widget,
                    $module,
                    $segment,
                    $analysis_path
                );
                $interactive = !empty($mapping['interactive']);

                if (!isset($widget_map[$widget]) || $interactive) {
                    $widget_map[$widget] = array(
                        'interactive' => $interactive,
                        'evidence' => $interactive ? 'attach-handler+interaction-binding' : 'attach-handler',
                        'chunkSrcPaths' => $mapping['chunkSrcPaths'],
                    );
                }
            }
        }

        // Elementor Core registers many widget handlers in the
        // elementsHandlers registry rather than through attachHandler() calls in
        // the bootstrap source. Parse both the initial object map and later
        // conditional assignments, then inspect their installed chunk bundles.
        $core_mapping_patterns = array(
            '/["\'`]([a-z0-9_-]+)\.default["\'`]\s*:\s*\(\)\s*=>\s*__elementorLoadChunk\(\s*["\'`]([a-z0-9_-]+)["\'`]\s*\)/i',
            '/elementsHandlers\[["\'`]([a-z0-9_-]+)\.default["\'`]\]\s*=\s*\(\)\s*=>\s*__elementorLoadChunk\(\s*["\'`]([a-z0-9_-]+)["\'`]\s*\)/i',
            '/["\']([a-z0-9_-]+)\.default["\']\s*:\s*\(\)\s*=>[\s\S]{0,1400}?["\'](\.\.\/(?:assets|modules)\/[^"\']+\.js)["\']/i',
            '/elementsHandlers\[["\']([a-z0-9_-]+)\.default["\']\]\s*=\s*\(\)\s*=>[\s\S]{0,1400}?["\'](\.\.\/(?:assets|modules)\/[^"\']+\.js)["\']/i',
        );
        foreach ($core_mapping_patterns as $core_mapping_pattern) {
            if (!preg_match_all($core_mapping_pattern, $content, $core_matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($core_matches as $match) {
                $widget = $this->normalize_elementor_compatibility_widget_name((string) ($match[1] ?? ''));
                $module = (string) ($match[2] ?? '');
                if ('' === $widget || '' === $module) {
                    continue;
                }
                $mapping = $this->analyze_elementor_compatibility_handler_mapping(
                    $widget,
                    $module,
                    (string) ($match[0] ?? ''),
                    $analysis_path
                );
                $interactive = !empty($mapping['interactive']);
                if (!isset($widget_map[$widget]) || $interactive) {
                    $widget_map[$widget] = array(
                        'interactive' => $interactive,
                        'evidence' => $interactive ? 'core-handler-registry+interaction-binding' : 'core-handler-registry',
                        'chunkSrcPaths' => $mapping['chunkSrcPaths'],
                    );
                }
            }
        }

        $analysis = array(
            'handle' => $handle,
            'srcPath' => (string) wp_parse_url($absolute_src, PHP_URL_PATH),
            'fingerprint' => $fingerprint,
            'widgets' => $widget_map,
            'selfInteractive' => $this->elementor_compatibility_source_has_interaction_evidence($content),
        );
        $knowledge['scripts'][$cache_key] = $analysis;
        return $analysis;
    }

    /**
     * Return whether a registered script is connected to the installed Elementor
     * ecosystem through its WordPress dependency graph.
     *
     * This catches addon runtimes whose plugin/handle name does not contain the
     * word "elementor" but which correctly declare a dependency on Elementor's
     * registered frontend assets.
     *
     * @param string            $handle     Registered script handle.
     * @param object|null       $wp_scripts WP_Scripts instance.
     * @param int               $depth      Current traversal depth.
     * @param array<string,bool> $visited   Visited handles.
     * @return bool
     */
    private function registered_script_depends_on_elementor_ecosystem($handle, $wp_scripts, $depth = 0, array $visited = array())
    {
        $handle = sanitize_key((string) $handle);
        if ('' === $handle || !is_object($wp_scripts) || $depth > 3 || !isset($wp_scripts->registered[$handle]) || !is_object($wp_scripts->registered[$handle])) {
            return false;
        }
        if (isset($visited[$handle])) {
            return false;
        }
        $visited[$handle] = true;

        $registered = $wp_scripts->registered[$handle];
        $dependencies = isset($registered->deps) && is_array($registered->deps) ? $registered->deps : array();
        foreach ($dependencies as $dependency) {
            $dependency = sanitize_key((string) $dependency);
            if ('' === $dependency || !isset($wp_scripts->registered[$dependency]) || !is_object($wp_scripts->registered[$dependency])) {
                continue;
            }

            $dependency_src = isset($wp_scripts->registered[$dependency]->src) ? (string) $wp_scripts->registered[$dependency]->src : '';
            $probe = strtolower($dependency . ' ' . $dependency_src);
            if (false !== strpos($probe, 'elementor') || false !== strpos($probe, 'header-footer') || false !== strpos($probe, 'hfe-')) {
                return true;
            }

            if ($this->registered_script_depends_on_elementor_ecosystem($dependency, $wp_scripts, $depth + 1, $visited)) {
                return true;
            }
        }

        return false;
    }


    /**
     * Collect script handles that are actually relevant to the current response.
     *
     * Elementor registers a large catalog of assets that may never be printed on
     * the page. Restrict source analysis to handles visible in the rendered HTML,
     * WordPress' current enqueue/printed queues, and dependencies declared by the
     * rendered widgets. This keeps the first knowledge build bounded per page.
     *
     * @param string                           $html              Frontend HTML.
     * @param object|null                      $wp_scripts        WP_Scripts instance.
     * @param array<string,array<int,string>>  $live_dependencies Widget dependencies.
     * @return array<int,string>
     */
    private function collect_current_elementor_compatibility_script_handles($html, $wp_scripts, array $live_dependencies)
    {
        $handles = array();
        $html = is_string($html) ? $html : '';

        if ('' !== $html && preg_match_all('/\bdata-ultracache-handle\s*=\s*["\']([^"\']+)["\']/i', $html, $matches)) {
            foreach ((array) ($matches[1] ?? array()) as $handle) {
                $handle = sanitize_key((string) $handle);
                if ('' !== $handle) {
                    $handles[$handle] = true;
                }
            }
        }

        if ('' !== $html && preg_match_all('/<script\b[^>]*\bid\s*=\s*["\']([^"\']+)["\']/i', $html, $matches)) {
            foreach ((array) ($matches[1] ?? array()) as $id) {
                $id = sanitize_key((string) $id);
                if (substr($id, -3) === '-js') {
                    $id = substr($id, 0, -3);
                }
                if ('' !== $id) {
                    $handles[$id] = true;
                }
            }
        }

        if (is_object($wp_scripts)) {
            foreach (array('queue', 'to_do', 'done') as $property) {
                if (!isset($wp_scripts->{$property}) || !is_array($wp_scripts->{$property})) {
                    continue;
                }
                foreach ($wp_scripts->{$property} as $handle) {
                    $handle = sanitize_key((string) $handle);
                    if ('' !== $handle) {
                        $handles[$handle] = true;
                    }
                }
            }
        }

        foreach ($live_dependencies as $dependencies) {
            if (!is_array($dependencies)) {
                continue;
            }
            foreach ($dependencies as $handle) {
                $handle = sanitize_key((string) $handle);
                if ('' !== $handle) {
                    $handles[$handle] = true;
                }
            }
        }

        return array_keys($handles);
    }


    /**
     * Resolve an adaptive, per-page Elementor compatibility policy.
     *
     * The policy combines rendered widget evidence, Elementor's live
     * get_script_depends() contract, installed JavaScript handler mappings, and
     * actual interaction-binding source. Only the runtime/dependency handles
     * required by interaction-critical widgets on this response are protected.
     *
     * @param string              $html     Frontend HTML.
     * @param array<string,mixed> $settings Engine settings.
     * @return array<string,mixed>
     */
    private function apply_elementor_js_compatibility_context($html, array $settings)
    {
        if (empty($settings['protect_elementor_compatibility'])) {
            return $settings;
        }

        $widgets = $this->collect_rendered_elementor_compatibility_widgets($html);
        if (empty($widgets)) {
            $settings['_elementor_compatibility_protected_handles'] = array();
            $settings['_elementor_compatibility_protected_src_paths'] = array();
            return $settings;
        }

        $knowledge = $this->get_elementor_js_compatibility_knowledge();
        $knowledge_before = wp_json_encode($knowledge);
        $live_dependencies = $this->collect_live_elementor_widget_script_dependencies($widgets);
        $wp_scripts = function_exists('wp_scripts') ? clone wp_scripts() : (object) array('registered' => array());
        // A Warm/STORE caller has its own WordPress registry, not the frontend
        // request's registrations. Use the actual source/dependency identities
        // already carried by this rendered response, without changing globals
        // or treating a filename as an owner. Current HTML also supersedes a
        // same-named registration belonging to the caller's different page.
        foreach ($this->collect_script_dependency_records_from_html($html) as $record) {
            if (empty($record['has_src'])) { continue; }
            $handle = sanitize_key((string) $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-handle'));
            if ('' === $handle) { continue; }
            $declared = (string) $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-deps');
            $dependencies = '' !== $declared ? explode(',', $declared) : (array) ($wp_scripts->registered[$handle]->deps ?? array());
            $dependencies = array_values(array_unique(array_filter(array_map('sanitize_key', $dependencies))));
            $wp_scripts->registered[$handle] = new _WP_Dependency($handle, (string) $record['src'], $dependencies, null, null);
        }
        $analyses = array();

        if (is_object($wp_scripts) && isset($wp_scripts->registered) && is_array($wp_scripts->registered)) {
            $live_dependency_handles = array();
            foreach ($live_dependencies as $dependencies) {
                foreach ((array) $dependencies as $dependency) {
                    $dependency = sanitize_key((string) $dependency);
                    if ('' !== $dependency) {
                        $live_dependency_handles[$dependency] = true;
                    }
                }
            }

            $current_handles = $this->collect_current_elementor_compatibility_script_handles($html, $wp_scripts, $live_dependencies);
            foreach ($current_handles as $handle) {
                if (!isset($wp_scripts->registered[$handle]) || !is_object($wp_scripts->registered[$handle])) {
                    continue;
                }
                $force_candidate = isset($live_dependency_handles[$handle])
                    || $this->registered_script_depends_on_elementor_ecosystem($handle, $wp_scripts);
                $analysis = $this->analyze_elementor_compatibility_registered_script(
                    $handle,
                    $wp_scripts->registered[$handle],
                    $knowledge,
                    $force_candidate
                );
                if (!empty($analysis)) {
                    $analyses[] = $analysis;
                }
            }
        }

        $protected = array();
        $protected_src_paths = array();
        $rendered = array_fill_keys($widgets, true);

        foreach ($widgets as $widget) {
            $widget = $this->normalize_elementor_compatibility_widget_name($widget);
            if ('' === $widget) {
                continue;
            }

            $widget_dependencies = isset($live_dependencies[$widget]) && is_array($live_dependencies[$widget])
                ? $live_dependencies[$widget]
                : array();
            $bootstrap_handles = array();
            $widget_chunk_paths = array();
            $interactive = false;
            $evidence = array();

            foreach ($analyses as $analysis) {
                $mapped_widgets = isset($analysis['widgets']) && is_array($analysis['widgets']) ? $analysis['widgets'] : array();
                if (!isset($mapped_widgets[$widget]) || !is_array($mapped_widgets[$widget])) {
                    continue;
                }

                // A declared dependency can own the input bindings while this
                // mapped bootstrap still creates the widget using that dependency.
                $bootstrap_handle = sanitize_key((string) ($analysis['handle'] ?? ''));
                if ('' !== $bootstrap_handle) { $bootstrap_handles[$bootstrap_handle] = true; }
                foreach ((array) ($mapped_widgets[$widget]['chunkSrcPaths'] ?? array()) as $path) { $widget_chunk_paths[$path] = true; }
                if (!empty($mapped_widgets[$widget]['interactive'])) {
                    $interactive = true;
                    $evidence[] = sanitize_key((string) ($mapped_widgets[$widget]['evidence'] ?? 'handler-interaction'));
                }
            }

            // A widget-declared dependency that itself binds immediate input is
            // sufficient interaction evidence even when the bootstrap mapping is
            // generated/minified beyond deterministic source reconstruction.
            if (!$interactive && !empty($widget_dependencies) && is_object($wp_scripts)) {
                foreach ($widget_dependencies as $dependency) {
                    $dependency = sanitize_key((string) $dependency);
                    if ('' === $dependency || empty($wp_scripts->registered[$dependency]) || !is_object($wp_scripts->registered[$dependency])) {
                        continue;
                    }
                    $dependency_analysis = $this->analyze_elementor_compatibility_registered_script($dependency, $wp_scripts->registered[$dependency], $knowledge, true);
                    if (!empty($dependency_analysis['selfInteractive'])) {
                        $interactive = true;
                        $evidence[] = 'declared-dependency-interaction';
                        break;
                    }
                }
            }

            if (!$interactive) { $bootstrap_handles = array(); }

            // Widget decisions are a projection of this response's current
            // source facts and declared dependencies. Cached source analyses
            // remain reusable; an earlier page's positive widget decision must
            // not overrule fresh contrary evidence or retain obsolete owners.
            $merged_dependencies = array();
            foreach ($widget_dependencies as $dependency) {
                $dependency = sanitize_key((string) $dependency);
                if ('' !== $dependency) {
                    $merged_dependencies[$dependency] = true;
                }
            }
            $merged_bootstraps = array();
            foreach (array_keys($bootstrap_handles) as $bootstrap_handle) {
                $bootstrap_handle = sanitize_key((string) $bootstrap_handle);
                if ('' !== $bootstrap_handle) {
                    $merged_bootstraps[$bootstrap_handle] = true;
                }
            }

            $knowledge['widgets'][$widget] = array(
                'interactive' => $interactive,
                'dependencies' => array_keys($merged_dependencies),
                'bootstrapHandles' => array_keys($merged_bootstraps),
                'evidence' => array_values(array_unique(array_filter($evidence))),
            );

            if (!$interactive) {
                continue;
            }

            $protected_src_paths += $widget_chunk_paths;
            foreach (array_keys($merged_dependencies) as $dependency) {
                $protected[$dependency] = true;
            }
            foreach (array_keys($merged_bootstraps) as $bootstrap_handle) {
                $protected[$bootstrap_handle] = true;
            }
        }

        if (is_object($wp_scripts) && isset($wp_scripts->registered) && is_array($wp_scripts->registered)) {
            foreach (array_keys($protected) as $handle) {
                if (!isset($wp_scripts->registered[$handle]) || !is_object($wp_scripts->registered[$handle])) {
                    continue;
                }
                $src = isset($wp_scripts->registered[$handle]->src) ? (string) $wp_scripts->registered[$handle]->src : '';
                $path = (string) wp_parse_url($src, PHP_URL_PATH);
                if ('' !== $path) {
                    $protected_src_paths[strtolower($path)] = true;
                }
            }
        }

        $settings['_elementor_compatibility_protected_handles'] = array_keys($protected);
        $settings['_elementor_compatibility_protected_src_paths'] = array_keys($protected_src_paths);
        $settings['_elementor_compatibility_rendered_widgets'] = array_keys($rendered);

        $knowledge_after = wp_json_encode($knowledge);
        if ($knowledge_after !== $knowledge_before) {
            $this->save_elementor_js_compatibility_knowledge($knowledge);
        }

        return $settings;
    }

    /**
     * Load the Elementor-only lazy-background recovery helper only when the
     * explicit Elementor Compatibility switch is enabled and the Delay runtime
     * is active for this request.
     */
    public function enqueue_elementor_compatibility_runtime_helper()
    {
        $settings = $this->get_settings();
        if (empty($settings['protect_elementor_compatibility'])) {
            return;
        }
        if (!method_exists($this, 'ultracache_is_frontend_runtime_module_requested')
            || !$this->ultracache_is_frontend_runtime_module_requested('ultracache-delayed-js-loader')
            || !method_exists($this, 'ultracache_enqueue_frontend_js_helper')) {
            return;
        }

        $this->ultracache_enqueue_frontend_js_helper(
            'ultracache-elementor-compatibility-runtime',
            'elementor-compatibility-runtime.js',
            array(),
            false
        );
    }

}
