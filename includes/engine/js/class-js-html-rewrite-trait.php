<?php
/**
 * JavaScript HTML tag parsing and rewrite helpers.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_JS_HTML_Rewrite_Trait
{

    /** A preload must not start the fetch of a script the final page delays. */
    private function ultracache_remove_delayed_script_preloads_in_html($html, $page_url)
    {
        if (false === stripos($html, 'preload') || false === stripos($html, 'ultracache-delayed')) { return $html; }
        $tags = ultracache_scan_raw_html_tags($html, array('base', 'link')); $base = $page_url;
        foreach ($tags as $tag) {
            if ('base' !== $tag['name'] || $tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']);
            if ($parser->next_tag() && is_string($parser->get_attribute('href'))) {
                $base = $this->absolutize_public_resource_url($parser->get_attribute('href'), $base); break;
            }
        }
        $delayed = array(); $native = array();
        foreach ($this->collect_script_dependency_records_from_html($html) as $record) {
            if (empty($record['src'])) { continue; }
            $source = $this->absolutize_public_resource_url($record['src'], $base);
            if ($record['delayed']) { $delayed[$source] = true; }
            else { $native[$source] = true; }
        }
        foreach (array_reverse($tags) as $tag) {
            if ('link' !== $tag['name'] || $tag['closing']) { continue; }
            $parser = new WP_HTML_Tag_Processor($tag['raw']); if (!$parser->next_tag()) { continue; }
            $href = $parser->get_attribute('href'); if (!is_string($href)) { continue; }
            $source = $this->absolutize_public_resource_url($href, $base);
            if (!isset($delayed[$source]) || isset($native[$source])) { continue; }
            $relations = preg_split('/[\t\n\f\r ]+/', trim((string) $parser->get_attribute('rel')));
            $remaining = array_filter($relations, static fn($rel) => 'modulepreload' !== strtolower($rel)
                && !('preload' === strtolower($rel) && 'script' === strtolower((string) $parser->get_attribute('as'))));
            if ($remaining === $relations) { continue; }
            if ($remaining) { $parser->set_attribute('rel', implode(' ', $remaining)); }
            $html = substr_replace($html, $remaining ? $parser->get_updated_html() : '', $tag['offset'], $tag['end'] - $tag['offset']);
        }
        return $html;
    }

    /** Registered parser diagnostics and factory capture precede page execution. */
    private function ultracache_place_interaction_capture_before_page_scripts($html, $preserve_shared_runtime = false)
    {
        $records = $this->collect_script_dependency_records_from_html($html);
        $family = ''; $diagnostics = array();
        foreach ($records as $record) {
            $module = 0 === strpos((string) $record['group'], 'ultracache-')
                ? $this->ultracache_get_frontend_runtime_module((string) $record['group']) : array();
            if (!empty($module['diagnostic_only']) && !empty($module['parser_early_required']) && ($module['lane'] ?? '') === 'native') {
                $diagnostics[(string) $record['group']] = true;
            }
            if ($preserve_shared_runtime && 'ultracache-runtime-native-js' === $this->extract_attribute_from_html_tag($record['open'], 'id')) { continue; }
            $bundle = $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-runtime-bundle');
            $modules = explode(',', (string) $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-modules'));
            if ('' === $family && 'native' === $bundle && (in_array('dynamic-script-finder-bootstrap', $modules, true)
                || in_array('delayed-js-interaction-bootstrap', $modules, true))) {
                $family = (string) $record['group'];
            }
        }
        if ('' === $family && !$diagnostics) { return $html; }

        $first = null; $capture = null; $parts = array(); $diagnostic_parts = array(); $remove = array();
        foreach ($records as $index => $record) {
            if (!$this->ultracache_script_record_is_executable_js($record)) { continue; }
            if ($first === null) { $first = (int) $record['offset']; }
            $diagnostic = isset($diagnostics[(string) $record['group']]);
            if (!$diagnostic && $family !== (string) $record['group']) { continue; }
            if ($capture === null) { $capture = (int) $record['offset']; }
            // Preserve the complete WordPress family in its original order:
            // configuration/nonce/attributes/source bytes are not reconstructed.
            if ($diagnostic) { $diagnostic_parts[] = $record['tag']; }
            else { $parts[] = $record['tag']; }
            $remove[$index] = '';
        }
        if ($first === null || $capture === null || (!$diagnostics && $capture <= $first)) { return $html; }
        $updated = $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $remove);
        // Everything removed followed the insertion point. Page scripts retain
        // their relative order and native policy; only our parser infrastructure
        // moves ahead of them, before a page script caches native factories or
        // a blocking script can lose visitor input. Timer-only Delay needs the
        // same factory capture even when interaction capture is not selected.
        return substr_replace($updated, implode("\n", array_merge($diagnostic_parts, $parts)) . "\n", $first, 0);
    }

    private function restore_user_excluded_delayed_scripts_in_html($html, array $settings = array())
    {
        if (!is_string($html) || '' === $html || false === stripos($html, 'text/ultracache-delayed-js')) {
            return $html;
        }

        $records = $this->collect_script_dependency_records_from_html($html);
        if (empty($records)) {
            return $html;
        }

        $settings = $this->with_registered_native_dependency_snapshot($settings, true, $records);
        $protected_groups = $this->get_user_excluded_script_dependency_groups($records, $settings);
        $protected_indexes = $this->get_user_excluded_script_dependency_indexes($records, $settings);
        $force_defer_groups = $this->get_user_force_deferred_script_dependency_groups($records, $settings);
        $elementor_force_defer_groups = array();
        foreach ($records as $record) {
            if (empty($record['has_src'])) {
                continue;
            }
            $group = isset($record['group']) ? (string) $record['group'] : '';
            if ('' === $group) {
                continue;
            }
            if ($this->should_protect_elementor_compatibility_script(
                isset($record['handle']) ? (string) $record['handle'] : '',
                isset($record['src']) ? (string) $record['src'] : '',
                isset($record['open']) ? (string) $record['open'] : '',
                $settings
            )) {
                $elementor_force_defer_groups[$group] = true;
            }
        }
        $replacements = array();

        foreach ($records as $index => $record) {
            if (empty($record['delayed']) || empty($record['tag'])) {
                continue;
            }

            $group = isset($record['group']) ? (string) $record['group'] : '';
            $elementor_force_defer = $this->should_protect_elementor_compatibility_script(
                isset($record['handle']) ? (string) $record['handle'] : '',
                isset($record['src']) ? (string) $record['src'] : '',
                isset($record['open']) ? (string) $record['open'] : '',
                $settings
            ) || ('' !== $group && !empty($elementor_force_defer_groups[$group]));
            $user_native = isset($protected_indexes[(int) $index])
                || $this->script_record_matches_user_defer_exclusion($record, $settings)
                || ('' !== $group && !empty($protected_groups[$group]));
            $user_force_defer = !$user_native && ($this->script_record_matches_user_force_defer($record, $settings) || ('' !== $group && !empty($force_defer_groups[$group])));
            $force_defer = !$user_native && ($elementor_force_defer || $user_force_defer);
            if (!$user_native && !$force_defer) {
                continue;
            }

            $restored = $this->restore_delayed_script_record_tag($record);
            if ($force_defer && !empty($record['has_src'])) {
                $restored = $this->add_defer_attribute_to_script_tag($restored, true);
            } elseif ($force_defer && $this->is_delayable_inline_script_tag($restored)) {
                $externalized = $this->build_deferred_external_inline_script_tag($record, $settings, $elementor_force_defer);
                if (is_string($externalized) && '' !== $externalized) {
                    $restored = $externalized;
                }
            }
            if (is_string($restored) && '' !== $restored && $restored !== $record['tag']) {
                $replacements[(int) $index] = $restored;
            }
        }

        if (empty($replacements)) {
            return $html;
        }

        ksort($replacements);
        $out = '';
        $last = 0;
        foreach ($replacements as $index => $replacement) {
            if (!isset($records[$index])) {
                continue;
            }
            $record = $records[$index];
            $offset = isset($record['offset']) ? (int) $record['offset'] : -1;
            $tag = isset($record['tag']) ? (string) $record['tag'] : '';
            if ($offset < 0 || '' === $tag) {
                continue;
            }
            $out .= substr($html, $last, $offset - $last) . $replacement;
            $last = $offset + strlen($tag);
        }

        return $out . substr($html, $last);
    }



    private function restore_delayed_script_record_tag(array $record)
    {
        $tag = isset($record['tag']) ? (string) $record['tag'] : '';
        if ('' === $tag || false === stripos($tag, 'text/ultracache-delayed-js')) {
            return $tag;
        }

        $spans = $this->ultracache_collect_script_tag_spans($tag);
        if (!isset($spans[0])) {
            return $tag;
        }

        $open = $spans[0]['open'];
        $content = $spans[0]['code'];
        $attrs = $this->extract_html_tag_attributes($open);
        $preserved = $this->decode_delayed_script_preserved_attributes($attrs);

        foreach (array('id', 'nonce', 'crossorigin', 'referrerpolicy', 'integrity') as $attr) {
            $data_key = 'data-ultracache-' . $attr;
            if (!isset($preserved[$attr]) && isset($attrs[$data_key]) && '' !== $attrs[$data_key]) {
                $preserved[$attr] = (string) $attrs[$data_key];
            }
        }

        $is_inline = !empty($record['inline_delayed']) || (isset($attrs['data-ultracache-inline']) && '1' === (string) $attrs['data-ultracache-inline']);
        if (!$is_inline) {
            $src = isset($record['src']) ? (string) $record['src'] : '';
            if ('' === $src && isset($attrs['data-ultracache-src'])) {
                $src = (string) $attrs['data-ultracache-src'];
            }
            if ('' === $src && isset($attrs['data-ultracache-original-src'])) {
                $src = (string) $attrs['data-ultracache-original-src'];
            }
            if ('' === $src) {
                return $tag;
            }
            $preserved['src'] = $src;
        } else {
            unset($preserved['src']);
        }

        $diagnostic_metadata = array();
        if ($this->is_runtime_js_scan_request() || '1' === sanitize_text_field(ultracache_query_value('ultracache_js_inventory'))) {
            foreach (array('data-ultracache-handle', 'data-ultracache-deps') as $name) {
                if (isset($attrs[$name])) { $diagnostic_metadata[$name] = (string) $attrs[$name]; }
            }
        }

        // Restore the source's actual execution mode as well as its body.
        // Module/nomodule and authored loading semantics are not classic aliases.
        unset($preserved['data-wp-strategy']);
        foreach (array_keys($preserved) as $name) {
            if (0 === strpos(strtolower((string) $name), 'data-ultracache-')) {
                unset($preserved[$name]);
            }
        }
        $preserved = array_merge($preserved, $diagnostic_metadata);

        $script_attributes = array();
        foreach ($preserved as $name => $value) {
            $name = strtolower(trim((string) $name));
            if ('' === $name || !preg_match('/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/', $name)) {
                continue;
            }
            $script_attributes[$name] = true === $value || $value === $name ? true : (string) $value;
        }

        // This restores a script from an UltraCache delayed-script placeholder in final rendered HTML.
        // The source tag was already printed before optimization, so core's tag APIs are used instead of manual markup.
        if ($is_inline) {
            $rebuilt = wp_get_inline_script_tag($content, $script_attributes);
            $spans = $this->ultracache_collect_script_tag_spans($rebuilt);
            return isset($spans[0]['open']) ? $spans[0]['open'] . $content . '</script>' : $tag;
        }

        return rtrim(wp_get_script_tag($script_attributes), "\r\n");
    }



    private function decode_delayed_script_preserved_attributes(array $attrs)
    {
        $encoded = isset($attrs['data-ultracache-attrs']) ? (string) $attrs['data-ultracache-attrs'] : '';
        if ('' === $encoded) {
            return array();
        }

        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded) || '' === $decoded) {
            return array();
        }

        $json = json_decode($decoded, true);
        if (!is_array($json)) {
            return array();
        }

        $out = array();
        foreach ($json as $name => $value) {
            $name = strtolower(trim((string) $name));
            if ('' === $name || 0 === strpos($name, 'data-ultracache-')) {
                continue;
            }
            if (is_scalar($value)) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }



    /**
     * Recover the original WordPress script id from a consent-controlled
     * placeholder when the CMP replaced the live DOM id. This is provenance
     * only: it restores family topology, it does not classify a vendor or
     * change consent ownership.
     */
    private function ultracache_consent_original_script_id_from_tag($tag)
    {
        $tag = (string) $tag;
        if ('' === $tag || false === stripos($tag, '<script')) {
            return '';
        }

        $original_id = html_entity_decode(
            (string) $this->extract_attribute_from_html_tag($tag, 'consent-original-id-_'),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        $original_id = trim($original_id);
        if ('' === $original_id) {
            return '';
        }

        // Only WordPress script-family companion ids are topology evidence.
        if (!preg_match('/-js-(?:extra|before|after|translations)$/i', $original_id)) {
            return '';
        }

        return $original_id;
    }



    /** Share one lexical source of script ranges across discovery and mutation. */
    private function ultracache_collect_script_tag_spans($html)
    {
        if (!function_exists('ultracache_scan_raw_html_tags')) {
            require_once dirname(__DIR__, 2) . '/core/html-tag-scanner-functions.php';
        }
        $spans = array();
        $opening = null;
        foreach (ultracache_scan_raw_html_tags($html, array('script')) as $token) {
            if (empty($token['closing'])) {
                $opening = $token;
            } elseif (null !== $opening) {
                $tag = substr($html, $opening['offset'], $token['end'] - $opening['offset']);
                $code = substr($html, $opening['end'], $token['offset'] - $opening['end']);
                $spans[] = array(
                    'tag' => $tag,
                    'open' => $opening['raw'],
                    'offset' => $opening['offset'],
                    'code' => $code,
                );
                $opening = null;
            }
        }
        return $spans;
    }

    /** Resolve actual WordPress ownership without treating a filename as a handle. */
    private function ultracache_registered_script_record_owner($open, $src, $scripts, &$resource_handles)
    {
        if (!($scripts instanceof WP_Scripts)) { return ''; }
        $declared = trim((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-handle'));
        if ('' !== $declared && isset($scripts->registered[$declared])) { return $declared; }
        $id = trim((string) $this->extract_attribute_from_html_tag($open, 'id'));
        if ('' === $id) { $id = trim((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-id')); }
        if (preg_match('/^(.+)-js(?:-(?:extra|before|after|translations))?$/', $id, $match)
            && isset($scripts->registered[$match[1]])) { return $match[1]; }
        if ('' === $src) { return ''; }
        if (null === $resource_handles) {
            $resource_handles = array();
            foreach ($scripts->registered as $handle => $registered) {
                $registered_src = trim((string) ($registered->src ?? ''));
                if ('' === $registered_src) { continue; }
                $public_src = $this->absolutize_public_resource_url($registered_src, (string) ($scripts->base_url ?: home_url('/')));
                if ('' !== $public_src) { $resource_handles[remove_query_arg('ver', $public_src)][] = (string) $handle; }
            }
        }
        $owners = $resource_handles[remove_query_arg('ver', $src)] ?? array();
        return 1 === count($owners) ? $owners[0] : '';
    }

    private function collect_script_dependency_records_from_html($html)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return array();
        }

        $records = array();
        $scripts = function_exists('wp_scripts') ? wp_scripts() : null;
        $resource_handles = null;
        foreach ($this->ultracache_collect_script_tag_spans($html) as $index => $span) {
            $tag = $span['tag'];
            $offset = $span['offset'];
            $open = $span['open'];
            $src = html_entity_decode((string) $this->extract_attribute_from_html_tag($open, 'src'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ('' === $src) {
                $src = html_entity_decode((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-src'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ('' === $src) {
                $src = html_entity_decode((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-original-src'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ('' === $src && false !== stripos($open, 'consent-original-src-_')
                && 'rcb' === ($this->ultracache_application_consent_contract_from_record(array('open' => $open))['_cmp'] ?? '')) {
                // A consent template still owns its registered external script.
                // Recover provenance without giving it an executable src/type.
                $src = html_entity_decode((string) $this->extract_attribute_from_html_tag($open, 'consent-original-src-_'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            $id = (string) $this->extract_attribute_from_html_tag($open, 'id');
            if ('' === $id) {
                $id = (string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-id');
            }

            $type = strtolower((string) $this->extract_attribute_from_html_tag($open, 'type'));
            $is_delayed = (false !== stripos($type, 'ultracache-delayed') || false !== stripos($open, 'data-ultracache-src=') || false !== stripos($open, 'data-ultracache-inline=') || false !== stripos($open, 'data-ultracache-delayed'));

            $code = $span['code'];
            if ('' === $id && '' !== trim($code) && preg_match('/#\s*sourceURL\s*=\s*([^\s\r\n<]+)/i', $code, $source_url_match)) {
                $source_id = trim((string) $source_url_match[1]);
                $source_id = preg_replace('/[?#].*$/', '', $source_id);
                $source_id = basename((string) $source_id);
                if (is_string($source_id) && '' !== $source_id) {
                    $id = sanitize_text_field($source_id);
                }
            }

            $handle = $this->infer_script_handle_from_tag($open, $src);
            $registered_handle = $this->ultracache_registered_script_record_owner($open, $src, $scripts, $resource_handles);
            if ('' !== $registered_handle) { $handle = $registered_handle; }
            if ('' === $handle && '' !== $src) {
                $handle = $src;
            }
            if ('' === $handle && '' !== $id) {
                $handle = $id;
            }

            $consent_original_id = $this->ultracache_consent_original_script_id_from_tag($open);
            $declared_group_handle = trim((string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-handle'));
            $group_handle = $consent_original_id;
            if ('' === $group_handle) {
                $group_handle = $declared_group_handle;
            }
            if ('' === $group_handle) {
                $dom_id = (string) $this->extract_attribute_from_html_tag($open, 'id');
                if ('' === $dom_id) {
                    $dom_id = (string) $this->extract_attribute_from_html_tag($open, 'data-ultracache-id');
                }
                if ('' !== $dom_id) {
                    $group_handle = $dom_id;
                }
            }
            // A URL basename remains useful for policy matching, but is not
            // proof that an unrelated external script owns an inline companion.
            if ('' !== $registered_handle) {
                $group = $registered_handle;
            } elseif ('' === $consent_original_id && '' !== $declared_group_handle) {
                $group = $declared_group_handle;
            } else {
                // Decode a WordPress DOM companion suffix once. A literal
                // handle such as theme-before or theme.js is already a key.
                $group = (string) preg_replace('/-js(?:-extra|-before|-after|-translations)?$/', '', $group_handle);
            }

            $records[$index] = array(
                'tag' => $tag,
                'open' => $open,
                'offset' => $offset,
                'src' => $src,
                'id' => $id,
                'handle' => $handle,
                'registered_handle' => $registered_handle,
                'consent_original_id' => $consent_original_id,
                'group' => $group,
                'has_src' => ('' !== $src),
                'delayed' => (bool) $is_delayed,
                'inline_delayed' => (bool) (false !== stripos($open, 'data-ultracache-inline=') || false !== stripos($open, 'data-ultracache-inline="1"') || false !== stripos($open, "data-ultracache-inline='1'")),
                'code' => ('' === $src) ? $code : '',
            );
        }

        return $records;
    }



    private function strip_native_loading_attributes_from_script_tag($tag)
    {
        $tag = (string) $tag;
        if ('' === $tag) {
            return $tag;
        }

        if (false === stripos($tag, ' async') && false === stripos($tag, ' defer') && false === stripos($tag, 'data-wp-strategy=')
            && false === stripos($tag, 'data-ultracache-inline-defer-') && false === stripos($tag, 'data-ultracache-lane')) {
            return $tag;
        }

        $tag = $this->remove_html_tag_attribute($tag, 'async');
        $tag = $this->remove_html_tag_attribute($tag, 'defer');
        $tag = $this->remove_html_tag_attribute($tag, 'data-wp-strategy');
        $tag = $this->remove_html_tag_attribute($tag, 'data-ultracache-inline-defer-candidate');
        $tag = $this->remove_html_tag_attribute($tag, 'data-ultracache-inline-defer-hash');
        $tag = $this->remove_html_tag_attribute($tag, 'data-ultracache-lane');

        return is_string($tag) ? $tag : '';
    }



    private function normalize_protected_script_loading_attributes_in_html($html, array $settings = array())
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return $html;
        }
        if ($this->ultracache_all_js_optimization_disabled($settings)) { return $html; }

        $html = $this->protect_mailerlite_lazy_nonce_startup_packet($html, $settings);
        $processed = $this->normalize_protected_script_loading_attributes_with_processor($html, $settings);
        return is_string($processed) ? $processed : $html;
    }

    /** The opt-in nonce helper needs the provider's load listener registered before load. */
    private function protect_mailerlite_lazy_nonce_startup_packet($html, array $settings)
    {
        if (empty($settings['lazy_mailerlite_nonce']) || !defined('MAILERLITE_PLUGIN_URL')
            || !class_exists('MailerLiteForms\\Views\\CustomForm', false)
            || false === strpos($html, 'mailerlite-form_') || !$this->html_tag_processor_available()) {
            return $html;
        }
        $forms = array();
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('DIV')) {
            $id = (string) $processor->get_attribute('id');
            $temporary = (string) $processor->get_attribute('data-temp-id');
            if (preg_match('/^mailerlite-form_[0-9]+$/D', $id) && preg_match('/^[a-f0-9]{13,}$/D', $temporary)) {
                $forms[$id . '|' . $temporary] = true;
            }
        }
        if (!$forms) { return $html; }
        $records = $this->collect_script_dependency_records_from_html($html);
        $validation_url = rtrim((string) MAILERLITE_PLUGIN_URL, '/') . '/assets/js/localization/validation-messages.js';
        $replacements = array();
        foreach ($records as $index => $record) {
            if ($index < 1 || !empty($record['has_src'])) { continue; }
            $code = (string) ($record['code'] ?? '');
            if (!preg_match('/document\.querySelector\(`#(mailerlite-form_[0-9]+)\[data-temp-id="([a-f0-9]{13,})"\] form`\)/', $code, $match)
                || empty($forms[$match[1] . '|' . $match[2]])
                || !preg_match('/window\.addEventListener\(\s*[\'"]load[\'"]\s*,/', $code)
                || !preg_match('/[\'"]action[\'"]\s*:\s*[\'"]ml_create_nonce[\'"]/', $code)
                || false === strpos($code, "form_container.addEventListener('submit'")
                || false === strpos($code, "fetch('" . admin_url('admin-ajax.php') . "',")) {
                continue;
            }
            $validation = $records[$index - 1];
            if (empty($validation['has_src']) || (string) $validation['src'] !== $validation_url) { continue; }
            $attrs = $this->extract_html_tag_attributes((string) $validation['open']);
            $inline_attrs = $this->extract_html_tag_attributes((string) $record['open']);
            $type = strtolower((string) ($attrs['type'] ?? ''));
            $inline_type = strtolower((string) ($inline_attrs['type'] ?? ''));
            if (isset($attrs['async']) || isset($attrs['defer'])
                || ('' !== $type && !$this->is_javascript_mime_type($type))
                || ('' !== $inline_type && !$this->is_javascript_mime_type($inline_type))) {
                continue;
            }
            // Exact provider URL + matching rendered form + native initializer
            // contract. Neither a bare action substring nor an inert CMP copy
            // grants this route. Preserve every byte of both script bodies.
            foreach (array($index - 1, $index) as $owned) {
                $tag = (string) $records[$owned]['tag'];
                $tag = $this->set_or_add_html_tag_attribute($tag, 'data-no-defer', '1');
                $tag = $this->set_or_add_html_tag_attribute($tag, 'data-ultracache-mailerlite-bootstrap', '1');
                $replacements[$owned] = method_exists($this, 'ultracache_add_classification_audit_attributes_to_script_tag')
                    ? $this->ultracache_add_classification_audit_attributes_to_script_tag($tag, array(
                        'lane' => 'native', 'reason' => 'explicit-mailerlite-startup-packet', 'rule_id' => 'explicit-integration',
                    ), (string) ($records[$owned]['handle'] ?? ''), (string) ($records[$owned]['src'] ?? ''), 'mailerlite-startup-normalizer')
                    : $tag;
            }
        }
        return $replacements ? $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements) : $html;
    }



    private function normalize_protected_script_loading_attributes_with_processor($html, array $settings = array())
    {
        if (!$this->html_tag_processor_available()) {
            return null;
        }

        require_once dirname(__DIR__, 2) . '/core/class-html-current-tag-processor.php';
        try {
            $processor = new Ultra_Cache_HTML_Current_Tag_Processor((string) $html);
            $changed = false;
            $defer_all_js = !empty($settings['defer_all_js']);

            while ($processor->next_tag('SCRIPT')) {
                $modules = explode(',', (string) $processor->get_attribute('data-ultracache-modules'));
                if (!empty($settings['_elementor_compatibility_protected_src_paths'])
                    && (in_array('delayed-js-loader', $modules, true) || 'ultracache-delayed-js-loader-js' === $processor->get_attribute('id'))) {
                    // The captured enqueue-time config predates per-page widget
                    // analysis. Bind its current canonical policy to the loader.
                    $policy_json = wp_json_encode($this->ultracache_build_unified_js_execution_policy($settings));
                    $processor->set_attribute('data-ultracache-js-policy', rtrim(strtr(base64_encode($policy_json), '+/', '-_'), '='));
                    $changed = true;
                }
                $async = $processor->get_attribute('async');
                $defer = $processor->get_attribute('defer');
                $strategy = $processor->get_attribute('data-wp-strategy');
                if (null === $async && null === $defer && null === $strategy) {
                    continue;
                }

                $handle = $processor->get_attribute('id');
                $src = $processor->get_attribute('src');
                $handle = (null === $handle || false === $handle) ? '' : html_entity_decode((string) $handle, ENT_QUOTES, 'UTF-8');
                $src = (null === $src || false === $src) ? '' : html_entity_decode((string) $src, ENT_QUOTES, 'UTF-8');
                $tag = $processor->current_tag_markup();

                if ($this->is_js_excluded_by_user_patterns($handle, $src, $tag, '', $settings)) {
                    continue;
                }

                if ($this->should_protect_elementor_compatibility_script($handle, $src, $tag, $settings)) {
                    $processor->remove_attribute('async');
                    $processor->remove_attribute('data-wp-strategy');
                    $processor->set_attribute('defer', 'defer');
                    $changed = true;
                    continue;
                }

                if (!$defer_all_js && $this->is_script_user_force_deferred($handle, $src, $tag, $settings)) {
                    $processor->remove_attribute('async');
                    $processor->remove_attribute('data-wp-strategy');
                    $processor->set_attribute('defer', 'defer');
                    $changed = true;
                    continue;
                }
            }

            if (!$changed) {
                return null;
            }

            $updated_html = $processor->get_updated_html();
            return is_string($updated_html) && '' !== $updated_html ? $updated_html : null;
        } catch (\Throwable $e) {
            return null;
        }
    }




    /**
     * Resolve delayed inline configuration blocks that are safe to execute
     * immediately before one of their declared runtime dependencies.
     *
     * The inversion is intentionally narrow and source-proven. The inline
     * handle must publish a global and dispatch a named ready event, while the
     * registered dependency must both consume a pre-existing copy of that
     * global and listen for the same ready event. A document.readyState/load
     * fallback is also required because that is the lifecycle edge that makes
     * normal WordPress ordering unsafe after UltraCache moves the pair beyond
     * window.load.
     *
     * @param string $handle  Inline-only WordPress script handle.
     * @param string $content Inline JavaScript source.
     * @return array<int,string>
     */
    private function get_delayed_inline_pre_dependency_handles($handle, $content)
    {
        $handle = (string) $handle;
        $content = (string) $content;
        if ('' === $handle || '' === trim($content) || !function_exists('wp_scripts')) {
            return array();
        }

        $globals = array();
        if (preg_match_all('/\\b(?:window|globalThis)\\s*\\.\\s*([A-Za-z_$][A-Za-z0-9_$]*)\\s*=(?!=)/m', $content, $matches)) {
            foreach ((array) ($matches[1] ?? array()) as $symbol) {
                $symbol = (string) $symbol;
                if ('' !== $symbol) {
                    $globals[$symbol] = true;
                }
            }
        }
        if (empty($globals)) {
            return array();
        }

        $events = array();
        if (preg_match_all('/\\bdispatchEvent\\s*\\(\\s*new\\s+(?:CustomEvent|Event)\\s*\\(\\s*(["\\\'])([^"\\\']+)\\1/i', $content, $matches)) {
            foreach ((array) ($matches[2] ?? array()) as $event_name) {
                $event_name = trim((string) $event_name);
                if ('' !== $event_name && strlen($event_name) <= 160) {
                    $events[$event_name] = true;
                }
            }
        }
        if (empty($events)) {
            return array();
        }

        $wp_scripts = wp_scripts();
        if (!is_object($wp_scripts) || empty($wp_scripts->registered[$handle]) || !is_object($wp_scripts->registered[$handle])) {
            return array();
        }

        $proven = array();
        foreach ((array) ($wp_scripts->registered[$handle]->deps ?? array()) as $dependency) {
            $dependency = (string) $dependency;
            if ('' === $dependency || empty($wp_scripts->registered[$dependency]) || !is_object($wp_scripts->registered[$dependency])) {
                continue;
            }

            $registered_src = trim((string) ($wp_scripts->registered[$dependency]->src ?? ''));
            if ('' === $registered_src) {
                continue;
            }

            $public_src = $this->absolutize_public_resource_url($registered_src, home_url('/'));
            $local_path = $this->resolve_local_path_from_public_url($public_src);
            if ('' === $local_path || !is_readable($local_path)) {
                continue;
            }

            $source = ultracache_guarded_asset_file_get_contents($local_path, 'js', 'js_delayed_lifecycle_contract', true);
            if (!is_string($source) || '' === $source) {
                continue;
            }

            $has_preexisting_global_path = false;
            foreach (array_keys($globals) as $symbol) {
                $global_pattern = '(?:window|globalThis)\\s*\\.\\s*' . preg_quote($symbol, '/') . '\\b';
                if (preg_match('/\\bif\\s*\\(\\s*' . $global_pattern . '\\s*\\)/i', $source)
                    || preg_match('/' . $global_pattern . '\\s*\\?/i', $source)
                    || preg_match('/' . $global_pattern . '\\s*&&/i', $source)) {
                    $has_preexisting_global_path = true;
                    break;
                }
            }
            if (!$has_preexisting_global_path) {
                continue;
            }

            $has_ready_listener = false;
            foreach (array_keys($events) as $event_name) {
                if (preg_match('/\\baddEventListener\\s*\\(\\s*(["\\\'])' . preg_quote($event_name, '/') . '\\1/i', $source)) {
                    $has_ready_listener = true;
                    break;
                }
            }
            if (!$has_ready_listener) {
                continue;
            }

            $has_complete_fallback = preg_match('/\\bdocument\\s*\\.\\s*readyState\\b/i', $source)
                && preg_match('/(["\\\'])complete\\1/i', $source)
                && preg_match('/\\b(?:window\\s*\\.\\s*)?addEventListener\\s*\\(\\s*(["\\\'])load\\1/i', $source);
            if (!$has_complete_fallback) {
                continue;
            }

            $proven[$dependency] = true;
        }

        return array_keys($proven);
    }



    private function get_delayed_inline_pre_dependency_metadata($handle, $content)
    {
        $handles = $this->get_delayed_inline_pre_dependency_handles($handle, $content);
        return empty($handles) ? '' : implode(',', $handles);
    }



    /** Resolve real executable dependencies, including active WordPress alias groups. */
    private function get_executable_wordpress_script_dependencies($handle, array $additional = array())
    {
        // These are exact WordPress registry keys, not case-insensitive policy patterns.
        $additional = array_values(array_unique(array_filter(array_map('strval', $additional), static fn($value) => '' !== $value)));
        $handle = (string) $handle;
        $scripts = function_exists('wp_scripts') ? wp_scripts() : null;
        if (!is_object($scripts) || !is_array($scripts->registered)) { return $additional; }
        $registered = $scripts->registered;
        $resolve = null;
        $resolve = static function($candidate, array &$seen) use (&$resolve, $registered) {
            $candidate = (string) $candidate;
            if ('' === $candidate || isset($seen[$candidate])) { return array(); }
            $seen[$candidate] = true;
            if (empty($registered[$candidate]) || !is_object($registered[$candidate])) { return array($candidate); }
            $sources = array();
            foreach ((array) ($registered[$candidate]->deps ?? array()) as $dependency) {
                $sources = array_merge($sources, $resolve($dependency, $seen));
            }
            // A source-less alias may still print localized data, translations
            // or before/after inline code. Keep that executable family identity.
            $extra = (array) ($registered[$candidate]->extra ?? array());
            $inline = !empty($extra['before']) || !empty($extra['after']) || !empty($extra['data']) || !empty($registered[$candidate]->textdomain);
            if (!empty($registered[$candidate]->src) || $inline) { $sources[] = $candidate; }
            return $sources;
        };
        $dependencies = array();
        $declared = array_merge((array) ($registered[$handle]->deps ?? array()), $additional);
        foreach ($declared as $dependency) {
            $seen = array();
            foreach ($resolve($dependency, $seen) as $source) { if ($source !== $handle) { $dependencies[$source] = true; } }
        }
        $active = array();
        foreach (array('queue', 'to_do', 'done') as $property) {
            foreach ((array) ($scripts->$property ?? array()) as $candidate) { $active[(string) $candidate] = true; }
        }
        foreach (array_keys($active) as $alias) {
            if (empty($registered[$alias]) || !empty($registered[$alias]->src)) { continue; }
            $seen = array();
            $members = $resolve($alias, $seen);
            $position = array_search($handle, $members, true);
            // An explicitly enqueued alias is one ordered WordPress dependency
            // group. Preserve its native provider sequence, without ordering
            // unrelated groups or inventing a vendor-specific dependency.
            if (false !== $position && $position > 0) { $dependencies[$members[$position - 1]] = true; }
        }
        return array_keys($dependencies);
    }

    private function build_delayed_script_tag($tag, $handle, $src, $reason = '')
    {
        // script_loader_tag may contain inline-before + provider + inline-after.
        // Rewrite the actual provider in that value, preserving every companion
        // for the rendered family's normal lane/order reconciliation.
        $spans = $this->ultracache_collect_script_tag_spans((string) $tag);
        if (count($spans) > 1) {
            foreach ($spans as $span) {
                $source = (string) $this->extract_attribute_from_html_tag($span['open'], 'src');
                if ('' === $source) { continue; }
                $id = (string) $this->extract_attribute_from_html_tag($span['open'], 'id');
                if (html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== html_entity_decode((string) $src, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    && $id !== (string) $handle . '-js') { continue; }
                $replacement = $this->build_delayed_script_tag($span['tag'], $handle, $source, $reason);
                return substr_replace($tag, $replacement, $span['offset'], strlen($span['tag']));
            }
            return $tag;
        }
        $original_attributes = $this->extract_html_tag_attributes($tag);
        $preserved_attributes = array();

        foreach ($original_attributes as $name => $value) {
            $name_lc = strtolower((string) $name);
            if (in_array($name_lc, array('src', 'data-wp-strategy'), true)) {
                continue;
            }

            if ('type' === $name_lc && 'module' !== strtolower((string) $value) && !$this->is_javascript_mime_type((string) $value)) {
                continue;
            }

            if (0 === strpos($name_lc, 'data-ultracache-')) {
                continue;
            }

            $preserved_attributes[$name_lc] = (string) $value;
        }

        $delayed_src = $this->absolutize_public_resource_url($src, home_url('/'));
        if ('' === $delayed_src) {
            $delayed_src = (string) $src;
        }

        $attributes = array(
            'type'                   => 'text/ultracache-delayed-js',
            'data-ultracache-src'          => $delayed_src,
            'data-ultracache-original-src' => (string) $src,
            'data-ultracache-handle'       => (string) $handle,
        );

        if ($this->script_handle_has_active_dependency_edges($handle)) {
            $attributes['data-ultracache-ordered'] = '1';
        }

        /*
         * Keep the real WordPress dependency edges on the executable DELAY
         * placeholder. This is transport topology, not routing policy: it never
         * promotes a script out of DELAY. The browser loader uses these exact
         * edges to preserve provider -> consumer order inside the delayed lane.
         */
        $declared = isset($original_attributes['data-ultracache-deps'])
            ? explode(',', (string) $original_attributes['data-ultracache-deps']) : array();
        $dependencies = $this->get_executable_wordpress_script_dependencies($handle, $declared);
        if (!empty($dependencies)) {
            $attributes['data-ultracache-deps'] = implode(',', $dependencies);
        }

        $reason = sanitize_key((string) $reason);
        if ('' !== $reason) {
            $attributes['data-ultracache-delay-reason'] = $reason;
        }

        if (!empty($preserved_attributes)) {
            $encoded = base64_encode((string) wp_json_encode($preserved_attributes));
            if ('' !== $encoded) {
                $attributes['data-ultracache-attrs'] = $encoded;
            }
        }

        foreach (array('id', 'crossorigin', 'referrerpolicy', 'integrity', 'nonce') as $attribute) {
            if (isset($preserved_attributes[$attribute]) && '' !== $preserved_attributes[$attribute]) {
                $attributes['data-ultracache-' . $attribute] = (string) $preserved_attributes[$attribute];
            }
        }

        // This rewrites an already-rendered script into an UltraCache delayed placeholder after the enqueue phase.
        // Use the WordPress script-tag API rather than compiling raw HTML attributes manually.
        return rtrim(wp_get_script_tag($attributes), "\r\n");
    }



    // Human pattern variants may omit suffixes; executable family keys do not.
    private function normalize_delayed_script_group_handle($handle)
    {
        $handle = trim((string) $handle);
        if ('' === $handle) {
            return '';
        }

        $handle = preg_replace('/-js(?:-extra|-before|-after|-translations)?$/', '', $handle);
        $handle = preg_replace('/-(?:extra|before|after)$/', '', (string) $handle);
        $handle = preg_replace('/\.min\.js$|\.js$/', '', (string) $handle);

        return is_string($handle) ? trim($handle) : '';
    }



    /**
     * Respect established script-level optimizer opt-out attributes emitted by
     * plugins, CMPs, CDN loaders, and integration SDKs. Only explicit skip
     * markers are interoperability contracts here; generic CMP metadata such as
     * data-consent-category must not opt an executable payload out of optimization.
     *
     * @param string $tag Rendered script tag.
     * @return bool
     */
    private function is_script_tag_optimizer_opted_out($tag)
    {
        $tag = (string) $tag;
        if ('' === $tag || false === stripos($tag, '<script')) {
            return false;
        }

        $attributes = $this->extract_html_tag_attributes($tag);
        if (empty($attributes)) {
            return false;
        }

        if (array_key_exists('data-cfasync', $attributes)) {
            $cfasync = strtolower(trim((string) $attributes['data-cfasync']));
            if (in_array($cfasync, array('false', '0', 'off', 'no'), true)) {
                return true;
            }
        }

        $explicit_opt_outs = array(
            'data-no-defer',
            'data-noptimize',
            'data-no-optimize',
            'data-skip-moving',
            'data-skip-lazy-load',
            'nitro-exclude',
            'data-dont-merge',
            'data-wpmeteor-nooptimize',
            'data-pagespeed-no-defer',
            'consent-skip-blocker',
            'data-consent-skip-blocker',
        );

        foreach ($explicit_opt_outs as $attribute) {
            if (array_key_exists($attribute, $attributes)) {
                // A bare/empty marker opts out; an explicitly disabled marker does not.
                $value = strtolower(trim((string) $attributes[$attribute]));
                if (!in_array($value, array('false', '0', 'off', 'no'), true)) {
                    return true;
                }
            }
        }

        return false;
    }



    private function is_delayable_inline_script_tag($tag)
    {
        $tag = (string) $tag;
        if ('' === $tag || false === stripos($tag, '<script')) {
            return false;
        }

        if ($this->is_script_tag_optimizer_opted_out($tag)) {
            return false;
        }

        if (false !== stripos($tag, 'id="ultracache-runtime-js-scan-collector"') || false !== stripos($tag, "id='ultracache-runtime-js-scan-collector'") || false !== stripos($tag, '__ultracacheRuntimeJsScan')) {
            return false;
        }

        if (false !== stripos($tag, ' src=') || false !== stripos($tag, ' data-ultracache-src=') || false !== stripos($tag, 'text/ultracache-delayed-js')) {
            return false;
        }

        $type = strtolower((string) $this->extract_attribute_from_html_tag($tag, 'type'));
        if ('' !== $type && 'module' !== $type && !$this->is_javascript_mime_type($type)) {
            return false;
        }

        $code = trim($this->get_inline_script_code_from_tag($tag));
        if ('' === $code) {
            return false;
        }

        if (false !== stripos($code, '__ultracacheDelayLoader') || false !== stripos($code, 'wp-emoji-settings') || false !== stripos($code, '_wpemojiSettings')) {
            return false;
        }

        if ($this->ultracache_inline_script_uses_document_stream_write($code)) {
            return false;
        }

        return true;
    }



    private function ultracache_inline_script_uses_document_stream_write($code)
    {
        $code = (string) $code;
        if ('' === $code || false === stripos($code, 'document')) {
            return false;
        }

        if (1 === preg_match('/(?:^|[^a-z0-9_$])document\s*(?:\?\.|\.)\s*write(?:ln)?\s*\(/i', $code)) {
            return true;
        }

        return 1 === preg_match('/(?:^|[^a-z0-9_$])document\s*(?:\?\.\s*)?\[\s*(["\'])write(?:ln)?\1\s*\]\s*\(/i', $code);
    }



    private function build_delayed_inline_script_tag($tag, $handle, $reason = '')
    {
        $tag = (string) $tag;
        $spans = $this->ultracache_collect_script_tag_spans($tag);
        if (!isset($spans[0])) {
            return $tag;
        }

        $content = $spans[0]['code'];
        $original_attributes = $this->extract_html_tag_attributes($tag);
        $preserved_attributes = array();

        foreach ($original_attributes as $name => $value) {
            $name_lc = strtolower((string) $name);
            if (in_array($name_lc, array('src', 'data-wp-strategy'), true)) {
                continue;
            }
            if ('type' === $name_lc && 'module' !== strtolower((string) $value) && !$this->is_javascript_mime_type((string) $value)) {
                continue;
            }
            if (0 === strpos($name_lc, 'data-ultracache-')) {
                continue;
            }
            $preserved_attributes[$name_lc] = (string) $value;
        }

        $attributes = array(
            'type'             => 'text/ultracache-delayed-js',
            'data-ultracache-inline' => '1',
            'data-ultracache-handle' => (string) $handle,
        );

        $dependencies = $this->get_executable_wordpress_script_dependencies($handle);
        if (!empty($dependencies)) { $attributes['data-ultracache-deps'] = implode(',', $dependencies); }

        $pre_dependency_metadata = $this->get_delayed_inline_pre_dependency_metadata($handle, $content);
        if ('' !== $pre_dependency_metadata) {
            $attributes['data-ultracache-before-deps'] = $pre_dependency_metadata;
        }

        $reason = sanitize_key((string) $reason);
        if ('' !== $reason) {
            $attributes['data-ultracache-delay-reason'] = $reason;
        }

        if (!empty($preserved_attributes)) {
            $encoded = base64_encode((string) wp_json_encode($preserved_attributes));
            if ('' !== $encoded) {
                $attributes['data-ultracache-attrs'] = $encoded;
            }
        }

        foreach (array('id', 'nonce') as $attribute) {
            if (isset($preserved_attributes[$attribute]) && '' !== $preserved_attributes[$attribute]) {
                $attributes['data-ultracache-' . $attribute] = (string) $preserved_attributes[$attribute];
            }
        }

        // Core supplies the attribute/filter API, but its formatting adds
        // newlines around the body. Preserve the original script bytes: even
        // whitespace is part of an author's valid CSP source hash.
        $rebuilt = wp_get_inline_script_tag($content, $attributes);
        $rebuilt_spans = $this->ultracache_collect_script_tag_spans($rebuilt);
        return isset($rebuilt_spans[0]['open']) ? $rebuilt_spans[0]['open'] . $content . '</script>' : $tag;
    }



    private function extract_html_tag_attributes($tag)
    {
        $attributes = array();
        $tag = (string) $tag;
        if ('' === $tag || false === strpos($tag, '<')) {
            return $attributes;
        }

        $processed = $this->extract_html_tag_attributes_with_processor($tag);
        if (is_array($processed)) {
            return $processed;
        }

        $inside = preg_replace('/^\s*<[a-zA-Z][a-zA-Z0-9:-]*\b/i', '', $tag, 1);
        $inside = preg_replace('/>.*$/s', '', is_string($inside) ? $inside : '');
        if (!is_string($inside) || '' === trim($inside)) {
            return $attributes;
        }

        if (preg_match_all('/\s+([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/i', $inside, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (empty($match[1])) {
                    continue;
                }

                $name = strtolower((string) $match[1]);
                $value = '';
                if (isset($match[2]) && '' !== $match[2]) {
                    $value = (string) $match[2];
                } elseif (isset($match[3]) && '' !== $match[3]) {
                    $value = (string) $match[3];
                } elseif (isset($match[4]) && '' !== $match[4]) {
                    $value = (string) $match[4];
                } else {
                    $value = $name;
                }

                $attributes[$name] = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
            }
        }

        return $attributes;
    }



    private function extract_html_tag_attributes_with_processor($tag)
    {
        if (!$this->html_tag_processor_available()) {
            return null;
        }

        try {
            $processor = new WP_HTML_Tag_Processor((string) $tag);
            if (!$processor->next_tag()) {
                return null;
            }

            $attributes = array();
            if (method_exists($processor, 'get_attribute_names_with_prefix')) {
                foreach ((array) $processor->get_attribute_names_with_prefix('') as $attribute_name) {
                    $name = strtolower((string) $attribute_name);
                    $value = $processor->get_attribute($name);
                    if (true === $value) {
                        $attributes[$name] = $name;
                    } elseif (false === $value || null === $value) {
                        $attributes[$name] = '';
                    } else {
                        $attributes[$name] = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
                    }
                }
                return $attributes;
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }



    private function is_delayable_external_script_tag($tag)
    {
        $tag = (string) $tag;
        if ($this->is_script_tag_optimizer_opted_out($tag)) {
            return false;
        }

        $type = $this->extract_attribute_from_html_tag($tag, 'type');
        if ('' === $type) {
            return true;
        }

        return 'module' === strtolower($type) || $this->is_javascript_mime_type($type);
    }



    private function is_javascript_mime_type($type)
    {
        $type = (string) $type;
        if ('' === $type) { return true; }
        // HTML script type is an essence token, not a Content-Type header.
        // Parameters denote inert data; only classic MIME tokens allow ASCII whitespace.
        $type = strtolower(trim($type, "\x09\x0A\x0C\x0D\x20"));
        return in_array($type, array(
            'application/ecmascript', 'application/javascript', 'application/x-ecmascript', 'application/x-javascript',
            'text/ecmascript', 'text/javascript', 'text/javascript1.0', 'text/javascript1.1', 'text/javascript1.2',
            'text/javascript1.3', 'text/javascript1.4', 'text/javascript1.5', 'text/jscript', 'text/livescript',
            'text/x-ecmascript', 'text/x-javascript',
        ), true);
    }



    private function apply_delayed_script_replacements_with_processor($html, array $records, array $replacements)
    {
        if (!is_string($html) || '' === $html || empty($records) || empty($replacements)) {
            return null;
        }
        // Record indexes belong only to our own scanner. A second tokenizer's
        // SCRIPT ordinal is not an identity (comments/templates can shift it).
        return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
    }



    private function delay_third_party_analytics_scripts_in_html($html, array $settings = array())
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script') || (empty($settings['delay_js_include_list']) && empty($settings['delay_non_critical_js']) && empty($settings['delay_safe_third_party_js']) && empty($settings['delay_functional_third_party_js']) && empty($settings['delay_all_third_party_js']))) {
            return $html;
        }

        $records = $this->collect_script_dependency_records_from_html($html);

        if (empty($records)) {
            return $html;
        }

        $settings = $this->with_registered_native_dependency_snapshot($settings, true, $records);
        $protected_groups = $this->get_user_excluded_script_dependency_groups($records, $settings);
        $protected_indexes = $this->get_user_excluded_script_dependency_indexes($records, $settings);
        $force_defer_groups = $this->get_user_force_deferred_script_dependency_groups($records, $settings);
        $optimizer_opt_out_groups = array();
        foreach ($records as $native_record) {
            $native_group = isset($native_record['group']) ? (string) $native_record['group'] : '';
            if ('' === $native_group) {
                continue;
            }
            $native_handle = isset($native_record['handle']) ? (string) $native_record['handle'] : '';
            $native_src = isset($native_record['src']) ? (string) $native_record['src'] : '';
            $native_tag = isset($native_record['tag']) ? (string) $native_record['tag'] : '';
            if ($this->is_script_tag_optimizer_opted_out($native_tag)) {
                $optimizer_opt_out_groups[$native_group] = true;
            }
        }
        $replacements = array();
        $inline_delay_matches = array();
        $google_queue_patterns = array();
        // Google's SDK is a separate parser-authored tag. Find its selected
        // public queues before routing external families and their companions.
        // Bind each SDK to its case-sensitive l argument (default: dataLayer).
        foreach ($records as $index => $record) {
            if (!empty($record['has_src'])) { continue; }
            $group = (string) ($record['group'] ?? '');
            if (isset($protected_indexes[(int) $index])
                || ('' !== $group && (!empty($protected_groups[$group]) || !empty($optimizer_opt_out_groups[$group]) || !empty($force_defer_groups[$group])))) {
                continue;
            }
            $match = $this->get_inline_third_party_delay_match($record['handle'], $record['tag'], $settings);
            $inline_delay_matches[$index] = $match;
            if (empty($match['matched']) || 'google-tag' !== (string) ($match['queue_sdk'] ?? '')) { continue; }
            $google_queue_patterns[$match['queue_name']] = (string) $match['matched_pattern'];
            $replacements[$index] = $this->set_or_add_html_tag_attribute($record['tag'], 'data-ultracache-queue-pattern', (string) $match['matched_pattern']);
        }
        foreach ($records as $index => $record) {
            if (empty($record['has_src']) || '' === $record['src']) {
                continue;
            }

            $record_group = isset($record['group']) ? (string) $record['group'] : '';
            $optimizer_opted_out = '' !== $record_group && !empty($optimizer_opt_out_groups[$record_group]);
            if (isset($protected_indexes[(int) $index])
                || $this->script_record_matches_user_defer_exclusion($record, $settings)
                || ('' !== $record_group && !empty($protected_groups[$record_group]))
                || $optimizer_opted_out) {
                continue;
            }

            if ($this->script_record_matches_user_force_defer($record, $settings) || ('' !== $record_group && !empty($force_defer_groups[$record_group]))) {
                $deferred = $this->add_defer_attribute_to_script_tag($record['tag'], true);
                if (is_string($deferred) && '' !== $deferred && $deferred !== $record['tag']) {
                    $replacements[$index] = $deferred;
                }
                continue;
            }

            $candidate_tag = $record['open'];
            if (!empty($google_queue_patterns)) {
                $sdk_url = wp_parse_url($this->absolutize_public_resource_url($record['src'], home_url('/')));
                if (in_array(strtolower((string) ($sdk_url['host'] ?? '')), array('www.googletagmanager.com', 'googletagmanager.com'), true)
                    && '/gtag/js' === (string) ($sdk_url['path'] ?? '')) {
                    $sdk_args = array();
                    parse_str((string) ($sdk_url['query'] ?? ''), $sdk_args);
                    $sdk_queue = $sdk_args['l'] ?? 'dataLayer';
                    if (is_string($sdk_queue) && isset($google_queue_patterns[$sdk_queue])) {
                        $candidate_tag = $this->set_or_add_html_tag_attribute($record['tag'], 'data-ultracache-inherited-safe-pattern', $google_queue_patterns[$sdk_queue]);
                    }
                }
            }
            $match = $this->get_third_party_delay_match($record['handle'], $record['src'], $candidate_tag, $settings);
            if (empty($match['matched']) && $this->is_delayable_external_script_tag($record['tag'])
                && $this->should_delay_non_critical_script($record['handle'], $record['src'], $record['tag'], $settings)) {
                $route = $this->ultracache_build_registered_script_route($record['tag'], $record['handle'], $record['src'], $settings);
                $match = array('matched' => true, 'reason' => (string) ($route['reason'] ?? 'non-critical-first-party'));
            }
            if (empty($match['matched'])) {
                continue;
            }

            $reason = isset($match['reason']) ? (string) $match['reason'] : 'third-party';
            $replacements[$index] = $this->build_delayed_script_tag($candidate_tag, $record['handle'], $record['src'], $reason);

            if ('' === $record['group']) {
                continue;
            }

            foreach ($records as $inline_index => $inline_record) {
                if ($inline_index === $index || !empty($inline_record['has_src']) || isset($replacements[$inline_index])) {
                    continue;
                }
                $inline_group = isset($inline_record['group']) ? (string) $inline_record['group'] : '';
                if (isset($protected_indexes[(int) $inline_index])
                    || ('' !== $inline_group && (!empty($protected_groups[$inline_group]) || !empty($optimizer_opt_out_groups[$inline_group])))) {
                    continue;
                }
                if ('' !== $inline_group && !empty($force_defer_groups[$inline_group]) && $this->is_delayable_inline_script_tag($inline_record['tag'])) {
                    $externalized = $this->build_deferred_external_inline_script_tag($inline_record, $settings);
                    if (is_string($externalized) && '' !== $externalized && $externalized !== $inline_record['tag']) {
                        $replacements[$inline_index] = $externalized;
                    }
                    continue;
                }
                if ('' === $inline_record['group'] || $inline_record['group'] !== $record['group']) {
                    continue;
                }
                if (!$this->is_delayable_inline_script_tag($inline_record['tag'])) {
                    continue;
                }
                $replacements[$inline_index] = $this->build_delayed_inline_script_tag($inline_record['tag'], $inline_record['handle'], $reason);
            }
        }

        foreach ($records as $inline_index => $inline_record) {
            if (!empty($inline_record['has_src']) || isset($replacements[$inline_index])) {
                continue;
            }
            $inline_group = isset($inline_record['group']) ? (string) $inline_record['group'] : '';
            if (isset($protected_indexes[(int) $inline_index])
                || $this->script_record_matches_user_defer_exclusion($inline_record, $settings)
                || ('' !== $inline_group && (!empty($protected_groups[$inline_group]) || !empty($optimizer_opt_out_groups[$inline_group])))) {
                continue;
            }
            if (($this->script_record_matches_user_force_defer($inline_record, $settings) || ('' !== $inline_group && !empty($force_defer_groups[$inline_group]))) && $this->is_delayable_inline_script_tag($inline_record['tag'])) {
                $externalized = $this->build_deferred_external_inline_script_tag($inline_record, $settings);
                if (is_string($externalized) && '' !== $externalized && $externalized !== $inline_record['tag']) {
                    $replacements[$inline_index] = $externalized;
                }
                continue;
            }
            if (!$this->is_delayable_inline_script_tag($inline_record['tag'])) {
                continue;
            }

            if ($this->is_wp_inline_dependency_script_record($inline_record)) {
                continue;
            }

            $inline_match = $inline_delay_matches[$inline_index] ?? $this->get_inline_third_party_delay_match($inline_record['handle'], $inline_record['tag'], $settings);
            if (empty($inline_match['matched'])) {
                continue;
            }
            if (!empty($inline_match['queue_bootstrap'])) {
                // Keep the public API native, while its synchronously created
                // SDK receives this actual selection through the dynamic finder.
                $replacements[$inline_index] = $this->set_or_add_html_tag_attribute(
                    $inline_record['tag'], 'data-ultracache-queue-pattern', (string) $inline_match['matched_pattern']
                );
                continue;
            }
            $inline_reason = isset($inline_match['reason']) ? (string) $inline_match['reason'] : 'third-party';
            $replacements[$inline_index] = $this->build_delayed_inline_script_tag($inline_record['tag'], $inline_record['handle'], $inline_reason);
        }

        if (empty($replacements)) {
            return $html;
        }

        ksort($replacements);
        $processed = $this->apply_delayed_script_replacements_with_processor($html, $records, $replacements);

        return is_string($processed) ? $processed : $html;
    }



    private function ultracache_apply_script_record_replacements_by_offset($html, array $records, array $replacements)
    {
        if (!is_string($html) || '' === $html || empty($replacements)) {
            return $html;
        }

        ksort($replacements);
        $out = '';
        $last = 0;
        foreach ($replacements as $index => $replacement) {
            if (!isset($records[$index])) {
                continue;
            }
            $offset = isset($records[$index]['offset']) ? (int) $records[$index]['offset'] : -1;
            $tag = isset($records[$index]['tag']) ? (string) $records[$index]['tag'] : '';
            if ($offset < $last || $offset < 0 || '' === $tag || substr($html, $offset, strlen($tag)) !== $tag) {
                return $html;
            }
            $out .= substr($html, $last, $offset - $last) . (string) $replacement;
            $last = $offset + strlen($tag);
        }

        return $out . substr($html, $last);
    }



    /**
     * Return the effective execution lane of one rendered script record.
     *
     * NATIVE is parser/native execution, DEFER includes defer/async transport,
     * and DELAY is an UltraCache inert delayed placeholder.
     */
    private function ultracache_script_record_lane(array $record)
    {
        if (!empty($record['delayed'])) {
            return 'delay';
        }

        $attrs = $this->extract_html_tag_attributes((string) ($record['open'] ?? ''));
        if (empty($record['has_src'])) {
            // Browser classic inline defer/async attributes have no effect.
            // Only an explicit UltraCache lane declaration may externalize it.
            return 'defer' === strtolower((string) ($attrs['data-ultracache-lane'] ?? '')) ? 'defer' : 'native';
        }
        if (array_key_exists('defer', $attrs) || array_key_exists('async', $attrs)
            || in_array(strtolower((string) ($attrs['data-wp-strategy'] ?? '')), array('defer', 'async'), true)) {
            return 'defer';
        }

        return 'native';
    }



    private function ultracache_script_lane_rank($lane)
    {
        $lane = strtolower(trim((string) $lane));
        if ('native' === $lane) {
            return 0;
        }
        if ('defer' === $lane) {
            return 1;
        }
        return 2;
    }



    /**
     * Return the executable script mode used by final identity dedupe.
     *
     * The delayed loader already treats classic/module and nomodule variants as
     * distinct execution identities. The final HTML pass mirrors that contract
     * after LCP/dependency lane promotion so restored placeholders do not execute
     * a second copy of a payload the loader would previously have discarded.
     */
    private function ultracache_script_record_execution_mode(array $record)
    {
        $open = (string) ($record['open'] ?? '');
        $attrs = $this->extract_html_tag_attributes($open);
        if (!empty($record['delayed'])) {
            $preserved = $this->decode_delayed_script_preserved_attributes($attrs);
            foreach ($preserved as $name => $value) {
                if (!array_key_exists($name, $attrs)) {
                    $attrs[$name] = $value;
                }
            }
        }

        $type = strtolower((string) ($attrs['type'] ?? ''));
        if ('text/ultracache-delayed-js' === $type) {
            $type = '';
        }
        $nomodule = array_key_exists('nomodule', $attrs);

        return $type . '|nomodule:' . ($nomodule ? '1' : '0');
    }



    /** Return true when a rendered record represents executable JavaScript. */
    private function ultracache_script_record_is_executable_js(array $record)
    {
        if (!empty($record['delayed'])) {
            return true;
        }

        $open = (string) ($record['open'] ?? '');
        $type = strtolower((string) $this->extract_attribute_from_html_tag($open, 'type'));
        if ('' === $type || 'module' === $type) {
            return true;
        }

        return $this->is_javascript_mime_type($type);
    }



    /**
     * Build the generic execution-identity keys for one final script record.
     *
     * Contract mirrors delayed-js-loader.js:
     * - duplicate id is scoped to the executable script mode;
     * - external scripts dedupe by absolute normalized src + JS mode;
     * - inline scripts dedupe only with the same occurrence ID and exact code.
     */
    private function ultracache_script_record_execution_identity_keys(array $record)
    {
        if (!$this->ultracache_script_record_is_executable_js($record)) {
            return array();
        }

        $keys = array();
        $id = trim((string) ($record['id'] ?? ''));
        $mode = $this->ultracache_script_record_execution_mode($record);
        $inline_hash = (string) $this->extract_attribute_from_html_tag((string) ($record['open'] ?? ''), 'data-ultracache-inline-source-hash');
        if ('' !== $inline_hash) {
            // Equal inline bodies may share a download but remain separate
            // executable occurrences. A shared src is not their identity.
            return '' === $id ? array() : array('inline-id:' . $id . ':' . $inline_hash . '|mode:' . $mode);
        }
        if ('' !== $id && !empty($record['has_src'])) {
            $keys[] = 'id:' . $id . '|mode:' . $mode;
        }

        if (!empty($record['has_src'])) {
            $src = (string) ($record['src'] ?? '');
            $absolute = $this->absolutize_public_resource_url($src, home_url('/'));
            if ('' === $absolute) {
                $absolute = $src;
            }
            $normalized = $this->normalize_public_resource_url($absolute);
            if ('' !== $normalized) {
                $keys[] = 'src:' . $normalized . '|mode:' . $mode;
            }
        } else {
            $code = (string) ($record['code'] ?? '');
            if ('' !== $id && '' !== $code) {
                $keys[] = 'inline-id:' . $id . ':' . hash('sha256', $code) . '|mode:' . $mode;
            }
        }

        return array_values(array_unique($keys));
    }



    /**
     * Select one executable survivor for every connected duplicate identity set.
     * Earlier lanes win (NATIVE, then DEFER, then DELAY); DOM order breaks ties.
     *
     * @return array<int,bool> Indexes that must be removed from final HTML.
     */
    private function ultracache_select_final_duplicate_script_indexes(array $records)
    {
        $parents = array();
        $owners = array();

        $find = static function ($index) use (&$parents, &$find) {
            if (!isset($parents[$index])) {
                $parents[$index] = $index;
            }
            if ($parents[$index] !== $index) {
                $parents[$index] = $find($parents[$index]);
            }
            return $parents[$index];
        };
        $union = static function ($a, $b) use (&$parents, &$find) {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parents[$rb] = $ra;
            }
        };

        $eligible = array();
        foreach ($records as $index => $record) {
            $keys = $this->ultracache_script_record_execution_identity_keys($record);
            if (empty($keys)) {
                continue;
            }
            $index = (int) $index;
            $eligible[$index] = true;
            $parents[$index] = $index;
            foreach ($keys as $key) {
                if (isset($owners[$key])) {
                    $union($index, (int) $owners[$key]);
                } else {
                    $owners[$key] = $index;
                }
            }
        }

        if (count($eligible) < 2) {
            return array();
        }

        $groups = array();
        foreach (array_keys($eligible) as $index) {
            $root = $find($index);
            if (!isset($groups[$root])) {
                $groups[$root] = array();
            }
            $groups[$root][] = $index;
        }

        $remove = array();
        foreach ($groups as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            $survivor = null;
            $survivor_rank = 99;
            $survivor_offset = PHP_INT_MAX;
            foreach ($indexes as $index) {
                if (!isset($records[$index])) {
                    continue;
                }
                $rank = $this->ultracache_script_lane_rank($this->ultracache_script_record_lane($records[$index]));
                $offset = isset($records[$index]['offset']) ? (int) $records[$index]['offset'] : PHP_INT_MAX;
                if (null === $survivor || $rank < $survivor_rank || ($rank === $survivor_rank && $offset < $survivor_offset)) {
                    $survivor = $index;
                    $survivor_rank = $rank;
                    $survivor_offset = $offset;
                }
            }
            if (null === $survivor) {
                continue;
            }
            foreach ($indexes as $index) {
                if ((int) $index !== (int) $survivor) {
                    $remove[(int) $index] = true;
                }
            }
        }

        return $remove;
    }



    /**
     * Build the one shared DEFER dispatcher tag for an inline registry entry.
     *
     * The dispatcher asset is shared by every DEFER occurrence on the page, so
     * the browser fetches one tiny file while each script occurrence keeps its
     * exact DOM position relative to external deferred scripts.
     */
    private function ultracache_build_inline_registry_defer_dispatcher_tag(array $record, $key, $fingerprint)
    {
        if (!defined('ULTRACACHE_URL')) {
            return (string) ($record['tag'] ?? '');
        }

        $source_tag = (string) ($record['tag'] ?? '');
        $original_attributes = $this->extract_html_tag_attributes($source_tag);
        $preserved_attributes = array();
        foreach ($original_attributes as $name => $value) {
            $name_lc = strtolower((string) $name);
            if (in_array($name_lc, array('src', 'async', 'defer', 'data-wp-strategy'), true)) {
                continue;
            }
            if (0 === strpos($name_lc, 'data-ultracache-')) {
                continue;
            }
            if (!preg_match('/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/', $name_lc)) {
                continue;
            }
            $preserved_attributes[$name_lc] = is_scalar($value) ? (string) $value : '';
        }

        $encoded_attrs = base64_encode((string) wp_json_encode($preserved_attributes));
        // Resolve at render time: bootstrap constants can predate URL/scheme filters.
        $dispatcher_src = function_exists('ultracache_plugin_url')
            ? ultracache_plugin_url('assets/js/inline-registry-dispatcher.js')
            : trailingslashit((string) ULTRACACHE_URL) . 'assets/js/inline-registry-dispatcher.js';
        if (function_exists('ultracache_normalize_public_url')) {
            $dispatcher_src = ultracache_normalize_public_url($dispatcher_src, array('preserve_path_encoding' => true));
        }
        if (defined('ULTRACACHE_VERSION')) {
            $dispatcher_src = add_query_arg('ver', rawurlencode((string) ULTRACACHE_VERSION), $dispatcher_src);
        }

        $attrs = array(
            'src' => $dispatcher_src,
            'defer' => true,
            'data-ultracache-inline-registry-dispatcher' => '1',
            'data-ultracache-inline-registry-key' => (string) $key,
            'data-ultracache-inline-fingerprint' => (string) $fingerprint,
            'data-ultracache-inline-registry-attrs' => $encoded_attrs,
            'data-ultracache-finder-bypass' => '1',
            'data-ultracache-lane' => 'defer',
        );

        $handle = trim((string) ($record['handle'] ?? ''));
        if ('' !== $handle) {
            $attrs['data-ultracache-handle'] = $handle;
        }
        foreach (array('id', 'nonce') as $attribute) {
            if (isset($preserved_attributes[$attribute]) && '' !== (string) $preserved_attributes[$attribute]) {
                $attrs[$attribute] = (string) $preserved_attributes[$attribute];
            }
        }

        $tag = rtrim(wp_get_script_tag($attrs), "\r\n");
        // Finalization replaces the routed inline node. Record the executable
        // transport itself, only during the existing verified Runtime Scan.
        return method_exists($this, 'ultracache_add_classification_audit_attributes_to_script_tag')
            ? $this->ultracache_add_classification_audit_attributes_to_script_tag($tag, array(
                'lane' => 'defer',
                'reason' => 'inline-registry-dispatcher',
                'rule_id' => 'ultracache-runtime-module',
            ), $handle, $dispatcher_src, 'inline-registry-finalizer')
            : $tag;
    }



    /** Replace one delayed inline body with a registry-key placeholder. */
    private function ultracache_build_inline_registry_delay_placeholder(array $record, $key, $fingerprint)
    {
        $tag = (string) ($record['tag'] ?? '');
        if ('' === $tag) {
            return $tag;
        }

        $attrs = $this->extract_html_tag_attributes($tag);
        if (empty($attrs)) {
            return $tag;
        }
        $attrs['data-ultracache-inline-registry-key'] = (string) $key;
        $attrs['data-ultracache-inline-fingerprint'] = (string) $fingerprint;
        $attrs['data-ultracache-inline-registry'] = '1';

        return rtrim(wp_get_inline_script_tag('', $attrs), "\r\n");
    }



    /**
     * Finalize selected inline execution without changing source-unit order.
     *
     * DEFER entries become native external scripts at the original DOM
     * position. DELAY entries remain delayed placeholders but carry only a
     * registry key. NATIVE and parser-sensitive/explicit-opt-out scripts remain
     * browser-owned.
     */
    private function ultracache_collect_non_native_inline_registry_in_html($html, array $settings = array())
    {
        unset($settings);

        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return $html;
        }

        $records = $this->collect_script_dependency_records_from_html($html);
        if (empty($records)) {
            return $html;
        }

        $entries = array();
        $replacements = array();
        $ordinal = 0;
        $public_inline_assets = null;

        foreach ($records as $index => $record) {
            if (!empty($record['has_src']) || !$this->ultracache_script_record_is_executable_js($record)) {
                continue;
            }

            // Runtime activations and their DOM markers belong to the original
            // helper, rather than the generic deferred inline transport.
            if ($this->is_ultracache_frontend_js_helper_record($record)) { continue; }

            $tag = (string) ($record['tag'] ?? '');
            if ('' === $tag
                || false !== stripos($tag, 'data-ultracache-inline-registry-manifest=')
                || false !== stripos($tag, 'data-ultracache-inline-registry-dispatcher=')) {
                continue;
            }

            $lane = $this->ultracache_script_record_lane($record);
            if (!in_array($lane, array('defer', 'delay'), true)) {
                continue;
            }

            $source_tag = !empty($record['delayed']) ? $this->restore_delayed_script_record_tag($record) : $tag;
            if (!$this->is_delayable_inline_script_tag($source_tag)) {
                continue;
            }

            $code = $this->get_inline_script_code_from_tag($source_tag);
            if ('' === trim($code)) {
                continue;
            }

            if ('defer' === $lane) {
                if (null === $public_inline_assets) {
                    // Reuse the actual request/response privacy policy even
                    // when HTML Page Cache is disabled. A worker transforms a
                    // previously admitted anonymous public source document.
                    $public_inline_assets = !empty($GLOBALS['ultracache_anonymous_public_cache_transform']);
                    if (!$public_inline_assets) {
                        $decision = $this->get_cache_eligibility_decision('', false);
                        $public_inline_assets = !empty($decision['cacheable']) && '' === $this->get_skip_store_reason($html);
                    }
                }
                if ($public_inline_assets && false === strpos($code, 'uc-esi-nonce-v1-')) {
                    $replacement = $this->build_native_deferred_inline_script_tag($record, $code);
                    if ($replacement !== $tag) { $replacements[(int) $index] = $replacement; }
                    continue;
                }
            }

            $ordinal++;
            $fingerprint = hash('sha256', $code);
            $key = 'uc-inline-' . $ordinal . '-' . substr($fingerprint, 0, 16);
            $handle = trim((string) ($record['handle'] ?? ''));
            $id = trim((string) ($record['id'] ?? ''));

            $entries[$key] = array(
                'ordinal' => $ordinal,
                'lane' => $lane,
                'handle' => $handle,
                'id' => $id,
                'fingerprint' => $fingerprint,
                'code' => $code,
            );

            // A private/nonshareable response keeps its source in that
            // response's existing execution transport, never a public file.
            $replacement = 'defer' === $lane
                ? $this->ultracache_build_inline_registry_defer_dispatcher_tag($record, $key, $fingerprint)
                : $this->ultracache_build_inline_registry_delay_placeholder($record, $key, $fingerprint);

            if (is_string($replacement) && '' !== $replacement && $replacement !== $tag) {
                $replacements[(int) $index] = $replacement;
            } else {
                unset($entries[$key]);
                $ordinal--;
            }
        }

        if (empty($replacements)) {
            return $html;
        }
        if (empty($entries)) {
            return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
        }

        $manifest = array(
            'version' => 1,
            'count' => count($entries),
            'entries' => $entries,
        );
        $json = wp_json_encode($manifest, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || '' === $json) {
            throw new RuntimeException('Could not encode the delayed/private inline execution registry: ' . json_last_error_msg());
        }

        $manifest_tag = rtrim(wp_get_inline_script_tag($json, array(
            'type' => 'application/json',
            'id' => 'ultracache-inline-registry-v1',
            'data-ultracache-inline-registry-manifest' => '1',
            'data-ultracache-inline-registry-count' => (string) count($entries),
        )), "\r\n");

        // A required transport failure is incomplete work, not a successful
        // conversion. The caller retains the original coherent JS group.
        if (!is_string($manifest_tag) || '' === $manifest_tag) {
            throw new RuntimeException('Could not render the delayed/private inline execution registry.');
        }
        $updated = $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
        if (!is_string($updated) || '' === $updated || $updated === $html) {
            throw new RuntimeException('Could not finalize the selected inline JavaScript replacements.');
        }
        $html = $updated;

        $body_pos = strripos($html, '</body>');
        if (false !== $body_pos) {
            return substr($html, 0, $body_pos) . $manifest_tag . "\n" . substr($html, $body_pos);
        }

        $html_pos = strripos($html, '</html>');
        if (false !== $html_pos) {
            return substr($html, 0, $html_pos) . $manifest_tag . "\n" . substr($html, $html_pos);
        }

        return $html . "\n" . $manifest_tag;
    }



    /**
     * Enforce one final executable instance per generic script identity after all
     * LCP and dependency lane promotions have completed.
     */
    private function ultracache_dedupe_final_script_execution_identities_in_html($html)
    {
        if (!is_string($html) || '' === $html || false === stripos($html, '<script')) {
            return $html;
        }

        $records = $this->collect_script_dependency_records_from_html($html);
        if (empty($records)) {
            return $html;
        }

        $remove = $this->ultracache_select_final_duplicate_script_indexes($records);
        if (empty($remove)) {
            return $html;
        }

        $replacements = array();
        foreach (array_keys($remove) as $index) {
            $replacements[(int) $index] = '';
        }

        return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
    }



    /** Reapply the selected route to known registered providers emitted raw by a later filter. */
    private function ultracache_reconcile_registered_defer_html_routes($html, array $settings = array())
    {
        if (empty($settings['defer_js']) || !empty($settings['delay_all_js']) || !function_exists('wp_scripts')) { return $html; }
        $scripts = wp_scripts();
        if (!($scripts instanceof WP_Scripts)) { return $html; }
        $records = $this->collect_script_dependency_records_from_html($html);
        $replacements = array();
        foreach ($records as $index => $record) {
            if (empty($record['has_src']) || !empty($record['delayed']) || $this->is_ultracache_frontend_js_helper_record($record)) { continue; }
            $handle = (string) ($record['registered_handle'] ?? '');
            if ('' === $handle || empty($scripts->registered[$handle])) { continue; }
            $src = (string) $record['src'];
            // Existing explicit loading attributes remain authored decisions.
            $attrs = $this->extract_html_tag_attributes($record['open']);
            if (array_key_exists('async', $attrs) || array_key_exists('defer', $attrs)) { continue; }
            $tag = (string) $record['tag'];
            $route = $this->ultracache_build_registered_script_route($tag, $handle, $src, $settings);
            $replacement = $this->ultracache_apply_registered_script_route($route, $tag, $handle, $src, $settings);
            if (is_string($replacement) && $replacement !== $tag) { $replacements[$index] = $replacement; }
        }
        return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
    }

    /**
     * Rebuild one rendered script record in an earlier/equal execution lane.
     * Dependency normalization never pushes a script later than its selected
     * policy lane; it only preserves an executable ordering invariant.
     */
    private function ultracache_build_script_record_for_lane(array $record, $lane, array $settings = array(), $reason = 'dependency-lane-coherence')
    {
        $lane = strtolower(trim((string) $lane));
        $source_tag = !empty($record['delayed']) ? $this->restore_delayed_script_record_tag($record) : (string) ($record['tag'] ?? '');
        if ('' === $source_tag) {
            return '';
        }

        // An explicit exclusion keeps the site's authored loading semantics,
        // including its real WordPress dependency closure. Family/source
        // reconciliation must not turn that exclusion into forced blocking
        // or externalize its inline companions on a later HTML pass.
        if ($this->script_record_matches_user_defer_exclusion($record, $settings)) {
            return $source_tag;
        }

        $handle = isset($record['handle']) ? (string) $record['handle'] : '';
        $src = isset($record['src']) ? (string) $record['src'] : '';

        if ('native' === $lane) {
            $replacement = $this->strip_native_loading_attributes_from_script_tag($source_tag);
        } elseif ('defer' === $lane) {
            if (!empty($record['has_src'])) {
                $replacement = $this->add_defer_attribute_to_script_tag($source_tag, true);
            } else {
                if (!$this->is_delayable_inline_script_tag($source_tag)) { return $source_tag; }
                $defer_record = $record;
                $defer_record['tag'] = $source_tag;
                $defer_record['delayed'] = false;
                $replacement = $this->build_deferred_external_inline_script_tag($defer_record, $settings, true);
                // Preserve the caller's exact no-conversion/fallback signal.
                if ($replacement === $source_tag) { return $replacement; }
            }
        } elseif ('delay' === $lane) {
            if (!empty($record['delayed'])) {
                $replacement = (string) ($record['tag'] ?? '');
            } elseif (!empty($record['has_src'])) {
                $replacement = $this->build_delayed_script_tag($source_tag, $handle, $src, $reason);
            } elseif ($this->is_delayable_inline_script_tag($source_tag)) {
                $replacement = $this->build_delayed_inline_script_tag($source_tag, $handle, $reason);
                if ($replacement === $source_tag) { return $replacement; }
            } else {
                return $source_tag;
            }
        } else {
            return $source_tag;
        }

        // Restoration/rebuilding drops transport metadata. Record the final
        // family lane rather than retaining an earlier Router decision.
        return method_exists($this, 'ultracache_add_classification_audit_attributes_to_script_tag')
            ? $this->ultracache_add_classification_audit_attributes_to_script_tag($replacement, array(
                'lane' => $lane, 'reason' => $reason, 'rule_id' => 'html-family-coherence',
            ), $handle, $src, 'html-family-normalizer')
            : $replacement;
    }



    /** Return the concrete execution phase of one WordPress script-family record. */
    private function ultracache_script_family_record_phase(array $record)
    {
        if (!empty($record['has_src'])) {
            return 'external';
        }

        $phase_id = trim((string) ($record['consent_original_id'] ?? ''));
        $id = strtolower('' !== $phase_id ? $phase_id : trim((string) ($record['id'] ?? '')));
        if (preg_match('/-js-before$/', $id)) {
            return 'before';
        }
        if (preg_match('/-js(?:-extra)?$/', $id) || preg_match('/-js-extra$/', $id)) {
            return 'data';
        }
        if (preg_match('/-js-translations$/', $id)) {
            return 'translations';
        }
        if (preg_match('/-js-after$/', $id)) {
            return 'after';
        }
        return 'inline';
    }



    /**
     * Return the structural Real Cookie Banner consent contract carried by an
     * inline WordPress family companion. This is intentionally vendor-agnostic:
     * the application/consent + consent-* attributes are the browser contract.
     */
    private function ultracache_application_consent_contract_from_record(array $record)
    {
        $open = (string) ($record['open'] ?? '');
        if ('' === $open) {
            return array();
        }

        $type = strtolower(trim((string) $this->extract_attribute_from_html_tag($open, 'type')));
        if ('text/plain' === $type) {
            $category = trim((string) $this->extract_attribute_from_html_tag($open, 'data-category'));
            if ('' !== $category) {
                return array('_cmp' => 'complianz', 'data-category' => $category,
                    'data-service' => trim((string) $this->extract_attribute_from_html_tag($open, 'data-service')));
            }
        }
        if ('application/consent' !== $type) {
            return array();
        }

        $required = trim((string) $this->extract_attribute_from_html_tag($open, 'consent-required'));
        $by = trim((string) $this->extract_attribute_from_html_tag($open, 'consent-by'));
        $consent_id = trim((string) $this->extract_attribute_from_html_tag($open, 'consent-id'));
        if ('' === $required || '' === $by || '' === $consent_id) {
            return array();
        }

        $original_type = trim((string) $this->extract_attribute_from_html_tag($open, 'consent-original-type-_'));
        if ('' === $original_type) {
            $original_type = 'application/javascript';
        }

        return array(
            '_cmp' => 'rcb',
            'consent-required' => $required,
            'consent-by' => $by,
            'consent-id' => $consent_id,
            'consent-original-type-_' => $original_type,
            'consent-condition' => trim((string) $this->extract_attribute_from_html_tag($open, 'consent-condition')),
            'consent-negate' => trim((string) $this->extract_attribute_from_html_tag($open, 'consent-negate')),
        );
    }



    /**
     * Rebuild an external consumer under the same application/consent contract
     * as its inline WordPress family companion. Real Cookie Banner represents
     * blocked external scripts with consent-original-src-_ and no live src; the
     * CMP then restores the payload after consent in original DOM order.
     */
    private function ultracache_build_application_consent_external_script_tag(array $record, array $contract)
    {
        $source_tag = !empty($record['delayed']) ? $this->restore_delayed_script_record_tag($record) : (string) ($record['tag'] ?? '');
        if ('' === $source_tag) {
            return '';
        }

        $src = trim((string) ($record['src'] ?? ''));
        if ('' === $src) {
            $src = trim((string) $this->extract_attribute_from_html_tag($source_tag, 'src'));
        }
        if ('' === $src) {
            $src = trim((string) $this->extract_attribute_from_html_tag($source_tag, 'consent-original-src-_'));
        }
        if ('' === $src) {
            return $source_tag;
        }

        $source_attrs = $this->extract_html_tag_attributes($source_tag);
        $attributes = array();
        foreach (array('id', 'nonce', 'crossorigin', 'referrerpolicy', 'integrity', 'nomodule') as $name) {
            if (!array_key_exists($name, $source_attrs)) {
                continue;
            }
            $value = $source_attrs[$name];
            $attributes[$name] = true === $value || $value === $name ? true : (string) $value;
        }

        if ('complianz' === ($contract['_cmp'] ?? '')) {
            $attributes['type'] = 'text/plain';
            $attributes['data-cmplz-src'] = $src;
            $attributes['data-category'] = (string) $contract['data-category'];
            if (!empty($contract['data-service'])) { $attributes['data-service'] = (string) $contract['data-service']; }
            if (!empty($source_attrs['data-waitfor'])) { $attributes['data-waitfor'] = (string) $source_attrs['data-waitfor']; }
            return rtrim(wp_get_script_tag($attributes), "\r\n");
        }
        // The coherent RCB family has transferred ownership to the provider.
        // Its native copy must retain that ownership after actual permission;
        // the inert type and original-src remain the authorization boundary.
        $attributes['data-no-defer'] = '1';
        $attributes['consent-original-src-_'] = $src;
        foreach (array('consent-required', 'consent-by', 'consent-id', 'consent-original-type-_', 'consent-condition', 'consent-negate') as $name) {
            if (isset($contract[$name]) && '' !== trim((string) $contract[$name])) {
                $attributes[$name] = (string) $contract[$name];
            }
        }
        $attributes['type'] = 'application/consent';

        return rtrim(wp_get_script_tag($attributes), "\r\n");
    }

    /**
     * Keep WordPress inline-before/after/data/translations companions in the
     * same lane as their registered external script without forcing the whole
     * group NATIVE. The selected lane remains policy-owned; family metadata only
     * preserves the original WordPress execution topology inside that lane.
     */
    private function ultracache_normalize_inline_companion_group_lanes_in_html($html, array $settings = array())
    {
        $records = $this->collect_script_dependency_records_from_html($html);
        if (empty($records)) {
            return $html;
        }

        $groups = array();
        foreach ($records as $index => $record) {
            $group = isset($record['group']) ? (string) $record['group'] : '';
            if ('' === $group) {
                continue;
            }
            if (!isset($groups[$group])) {
                $groups[$group] = array();
            }
            $groups[$group][] = (int) $index;
        }

        $replacements = array();
        if (!empty($settings['real_cookie_banner_compatibility'])) {
            foreach ($records as $index => $record) {
                $contract = $this->ultracache_application_consent_contract_from_record($record);
                if ('rcb' !== ($contract['_cmp'] ?? '')) { continue; }
                // Mark the inert template, never infer permission from metadata
                // on an already executable third-party script. RCB preserves
                // this optimizer attribute when it later activates the copy.
                // WP_HTML_Tag_Processor needs the complete raw-text element.
                $replacements[(int) $index] = $this->set_or_add_html_tag_attribute((string) $record['tag'], 'data-no-defer', '1');
            }
        }
        foreach ($groups as $group => $indexes) {
            // Bundle configs are WordPress inline-before data for the executor.
            // Preserve that order instead of externalizing them through a
            // dispatcher that adds a request before the deferred runtime.
            if (0 === strpos((string) $group, 'ultracache-runtime-')
                && !empty($this->ultracache_get_frontend_runtime_bundle($group))) {
                continue;
            }
            $external = array();
            $inline = array();
            foreach ($indexes as $index) {
                if (!isset($records[$index])) {
                    continue;
                }
                if (!empty($records[$index]['has_src'])) {
                    $external[] = $index;
                } else {
                    $inline[] = $index;
                }
            }
            if (empty($external) || empty($inline)) {
                continue;
            }

            /*
             * If an inline companion is already owned by an application/consent
             * controller, the external consumer must inherit that exact consent
             * contract instead of being released as native JavaScript. Otherwise
             * the consumer can execute before its consent-held data/before script.
             */
            $consent_contract = array();
            $consent_contract_conflict = false;
            $has_consent_ownership = false;
            foreach ($inline as $index) {
                if (!isset($records[$index])) {
                    continue;
                }
                $candidate = $this->ultracache_application_consent_contract_from_record($records[$index]);
                $open = (string) ($records[$index]['open'] ?? '');
                $type = strtolower(trim((string) $this->extract_attribute_from_html_tag($open, 'type')));
                $owned = 'application/consent' === $type || ('text/plain' === $type
                    && '' !== (string) $this->extract_attribute_from_html_tag($open, 'data-category'));
                $has_consent_ownership = $has_consent_ownership || $owned;
                if (empty($candidate)) {
                    if ($owned) { $consent_contract_conflict = true; }
                    continue;
                }
                if (empty($consent_contract)) {
                    $consent_contract = $candidate;
                    continue;
                }
                if ($consent_contract !== $candidate) {
                    $consent_contract_conflict = true;
                }
            }

            if ($has_consent_ownership && ($consent_contract_conflict || empty($consent_contract))) {
                // No single provider contract can own this whole family. Keep
                // each authored CMP type/source and each executable member's
                // selected lane; do not invent an inert type with no releaser.
                continue;
            }

            if (!empty($consent_contract) && !$consent_contract_conflict) {
                $complianz_after_source = '';
                if ('complianz' === ($consent_contract['_cmp'] ?? '')) {
                    foreach ($external as $external_index) {
                        $complianz_after_source = (string) ($records[$external_index]['src'] ?? '');
                    }
                }
                $family_sequence = 0;
                foreach ($indexes as $index) {
                    if (!isset($records[$index])) {
                        continue;
                    }
                    $family_sequence++;
                    if (!empty($records[$index]['has_src'])) {
                        $replacement = $this->ultracache_build_application_consent_external_script_tag($records[$index], $consent_contract);
                    } else {
                        $replacement = (string) ($records[$index]['tag'] ?? '');
                    }
                    if (!is_string($replacement) || '' === $replacement) {
                        continue;
                    }
                    if ('rcb' === ($consent_contract['_cmp'] ?? '')) {
                        $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-no-defer', '1');
                    }
                    $phase = $this->ultracache_script_family_record_phase($records[$index]);
                    if ('' !== $complianz_after_source && 'after' === $phase
                        && '' === trim((string) $this->extract_attribute_from_html_tag((string) $records[$index]['open'], 'data-waitfor'))) {
                        // Complianz otherwise runs inline-after immediately
                        // while its dynamic external is still downloading.
                        // Use its native dependency contract, preserving any
                        // dependency already authored on the original template.
                        $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-waitfor', $complianz_after_source);
                    }
                    $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family', (string) $group);
                    $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family-sequence', (string) $family_sequence);
                    $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family-phase', $phase);
                    if ($replacement !== (string) ($records[$index]['tag'] ?? '')) {
                        $replacements[(int) $index] = $replacement;
                    }
                }
                continue;
            }

            $target_rank = 2;
            foreach ($external as $index) {
                $target_rank = min($target_rank, $this->ultracache_script_lane_rank($this->ultracache_script_record_lane($records[$index])));
            }

            foreach ($inline as $index) {
                $source_tag = !empty($records[$index]['delayed']) ? $this->restore_delayed_script_record_tag($records[$index]) : (string) ($records[$index]['tag'] ?? '');
                if ($this->is_script_tag_optimizer_opted_out($source_tag) || !$this->is_delayable_inline_script_tag($source_tag)) {
                    $target_rank = 0;
                    break;
                }
            }

            $target_lane = 0 === $target_rank ? 'native' : (1 === $target_rank ? 'defer' : 'delay');
            $group_replacements = array();
            $defer_failed = false;
            $family_sequence = 0;
            foreach ($indexes as $index) {
                if (!isset($records[$index])) {
                    continue;
                }
                $family_sequence++;
                $replacement = $this->ultracache_build_script_record_for_lane($records[$index], $target_lane, $settings, 'inline-companion-lane-coherence');
                // A second pass may return an already deferred inline record
                // unchanged. That is success, not a reason to make the family native.
                if ('defer' === $target_lane && empty($records[$index]['has_src'])
                    && 'defer' !== $this->ultracache_script_record_lane($records[$index])
                    && $replacement === (string) ($records[$index]['tag'] ?? '')) {
                    $defer_failed = true;
                    break;
                }
                if (!is_string($replacement) || '' === $replacement) {
                    continue;
                }

                $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family', (string) $group);
                $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family-sequence', (string) $family_sequence);
                $replacement = $this->set_or_add_html_tag_attribute($replacement, 'data-ultracache-family-phase', $this->ultracache_script_family_record_phase($records[$index]));

                if ($replacement !== (string) ($records[$index]['tag'] ?? '')) {
                    $group_replacements[$index] = $replacement;
                }
            }

            if ($defer_failed) {
                $group_replacements = array();
                foreach ($indexes as $index) {
                    if (!isset($records[$index])) {
                        continue;
                    }
                    $replacement = $this->ultracache_build_script_record_for_lane($records[$index], 'native', $settings, 'inline-companion-native-fallback');
                    if (is_string($replacement) && '' !== $replacement && $replacement !== (string) ($records[$index]['tag'] ?? '')) {
                        $group_replacements[$index] = $replacement;
                    }
                }
            }

            foreach ($group_replacements as $index => $replacement) {
                $replacements[(int) $index] = $replacement;
            }
        }

        if (empty($replacements)) {
            return $html;
        }

        return $this->ultracache_apply_script_record_replacements_by_offset($html, $records, $replacements);
    }



    private function ultracache_resolve_dependency_lane_ranks(array $handle_rank, array $dependency_map)
    {
        $target_rank = array();
        foreach ($handle_rank as $handle => $rank) {
            $handle = (string) $handle;
            if ('' === $handle) {
                continue;
            }
            $target_rank[$handle] = max(0, min(2, (int) $rank));
        }

        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($target_rank as $dependent => $dependent_rank) {
                foreach ((array) ($dependency_map[$dependent] ?? array()) as $dependency) {
                    $dependency = (string) $dependency;
                    if ('' === $dependency || !isset($target_rank[$dependency])) {
                        continue;
                    }
                    if ($target_rank[$dependency] > $dependent_rank) {
                        $target_rank[$dependency] = $dependent_rank;
                        $changed = true;
                    }
                }
            }
        }

        return $target_rank;
    }



    private function get_inline_script_code_from_tag($tag)
    {
        $tag = (string) $tag;
        if ('' === $tag) {
            return '';
        }

        $spans = $this->ultracache_collect_script_tag_spans($tag);
        return isset($spans[0]) ? (string) $spans[0]['code'] : '';
    }



    private function infer_script_handle_from_tag($tag, $src = '')
    {
        $handle = $this->extract_attribute_from_html_tag($tag, 'data-ultracache-handle');
        $handle = trim((string) $handle);
        if ('' !== $handle) {
            return $handle;
        }

        $id = $this->extract_attribute_from_html_tag($tag, 'id');
        $id = trim((string) $id);
        if ('' === $id) {
            $id = trim((string) $this->extract_attribute_from_html_tag($tag, 'data-ultracache-id'));
        }
        if ('' !== $id) {
            $id = preg_replace('/-js(?:-extra|-before|-after|-translations)?$/', '', $id);
            return is_string($id) ? $id : '';
        }

        $path = (string) wp_parse_url((string) $src, PHP_URL_PATH);
        $base = basename($path);
        if ('' === $base) {
            return '';
        }

        return preg_replace('/\.min\.js$|\.js$/i', '', $base);
    }

}
