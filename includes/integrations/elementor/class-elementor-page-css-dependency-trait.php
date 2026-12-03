<?php
/**
 * Elementor per-page generated CSS dependency reconciliation.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Elementor_Page_CSS_Dependency_Trait
{
    /** @var string Unresolved Elementor CSS dependency from the latest finalizer pass. */
    private $elementor_page_css_dependency_error = '';

    /** @var array<string,mixed> Request-local Elementor CSS dependency diagnostics. */
    private $elementor_page_css_dependency_diagnostics = array();

    /**
     * Return the unresolved Elementor CSS dependency error from the latest pass.
     *
     * @return string
     */
    private function get_elementor_page_css_dependency_error()
    {
        return (string) $this->elementor_page_css_dependency_error;
    }

    /**
     * Return request-local Elementor CSS dependency diagnostics.
     *
     * @return array<string,mixed>
     */
    private function get_elementor_page_css_dependency_diagnostics()
    {
        return is_array($this->elementor_page_css_dependency_diagnostics)
            ? $this->elementor_page_css_dependency_diagnostics
            : array();
    }

    /**
     * Resolve the canonical Elementor generated-CSS URL and filesystem roots.
     *
     * Elementor Core\Files\Base publishes generated files below the active
     * WordPress uploads base in elementor/css/. Use wp_upload_dir() so custom
     * and multisite uploads layouts remain authoritative.
     *
     * @return array{url:string,url_path:string,dir:string}|array{}
     */
    private function get_elementor_page_css_dependency_roots()
    {
        $uploads = wp_upload_dir(null, false);
        if (!is_array($uploads) || !empty($uploads['error'])) {
            return array();
        }

        $base_url = isset($uploads['baseurl']) ? (string) $uploads['baseurl'] : '';
        $base_dir = isset($uploads['basedir']) ? (string) $uploads['basedir'] : '';
        if ('' === $base_url || '' === $base_dir) {
            return array();
        }

        $base_url_path = wp_parse_url($base_url, PHP_URL_PATH);
        if (false === $base_url_path) {
            return array();
        }
        $base_url_path = is_string($base_url_path) ? $base_url_path : '';

        return array(
            'url' => rtrim($base_url, '/') . '/elementor/css/',
            'url_path' => '/' . ltrim(rtrim($base_url_path, '/') . '/elementor/css/', '/'),
            'dir' => trailingslashit(wp_normalize_path($base_dir)) . 'elementor/css/',
        );
    }

    /** Resolve only live LINK records with an explicitly owned origin and uploads path. */
    private function collect_owned_elementor_css_dependency_records($html, array $roots, array $context)
    {
        if (!function_exists('ultracache_scan_raw_html_tags')) {
            require_once dirname(__DIR__, 2) . '/core/html-tag-scanner-functions.php';
        }
        $origins = ultracache_http_hardening_trusted_frontend_origins();
        $urls = array(home_url('/'), site_url('/'), (string) ($roots['url'] ?? ''));
        $additional = (array) apply_filters('ultracache_elementor_css_dependency_additional_origins', array(), $roots, $context);
        foreach (array_merge($urls, $additional) as $url) {
            if (!is_string($url)) { continue; }
            $origin = ultracache_http_hardening_origin_tuple($url);
            if (is_array($origin)) { $origins[$origin['key']] = true; }
        }
        $base = (string) ($context['url'] ?? home_url('/'));
        $tags = ultracache_scan_raw_html_tags($html, array('base', 'link'));
        foreach ($tags as $tag) {
            if ('base' !== $tag['name'] || $tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']);
            if ($parser->next_tag('BASE') && is_string($parser->get_attribute('href'))) {
                $href = (string) $parser->get_attribute('href');
                if ('' !== $href) { $base = WP_Http::make_absolute_url($href, $base); }
                break;
            }
        }
        $expected = '/' . ltrim((string) $roots['url_path'], '/');
        $records = array();
        foreach ($tags as $tag) {
            if ('link' !== $tag['name'] || $tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']);
            if (!$parser->next_tag('LINK')) { continue; }
            $href = $parser->get_attribute('href');
            if (!is_string($href) || '' === $href || false === stripos($href, 'post-')) { continue; }
            // WP_HTML_Tag_Processor already decodes attribute references once.
            $parts = wp_parse_url($href);
            if (!is_array($parts) || !empty($parts['user']) || !empty($parts['pass'])
                || (empty($parts['scheme']) && !is_array(ultracache_http_hardening_origin_tuple($base)))) { continue; }
            $absolute = WP_Http::make_absolute_url($href, $base);
            $origin = ultracache_http_hardening_origin_tuple($absolute);
            if (!is_array($origin) || empty($origins[$origin['key']])) { continue; }
            $path = wp_parse_url($absolute, PHP_URL_PATH);
            if (!is_string($path) || 0 !== strpos($path, $expected)
                || 1 !== preg_match('/^post-([1-9][0-9]*)\.css$/', substr($path, strlen($expected)), $matches)) { continue; }
            $records[] = array('processor' => $parser, 'href' => $href,
                'post_id' => absint($matches[1]), 'offset' => $tag['offset'], 'tag' => $tag['raw']);
        }
        return $records;
    }

    /**
     * Regenerate and verify Elementor post CSS files referenced by one rendered
     * page before UltraCache stores that page.
     *
     * The dependency IDs are discovered from the rendered page itself. For a
     * missing dependency, UltraCache follows Elementor's own per-document CSS
     * generation contract: resolve the frontend document, create Post_CSS for
     * that ID, call update(), then verify the generated file. Existing files
     * are not regenerated.
     *
     * @param string $html    Final frontend HTML being prepared for cache storage.
     * @param array  $context Finalizer context.
     * @return string
     */
    private function reconcile_elementor_page_css_dependencies($html, array $context = array())
    {
        $result = $this->reconcile_elementor_page_css_content($html, $context);
        if ('' !== $this->elementor_page_css_dependency_error && class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record('elementor_css', 'dependency_unresolved', $this->elementor_page_css_dependency_error,
                array('url' => (string) ($context['url'] ?? ''), 'stage' => 'elementor-css',
                    'detail' => wp_json_encode($this->elementor_page_css_dependency_diagnostics['failures'] ?? array())));
        }
        return $result;
    }

    private function reconcile_elementor_page_css_content($html, array $context = array())
    {
        $this->elementor_page_css_dependency_error = '';
        $this->elementor_page_css_dependency_diagnostics = array(
            'source' => sanitize_key((string) ($context['source'] ?? '')),
            'discovered' => 0,
            'generated' => 0,
            'verified' => 0,
            'rewritten' => 0,
            'empty' => 0,
            'failed' => 0,
            'postIds' => array(),
            'failures' => array(),
        );

        if (!is_string($html) || '' === $html || false === stripos($html, 'post-')) {
            return $html;
        }

        if (!class_exists('WP_HTML_Tag_Processor')) {
            $this->elementor_page_css_dependency_error = 'Elementor CSS dependency validation requires WP_HTML_Tag_Processor.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'html-tag-processor-unavailable';
            return $html;
        }

        $roots = $this->get_elementor_page_css_dependency_roots();
        if (empty($roots['url_path']) || empty($roots['dir'])) {
            $this->elementor_page_css_dependency_error = 'Elementor CSS dependency roots could not be resolved from WordPress uploads.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'uploads-root-unavailable';
            return $html;
        }

        try {
            $dependency_records = $this->collect_owned_elementor_css_dependency_records($html, $roots, $context);
        } catch (Throwable $throwable) {
            $this->elementor_page_css_dependency_error = 'Elementor CSS ownership discovery failed.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'dependency-ownership-unavailable';
            return $html;
        }
        // Foreign/inert/tag-looking references do not require a local provider.
        if (empty($dependency_records)) { return $html; }

        // Rendered, readable files need no document lookup or regeneration.
        // Keep their authored href/version; provider metadata is not admission
        // permission for HTML which already references a usable stylesheet.
        $pending = array(); $ready_ids = array();
        foreach ($dependency_records as $record) {
            $post_id = (int) $record['post_id'];
            $path = trailingslashit($roots['dir']) . 'post-' . $post_id . '.css';
            if (is_file($path) && is_readable($path)) {
                if (!isset($ready_ids[$post_id])) {
                    $ready_ids[$post_id] = true;
                    $this->elementor_page_css_dependency_diagnostics['discovered']++;
                    $this->elementor_page_css_dependency_diagnostics['verified']++;
                    $this->elementor_page_css_dependency_diagnostics['postIds'][] = $post_id;
                }
            } else { $pending[] = $record; }
        }
        $dependency_records = $pending;
        if (!$dependency_records) { return $html; }

        $post_css_class = 'Elementor\\Core\\Files\\CSS\\Post';
        if (!class_exists($post_css_class)
            || !method_exists($post_css_class, 'create')) {
            $this->elementor_page_css_dependency_error = 'Elementor post CSS generation API is unavailable.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'post-css-api-unavailable';
            return $html;
        }

        if (!class_exists('Elementor\\Plugin') || !method_exists('Elementor\\Plugin', 'instance')) {
            $this->elementor_page_css_dependency_error = 'Elementor runtime is unavailable for CSS dependency generation.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'elementor-runtime-unavailable';
            return $html;
        }

        try {
            $elementor = \Elementor\Plugin::instance();
        } catch (Throwable $throwable) {
            $this->elementor_page_css_dependency_error = 'Elementor runtime could not be initialized for CSS dependency generation.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'elementor-runtime-initialization-failed';
            return $html;
        }

        if (!is_object($elementor)
            || !isset($elementor->documents)
            || !is_object($elementor->documents)
            || !method_exists($elementor->documents, 'get_doc_for_frontend')) {
            $this->elementor_page_css_dependency_error = 'Elementor frontend document manager is unavailable for CSS dependency generation.';
            $this->elementor_page_css_dependency_diagnostics['failed'] = 1;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = 'document-manager-unavailable';
            return $html;
        }

        $expected_fs_dir = trailingslashit(wp_normalize_path((string) $roots['dir']));
        $seen = array();
        $replacements = array();

        try {
            foreach ($dependency_records as $dependency_record) {
                $processor = $dependency_record['processor'];
                $decoded_href = $dependency_record['href'];
                $post_id = $dependency_record['post_id'];

                if (!isset($seen[$post_id])) {
                    $seen[$post_id] = array(
                        'success' => false,
                        'empty' => false,
                        'version' => 0,
                    );

                    $this->elementor_page_css_dependency_diagnostics['discovered']++;
                    $this->elementor_page_css_dependency_diagnostics['postIds'][] = $post_id;

                    try {
                        $document = $elementor->documents->get_doc_for_frontend($post_id);
                        if (!is_object($document)) {
                            throw new RuntimeException('Elementor frontend document could not be resolved.');
                        }

                        $css_file = $post_css_class::create($post_id);
                        if (!is_object($css_file)
                            || !method_exists($css_file, 'get_path')
                            || !method_exists($css_file, 'get_meta')
                            || !method_exists($css_file, 'update')) {
                            throw new RuntimeException('Elementor Post_CSS object does not expose the required generation contract.');
                        }

                        $css_path = wp_normalize_path((string) $css_file->get_path());
                        $expected_path = $expected_fs_dir . 'post-' . $post_id . '.css';
                        if ('' === $css_path || $css_path !== $expected_path) {
                            throw new RuntimeException('Elementor Post_CSS path does not match the rendered dependency path.');
                        }

                        $meta = $css_file->get_meta();
                        $meta = is_array($meta) ? $meta : array();
                        $needs_generation = !is_file($css_path) || max(0, (int) ($meta['time'] ?? 0)) < 1;

                        if ($needs_generation) {
                            $css_file->update();
                            $this->elementor_page_css_dependency_diagnostics['generated']++;
                            $meta = $css_file->get_meta();
                            $meta = is_array($meta) ? $meta : array();
                        }

                        $status = sanitize_key((string) ($meta['status'] ?? ''));
                        if ('empty' === $status) {
                            $seen[$post_id]['success'] = true;
                            $seen[$post_id]['empty'] = true;
                            $seen[$post_id]['version'] = max(0, (int) ($meta['time'] ?? 0));
                            $this->elementor_page_css_dependency_diagnostics['empty']++;
                        } elseif (!is_file($css_path) || !is_readable($css_path)) {
                            throw new RuntimeException('Elementor Post_CSS update completed without a readable generated CSS file.');
                        } else {
                            $seen[$post_id]['success'] = true;
                            $seen[$post_id]['version'] = max(0, (int) ($meta['time'] ?? 0));
                            $this->elementor_page_css_dependency_diagnostics['verified']++;
                        }
                    } catch (Throwable $throwable) {
                        $message = sanitize_text_field($throwable->getMessage());
                        $this->elementor_page_css_dependency_diagnostics['failed']++;
                        $this->elementor_page_css_dependency_diagnostics['failures'][] = array(
                            'postId' => $post_id,
                            'message' => $message,
                        );
                        if ('' === $this->elementor_page_css_dependency_error) {
                            $this->elementor_page_css_dependency_error = sprintf(
                                /* translators: 1: Elementor document ID, 2: dependency failure reason. */
                                __('Elementor CSS dependency post-%1$d.css is unresolved: %2$s', 'ultracache'),
                                $post_id,
                                $message
                            );
                        }
                    }
                }

                $result = $seen[$post_id];
                if (empty($result['success'])) {
                    continue;
                }

                if (!empty($result['empty'])) {
                    $processor->remove_attribute('href');
                    $processor->remove_attribute('rel');
                    $processor->set_attribute('data-ultracache-elementor-css-empty', (string) $post_id);
                    $replacements[] = array_merge($dependency_record, array('replacement' => $processor->get_updated_html()));
                    continue;
                }

                $version = max(0, (int) ($result['version'] ?? 0));
                if ($version > 0) {
                    $updated_href = add_query_arg('ver', $version, $decoded_href);
                    if (is_string($updated_href) && '' !== $updated_href && $updated_href !== $decoded_href) {
                        $processor->set_attribute('href', $updated_href);
                        $this->elementor_page_css_dependency_diagnostics['rewritten']++;
                        $replacements[] = array_merge($dependency_record, array('replacement' => $processor->get_updated_html()));
                    }
                }
            }

            if (empty($replacements)) { return $html; }
            $output = '';
            $last = 0;
            foreach ($replacements as $replacement) {
                $offset = (int) $replacement['offset'];
                $tag = (string) $replacement['tag'];
                if ($offset < $last || substr($html, $offset, strlen($tag)) !== $tag
                    || !is_string($replacement['replacement'])) { return $html; }
                $output .= substr($html, $last, $offset - $last) . $replacement['replacement'];
                $last = $offset + strlen($tag);
            }
            return $output . substr($html, $last);
        } catch (Throwable $throwable) {
            $message = sanitize_text_field($throwable->getMessage());
            if ('' === $this->elementor_page_css_dependency_error) {
                $this->elementor_page_css_dependency_error = sprintf(
                    /* translators: %s: HTML dependency reconciliation error. */
                    __('Elementor CSS dependency reconciliation failed: %s', 'ultracache'),
                    $message
                );
            }
            $this->elementor_page_css_dependency_diagnostics['failed']++;
            $this->elementor_page_css_dependency_diagnostics['failures'][] = array(
                'postId' => 0,
                'message' => $message,
            );
            return $html;
        }
    }
}
