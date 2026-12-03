<?php
/**
 * Font cache storage, generated assets, locks, and persistence helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Font_Storage_Trait
{
    private $google_fonts_pending_dispatch = array();
    private $google_fonts_background_build = false;

    /** Resolve only the configured public CSS buckets to their actual owned files. */
    private function resolve_generated_stylesheet_path($url, array $buckets = array('font-css', 'optimized-css', 'css-bundles'), &$resolved_bucket = null)
    {
        $resolved_bucket = null;
        $source = wp_parse_url($url);
        $origin = static function ($parts) {
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            return $scheme . '://' . strtolower((string) ($parts['host'] ?? '')) . ':'
                . (int) ($parts['port'] ?? ('https' === $scheme ? 443 : 80));
        };
        $path = (string) ($source['path'] ?? '');
        if ('css' !== strtolower(pathinfo($path, PATHINFO_EXTENSION))) { return ''; }
        foreach ($buckets as $bucket) {
            $base = wp_parse_url(ultracache_generated_asset_url($bucket));
            $prefix = trailingslashit((string) ($base['path'] ?? ''));
            if ($origin($source) !== $origin($base) || '/' === $prefix || 0 !== strpos($path, $prefix)) { continue; }
            $file = ultracache_canonical_local_path_from_relative(ultracache_generated_asset_dir($bucket), substr($path, strlen($prefix)));
            if ('' !== $file) { $resolved_bucket = $bucket; }
            return $file;
        }
        return '';
    }

    /** Write an immutable public CSS resource; verify bytes, not provider metadata. */
    private function write_font_delay_css_resource($css, $kind, $bucket = 'font-css')
    {
        $owner = $this->acquire_page_cache_variant_family_lock(ultracache_generated_asset_dir($bucket) . 'font-delay');
        if (empty($owner['acquired'])) {
            $this->require_current_collector_publication();
            throw new RuntimeException('Delayed font CSS publication ownership is unavailable.');
        }
        try {
            $this->require_current_collector_publication();
            if (is_array($this->page_cache_source)
                && !$this->page_cache_source_is_current($this->page_cache_source, ultracache_generated_asset_dir($bucket))) {
                throw new Ultra_Cache_Collector_Publication_Retired('Purge All retired delayed font CSS publication.');
            }
            return $this->write_owned_font_delay_css_resource($css, $kind, $bucket);
        } finally { $this->release_page_cache_variant_family_lock($owner); }
    }

    private function write_owned_font_delay_css_resource($css, $kind, $bucket = 'font-css')
    {
        $css = (string) $css;
        $identity = hash('sha256', $css);
        $filename = 'font-delay-' . $kind . '-' . $identity . '.css';
        $directory = ultracache_generated_asset_dir($bucket);
        if ('' === $directory) { throw new \RuntimeException('The generated font CSS directory is unavailable.'); }
        $file = $directory . $filename;
        $existing = file_exists($file) ? ultracache_guarded_asset_file_get_contents($file, 'font-css', 'font-delay-existing', true) : false;
        if (!is_string($existing) || !hash_equals($identity, hash('sha256', $existing))) {
            $temporary = dirname($file) . '/' . pathinfo($filename, PATHINFO_FILENAME) . '-tmp-' . wp_generate_uuid4() . '.css';
            try {
                ultracache_safe_file_put_contents($temporary, $css, LOCK_EX, 'font-delay-' . $kind);
                $staged = ultracache_guarded_asset_file_get_contents($temporary, 'font-css', 'font-delay-staged', true);
                if (!is_string($staged) || !hash_equals($identity, hash('sha256', $staged))) {
                    throw new \RuntimeException('Could not stage the requested delayed font ' . $kind . ' CSS bytes: ' . $temporary);
                }
                // Publish complete bytes. Readers must not see a cooperating
                // writer truncate/rewrite this same content-addressed resource.
                ultracache_safe_rename($temporary, $file);
            } finally {
                ultracache_safe_unlink($temporary, 'font-delay-staged-cleanup');
            }
        }
        $actual = ultracache_guarded_asset_file_get_contents($file, 'font-css', 'font-delay-written', true);
        if (!is_string($actual) || !hash_equals($identity, hash('sha256', $actual))) {
            $reason = is_dir($file) ? 'The destination is a directory.' : (is_string($actual) ? 'The published CSS bytes differ from the requested content.' : 'The published resource could not be read.');
            throw new \RuntimeException('Delayed font ' . $kind . ' CSS could not be published: ' . $reason . ' ' . $file);
        }
        return array('identity' => $identity, 'file' => $file, 'css_url' => ultracache_generated_asset_url($bucket, $filename));
    }

    /** Final sources include ordinary, ordered page and FontMix bundle producers. */
    private function prepare_delayed_font_sources_in_html($html, $page_url)
    {
        $page = wp_parse_url($page_url);
        $origin = static function ($parts) {
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            return $scheme . '://' . strtolower((string) ($parts['host'] ?? '')) . ':'
                . (int) ($parts['port'] ?? ('https' === $scheme ? 443 : 80));
        };
        // Inline page bundles contain the same prepared font groups. Their
        // original STYLE sheet is also the activation owner; no late copy.
        $styles = new WP_HTML_Tag_Processor($html);
        while ($styles->next_tag('STYLE')) {
            $type = strtolower(trim((string) $styles->get_attribute('type')));
            if ('' !== $type && 'text/css' !== $type) { continue; }
            $css = (string) $styles->get_modifiable_text();
            if (false === stripos($css, 'ultracache-delayed-fonts')) { continue; }
            $scan = ultracache_css_scan_font_face_blocks($css, $page_url);
            foreach (ultracache_css_font_face_scopes($css, $scan['ranges']) as $scopes) {
                foreach ($scopes as $scope) {
                    if (ultracache_css_is_font_delay_scope($scope['header'])) {
                        $styles->set_attribute('data-ultracache-font-delay-prepared-source', 'inline');
                        break 2;
                    }
                }
            }
        }
        $html = $styles->get_updated_html();
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('LINK')) {
            if (!preg_match('/(^|\s)stylesheet(\s|$)/i', (string) $processor->get_attribute('rel'))) { continue; }
            $href = (string) $processor->get_attribute('href');
            $source_url = $this->absolutize_public_resource_url($href, $page_url);
            $source = wp_parse_url($source_url);
            // Same-origin/CORS sources retain their native original rule tree.
            // No-CORS generated CSS gets one readable complete native source.
            // Preserve anonymous layers and all original rule relationships;
            // absolute asset URLs retain their configured source origins.
            // The configured generated URL already identifies its owned bucket.
            // A separate site-host list must not reject this uploads/CDN origin.
            // Map only that exact configured origin/path; canonical resolution
            // retains the existing traversal and symlink protections.
            $path = $this->resolve_generated_stylesheet_path($source_url, array('font-css', 'optimized-css', 'css-bundles'), $source_bucket);
            if ('' === $path) { continue; }
            try {
                $css = ultracache_guarded_asset_file_get_contents($path, 'font-css', 'font-delay-final-source', true);
                if (!is_string($css)) { throw new \RuntimeException('Could not read the delayed font source: ' . $path); }
                if (false === stripos($css, 'ultracache-delayed-fonts')) { continue; }
                if ($origin($source) === $origin($page) || null !== $processor->get_attribute('crossorigin')) {
                    $processor->set_attribute('data-ultracache-font-delay-prepared-source', $source_url);
                    continue;
                }
                $css = $this->rewrite_frontpage_css_urls_for_bundle($css, $source_url, false);
                if (!is_string($css)) { throw new \RuntimeException('Could not resolve delayed font source URLs: ' . $source_url); }
                // A source-bound comment keeps distinct original resources distinct
                // even when their bytes coincide. Repeated occurrences of this
                // same source retain the browser's native cached-sheet identity.
                // Do not split faces or manufacture names for anonymous layers.
                $css = '/* UltraCache font source ' . hash('sha256', $source_url) . " */\n" . $css;
                $root = $this->write_font_delay_css_resource($css, 'root');
                $relative = wp_make_link_relative(rest_url('ultracache/v1/fonts/delayed-style/' . $root['identity'] . '.css'));
                $root_url = WP_Http::make_absolute_url($relative, $page_url);
                $root_url = add_query_arg('issued', ultracache_internal_sign('font-delay-issued-root', $root['identity']), $root_url);
                $processor->set_attribute('href', $root_url);
                $processor->set_attribute('data-ultracache-font-delay-root', $root_url);
                try {
                    $active = $this->write_font_delay_css_resource(ultracache_css_activate_prepared_font_groups($css), 'active', $source_bucket);
                    $processor->set_attribute('data-ultracache-font-delay-active-source', $active['css_url']);
                } catch (\Throwable $error) {
                    // Retention is independent of the healthy primary source.
                    $this->record_font_delay_source_failure($source_url, 'font-delay-css-retention', 'delayed_css_retention_write_failed', $error);
                }
                $processor->set_attribute('data-ultracache-font-delay-prepared-source', $root_url);
            } catch (\Throwable $error) {
                $this->record_font_delay_source_failure($source_url, 'font-delay-source', 'delayed_source_preparation_failed', $error);
            }
        }
        $html = $processor->get_updated_html();
        // A browser without scripting cannot perform the native-error recovery.
        // Keep complete CSS at its configured source origin/path and original
        // position even when the readable first-party URL is blocked by CSP.
        // NOSCRIPT is inert in the normal scripted activation path.
        foreach (array_reverse(ultracache_scan_raw_html_tags($html, array('link'))) as $tag) {
            if ($tag['closing']) { continue; }
            $source = new WP_HTML_Tag_Processor($tag['raw']);
            $source->next_tag('LINK');
            $active = $source->get_attribute('data-ultracache-font-delay-active-source');
            if (!is_string($active) || '' === $active) { continue; }
            $fallback = new WP_HTML_Tag_Processor('<link>');
            $fallback->next_tag('LINK');
            foreach ((array) $source->get_attribute_names_with_prefix('') as $name) {
                if ('id' === $name || 0 === stripos($name, 'on') || 0 === stripos($name, 'data-ultracache-font-delay-')) { continue; }
                $fallback->set_attribute($name, $source->get_attribute($name));
            }
            $fallback->set_attribute('href', $active);
            $fallback->set_attribute('data-ultracache-font-delay-noscript', '1');
            $html = substr_replace($html, '<noscript>' . $fallback->get_updated_html() . '</noscript>', $tag['end'], 0);
        }
        return $html;
    }

    private function record_font_delay_source_failure($source_url, $stage, $code, $error)
    {
        // Diagnostic failure never vetoes this source or another source's work.
        try {
            if (!Ultra_Cache_Error_History::record('font_css', $code, $error->getMessage(), array('url' => $source_url, 'stage' => $stage))) {
                error_log('UltraCache delayed font source: ' . $error->getMessage() . ' History: ' . Ultra_Cache_Error_History::get_record_error());
            }
        } catch (\Throwable $diagnostic) { error_log('UltraCache delayed font source: ' . $error->getMessage() . ' History: ' . $diagnostic->getMessage()); }
    }

    /** Explicit rebuild refreshes assets without deleting the last usable files first. */
    private $google_fonts_force_refresh = false;

    /** Basic container/directory bounds, without decompression or glyph-table parsing. */
    private function google_font_container_header_is_valid($header, $size, $extension)
    {
        $size = (int) $size;
        if ($size < 12 || strlen($header) < 12) { return false; }
        $magic = substr($header, 0, 4);
        if ('woff2' === $extension || 'woff' === $extension) {
            $length = 'woff2' === $extension ? 48 : 44;
            if (('woff2' === $extension ? 'wOF2' : 'wOFF') !== $magic || strlen($header) < $length) { return false; }
            $declared = unpack('Nvalue', substr($header, 8, 4))['value'];
            $tables = unpack('nvalue', substr($header, 12, 2))['value'];
            if ($declared !== $size || $tables < 1) { return false; }
            if ('woff2' === $extension) {
                $compressed = unpack('Nvalue', substr($header, 20, 4))['value'];
                return $compressed > 0 && $compressed <= $size - 48;
            }
            $directory_size = 44 + 20 * $tables;
            if (strlen($header) < $directory_size || $size < $directory_size) { return false; }
            for ($i = 0; $i < $tables; ++$i) {
                $record = unpack('Noffset/Ncompressed/Noriginal', substr($header, 44 + 20 * $i + 4, 12));
                if ($record['compressed'] > $record['original'] || $record['offset'] + $record['compressed'] > $size
                    || ($record['compressed'] > 0 && $record['offset'] < $directory_size)) { return false; }
            }
            return true;
        }
        if (!in_array($extension, array('ttf', 'otf'), true)
            || !in_array($magic, array("\x00\x01\x00\x00", 'true', 'OTTO'), true)) { return false; }
        $tables = unpack('nvalue', substr($header, 4, 2))['value'];
        $directory_size = 12 + 16 * $tables;
        if ($tables < 1 || strlen($header) < $directory_size || $size < $directory_size) { return false; }
        for ($i = 0; $i < $tables; ++$i) {
            $record = unpack('Noffset/Nlength', substr($header, 12 + 16 * $i + 8, 8));
            if ($record['offset'] + $record['length'] > $size || ($record['length'] > 0 && $record['offset'] < $directory_size)) { return false; }
        }
        return true;
    }

    private function cached_google_font_file_is_valid($file, $extension = '')
    {
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) { return false; }
        try {
            $stat = fstat($handle); $header = fread($handle, 48);
            if (!is_array($stat) || !is_string($header) || strlen($header) < 12) { return false; }
            $magic = substr($header, 0, 4); $needed = 48;
            if ('wOFF' === $magic && strlen($header) >= 44) { $needed = 44 + 20 * unpack('nvalue', substr($header, 12, 2))['value']; }
            elseif (in_array($magic, array("\x00\x01\x00\x00", 'true', 'OTTO'), true)) { $needed = 12 + 16 * unpack('nvalue', substr($header, 4, 2))['value']; }
            if ($needed > $stat['size']) { return false; }
            if ($needed > strlen($header)) { $header .= (string) fread($handle, $needed - strlen($header)); }
            return $this->google_font_container_header_is_valid($header, $stat['size'], '' !== $extension ? $extension : strtolower(pathinfo($file, PATHINFO_EXTENSION)));
        } finally { fclose($handle); }
    }

    /** A local stylesheet must not point at missing/invalid fonts or remote font URLs. */
    private function google_fonts_css_dependencies_are_valid($css)
    {
        if (!is_string($css) || false === stripos($css, '@font-face')) { return false; }
        $count = preg_match_all('/url\(([^)]+)\)/i', $css, $matches);
        if (false === $count) { return false; }
        if (0 === $count) { return 1 === preg_match('/\bsrc\s*:\s*local\s*\(/i', $css); }
        $base = trailingslashit(rawurldecode((string) wp_parse_url($this->get_google_fonts_cache_url_base(), PHP_URL_PATH)));
        foreach ($matches[1] as $raw) {
            $url = trim(html_entity_decode((string) $raw, ENT_QUOTES, 'UTF-8'), " \t\n\r\"'");
            if (preg_match('#^data:(?:font/|application/(?:font|x-font|octet-stream))#i', $url)) { continue; }
            if (wp_parse_url($url, PHP_URL_HOST) && function_exists('ultracache_is_local_site_url') && !ultracache_is_local_site_url($url)) { return false; }
            $path = rawurldecode((string) wp_parse_url($url, PHP_URL_PATH));
            if (0 !== strpos($path, $base)) { return false; }
            $name = substr($path, strlen($base));
            if (!preg_match('/^[A-Za-z0-9_.-]+\.(?:woff2?|ttf|otf)$/i', $name) || !$this->cached_google_font_file_is_valid($this->get_google_fonts_cache_dir() . $name)) { return false; }
        }
        return true;
    }

    private function read_usable_google_fonts_css_file($file)
    {
        if (!is_readable($file)) { return ''; }
        $css = ultracache_guarded_asset_file_get_contents($file, 'font-css', 'google-fonts-cache-dependencies', true);
        return $this->google_fonts_css_dependencies_are_valid($css) ? $css : '';
    }

    private function prepare_google_fonts_cache_dir($dir = '')
    {
        $dir = '' === (string) $dir ? $this->get_google_fonts_cache_dir() : (string) $dir;
        if ('' === $dir) {
            return false;
        }

        $dir = trailingslashit($dir);
        if (!is_dir($dir)) {
            ultracache_safe_mkdir($dir, 0755, true, 'google-fonts-cache-dir');
        }

        if (!is_dir($dir)) {
            return false;
        }

        $index_file = $dir . 'index.php';
        if (!file_exists($index_file)) {
            ultracache_safe_file_put_contents($index_file, "<?php\n// Silence is golden.\n", 0, 'google-fonts-index');
        }

        return true;
    }


    private function set_google_fonts_last_build_failure($stage, $message, $url = '')
    {
        $this->google_fonts_last_build_failure = array(
            'stage' => sanitize_key((string) $stage),
            'message' => sanitize_text_field((string) $message),
            'url' => esc_url_raw((string) $url),
        );
        // A normal deferred build or another active builder is not an error.
        if ('deferred' !== $stage) {
            Ultra_Cache_Error_History::record('google_fonts', 'localization_failed', $message,
                array('action' => 'localize', 'stage' => (string) $stage, 'url' => (string) $url));
        }
    }


    private function get_google_fonts_last_build_failure()
    {
        return is_array($this->google_fonts_last_build_failure) ? $this->google_fonts_last_build_failure : array();
    }


    private function clear_google_fonts_last_build_failure()
    {
        $this->google_fonts_last_build_failure = array();
    }


    private function should_build_google_fonts_synchronously()
    {
        if (!empty($this->google_fonts_sync_build_mode)) {
            return true;
        }

        if (defined('ULTRACACHE_GOOGLE_FONTS_SYNC') && ULTRACACHE_GOOGLE_FONTS_SYNC) {
            return true;
        }

        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }

        /*
         * Frontend and loopback/internal revalidation requests must not perform
         * remote Google Fonts downloads on the critical path. Only explicit
         * sync mode and WP-CLI/server-cron executions may build the local cache.
         */
        return false;
    }

    public function rebuild_google_fonts_cache_from_scan_urls(array $extra_urls = array(), $clear_cache = false, $reason = 'manual', $additional_urls_override = null)
    {
        $settings = $this->get_settings();
        if (empty($settings['google_fonts_local_optimization'])) {
            return array(
                'success' => false,
                'message' => __('Local Google Fonts Optimization is disabled.', 'ultracache'),
                'scannedUrls' => 0,
                'fontUrls' => 0,
                'built' => 0,
                'failed' => 0,
            );
        }

        $previous_force = $this->google_fonts_force_refresh;
        $this->google_fonts_force_refresh = (bool) $clear_cache;
        $previous_sync = $this->google_fonts_sync_build_mode;
        $previous_pending = $this->google_fonts_async_pending;
        $this->google_fonts_sync_build_mode = true;
        $this->google_fonts_async_pending = false;

        try {
            // Force refresh retains old files for failure fallback and stale HTML.
            $scan_urls = $this->get_google_fonts_scan_page_urls($extra_urls, $additional_urls_override);
            $font_urls = array();
            $scanned_pages = 0;
            $failed_pages = array();
            $attempted_stylesheets = 0;
            $scanned_stylesheets = 0;
            $stylesheet_failures = array();
            foreach ($scan_urls as $scan_url) {
                $html = $this->fetch_google_fonts_scan_html($scan_url);
                if (is_wp_error($html) || '' === $html) {
                    $message = is_wp_error($html) ? $html->get_error_message() : 'Page could not be fetched as usable HTML.';
                    $failed_pages[] = array('stage' => 'page-fetch', 'message' => $message, 'url' => $scan_url);
                    Ultra_Cache_Error_History::record('google_fonts', 'page_scan_failed', $message, array(
                        'url' => $scan_url, 'action' => 'rebuild', 'stage' => 'page-fetch',
                        'detail' => is_wp_error($html) ? (string) $html->get_error_code() : 'empty-html',
                    ));
                    continue;
                }
                ++$scanned_pages;
                foreach ($this->extract_google_fonts_stylesheet_urls_from_html($html) as $font_url) {
                    $font_urls[$font_url] = $font_url;
                }

                foreach ($this->extract_same_origin_stylesheet_urls_from_html($html, $scan_url) as $css_url) {
                    $attempted_stylesheets++;
                    $css = $this->fetch_google_fonts_scan_css($css_url);
                    if (is_wp_error($css)) {
                        $stylesheet_failures[] = array('stage' => 'stylesheet-fetch', 'message' => $css->get_error_message(), 'url' => $css_url);
                        if (class_exists('Ultra_Cache_Error_History')) {
                            Ultra_Cache_Error_History::record('google_fonts', 'stylesheet_scan_failed', $css->get_error_message(), array(
                                'url' => $css_url,
                                'action' => 'rebuild',
                                'stage' => 'stylesheet-fetch',
                                'detail' => (string) $css->get_error_code(),
                            ));
                        }
                        continue;
                    }
                    $scanned_stylesheets++;
                    foreach ($this->extract_google_fonts_stylesheet_urls_from_css($css, $css_url) as $font_url) {
                        $font_urls[$font_url] = $font_url;
                    }
                }
            }

            $built = 0;
            $failed = 0;
            $failure_details = array();
            foreach (array_values($font_urls) as $font_url) {
                $this->clear_google_fonts_last_build_failure();
                $local = $this->maybe_get_local_google_fonts_stylesheet_url($font_url);
                if (is_string($local) && '' !== $local) {
                    $built++;
                } else {
                    $failed++;
                    $failure = $this->get_google_fonts_last_build_failure();
                    if (empty($failure)) {
                        $failure = array('stage' => 'unknown', 'message' => 'Local Google Fonts stylesheet was not generated.', 'url' => (string) $font_url);
                    }
                    $failure_details[] = $failure;
                }
            }

            $failure_details = array_merge($failure_details, $failed_pages, $stylesheet_failures);
            $complete = $scanned_pages > 0 && empty($failed_pages) && empty($stylesheet_failures) && 0 === $failed;
            $result = array(
                'success' => $complete,
                'partial' => !$complete && ($scanned_pages > 0 || $built > 0),
                'attemptedUrls' => count($scan_urls),
                'failedPages' => count($failed_pages),
                'attemptedStylesheets' => $attempted_stylesheets,
                'scannedStylesheets' => $scanned_stylesheets,
                'failedStylesheets' => count($stylesheet_failures),
                'refreshRequested' => (bool) $clear_cache,
                'message' => sprintf('Google Fonts scan fetched %d of %d page(s) and %d of %d linked stylesheet(s), found %d Google Fonts stylesheet URL(s), built %d, failed %d; %d page fetch(es) and %d stylesheet fetch(es) failed. Prior cache assets were retained.', $scanned_pages, count($scan_urls), $scanned_stylesheets, $attempted_stylesheets, count($font_urls), $built, $failed, count($failed_pages), count($stylesheet_failures)),
                'reason' => (string) $reason,
                'scannedUrls' => $scanned_pages,
                'fontUrls' => count($font_urls),
                'built' => $built,
                'failed' => $failed,
                'failureDetails' => $failure_details,
                'cleared' => false,
                'finishedAt' => time(),
                'finishedAtUtc' => gmdate('c'),
            );

            $this->store_google_fonts_last_scan_result($result);

            return $result;
        } finally {
            $this->google_fonts_force_refresh = $previous_force;
            $this->google_fonts_sync_build_mode = $previous_sync;
            $this->google_fonts_async_pending = $previous_pending;
        }
    }


    private function get_google_fonts_last_scan_option_key()
    {
        return (defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings') . '_google_fonts_last_scan';
    }


    private function store_google_fonts_last_scan_result(array $result)
    {
        $stored = array(
            'success' => !empty($result['success']),
            'reason' => sanitize_key((string) ($result['reason'] ?? '')),
            'scannedUrls' => max(0, (int) ($result['scannedUrls'] ?? 0)),
            'attemptedUrls' => max(0, (int) ($result['attemptedUrls'] ?? $result['scannedUrls'] ?? 0)),
            'failedPages' => max(0, (int) ($result['failedPages'] ?? 0)),
            'attemptedStylesheets' => max(0, (int) ($result['attemptedStylesheets'] ?? 0)),
            'scannedStylesheets' => max(0, (int) ($result['scannedStylesheets'] ?? 0)),
            'failedStylesheets' => max(0, (int) ($result['failedStylesheets'] ?? 0)),
            'partial' => !empty($result['partial']),
            'refreshRequested' => !empty($result['refreshRequested']),
            'fontUrls' => max(0, (int) ($result['fontUrls'] ?? 0)),
            'built' => max(0, (int) ($result['built'] ?? 0)),
            'failed' => max(0, (int) ($result['failed'] ?? 0)),
            'cleared' => !empty($result['cleared']),
            'finishedAt' => max(0, (int) ($result['finishedAt'] ?? time())),
            'finishedAtUtc' => sanitize_text_field((string) ($result['finishedAtUtc'] ?? gmdate('c'))),
            'message' => sanitize_text_field((string) ($result['message'] ?? '')),
            'failureDetails' => array(),
        );

        if (!empty($result['failureDetails']) && is_array($result['failureDetails'])) {
            foreach ($result['failureDetails'] as $failure) {
                if (!is_array($failure)) {
                    continue;
                }
                $stored['failureDetails'][] = array(
                    'stage' => sanitize_key((string) ($failure['stage'] ?? 'unknown')),
                    'message' => sanitize_text_field((string) ($failure['message'] ?? '')),
                    'url' => esc_url_raw((string) ($failure['url'] ?? '')),
                );
            }
        }

        update_option($this->get_google_fonts_last_scan_option_key(), $stored, false);
    }


    private function get_google_fonts_last_scan_result()
    {
        $stored = get_option($this->get_google_fonts_last_scan_option_key(), array());
        if (!is_array($stored)) {
            return array();
        }

        return array(
            'success' => !empty($stored['success']),
            'reason' => sanitize_key((string) ($stored['reason'] ?? '')),
            'scannedUrls' => max(0, (int) ($stored['scannedUrls'] ?? 0)),
            'attemptedUrls' => max(0, (int) ($stored['attemptedUrls'] ?? $stored['scannedUrls'] ?? 0)),
            'failedPages' => max(0, (int) ($stored['failedPages'] ?? 0)),
            'attemptedStylesheets' => max(0, (int) ($stored['attemptedStylesheets'] ?? 0)),
            'scannedStylesheets' => max(0, (int) ($stored['scannedStylesheets'] ?? 0)),
            'failedStylesheets' => max(0, (int) ($stored['failedStylesheets'] ?? 0)),
            'partial' => !empty($stored['partial']),
            'refreshRequested' => !empty($stored['refreshRequested']),
            'fontUrls' => max(0, (int) ($stored['fontUrls'] ?? 0)),
            'built' => max(0, (int) ($stored['built'] ?? 0)),
            'failed' => max(0, (int) ($stored['failed'] ?? 0)),
            'cleared' => !empty($stored['cleared']),
            'finishedAt' => max(0, (int) ($stored['finishedAt'] ?? 0)),
            'finishedAtUtc' => sanitize_text_field((string) ($stored['finishedAtUtc'] ?? '')),
            'message' => sanitize_text_field((string) ($stored['message'] ?? '')),
            'failureDetails' => isset($stored['failureDetails']) && is_array($stored['failureDetails']) ? $stored['failureDetails'] : array(),
        );
    }


    public function get_google_fonts_cache_summary()
    {
        $dir = trailingslashit($this->get_google_fonts_cache_dir());
        $settings = $this->get_settings();
        $last_scan = $this->get_google_fonts_last_scan_result();
        $enabled = !empty($settings['google_fonts_local_optimization']);
        $summary = array(
            'enabled' => $enabled,
            'built' => false,
            'path' => $dir,
            'cssFiles' => 0,
            'usableCssFiles' => 0,
            'validFontFiles' => 0,
            'fontFiles' => 0,
            'totalFiles' => 0,
            'bytes' => 0,
            'lastBuilt' => 0,
            'lastScan' => $last_scan,
            'lastScanAt' => (int) ($last_scan['finishedAt'] ?? 0),
            'lastScanAtUtc' => (string) ($last_scan['finishedAtUtc'] ?? ''),
            'lastScanScannedUrls' => (int) ($last_scan['scannedUrls'] ?? 0),
            'lastScanGoogleFontsUrls' => (int) ($last_scan['fontUrls'] ?? 0),
            'lastScanBuilt' => (int) ($last_scan['built'] ?? 0),
            'lastScanFailed' => (int) ($last_scan['failed'] ?? 0),
            'message' => $enabled ? 'Google Fonts cache has not been built yet. Rebuild the local cache to localize remote Google Fonts URLs.' : 'Local Google Fonts Optimization is disabled.',
        );

        if ('' !== $dir && is_dir($dir)) {
            $items = ultracache_safe_scandir($dir, 'google_fonts_cache_summary');
            if (is_array($items)) {
                foreach ($items as $item) {
                    if ('.' === $item || '..' === $item || 'index.php' === $item) {
                        continue;
                    }
                    $path = $dir . $item;
                    if (!is_file($path)) {
                        continue;
                    }
                    $size = ultracache_safe_filesize($path, 'google_fonts_cache_summary');
                    $mtime = ultracache_safe_filemtime($path, 'google_fonts_cache_summary');

                    $summary['totalFiles']++;
                    if (is_int($size)) {
                        $summary['bytes'] += $size;
                    }
                    if (is_int($mtime)) {
                        $summary['lastBuilt'] = max((int) $summary['lastBuilt'], $mtime);
                    }
                    if (preg_match('/\.css$/i', $item)) {
                        $summary['cssFiles']++;
                        if ('' !== $this->read_usable_google_fonts_css_file($path)) { ++$summary['usableCssFiles']; }
                    } elseif (preg_match('/\.(?:woff2?|ttf|otf)$/i', $item)) {
                        $summary['fontFiles']++;
                        if ($this->cached_google_font_file_is_valid($path)) { ++$summary['validFontFiles']; }
                    }
                }
            }
        }

        $summary['built'] = $summary['usableCssFiles'] > 0;
        if ($summary['built']) {
            $summary['message'] = sprintf('Google Fonts cache built: %d stylesheet(s), %d font file(s).', (int) $summary['cssFiles'], (int) $summary['fontFiles']);
            if (!empty($last_scan)) {
                $summary['message'] .= sprintf(' Last scan: %d URL(s), %d remote Google Fonts stylesheet URL(s), %d built, %d failed.', (int) ($last_scan['scannedUrls'] ?? 0), (int) ($last_scan['fontUrls'] ?? 0), (int) ($last_scan['built'] ?? 0), (int) ($last_scan['failed'] ?? 0));
            }
        } elseif ($summary['totalFiles'] > 0) {
            $summary['message'] = 'Google Fonts cache contains partial files. Rebuild the Google Fonts cache to refresh it.';
        } elseif (!empty($last_scan['success']) && 0 === (int) ($last_scan['fontUrls'] ?? 0) && (int) ($last_scan['scannedUrls'] ?? 0) > 0) {
            $summary['message'] = sprintf('Google Fonts scan completed: no remote Google Fonts stylesheet URLs were found across %d scanned URL(s). No remote Google Fonts stylesheets were observed on the successfully fetched pages.', (int) ($last_scan['scannedUrls'] ?? 0));
        } elseif (!empty($last_scan) && (int) ($last_scan['fontUrls'] ?? 0) > 0) {
            $summary['message'] = sprintf('Google Fonts cache is not built. Last scan found %d remote Google Fonts stylesheet URL(s), built %d, failed %d.', (int) ($last_scan['fontUrls'] ?? 0), (int) ($last_scan['built'] ?? 0), (int) ($last_scan['failed'] ?? 0));
            if (!empty($last_scan['failureDetails']) && is_array($last_scan['failureDetails'])) {
                $first_failure = reset($last_scan['failureDetails']);
                if (is_array($first_failure) && !empty($first_failure['message'])) {
                    $summary['message'] .= ' First failure: ' . (string) $first_failure['message'];
                }
                $summary['failureDetails'] = $last_scan['failureDetails'];
            }
        }

        if (!empty($last_scan) && empty($last_scan['success'])) {
            $summary['lastScanIncomplete'] = true;
            $summary['message'] .= sprintf(' Last scan incomplete: %d of %d page(s) and %d of %d linked stylesheet(s) fetched; %d page fetch(es) and %d stylesheet fetch(es) failed. Previous assets were retained.', (int) ($last_scan['scannedUrls'] ?? 0), (int) ($last_scan['attemptedUrls'] ?? 0), (int) ($last_scan['scannedStylesheets'] ?? 0), (int) ($last_scan['attemptedStylesheets'] ?? 0), (int) ($last_scan['failedPages'] ?? 0), (int) ($last_scan['failedStylesheets'] ?? 0));
        }
        return $summary;
    }


    private function clear_google_fonts_cache_files()
    {
        $dir = $this->get_google_fonts_cache_dir();
        if ('' === $dir) {
            return;
        }

        $dir = trailingslashit($dir);
        if (!is_dir($dir)) {
            $this->prepare_google_fonts_cache_dir($dir);
            return;
        }

        $items = ultracache_safe_scandir($dir, 'google_fonts_cache_clear scandir');
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item || 'index.php' === $item) {
                continue;
            }

            $path = $dir . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->recursive_delete($path);
            } else {
                ultracache_safe_unlink($path);
            }
        }

        $this->prepare_google_fonts_cache_dir($dir);
    }


    private function should_defer_google_fonts_build_on_current_request()
    {
        if (defined('ULTRACACHE_GOOGLE_FONTS_SYNC') && ULTRACACHE_GOOGLE_FONTS_SYNC) {
            return false;
        }

        if (defined('WP_CLI') && WP_CLI) {
            return false;
        }

        if (!empty($this->google_fonts_sync_build_mode)) {
            return false;
        }

        return true;
    }


    private function get_existing_local_google_fonts_stylesheet_url($url, $queue_missing = true)
    {
        $normalized_url = $this->append_google_fonts_display_swap((string) $url);
        if (!$this->is_google_fonts_stylesheet_url($normalized_url)) {
            return '';
        }

        $hash = md5($normalized_url);
        $css_file = $this->get_google_fonts_cache_dir() . $hash . '.css';
        if ('' !== ($cached_css = $this->read_usable_google_fonts_css_file($css_file))) {
            $this->normalize_google_fonts_cache_css_file($css_file, $cached_css);
            return $this->get_google_fonts_cache_url_base() . $hash . '.css';
        }
        if ($queue_missing) { $this->queue_missing_google_fonts_stylesheet($normalized_url); }
        return '';
    }


    private function get_google_fonts_url_for_current_request($url, $queue_missing = true)
    {
        if ($this->should_defer_google_fonts_build_on_current_request()) {
            return $this->get_existing_local_google_fonts_stylesheet_url($url, $queue_missing);
        }

        return $this->maybe_get_local_google_fonts_stylesheet_url($url);
    }

    /** Font optimization work belongs to the font source, independently of page HTML. */
    private function queue_missing_google_fonts_stylesheet($url)
    {
        return $this->with_google_fonts_processing_operation(fn()=>$this->queue_missing_google_fonts_with_operation($url));
    }

    /** Reuse collector/GC coordination without adopting a page-render generation. */
    private function with_google_fonts_processing_operation(callable $operation)
    {
        $busy = false;
        $handle = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-storage-operation'), LOCK_SH, $busy, 0, 'google-fonts-operation');
        if (!is_resource($handle)) {
            return new WP_Error('google_fonts_operation_lock', 'Google Fonts processing ownership is unavailable.');
        }
        try { return $operation(); }
        finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    private function queue_missing_google_fonts_with_operation($url)
    {
        // Internal source capture has an explicit synchronous styles stage.
        if (ultracache_is_authenticated_internal_request('warm') || ultracache_is_authenticated_internal_request('css')) { return; }
        $lock = null;
        try {
            $key = hash('sha256', 'google-fonts-local-v2|' . $url . '|' . $this->get_google_fonts_remote_user_agent());
            if (isset($this->google_fonts_pending_dispatch[$key])) { return; }
            // Enqueue must never wait for a font builder that owns this resource.
            $busy = false;
            $lock = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-result-' . $key), LOCK_EX | LOCK_NB, $busy, 0, 'google-fonts-enqueue');
            if (!is_resource($lock)) {
                if ($busy) { return; }
                throw new RuntimeException('Google Fonts processing ownership could not be opened.');
            }
            $input = array('version' => $key, 'url' => home_url('/'), 'font_url' => $url);
            $row = Ultra_Cache_Processing_Results::register_asset('google-fonts', $key, $input);
            if (is_wp_error($row)) { throw new RuntimeException($row->get_error_message()); }
            if ('queued' !== $row['state']) {
                // The actual mutex is ours and the required files are missing.
                $queued = Ultra_Cache_Processing_Results::queue_again($key);
                if (is_wp_error($queued)) { throw new RuntimeException($queued->get_error_message()); }
            }
            $this->google_fonts_pending_dispatch[$key] = true;
            add_action('shutdown', array($this, 'dispatch_pending_google_fonts'), PHP_INT_MAX);
        } catch (Throwable $error) {
            $this->set_google_fonts_last_build_failure('enqueue', $error->getMessage(), $url);
        } finally {
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    public function dispatch_pending_google_fonts()
    {
        if (!$this->google_fonts_pending_dispatch) { return; }
        $finish_locally = function_exists('fastcgi_finish_request') && 'cli' !== PHP_SAPI;
        $pending = $this->google_fonts_pending_dispatch; $this->google_fonts_pending_dispatch = array();
        if ($finish_locally) {
            $previous_ignore = ignore_user_abort(true);
            try {
                fastcgi_finish_request();
                // Output from provider filters must not terminate this worker
                // after the visitor's response has already been sent.
                foreach ($pending as $key => $unused) { $this->process_queued_google_fonts_result($key); }
            } finally { ignore_user_abort($previous_ignore); }
            return;
        }
        foreach ($pending as $key => $unused) { $this->collector_dispatch_worker('google-fonts', $key); }
    }

    /** Use the shared durable result and actual mutex, independently of HTML cache. */
    public function process_queued_google_fonts_result($key)
    {
        return $this->with_google_fonts_processing_operation(fn()=>$this->process_queued_google_fonts_with_operation($key));
    }

    private function process_queued_google_fonts_with_operation($key)
    {
        $busy = false;
        $lock = $this->acquire_runtime_lock_handle($this->get_runtime_lock_file('collector-result-' . $key), LOCK_EX, $busy, 0, 'google-fonts-result');
        if (!is_resource($lock)) { return new WP_Error('google_fonts_result_lock', 'Google Fonts processing ownership is unavailable.'); }
        $finished = false; $owned = false;
        $previous_sync = $this->google_fonts_sync_build_mode;
        $previous_background = $this->google_fonts_background_build;
        $this->clear_google_fonts_last_build_failure();
        try {
            $row = Ultra_Cache_Processing_Results::get($key);
            if (is_wp_error($row)) { return $row; }
            if (!is_array($row) || 'google-fonts' !== $row['subsystem']) { throw new RuntimeException('The Google Fonts processing input is unavailable.'); }
            if ('retiring' === $row['state']) { return new WP_Error('google_fonts_result_retired', 'The unreferenced font input is being retired; a new source registration is required.'); }
            $owned = true;
            $input = Ultra_Cache_Processing_Results::input($key);
            if (is_wp_error($input)) { throw new RuntimeException($input->get_error_message()); }
            if (!$this->is_google_fonts_stylesheet_url($input['font_url'] ?? '')) { throw new RuntimeException('The queued Google Fonts URL is invalid.'); }
            $this->google_fonts_background_build = true;
            $this->assert_google_fonts_background_settings_current();
            $this->google_fonts_sync_build_mode = true;
            if ('done' === $row['state'] && '' !== $this->get_existing_local_google_fonts_stylesheet_url($input['font_url'], false)) {
                return Ultra_Cache_Processing_Results::output($key);
            }
            if ('queued' !== $row['state']) {
                $queued = Ultra_Cache_Processing_Results::queue_again($key);
                if (is_wp_error($queued)) { throw new RuntimeException($queued->get_error_message()); }
            }
            $started = Ultra_Cache_Processing_Results::start($key);
            if (is_wp_error($started) || !$started) { throw new RuntimeException('The Google Fonts job could not enter processing.'); }
            register_shutdown_function(function () use ($key, &$finished) {
                if ($finished) { return; }
                $error = error_get_last();
                $message = $error ? $error['message'] . ' (' . basename($error['file']) . ':' . $error['line'] . ')' : 'The server ended Google Fonts processing before completion.';
                Ultra_Cache_Processing_Results::finish($key, '', new WP_Error('google_fonts_worker_interrupted', $message));
                $this->set_google_fonts_last_build_failure('worker-interrupted', $message);
            });
            $this->clear_google_fonts_last_build_failure();
            $local = $this->maybe_get_local_google_fonts_stylesheet_url($input['font_url']);
            if ('' === $local) {
                $failure = $this->get_google_fonts_last_build_failure();
                throw new RuntimeException($failure['message'] ?? 'Google Fonts did not produce usable local CSS and font dependencies.');
            }
            $this->assert_google_fonts_background_settings_current();
            $result = array('url' => $local);
            $saved = Ultra_Cache_Processing_Results::finish_output($key, $result);
            if (is_wp_error($saved)) { throw new RuntimeException($saved->get_error_message()); }
            $finished = true;
            return $result;
        } catch (Throwable $error) {
            $finished = true;
            $failure = new WP_Error('google_fonts_worker_failed', $error->getMessage());
            if ($owned) { Ultra_Cache_Processing_Results::finish($key, '', $failure); }
            if (!$this->get_google_fonts_last_build_failure()) {
                $this->set_google_fonts_last_build_failure('worker', $error->getMessage(), $input['font_url'] ?? '');
            }
            return $failure;
        } finally {
            $this->google_fonts_sync_build_mode = $previous_sync;
            $this->google_fonts_background_build = $previous_background;
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    private function assert_google_fonts_background_settings_current()
    {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, ULTRACACHE_SETTINGS_KEY));
        if ('' !== (string) $wpdb->last_error) { throw new RuntimeException('Google Fonts settings could not be observed: ' . $wpdb->last_error); }
        $settings = maybe_unserialize($raw);
        if (empty($settings['googleFontsLocalOptimizationEnabled'])) { throw new RuntimeException('Local Google Fonts was disabled before this result completed.'); }
        if (true !== Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            throw new RuntimeException('Google Fonts storage has been reset or removed.');
        }
    }

    private function maybe_get_local_google_fonts_stylesheet_url($url)
    {
        $normalized_url = $this->append_google_fonts_display_swap((string) $url);
        if (!$this->is_google_fonts_stylesheet_url($normalized_url)) {
            return '';
        }

        $hash = md5($normalized_url);
        $dir = $this->get_google_fonts_cache_dir();
        $css_file = $dir . $hash . '.css';
        $css_url = $this->get_google_fonts_cache_url_base() . $hash . '.css';

        if (!$this->google_fonts_force_refresh && '' !== ($cached_css = $this->read_usable_google_fonts_css_file($css_file))) {
            $this->normalize_google_fonts_cache_css_file($css_file, $cached_css);
            return $css_url;
        }

        if (!$this->prepare_google_fonts_cache_dir($dir)) {
            $this->set_google_fonts_last_build_failure('storage', 'Google Fonts cache directory could not be prepared.', $normalized_url);
            return '';
        }

        if (!$this->should_build_google_fonts_synchronously()) {
            $this->set_google_fonts_last_build_failure('deferred', 'Synchronous Google Fonts build is disabled for this request.', $normalized_url);
            return '';
        }

        if (!$this->google_fonts_force_refresh && '' !== ($cached_css = $this->read_usable_google_fonts_css_file($css_file))) {
            $this->normalize_google_fonts_cache_css_file($css_file, $cached_css);
            return $css_url;
        }

        $this->clear_google_fonts_last_build_failure();
        $response = ultracache_wordpress_http_request_with_execution_timeout(
            $normalized_url,
            array(
                'timeout' => 0,
                'reject_unsafe_urls' => true,
                'redirection' => 0,
                'sslverify' => true,
                'user-agent' => $this->get_google_fonts_remote_user_agent(),
                'headers' => array(
                    'Accept' => 'text/css,*/*;q=0.1',
                ),
            ),
            true
        );

        if (is_wp_error($response)) {
            $this->set_google_fonts_last_build_failure('fetch', $response->get_error_message(), $normalized_url);
            return '';
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $css = (string) wp_remote_retrieve_body($response);
        if (200 !== $code || '' === trim($css)) {
            $this->set_google_fonts_last_build_failure('fetch', 'Google Fonts stylesheet fetch returned HTTP ' . (string) $code . ' or empty CSS.', $normalized_url);
            return '';
        }

        $localized_css = $this->build_local_google_fonts_css($css, $normalized_url, $hash);
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $localized_css = ultracache_strip_source_mapping_url_comments($localized_css);
        }
        if ('' === trim($localized_css)) {
            if (!$this->get_google_fonts_last_build_failure()) {
                $this->set_google_fonts_last_build_failure('parse', 'Google Fonts stylesheet localized to empty CSS.', $normalized_url);
            }
            return '';
        }

        if (!$this->prepare_google_fonts_cache_dir($dir)) {
            $this->set_google_fonts_last_build_failure('storage', 'Google Fonts cache directory became unavailable before stylesheet write.', $normalized_url);
            return '';
        }

        if (!$this->publish_google_fonts_asset($css_file, $localized_css, 'google-fonts-css')) {
            $this->set_google_fonts_last_build_failure('write', 'Could not write localized Google Fonts stylesheet to uploads/ultracache/google-fonts/.', $normalized_url);
            return '';
        }

        return $css_url;
    }


    private function build_local_google_fonts_css($css, $css_url, $group_hash, $existing_only = false)
    {
        $font_display_stats = array();
        $css = $this->normalize_font_face_display_in_css((string) $css, $font_display_stats, true, $css_url);
        if ('' === trim($css)) {
            return '';
        }

        $dependency_failed = false;
        $localized = $this->safe_google_fonts_preg_replace_callback('/url\(([^)]+)\)/i', function ($matches) use ($css_url, $group_hash, $existing_only, &$dependency_failed) {
            $raw = trim((string) $matches[1]);
            $trimmed = trim($raw, " \t\n\r\0\x0B\"'");
            if ('' === $trimmed) {
                return (string) $matches[0];
            }

            $absolute = $this->absolutize_public_resource_url($trimmed, $css_url);
            if ('' === $absolute) {
                return (string) $matches[0];
            }

            $host = strtolower((string) wp_parse_url($absolute, PHP_URL_HOST));
            if ('fonts.gstatic.com' !== rtrim($host, '.')) {
                return 'url("' . esc_url_raw($absolute) . '")';
            }

            if ($dependency_failed) { return (string) $matches[0]; }

            $local = $existing_only ? $this->get_existing_google_font_binary_url($absolute, $group_hash)
                : $this->download_google_font_binary_to_cache($absolute, $group_hash);
            if ('' === $local) {
                $dependency_failed = true;
                return 'url("' . esc_url_raw($absolute) . '")';
            }

            $local = $this->normalize_google_fonts_cache_url_for_css($local);
            if ('' === $local) {
                return (string) $matches[0];
            }

            return 'url("' . esc_url_raw($local) . '")';
        }, $css);
        if (!$this->google_fonts_css_dependencies_are_valid($localized)) {
            if (!$this->get_google_fonts_last_build_failure()) {
                $this->set_google_fonts_last_build_failure('dependencies', 'Google Fonts localization could not produce all usable local font dependencies.', $css_url);
            }
            return '';
        }
        return $localized;
    }


    /** Resolve the existing provider/cache identity without touching storage. */
    private function google_font_binary_cache_entry($remote_url, $group_hash)
    {
        $remote_url = (string) $remote_url;
        if ('' === $remote_url) {
            return array();
        }

        $parts = wp_parse_url($remote_url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = (int) ($parts['port'] ?? 0);
        if ('fonts.gstatic.com' !== rtrim(strtolower((string) ($parts['host'] ?? '')), '.')
            || !in_array($scheme, array('http', 'https'), true) || ($port > 0 && $port !== ('https' === $scheme ? 443 : 80))) { return array(); }
        $remote_url = set_url_scheme($remote_url, 'https');

        $path = (string) wp_parse_url($remote_url, PHP_URL_PATH);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, array('woff2', 'woff', 'ttf', 'otf'), true)) {
            $extension = 'woff2';
        }

        $file_hash = md5($remote_url);
        $dir = $this->get_google_fonts_cache_dir();
        $file_name = $group_hash . '-' . $file_hash . '.' . $extension;
        $file_path = $dir . $file_name;
        $file_url = $this->get_google_fonts_cache_url_base() . $file_name;

        return array('remote_url' => $remote_url, 'extension' => $extension, 'dir' => $dir,
            'file_path' => $file_path, 'file_url' => $file_url);
    }

    private function get_existing_google_font_binary_url($remote_url, $group_hash)
    {
        $entry = $this->google_font_binary_cache_entry($remote_url, $group_hash);
        return !empty($entry) && $this->cached_google_font_file_is_valid($entry['file_path'], $entry['extension'])
            ? $entry['file_url'] : '';
    }

    private function download_google_font_binary_to_cache($remote_url, $group_hash)
    {
        $entry = $this->google_font_binary_cache_entry($remote_url, $group_hash);
        if (empty($entry)) { return ''; }
        $remote_url = $entry['remote_url']; $extension = $entry['extension']; $dir = $entry['dir'];
        $file_path = $entry['file_path']; $file_url = $entry['file_url'];

        if (!$this->google_fonts_force_refresh && $this->cached_google_font_file_is_valid($file_path)) {
            return $file_url;
        }

        if (!$this->prepare_google_fonts_cache_dir($dir)) {
            $this->set_google_fonts_last_build_failure('binary-storage', 'Google Fonts cache directory could not be prepared.', $remote_url);
            return '';
        }

        $temporary = '';
        $native_publication = false;
        try {
            if (!$this->google_fonts_force_refresh && $this->cached_google_font_file_is_valid($file_path)) {
                return $file_url;
            }

            $filesystem = ultracache_get_wp_filesystem();
            $native_publication = is_object($filesystem) && get_class($filesystem) === 'WP_Filesystem_Direct';
            if ($native_publication) {
                $temporary = ultracache_safe_tempnam($dir, 'google-font-binary', 'google-font-binary');
            } elseif (function_exists('wp_tempnam') || ultracache_require_wordpress_admin_include('file.php', 'wp_tempnam')) {
                // Remote filesystem providers receive their existing byte-write
                // contract after the native HTTP transport finishes its local file.
                $temporary = wp_tempnam(basename($file_path));
            }
            if (!is_string($temporary) || '' === $temporary) {
                $this->set_google_fonts_last_build_failure('binary-storage', 'Could not create the temporary Google Fonts download file.', $remote_url);
                return '';
            }

            $response = ultracache_wordpress_http_request_with_execution_timeout(
                $remote_url,
                array(
                    'timeout' => 0,
                    'redirection' => 0,
                    'stream' => true,
                    'filename' => $temporary,
                    'reject_unsafe_urls' => true,
                    'sslverify' => true,
                    'user-agent' => $this->get_google_fonts_remote_user_agent(),
                ),
                true
            );
            if (is_wp_error($response)) {
                $this->set_google_fonts_last_build_failure('binary-fetch', $response->get_error_message(), $remote_url);
                return '';
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            if (200 !== $code) {
                $this->set_google_fonts_last_build_failure('binary-fetch', 'Google Fonts binary fetch returned HTTP ' . (string) $code . '.', $remote_url);
                return '';
            }
            // A WordPress HTTP short-circuit filter may supply its complete body
            // instead of writing the requested stream. Retain that response API;
            // the normal native transfer already populated the file without it.
            $supplied_body = wp_remote_retrieve_body($response);
            clearstatcache(true, $temporary);
            if (is_string($supplied_body) && '' !== $supplied_body && 0 === filesize($temporary)) {
                $written = @file_put_contents($temporary, $supplied_body);
                if ($written !== strlen($supplied_body)) {
                    $error = error_get_last();
                    $this->set_google_fonts_last_build_failure('binary-storage', 'Could not stage the supplied Google Fonts response body: ' . (string) ($error['message'] ?? 'incomplete write'), $remote_url);
                    return '';
                }
            }
            unset($supplied_body);
            if (!$this->cached_google_font_file_is_valid($temporary, $extension)) {
                $this->set_google_fonts_last_build_failure('binary-container', 'The downloaded Google Fonts file is not a complete valid ' . $extension . ' container.', $remote_url);
                return '';
            }

            if (!$this->prepare_google_fonts_cache_dir($dir)) {
                $this->set_google_fonts_last_build_failure('binary-storage', 'Google Fonts cache directory became unavailable before font write.', $remote_url);
                return '';
            }

            if ($native_publication) {
                // The verified staging file already shares the cache filesystem.
                // Rename publishes those complete bytes without buffering them.
                $published = $this->with_google_fonts_publication_source($file_path, static function () use ($filesystem, $temporary, $file_path) {
                    return $filesystem->chmod($temporary, FS_CHMOD_FILE)
                        && ultracache_safe_rename($temporary, $file_path, 'google-font-binary');
                });
            } else {
                // WP_Filesystem remote providers expose string writes. Preserve
                // that supported path without imposing a total font-size veto.
                $body = file_get_contents($temporary);
                $published = is_string($body) && $this->publish_google_fonts_asset($file_path, $body, 'google-font-binary');
            }
            if (!$published) {
                $this->set_google_fonts_last_build_failure('binary-write', 'Could not write the localized Google Fonts font file.', $remote_url);
                return '';
            }

            return $file_url;
        } finally {
            if (is_string($temporary) && '' !== $temporary) {
                if ($native_publication) { ultracache_safe_unlink($temporary, 'google-font-binary temporary cleanup'); }
                else { wp_delete_file($temporary); }
            }
        }
    }


    /** Font files own their writer; page-derived CSS retains page publication checks. */
    private function with_google_fonts_publication_source($path, callable $publish)
    {
        // Downloaded fonts and their source CSS are optimization output. A page
        // purge must not reject a completed font transfer or remove its bytes.
        if (ultracache_path_has_dir_prefix(wp_normalize_path($path), wp_normalize_path($this->get_google_fonts_cache_dir()))) {
            $result = Ultra_Cache_Storage_Lifecycle::with_current_configuration(fn() => ultracache_filesystem_exclusive_write($path, 'google-fonts-publication', function () use ($publish) {
                if ($this->google_fonts_background_build) { $this->assert_google_fonts_background_settings_current(); }
                if (true !== Ultra_Cache_Storage_Lifecycle::request_write_is_current()) { return false; }
                return $publish();
            }));
            return !is_wp_error($result) && $result;
        }
        $lock = $this->acquire_page_cache_variant_family_lock($path);
        if (empty($lock['acquired'])) {
            $this->require_current_collector_publication();
            throw new RuntimeException('Font publication ownership is unavailable.');
        }
        try {
            return $this->with_cache_file_publication_owner($path, function () use ($publish) {
                if ($this->google_fonts_background_build) {
                    $this->assert_google_fonts_background_settings_current();
                }
                return $publish();
            });
        } finally { $this->release_page_cache_variant_family_lock($lock); }
    }

    /** Keep provider move/restore on one target together; network builds are independent. */
    private function publish_google_fonts_asset($path, $contents, $context)
    {
        $publish = static function () use ($path, $contents, $context) {
            return ultracache_safe_publish_asset($path, $contents, $context);
        };
        $filesystem = ultracache_get_wp_filesystem();
        return $this->with_google_fonts_publication_source($path, static function () use ($filesystem, $path, $context, $publish) {
            return (!is_object($filesystem) || get_class($filesystem) === 'WP_Filesystem_Direct')
                ? $publish() : ultracache_filesystem_exclusive_write($path, $context, $publish);
        });
    }


    private function get_google_fonts_cache_dir()
    {
        return ultracache_generated_asset_dir('google-fonts');
    }


    private function get_google_fonts_cache_url_base()
    {
        return $this->get_google_fonts_cache_root_relative_url_base();
    }


    private function get_google_fonts_cache_root_relative_url_base()
    {
        $path = ultracache_generated_asset_public_path('google-fonts');
        if ('' === $path) {
            return '';
        }

        $path = '/' . ltrim($path, '/');
        return trailingslashit($path);
    }


    private function normalize_google_fonts_cache_url_for_css($url)
    {
        $url = trim(html_entity_decode((string) $url, ENT_QUOTES, 'UTF-8'));
        if ('' === $url) {
            return '';
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ('' === $path && 0 === strpos($url, '/')) {
            $path = strtok($url, '?');
            if (false === $path) {
                $path = $url;
            }
        }

        if ('' === $path) {
            return '';
        }

        $cache_base = untrailingslashit($this->get_google_fonts_cache_root_relative_url_base());
        if (0 !== strpos($path, $cache_base . '/')) {
            return '';
        }

        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        return $path . ('' !== $query ? ('?' . $query) : '');
    }


    private function normalize_google_fonts_cache_urls_in_css($css)
    {
        $css = (string) $css;
        if ('' === $css || false === stripos($css, 'uploads/ultracache/google-fonts')) {
            return $css;
        }

        return $this->safe_google_fonts_preg_replace_callback('/url\(([^)]+)\)/i', function ($matches) {
            $raw = trim((string) $matches[1]);
            $trimmed = trim($raw, " \t\n\r\0\x0B\"'");
            $local = $this->normalize_google_fonts_cache_url_for_css($trimmed);
            if ('' === $local) {
                return (string) $matches[0];
            }

            return 'url("' . esc_url_raw($local) . '")';
        }, $css);
    }


    private function normalize_google_fonts_cache_css_file($css_file, $css = null)
    {
        $css_file = (string) $css_file;
        if ('' === $css_file || !is_readable($css_file)) {
            return false;
        }

        if (null === $css) { $css = ultracache_guarded_asset_file_get_contents($css_file, 'font-css', 'google-fonts-css-normalize', true); }
        if (!is_string($css) || '' === $css || false === stripos($css, 'uploads/ultracache/google-fonts')) {
            return false;
        }

        $normalized = $this->normalize_google_fonts_cache_urls_in_css($css);
        $font_display_stats = array();
        $normalized = $this->normalize_font_face_display_in_css($normalized, $font_display_stats, true);
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $normalized = ultracache_strip_source_mapping_url_comments($normalized);
        }
        if (!is_string($normalized) || $normalized === $css) {
            return false;
        }

        return $this->publish_google_fonts_asset($css_file, $normalized, 'google-fonts-css-normalize');
    }


    private function get_google_fonts_remote_user_agent()
    {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36';
    }


    private function get_optimized_font_css_asset_for_current_request($url)
    {
        static $request_assets = array();

        $source_url = $this->normalize_public_resource_url($url);
        if ('' === $source_url) {
            return array();
        }

        if (array_key_exists($source_url, $request_assets)) {
            return is_array($request_assets[$source_url]) ? $request_assets[$source_url] : array();
        }

        $normalized_path = strtolower((string) wp_parse_url($source_url, PHP_URL_PATH));
        if (ultracache_generated_asset_reference_matches($normalized_path, array('css-bundles', 'font-css', 'optimized-css'))) {
            $request_assets[$source_url] = array();
            return array();
        }

        /*
         * CSS Bundle Exclusions only protect a stylesheet from being merged into
         * generated CSS bundles. They should not opt that stylesheet out of other
         * safe CSS optimizations. Build a current-request optimized copy only for
         * the explicit local stylesheet links present in this HTML, then keep that
         * CSS as a separate link. This avoids a broad filesystem scan while still
         * allowing excluded local CSS to receive font-display/URL normalization.
         */
        $policy = $this->get_font_optimization_policy();
        $failure = '';
        $asset = !empty($policy['font_display_css'])
            ? $this->get_runtime_font_css_asset($source_url, $failure, false)
            : $this->build_optimized_font_css_asset($source_url);
        if (!empty($asset['css_url'])) {
            $this->remember_runtime_font_css_url_mapping($source_url, (string) $asset['css_url']);
            $request_assets[$source_url] = $asset;
            return $request_assets[$source_url];
        }

        $request_assets[$source_url] = array();
        return array();
    }


    /** The original URL is a provider identity, never a caller-selected egress host. */
    private function google_font_original_source_url($source)
    {
        $parts = is_string($source) ? wp_parse_url($source) : false;
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!is_array($parts) || !in_array($scheme, array('http', 'https'), true)
            || 'fonts.googleapis.com' !== strtolower((string) ($parts['host'] ?? ''))
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== ('https' === $scheme ? 443 : 80))
            || preg_match('/[\x00-\x20\x7f\\\\]/', $source)) {
            return new WP_Error('google_font_integrity_source', __('A Google Fonts HTTP or HTTPS stylesheet URL without credentials or a nondefault port is required.', 'ultracache'), array('status' => 400));
        }
        // Preserve the ORIGINAL query bytes, ordering, repeated families and text.
        // Only the known provider's transport/authority is normalized to HTTPS.
        $fetch_url = 'https://fonts.googleapis.com' . ($parts['path'] ?? '/');
        if (isset($parts['query'])) { $fetch_url .= '?' . $parts['query']; }
        return $fetch_url;
    }

    /** Use the same supported source-metadata grammar for every Google path. */
    private function google_font_source_integrity_hashes($integrity)
    {
        $hashes = array();
        $metadata = is_string($integrity) ? preg_replace('/^[\x09-\x0D\x20]+|[\x09-\x0D\x20]+$/', '', $integrity) : '';
        foreach (preg_split('/[\t\n\f\r ]+/', $metadata) as $token) {
            if (preg_match('/^(sha256|sha384|sha512)-([A-Za-z0-9+\/_=-]+)(?:\?[^\s]*)?$/iD', $token, $match)) {
                $hashes[strtolower($match[1])][] = base64_decode(strtr($match[2], '-_', '+/'), true);
            }
        }
        return $hashes;
    }

    /** Read original CSS only; no font download or generated publication. */
    private function read_google_font_original_source($source, $integrity, $user_agent, $accept_language, $origin, $require_integrity)
    {
        $fetch_url = $this->google_font_original_source_url($source);
        if (is_wp_error($fetch_url)) { return $fetch_url; }
        $hashes = $this->google_font_source_integrity_hashes($integrity);
        if ($require_integrity && empty($hashes)) {
            return new WP_Error('google_font_integrity_metadata', __('Supported nonempty stylesheet integrity metadata is required.', 'ultracache'), array('status' => 400));
        }
        if (!is_string($user_agent) || !is_string($accept_language) || !is_string($origin)
            || preg_match('/[\r\n]/', $user_agent . $accept_language . $origin)) {
            return new WP_Error('google_font_integrity_headers', __('The actual stylesheet request headers are invalid.', 'ultracache'), array('status' => 400));
        }
        $headers = array('Accept' => 'text/css,*/*;q=0.1');
        if ('' !== $accept_language) { $headers['Accept-Language'] = $accept_language; }
        if ('' !== $origin) { $headers['Origin'] = $origin; }
        $response = ultracache_wordpress_http_request_with_execution_timeout($fetch_url, array(
            'timeout' => 0, 'redirection' => 0, 'reject_unsafe_urls' => true, 'sslverify' => true,
            'user-agent' => $user_agent, 'headers' => $headers,
        ), true);
        if (is_wp_error($response)) {
            return new WP_Error('google_font_integrity_fetch', $response->get_error_message(), array('status' => 502, 'cause' => $response->get_error_code()));
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if (200 !== $status) {
            return new WP_Error('google_font_integrity_http', sprintf(__('Google Fonts returned HTTP %d.', 'ultracache'), $status), array('status' => 502, 'responseStatus' => $status));
        }
        $mime = strtolower(trim(explode(';', (string) wp_remote_retrieve_header($response, 'content-type'))[0]));
        if ('text/css' !== $mime) {
            return new WP_Error('google_font_integrity_mime', __('Google Fonts did not return a CSS Content-Type.', 'ultracache'), array('status' => 502, 'contentType' => $mime));
        }
        if (!is_array($response) || !isset($response['body']) || !is_string($response['body'])) {
            return new WP_Error('google_font_integrity_read', __('The original Google Fonts stylesheet bytes could not be read.', 'ultracache'), array('status' => 502));
        }
        $css = $response['body'];
        $strongest = isset($hashes['sha512']) ? 'sha512' : (isset($hashes['sha384']) ? 'sha384' : 'sha256');
        if (!empty($hashes) && !in_array(hash($strongest, $css, true), $hashes[$strongest], true)) {
            return new WP_Error('google_font_integrity_mismatch', __('The original Google Fonts stylesheet does not match its strongest supplied integrity hash.', 'ultracache'), array('status' => 409, 'algorithm' => $strongest));
        }
        $cors = array('allowOrigin' => (string) wp_remote_retrieve_header($response, 'access-control-allow-origin'),
            'allowCredentials' => (string) wp_remote_retrieve_header($response, 'access-control-allow-credentials'));
        return array('css' => $css, 'fetch_url' => $fetch_url, 'cors' => $cors,
            'source_integrity_verified' => !empty($hashes));
    }

    /** Prepare only a validated Google source, without a URL-only variant cache. */
    public function prepare_google_font_display_integrity_source($source, $integrity, $user_agent, $accept_language = '', $origin = '')
    {
        $policy = $this->get_font_optimization_policy();
        if (empty($policy['font_display']) && empty($policy['google_fonts_local'])) {
            return array('status' => 'unchanged', 'source' => $source, 'reason' => 'font-display-off');
        }
        $original = $this->read_google_font_original_source($source, $integrity, $user_agent, $accept_language, $origin, true);
        if (is_wp_error($original)) { return $original; }
        $css = $original['css']; $fetch_url = $original['fetch_url']; $cors = $original['cors'];
        $stats = array();
        $target_source_base = $fetch_url;
        if (!empty($policy['google_fonts_local']) && '' !== $css) {
            $this->clear_google_fonts_last_build_failure();
            $target_css = $this->build_local_google_fonts_css($css, $fetch_url, hash('sha256', $css));
            if ('' === $target_css) {
                $failure = $this->get_google_fonts_last_build_failure();
                return new WP_Error('google_font_integrity_localize', (string) ($failure['message'] ?? __('The validated Google Fonts CSS could not be localized.', 'ultracache')), array('status' => 503, 'stage' => $failure['stage'] ?? 'localization'));
            }
            // The localization builder already resolved remote source URLs;
            // its root-relative cache references belong to this site's origin.
            $target_source_base = home_url('/');
        } else {
            $target_css = $this->normalize_font_face_display_in_css($css, $stats, true, $fetch_url);
        }
        if ($target_css === $css) {
            return array('status' => 'unchanged', 'source' => $source, 'reason' => 'no-selected-font-change', 'cors' => $cors);
        }
        $target_css = $this->normalize_protocol_relative_urls_in_css($target_css, $target_source_base);
        $identity = hash('sha256', $target_css);
        $name = 'css-font-google-sri-' . $identity . '.css';
        $dir = ultracache_generated_asset_dir('optimized-css');
        $target = ultracache_generated_asset_url('optimized-css', $name);
        if ('' === $dir || '' === $target || (!is_dir($dir) && !ultracache_safe_mkdir($dir, 0755, true, 'google-font-integrity-css'))) {
            return new WP_Error('google_font_integrity_storage', __('The generated Google Fonts CSS directory is unavailable.', 'ultracache'), array('status' => 503));
        }
        $file = $dir . $name;
        if (!$this->publish_google_fonts_asset($file, $target_css, 'google-font-integrity-css')) {
            return new WP_Error('google_font_integrity_publish', __('The validated Google Fonts stylesheet could not be published.', 'ultracache'), array('status' => 503));
        }
        $actual = ultracache_guarded_asset_file_get_contents($file, 'optimized-css', 'google-font-integrity-verify', true);
        if (!is_string($actual)) {
            return new WP_Error('google_font_integrity_target_read', __('The generated Google Fonts stylesheet could not be read.', 'ultracache'), array('status' => 503));
        }
        if (!hash_equals($identity, hash('sha256', $actual))) {
            return new WP_Error('google_font_integrity_target_mismatch', __('The generated Google Fonts stylesheet bytes do not match their content identity.', 'ultracache'), array('status' => 409));
        }
        $digests = array('source' => array(), 'target' => array());
        foreach (array('sha256', 'sha384', 'sha512') as $algorithm) {
            $digests['source'][$algorithm] = base64_encode(hash($algorithm, $css, true));
            $digests['target'][$algorithm] = base64_encode(hash($algorithm, $actual, true));
        }
        return array('status' => 'ready', 'source' => $source, 'target' => $target, 'integrity' => $digests, 'cors' => $cors);
    }

    /** Authorize an already-built Local Google resource without building on a visitor request. */
    public function prepare_google_font_local_source($source, $integrity, $user_agent, $accept_language = '', $origin = '', $cross_origin = null)
    {
        $policy = $this->get_font_optimization_policy();
        if (empty($policy['google_fonts_local'])) {
            return array('status' => 'unchanged', 'source' => $source, 'reason' => 'google-local-off');
        }
        if (!is_string($integrity) || (null !== $cross_origin && !is_string($cross_origin))) {
            return new WP_Error('google_font_local_metadata', __('The original LINK integrity and crossorigin metadata are invalid.', 'ultracache'), array('status' => 400));
        }
        $fetch_url = $this->google_font_original_source_url($source);
        if (is_wp_error($fetch_url)) { return $fetch_url; }
        // The ordinary admin builder keys both CSS and font dependencies by this
        // exact normalized URL. The key locates bytes; it does not authorize them.
        $group = md5($this->append_google_fonts_display_swap($fetch_url));
        $directory = $this->get_google_fonts_cache_dir();
        $url_base = $this->get_google_fonts_cache_url_base();
        if ('' === $directory || '' === $url_base) {
            return new WP_Error('google_font_local_prebuilt_storage', __('The existing Google Fonts cache location is unavailable.', 'ultracache'), array('status' => 503));
        }
        $file = $directory . $group . '.css';
        $cached_css = $this->read_usable_google_fonts_css_file($file);
        if ('' === $cached_css) {
            return new WP_Error('google_font_local_prebuilt_missing', __('The selected Google stylesheet has no usable prebuilt local CSS and font dependencies. Rebuild the Google Fonts cache from its scan URL.', 'ultracache'), array('status' => 409, 'stage' => 'prebuilt-source'));
        }
        // Ordinary no-CORS CSS has no original SRI/CORS constraint. The
        // selected admin-built usable resource is its existing Local authority;
        // do not make its availability depend on a fresh provider response.
        if (null === $cross_origin && empty($this->google_font_source_integrity_hashes($integrity))) {
            $target_digests = array();
            foreach (array('sha256', 'sha384', 'sha512') as $algorithm) {
                $target_digests[$algorithm] = base64_encode(hash($algorithm, $cached_css, true));
            }
            return array('status' => 'ready', 'source' => $source,
                'target' => $url_base . $group . '.css', 'integrity' => array('target' => $target_digests),
                'cache' => 'prebuilt', 'sourceIntegrityVerified' => false,
                'sourceValidation' => 'not-required-no-source-constraint');
        }
        $original = $this->read_google_font_original_source($source, $integrity, $user_agent, $accept_language, $origin, false);
        if (is_wp_error($original)) { return $original; }
        $cors = $original['cors'];
        // No-SRI absent crossorigin is native no-CORS stylesheet loading. A
        // supported source hash or explicit CORS setting retains original CORS.
        if ($original['source_integrity_verified'] || null !== $cross_origin) {
            if (null === $cross_origin) {
                return new WP_Error('google_font_integrity_cors', __('The original cross-origin stylesheet requires a crossorigin attribute for native integrity validation.', 'ultracache'), array('status' => 409, 'stage' => 'missing-crossorigin'));
            }
            $page = wp_parse_url($origin);
            if (!is_array($page) || empty($page['host']) || empty($page['scheme'])
                || !in_array(strtolower($page['scheme']), array('http', 'https'), true)
                || isset($page['user']) || isset($page['pass']) || isset($page['query']) || isset($page['fragment'])
                || !empty($page['path'])) {
                return new WP_Error('google_font_integrity_origin', __('The actual request Origin is unavailable for original stylesheet CORS validation.', 'ultracache'), array('status' => 409));
            }
            $credentials = 'use-credentials' === strtolower($cross_origin);
            if ($credentials ? ($cors['allowOrigin'] !== $origin || 'true' !== $cors['allowCredentials'])
                : ('*' !== $cors['allowOrigin'] && $origin !== $cors['allowOrigin'])) {
                return new WP_Error('google_font_integrity_cors', __('The original Google stylesheet does not satisfy this LINK\'s cross-origin requirements.', 'ultracache'), array('status' => 409, 'stage' => $credentials ? 'credentialed-crossorigin' : 'anonymous-crossorigin'));
            }
        }
        // Transform only in memory with the exact existing admin algorithm and
        // validated existing group files. This mode never invokes a downloader.
        $expected = $this->build_local_google_fonts_css($original['css'], $original['fetch_url'], $group, true);
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $expected = ultracache_strip_source_mapping_url_comments($expected);
        }
        if ('' === $expected || $expected !== $cached_css) {
            return new WP_Error('google_font_local_prebuilt_mismatch', __('The existing local Google stylesheet does not match this original source and its prebuilt font files. Rebuild the Google Fonts cache for this source variant.', 'ultracache'), array('status' => 409, 'stage' => 'prebuilt-content'));
        }
        $digests = array('source' => array(), 'target' => array());
        foreach (array('sha256', 'sha384', 'sha512') as $algorithm) {
            $digests['source'][$algorithm] = base64_encode(hash($algorithm, $original['css'], true));
            $digests['target'][$algorithm] = base64_encode(hash($algorithm, $cached_css, true));
        }
        return array('status' => 'ready', 'source' => $source,
            'target' => $url_base . $group . '.css',
            'integrity' => $digests, 'cors' => $cors, 'cache' => 'prebuilt',
            'sourceIntegrityVerified' => $original['source_integrity_verified']);
    }

    public function prepare_runtime_font_css_source($url, $display_only = false)
    {
        $policy = $this->get_font_optimization_policy();
        $source = $this->normalize_public_resource_url($url);
        // Use the existing public local-CSS mapping/read contract. Never read a
        // PHP/config file as CSS or turn a browser URL into a remote HTTP fetch.
        $path = ultracache_local_path_from_public_url($source, array('css'));
        if ('' === $source || '' === $path) {
            return new WP_Error('runtime_font_css_source', __('The stylesheet URL does not map to a local CSS file.', 'ultracache'), array('status' => 400));
        }
        if (empty($policy['font_css_links'])) {
            return array('status' => 'unchanged', 'source' => $source, 'reason' => 'font-transformations-off');
        }
        if ($display_only) {
            // Font Display needs source descriptors, not URL rewriting or a
            // generated stylesheet. Read the same bounded local CSS/imports.
            $faces = array(); $warnings = array(); $seen = array(); $pending = array($source);
            while ($pending && !empty($policy['font_display_css'])) {
                $current = array_pop($pending);
                if (isset($seen[$current])) { continue; }
                $seen[$current] = true;
                $current_path = ultracache_local_path_from_public_url($current, array('css'));
                $css = '' !== $current_path ? ultracache_guarded_asset_file_get_contents($current_path, 'font-css', 'runtime_font_display_source', true) : false;
                if (!is_string($css)) {
                    if ($current === $source) {
                        return new WP_Error('runtime_font_css_source', __('The local font stylesheet could not be read.', 'ultracache'), array('status' => 500));
                    }
                    $warnings[] = array('url' => $current, 'message' => 'Imported local font CSS could not be read for Font Display.');
                    continue;
                }
                $faces = array_merge($faces, $this->runtime_font_display_faces($css));
                foreach ($this->runtime_font_css_imports($css, $current) as $import) { $pending[] = $import['url']; }
            }
            return array('status' => 'ready', 'source' => $source, 'displayFaces' => $faces, 'warnings' => $warnings);
        }
        $failure = '';
        $asset = $this->get_runtime_font_css_asset($source, $failure);
        if ('' !== $failure) {
            return new WP_Error('runtime_font_css_build', sprintf(__('Runtime font CSS preparation failed: %s.', 'ultracache'), $failure), array('status' => 500));
        }
        if (empty($asset['css_url'])) {
            return array('status' => 'unchanged', 'source' => $source, 'reason' => 'no-selected-font-change', 'warnings' => $asset['warnings'] ?? array());
        }
        // A registry write records discovery for future page preparation. Its
        // own real failure must not veto an already generated usable stylesheet.
        $inventory_saved = Ultra_Cache_WP::record_css_rewrite_map($source, $asset['css_url'], array(
            'source_path' => $path, 'generated_path' => $asset['file'],
            'optimization_type' => 'runtime-font-css', 'content_hash' => md5_file($asset['file']),
        ));
        return array('status' => 'ready', 'source' => $source,
            'target' => $asset['css_url'], 'integrity' => $asset['integrity'], 'inventorySaved' => $inventory_saved,
            'displayFaces' => $asset['displayFaces'] ?? array(), 'warnings' => $asset['warnings'] ?? array());
    }

    private function build_optimized_font_css_asset($url, $runtime = false, &$failure = null, $prepare_only = false, $source_css = null)
    {
        $failure = '';
        $source_url = $this->normalize_public_resource_url($url);
        if ('' === $source_url) {
            return array();
        }

        $source_path = $this->resolve_local_path_from_public_url($source_url);
        if ('' === $source_path || !is_readable($source_path)) {
            $failure = 'source-read';
            return array();
        }

        $source_path_normalized = str_replace('\\', '/', $source_path);
        if (ultracache_generated_asset_local_path_matches($source_path_normalized, array('css-bundles', 'font-css', 'optimized-css'))) {
            return array();
        }

        $css = is_string($source_css) ? $source_css : ultracache_guarded_asset_file_get_contents($source_path, 'font-css', 'build_optimized_font_css_asset', true);
        if (!is_string($css)) {
            $failure = 'source-read';
            return array();
        }
        if ('' === $css) {
            return array();
        }

        $settings = $this->get_settings();
        $policy = $this->get_font_optimization_policy($settings);
        $has_font_faces = false !== stripos($css, '@font-face');
        $has_google_imports = false !== stripos($css, 'fonts.googleapis.com');
        if (!$has_font_faces && !$has_google_imports) {
            return array();
        }
        if (empty($policy['local_font_css_rewrite']) && (empty($policy['google_fonts_local']) || !$has_google_imports)) {
            return array();
        }

        $has_missing_font_display = !empty($policy['font_display_css']) && $this->css_has_font_face_requiring_display_normalization($css, $source_url);
        $google_import_stats = array();
        $url_normalized_source = '';
        $optimized_css = $this->rewrite_self_hosted_font_css_content($css, $source_url, $google_import_stats, !empty($policy['font_display_css']), $url_normalized_source);
        $font_content_changed = $optimized_css !== $url_normalized_source;
        $google_imports_localized = !empty($google_import_stats['localized']);
        $google_imports_changed = $optimized_css !== $css && !empty($google_import_stats['found']);
        $delayed_font_css = '';
        $delayed_font_families = array();
        $delayed_font_patterns = array();
        $delayed_font_count = 0;
        $preserve_mixed_css_for_delayed_icon_fonts = false;
        $font_source_parts = $has_missing_font_display ? ultracache_extract_font_face_blocks_from_css($css, $source_url) : array();
        $preserve_mixed_css_for_font_display = $has_missing_font_display && !empty($font_source_parts['hasNonFontCss']);
        $preserve_mixed_css_for_self_hosted = false;

        if (!$runtime && !empty($policy['delay_icon_fonts'])) {
            $font_split = $this->split_delayed_icon_font_faces_from_css($optimized_css, $source_url, $settings);
            if (!empty($font_split['delayedCount']) && is_string($font_split['body'])) {
                $optimized_css = (string) $font_split['body'];
                $delayed_font_css = (string) ($font_split['delayedCss'] ?? '');
                $delayed_font_families = array_values(array_unique(array_map('strval', (array) ($font_split['families'] ?? array()))));
                $delayed_font_patterns = array_values(array_unique(array_map('strval', (array) ($font_split['patterns'] ?? array()))));
                $delayed_font_count = max(0, (int) ($font_split['delayedCount'] ?? 0));
                $preserve_mixed_css_for_delayed_icon_fonts = true;
            }
        }

        // Without a selected transformation, keep the source link and its bytes.
        // An empty Delay list does not request general font normalization.
        if (empty($policy['self_hosted_css']) && !$has_missing_font_display && !$google_imports_changed && !$preserve_mixed_css_for_delayed_icon_fonts) {
            return array();
        }

        $font_css_optimization_stats = array();
        if (!empty($policy['self_hosted_css']) && function_exists('ultracache_optimize_generated_font_css')) {
            $font_css_optimization = ultracache_optimize_generated_font_css($optimized_css, $source_url);
            if (is_array($font_css_optimization) && isset($font_css_optimization['stats']) && is_array($font_css_optimization['stats'])) {
                $font_css_optimization_stats = $font_css_optimization['stats'];
            }
            if (!empty($font_css_optimization_stats['nonFontCssDetected'])) {
                $preserve_mixed_css_for_self_hosted = true;
                $font_css_optimization_stats['mixedCssPreservedForSelfHostedOptimization'] = true;
            }
            if (is_array($font_css_optimization) && isset($font_css_optimization['css']) && is_string($font_css_optimization['css'])) {
                $optimized_css = $font_css_optimization['css'];
            }
        }

        if ($preserve_mixed_css_for_delayed_icon_fonts) {
            $font_css_optimization_stats = array(
                'sourceUrl' => $source_url,
                'mixedCssPreservedForDelayedIconFonts' => true,
                'delayedIconFontFaceBlocks' => $delayed_font_count,
                'delayedIconFontFamilies' => $delayed_font_families,
                'delayedIconFontPatterns' => $delayed_font_patterns,
                'beforeBytes' => strlen($css),
                'afterBytes' => strlen((string) $optimized_css),
            );
            $optimized_css = (string) $optimized_css;
            if ('' === trim($optimized_css)) {
                $optimized_css = '/* UltraCache delayed all matching icon @font-face blocks from this stylesheet. */';
            }
            $optimized_css = "/* UltraCache delayed icon font active CSS: preserved source CSS with in-place delayed icon @font-face blocks. */
" . $optimized_css;
        }

        if (!$runtime && !$font_content_changed && !$delayed_font_count
            && empty($font_css_optimization_stats['fontDisplayAdded'])
            && empty($font_css_optimization_stats['duplicateSrcRemoved'])) {
            // Relative URLs already work at the original location. Do not copy
            // complete layout CSS merely to relocate URLs or minify a font block.
            // Keep optional ordered consolidation working.
            return array(
                'css_url' => $source_url,
                'file' => $source_path,
                'sourceUrl' => $source_url,
                'sourceUnchanged' => true,
                'activeCssIsMixed' => $preserve_mixed_css_for_self_hosted,
            );
        }

        // Unchanged sources are handled by the final bundle or standalone media
        // producer. Publish this font copy only when its font work is needed.
        $css_image_rewrite_stats = array();
        if (method_exists($this, 'rewrite_stylesheet_css_image_urls_for_media_optimization')) {
            $optimized_css = $this->rewrite_stylesheet_css_image_urls_for_media_optimization((string) $optimized_css, $source_url, $css_image_rewrite_stats);
        }

        $preserve_mixed_css_for_google_imports = !empty($google_imports_changed);

        if ('' === trim((string) $optimized_css) || (false === stripos((string) $optimized_css, '@font-face') && '' === trim($delayed_font_css) && empty($preserve_mixed_css_for_google_imports) && empty($css_image_rewrite_stats['cssImageUrlsRewritten']))) {
            return array();
        }

        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $optimized_css = ultracache_strip_source_mapping_url_comments($optimized_css);
        }

        $hash = md5($source_url . '|' . md5($optimized_css));
        $active_css_is_mixed = !empty($preserve_mixed_css_for_delayed_icon_fonts) || !empty($preserve_mixed_css_for_google_imports) || !empty($preserve_mixed_css_for_font_display) || $preserve_mixed_css_for_self_hosted;
        $asset_dir_slug = $active_css_is_mixed ? 'optimized-css' : 'font-css';
        $asset_file_prefix = $active_css_is_mixed ? 'css-font-mix-' : '';
        if ($prepare_only) {
            return array('preparedCss' => $optimized_css, 'bucket' => $asset_dir_slug);
        }
        $write_reason = !empty($preserve_mixed_css_for_google_imports) ? 'optimized active css with localized Google Fonts imports' : ($preserve_mixed_css_for_self_hosted ? 'optimized active css with self-hosted font changes' : (!empty($preserve_mixed_css_for_font_display) ? 'optimized active css with font-display patches' : ($active_css_is_mixed ? 'optimized active css with in-place delayed icon font-face blocks' : 'optimized font css')));

        /*
         * 2.56.198: /font-css/ is reserved for actual font-only or delayed
         * font-face CSS. When Delay icon font-face blocks preserves a mixed
         * theme/plugin stylesheet after extracting icon @font-face blocks, keep
         * the active non-font CSS under /optimized-css/ instead. Otherwise tools
         * such as Lighthouse correctly flag a large render stylesheet, but show
         * it misleadingly as font-css.
         */
        $dir = ultracache_generated_asset_dir($asset_dir_slug);
        if ('' === $dir) {
            $failure = 'asset-directory';
            return array();
        }
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        $index_file = $dir . 'index.php';
        if (!file_exists($index_file)) {
            ultracache_safe_file_put_contents($index_file, "<?php
// Silence is golden.
");
        }

        $filename = $asset_file_prefix . $hash . '.css';
        $file = $dir . $filename;
        if (!file_exists($file) || md5_file($file) !== md5($optimized_css)) {
            if (false === $this->publish_google_fonts_asset($file, $optimized_css, $write_reason)) {
                $failure = 'asset-write';
                return array();
            }
        }
        clearstatcache(true, $file);
        if (!is_readable($file) || filesize($file) <= 0) {
            $failure = 'asset-read';
            return array();
        }

        $asset = array(
            'css_url'      => ultracache_generated_asset_url($asset_dir_slug, $filename),
            'file'         => $file,
            'sourceBytes'  => strlen($css),
            'cssBytes'     => strlen($optimized_css),
        );
        if ($active_css_is_mixed) {
            $asset['activeCssIsMixed'] = true;
            $asset['activeCssBucket'] = $asset_dir_slug;
        }
        if (!empty($preserve_mixed_css_for_google_imports)) {
            $asset['googleFontsImportOptimization'] = array(
                'sourceUrl' => $source_url,
                'found' => (int) ($google_import_stats['found'] ?? 0),
                'localized' => (int) ($google_import_stats['localized'] ?? 0),
                'remainingRemote' => (int) ($google_import_stats['remainingRemote'] ?? 0),
                'displaySwapOnly' => (int) ($google_import_stats['displaySwapOnly'] ?? 0),
                'beforeBytes' => strlen($css),
                'afterBytes' => strlen((string) $optimized_css),
            );
        }
        if (!empty($font_css_optimization_stats)) {
            $asset['fontCssOptimization'] = $font_css_optimization_stats;
        }
        if (!empty($css_image_rewrite_stats['cssImageUrlsRewritten'])) {
            $asset['cssImageUrlOptimization'] = array(
                'sourceUrl' => $source_url,
                'scanned' => max(0, (int) ($css_image_rewrite_stats['cssImageUrlsScanned'] ?? 0)),
                'rewritten' => max(0, (int) ($css_image_rewrite_stats['cssImageUrlsRewritten'] ?? 0)),
                'imageSet' => max(0, (int) ($css_image_rewrite_stats['cssImageUrlsImageSet'] ?? 0)),
                'skipped' => max(0, (int) ($css_image_rewrite_stats['cssImageUrlsSkipped'] ?? 0)),
            );
        }

        if ('' !== trim($delayed_font_css)) {
            $delayed_font_content = trim($delayed_font_css) . "
";
            if (function_exists('ultracache_strip_source_mapping_url_comments')) {
                $delayed_font_content = trim(ultracache_strip_source_mapping_url_comments($delayed_font_content)) . "
";
            }
            if (!empty($policy['self_hosted_css']) && false !== stripos($delayed_font_content, '.ttf')) {
                // 2.56.197: delayed standalone font-css output must get the
                // same local TTF -> WOFF2/WOFF sibling cleanup as the render path.
                $delayed_font_content = $this->rewrite_font_face_ttf_sources_to_preferred_formats($delayed_font_content, $source_url);
                $delayed_font_content = trim((string) $delayed_font_content) . "
";
            }
            $delayed_font_display_stats = array();
            if (!empty($policy['font_display_css'])) {
                $delayed_font_content = $this->normalize_font_face_display_in_css($delayed_font_content, $delayed_font_display_stats);
            }
            if ('' === trim($delayed_font_content) || false === stripos($delayed_font_content, '@font-face')) {
                if ($active_css_is_mixed) {
                    return array();
                }
            } else {
                /*
                 * 2.56.199: delayed icon-font CSS always belongs in /font-css/,
                 * even when the active preserved stylesheet is stored under
                 * /optimized-css/. The previous build wrote mixed active CSS to
                 * optimized-css but still used that active directory for delayed-*.css,
                 * while the HTML pointed to font-css/delayed-*.css. That created
                 * missing stylesheet refs and broke icon-font glyphs after a clean CSS
                 * rebuild. Keep the extraction atomic: if the delayed font file cannot
                 * be written and verified, do not replace the original stylesheet.
                 */
                $delayed_dir = ultracache_generated_asset_dir('font-css');
                if (!is_dir($delayed_dir)) {
                    wp_mkdir_p($delayed_dir);
                }
                $delayed_index_file = $delayed_dir . 'index.php';
                if (!file_exists($delayed_index_file)) {
                    ultracache_safe_file_put_contents($delayed_index_file, "<?php
// Silence is golden.
");
                }
                $delayed_font_hash = md5($source_url . '|delayed|' . md5($delayed_font_content));
                $delayed_font_filename = 'delayed-' . $delayed_font_hash . '.css';
                $delayed_font_file = $delayed_dir . $delayed_font_filename;
                if (!file_exists($delayed_font_file) || md5_file($delayed_font_file) !== md5($delayed_font_content)) {
                    $this->publish_google_fonts_asset($delayed_font_file, $delayed_font_content, 'delayed optimized font css');
                }
                clearstatcache(true, $delayed_font_file);
                if (!is_readable($delayed_font_file) || filesize($delayed_font_file) <= 0) {
                    return array();
                }
                $delayed_font_url = ultracache_generated_asset_url('font-css', $delayed_font_filename);
                $asset['delayedFontUrl'] = $delayed_font_url;
                $asset['delayed_font_url'] = $delayed_font_url;
                $asset['delayedFontFile'] = $delayed_font_file;
                $asset['delayedFontFaceBlocks'] = $delayed_font_count;
                $asset['delayedFontFamilies'] = $delayed_font_families;
                $asset['delayedFontPatterns'] = $delayed_font_patterns;
                $this->delayed_font_css_assets_current_request[$source_url] = $asset;
            }
        }

        if (!$runtime && $active_css_is_mixed && class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'record_css_rewrite_map')) {
            Ultra_Cache_WP::record_css_rewrite_map($source_url, (string) $asset['css_url'], array(
                'source_path'       => $source_path,
                'generated_path'    => $file,
                'optimization_type' => 'css-font-mix',
                'content_hash'      => md5((string) $optimized_css),
            ));
        }

        if ($runtime) {
            // Runtime Delay owns its selected faces in the browser. Keep them in
            // this current source copy rather than dropping an undelivered companion.
            $asset['integrity'] = array('source' => array(), 'target' => array());
            foreach (array('sha256', 'sha384', 'sha512') as $algorithm) {
                $asset['integrity']['source'][$algorithm] = base64_encode(hash($algorithm, $css, true));
                $asset['integrity']['target'][$algorithm] = base64_encode(hash($algorithm, $optimized_css, true));
            }
        }
        return $asset;
    }


    private function clear_runtime_font_css_map_cache()
    {
        $this->runtime_font_css_url_map = null;
        $this->runtime_font_css_url_map_current_request = array();

        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'deactivate_css_rewrite_maps_by_optimization_type')) {
            $all_complete = true;
            foreach (array('css-font-mix', 'runtime-font-css') as $type) {
                $complete = false;
                Ultra_Cache_WP::deactivate_css_rewrite_maps_by_optimization_type($type, $complete);
                $all_complete = $complete && $all_complete;
            }
            return $all_complete;
        }
        return true;
    }


    private function get_runtime_local_font_css_url_map()
    {
        if (is_array($this->runtime_font_css_url_map)) {
            return $this->runtime_font_css_url_map;
        }

        $map = array();
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_css_rewrite_maps_by_optimization_type')) {
            $rows = array_merge(Ultra_Cache_WP::get_css_rewrite_maps_by_optimization_type('css-font-mix'),
                Ultra_Cache_WP::get_css_rewrite_maps_by_optimization_type('runtime-font-css'));
            foreach ((array) $rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $source_url = isset($row['source_url']) ? (string) $row['source_url'] : '';
                $generated_url = isset($row['generated_url']) ? (string) $row['generated_url'] : '';
                if ('' !== $source_url && '' !== $generated_url) {
                    $map[$source_url] = $generated_url;
                }
            }
        }

        // These rows provide source inventory, not approval to publish old bytes.
        // Runtime publication derives a new result from current source/options.
        $this->runtime_font_css_url_map = $this->normalize_runtime_font_css_url_map($map);
        return $this->runtime_font_css_url_map;
    }


    private function normalize_runtime_font_css_url_map(array $map)
    {
        $normalized = array();
        foreach ($map as $source_url => $css_url) {
            $source_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $source_url));
            $css_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $css_url));
            if ('' === $source_url || '' === $css_url || $source_url === $css_url) {
                continue;
            }
            $normalized[$source_url] = $css_url;
        }

        ksort($normalized);
        return $normalized;
    }


    private function save_runtime_local_font_css_url_map(array $map)
    {
        $map = $this->normalize_runtime_font_css_url_map($map);
        $this->runtime_font_css_url_map = $map;
        return $map;
    }


    private function remember_runtime_font_css_url_mapping($source_url, $css_url)
    {
        $source_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $source_url));
        $css_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $css_url));
        if ('' === $source_url || '' === $css_url || $source_url === $css_url) {
            return;
        }

        $this->runtime_font_css_url_map_current_request[$source_url] = $css_url;
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'record_css_rewrite_map')) {
            $generated_path = $this->resolve_local_path_from_public_url($css_url);
            $source_path = $this->resolve_local_path_from_public_url($source_url);
            $generated_path_normalized = str_replace('\\', '/', (string) $generated_path);
            if (ultracache_generated_asset_local_path_matches($generated_path_normalized, array('optimized-css'))) {
                Ultra_Cache_WP::record_css_rewrite_map($source_url, $css_url, array(
                    'source_path'       => $source_path,
                    'generated_path'    => $generated_path,
                    'optimization_type' => 'css-font-mix',
                    'content_hash'      => (is_readable($generated_path) ? md5_file($generated_path) : ''),
                ));
            }
        }

        $map = $this->get_runtime_local_font_css_url_map();
        if (isset($map[$source_url]) && $map[$source_url] === $css_url) {
            return;
        }

        $map[$source_url] = $css_url;
        $this->save_runtime_local_font_css_url_map($map);
    }


    private function remember_runtime_font_css_url_mappings(array $map)
    {
        if (empty($map)) {
            return;
        }

        $merged = $this->get_runtime_local_font_css_url_map();
        foreach ($map as $source_url => $css_url) {
            $source_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $source_url));
            $css_url = esc_url_raw((string) $this->normalize_public_resource_url((string) $css_url));
            if ('' === $source_url || '' === $css_url || $source_url === $css_url) {
                continue;
            }
            $this->runtime_font_css_url_map_current_request[$source_url] = $css_url;
            if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'record_css_rewrite_map')) {
                $generated_path = $this->resolve_local_path_from_public_url($css_url);
                $source_path = $this->resolve_local_path_from_public_url($source_url);
                $generated_path_normalized = str_replace('\\', '/', (string) $generated_path);
                if (ultracache_generated_asset_local_path_matches($generated_path_normalized, array('optimized-css'))) {
                    Ultra_Cache_WP::record_css_rewrite_map($source_url, $css_url, array(
                        'source_path'       => $source_path,
                        'generated_path'    => $generated_path,
                        'optimization_type' => 'css-font-mix',
                        'content_hash'      => (is_readable($generated_path) ? md5_file($generated_path) : ''),
                    ));
                }
            }
            $merged[$source_url] = $css_url;
        }

        $this->save_runtime_local_font_css_url_map($merged);
    }


    private function build_combined_local_font_display_patch_asset(array $source_urls)
    {
        $source_urls = array_values(array_unique(array_filter(array_map('strval', $source_urls))));
        if (empty($source_urls)) {
            return array();
        }

        $combined_blocks = array();
        $signature_parts = array();
        $settings = $this->get_settings();
        $stats = array(
            'sourceStylesheets' => 0,
            'fontFaceBlocksScanned' => 0,
            'fontFaceBlocksPatched' => 0,
            'fontDisplayAdded' => 0,
            'duplicateSrcRemoved' => 0,
            'ttfSourcesRemoved' => 0,
            'fontFaceBlocksChanged' => 0,
        );

        foreach ($source_urls as $source_url) {
            $source_url = $this->normalize_public_resource_url($source_url);
            if ('' === $source_url || !$this->is_cacheable_local_url($source_url)) {
                continue;
            }

            $source_path = $this->resolve_local_path_from_public_url($source_url);
            if ('' === $source_path || !is_readable($source_path)) {
                continue;
            }

            $source_path_normalized = str_replace('\\', '/', $source_path);
            if (ultracache_internal_cache_local_path_matches($source_path_normalized) || ultracache_generated_asset_local_path_matches($source_path_normalized)) {
                continue;
            }

            $css = ultracache_guarded_asset_file_get_contents($source_path, 'font-css', 'build_local_font_display_patch_asset', true);
            if (!is_string($css) || '' === $css || false === stripos($css, '@font-face')) {
                continue;
            }

            if (!function_exists('ultracache_extract_font_face_blocks_from_css')) {
                continue;
            }

            $extracted = ultracache_extract_font_face_blocks_from_css($css, $source_url);
            $blocks = isset($extracted['blocks']) && is_array($extracted['blocks']) ? $extracted['blocks'] : array();
            if (empty($blocks)) {
                continue;
            }

            $stats['sourceStylesheets']++;
            $signature_parts[] = $source_url . '|' . (string) ultracache_safe_filemtime($source_path, 'font_display_patch_signature') . '|' . strlen($css);

            foreach ($blocks as $block) {
                $block = (string) $block;
                $stats['fontFaceBlocksScanned']++;
                if (!empty($settings['delay_icon_fonts'])) {
                    $delay_meta = array();
                    if ($this->should_delay_css_font_face_block($block, $css, $settings, $delay_meta)) {
                        // 2.56.196: do not create a render-path font-display patch
                        // that duplicates an icon font scheduled for delayed loading.
                        continue;
                    }
                }
                if (false !== stripos($block, 'font-display')) {
                    continue;
                }

                $patch_stats = array(
                    'fontDisplayAdded' => 0,
                    'duplicateSrcRemoved' => 0,
                    'ttfSourcesRemoved' => 0,
                    'fontFaceBlocksChanged' => 0,
                );
                $block = $this->normalize_protocol_relative_urls_in_css($block, $source_url);
                if (function_exists('ultracache_optimize_font_face_block')) {
                    $block = ultracache_optimize_font_face_block($block, $patch_stats);
                } else {
                    $block = $this->normalize_font_face_display_in_css($block);
                }

                if ('' === trim($block) || false === stripos($block, '@font-face')) {
                    continue;
                }

                $stats['fontFaceBlocksPatched']++;
                foreach (array('fontDisplayAdded', 'duplicateSrcRemoved', 'ttfSourcesRemoved', 'fontFaceBlocksChanged') as $key) {
                    $stats[$key] += max(0, (int) ($patch_stats[$key] ?? 0));
                }
                $combined_blocks[] = trim($block);
            }
        }

        if (empty($combined_blocks)) {
            return array();
        }

        $seen = array();
        $deduped = array();
        foreach ($combined_blocks as $block) {
            $key = strtolower((string) preg_replace('/\s+/', '', $block));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $deduped[] = $block;
        }

        $content = implode("\n", $deduped);
        if (function_exists('ultracache_css_minify_preserve_strings')) {
            $minified = ultracache_css_minify_preserve_strings($content);
            if ('' !== $minified) {
                $content = $minified;
            }
        }
        $content = trim($content);
        if (function_exists('ultracache_strip_source_mapping_url_comments')) {
            $content = trim(ultracache_strip_source_mapping_url_comments($content));
        }
        if ('' === $content) {
            return array();
        }
        $content .= "\n";

        $dir = ultracache_generated_asset_dir('font-css');
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        $index_file = $dir . 'index.php';
        if (!file_exists($index_file)) {
            ultracache_safe_file_put_contents($index_file, "<?php\n// Silence is golden.\n");
        }

        $hash = md5(implode('||', $signature_parts) . '|' . md5($content));
        $filename = 'font-display-' . $hash . '.css';
        $file = $dir . $filename;
        if (!file_exists($file) || md5_file($file) !== md5($content)) {
            $this->publish_google_fonts_asset($file, $content, 'font display patch css');
        }

        $stats['bytes'] = strlen($content);
        $stats['file'] = $file;
        return array(
            'css_url' => ultracache_generated_asset_url('font-css', $filename),
            'file' => $file,
            'stats' => $stats,
        );
    }
}
