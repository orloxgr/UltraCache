<?php
/** Registered WordPress render boundaries, using the existing signed fragment owner. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_ESI_WordPress_Parts
{
    private static $selected = array();
    private static $rendering = false;
    private static $unisolated = false;
    private static $sources = array();
    private static $menu_frames = array();

    public static function private_reason()
    {
        return self::$unisolated ? 'selected-wordpress-part-without-fragment-delivery' : '';
    }

    /** Read the site's native registries; do not crawl posts or run callbacks to discover them. */
    public static function discover()
    {
        global $wp_widget_factory, $shortcode_tags;
        $parts = array();
        $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
        $add = static function ($kind, $name, $label) use (&$parts, $registry) {
            if ($registry->native_part_component($kind, $name)) { return; }
            $id = 'wordpress-' . $kind . '-' . hash('sha256', $name);
            $parts[$id] = array('id' => $id, 'kind' => $kind, 'name' => $name,
                'label' => $label, 'defaultMode' => 'native',
                'declaration' => apply_filters('ultracache_wordpress_part_declaration', array(
                    'scope' => 'public', 'scope_source' => 'registry-default',
                    'cookie_names' => array(), 'cookie_prefixes' => array(), 'requires_full_request_context' => false), $kind, $name));
        };
        foreach ((array) ($wp_widget_factory->widgets ?? array()) as $widget) {
            if ($widget instanceof WP_Widget) {
                $add('widget', get_class($widget), __('Widget', 'ultracache') . ': ' . wp_strip_all_tags($widget->name));
            }
        }
        foreach ((array) $shortcode_tags as $tag => $callback) {
            if (is_callable($callback)) { $add('shortcode', (string) $tag, __('Shortcode', 'ultracache') . ': [' . $tag . ']'); }
        }
        if (class_exists('WP_Block_Type_Registry')) {
            foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
                if (is_callable($type->render_callback)) {
                    $add('block', $name, __('Dynamic block', 'ultracache') . ': ' . ($type->title ?: $name) . ' (' . $name . ')');
                }
            }
        }
        uasort($parts, static function ($left, $right) { return strnatcasecmp($left['label'], $right['label']); });
        return $parts;
    }

    /** Unselected discoveries do not register transforms or acquire privacy authority. */
    public static function register_selected()
    {
        $settings = class_exists('Ultra_Cache_WP') ? Ultra_Cache_WP::get_settings() : array();
        $choices = $settings['fragment_delivery_modes'] ?? array();
        $default = $settings['fragment_delivery_default'] ?? 'native';
        $private_choices = array_filter((array) ($settings['fragment_scopes'] ?? array()), static fn($scope) => $scope === 'private');
        $registry = Ultra_Cache_Varnish_ESI_Registry::instance();
        $new = array_filter((array) $choices, static function ($mode, $id) use ($registry) {
            return in_array($mode, array('esi', 'ajax'), true)
                && preg_match('/\Awordpress-(?:widget|shortcode|block)-[a-f0-9]{64}\z/D', $id) && !$registry->get($id);
        }, ARRAY_FILTER_USE_BOTH);
        if (!$new && !$private_choices && !in_array($default, array('esi', 'ajax'), true)) { return; }
        foreach (self::discover() as $id => $part) {
            if (isset(self::$selected[$id]) || (!isset($private_choices[$id]) && !in_array($choices[$id] ?? $default, array('esi', 'ajax'), true))) { continue; }
            $definition = array_merge($part['declaration'], array('label' => $part['label'], 'delivery_modes' => array('native', 'esi', 'ajax'),
                'default_delivery' => 'native', 'auto_discovered' => true,
                'renderer' => array(__CLASS__, 'render'), 'fallback' => '',
                'context_keys' => array('post', 'source', 'origin', 'reference', 'template_type', 'element', 'placement', 'depth', 'page_uri'), 'needs_main_query' => true));
            $result = $part['kind'] === 'widget'
                ? Ultra_Cache_ESI_Widgets::register($part['name'], $definition)
                : ultracache_register_varnish_esi_fragment($id, $definition);
            if (true === $result) { self::$selected[$id] = $part; }
            elseif (is_wp_error($result)) { do_action('ultracache_esi_part_registration_error', $result); }
        }
    }

    private static function document_context()
    {
        return self::$selected && !self::$rendering && !Ultra_Cache_Varnish_Delivery::is_preparing()
            && !ultracache_should_bypass_logged_in_frontend_optimizations()
            && !is_admin() && !wp_doing_ajax() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    private static function selected($kind, $name)
    {
        $id = 'wordpress-' . $kind . '-' . hash('sha256', $name);
        return isset(self::$selected[$id]) ? Ultra_Cache_Varnish_ESI_Registry::instance()->get($id) : null;
    }

    private static function public_post($id)
    {
        $post = get_post(absint($id));
        return $post && 'publish' === $post->post_status && '' === $post->post_password ? $post : null;
    }

    private static function fingerprint($value)
    {
        return hash('sha256', is_string($value) ? $value : wp_json_encode($value));
    }

    private static function source($part, $content, $fingerprint)
    {
        $key = hash('sha256', $content) . '|' . $part['id'];
        if (!isset(self::$sources[$key])) {
            $index = array();
            if ($part['kind'] === 'shortcode') {
                preg_match_all('/' . get_shortcode_regex(array($part['name'])) . '/s', $content, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) { $index[self::fingerprint($match[0])] = $match[0]; }
            } else {
                $walk = static function (array $blocks) use (&$walk, &$index, $part) {
                    foreach ($blocks as $block) {
                        if (($block['blockName'] ?? '') === $part['name']) { $index[self::fingerprint($block)] = $block; }
                        $walk((array) ($block['innerBlocks'] ?? array()));
                    }
                };
                $walk(parse_blocks($content));
            }
            self::$sources[$key] = $index;
        }
        return self::$sources[$key][$fingerprint] ?? null;
    }

    /** Resolve only a signed authored source through its native WordPress owner. */
    private static function source_content(array $reference)
    {
        if (($reference['origin'] ?? '') === 'post') {
            $post = self::public_post($reference['reference'] ?? 0);
            return $post ? $post->post_content : null;
        }
        if (($reference['origin'] ?? '') === 'template' && function_exists('get_block_template')
            && in_array($reference['template_type'] ?? '', array('wp_template', 'wp_template_part'), true)) {
            $template = get_block_template((string) $reference['reference'], $reference['template_type']);
            return $template && (empty($template->wp_id) || self::public_post($template->wp_id)) ? $template->content : null;
        }
        if (($reference['origin'] ?? '') === 'pattern' && class_exists('WP_Block_Patterns_Registry')) {
            $pattern = WP_Block_Patterns_Registry::get_instance()->get_registered((string) $reference['reference']);
            return is_array($pattern) && is_string($pattern['content'] ?? null) ? $pattern['content'] : null;
        }
        return null;
    }

    /** Follow only references in the current authored page/template, not the site's content catalogue. */
    private static function find_reference(array $part, array $reference, $fingerprint, array &$visited)
    {
        $key = wp_json_encode($reference);
        if (isset($visited[$key])) { return null; }
        $visited[$key] = true;
        $content = self::source_content($reference);
        if (!is_string($content)) { return null; }
        if (null !== self::source($part, $content, $fingerprint)) { return $reference; }
        $walk = static function (array $blocks) use (&$walk, $part, $fingerprint, &$visited) {
            foreach ($blocks as $block) {
                $name = $block['blockName'] ?? ''; $attrs = $block['attrs'] ?? array(); $ref = null;
                if ('core/template-part' === $name && !empty($attrs['slug'])) {
                    $ref = array('origin' => 'template', 'reference' => ($attrs['theme'] ?? get_stylesheet()) . '//' . $attrs['slug'], 'template_type' => 'wp_template_part');
                } elseif (in_array($name, array('core/block', 'core/navigation'), true) && !empty($attrs['ref'])) {
                    $ref = array('origin' => 'post', 'reference' => (int) $attrs['ref']);
                } elseif ('core/pattern' === $name && !empty($attrs['slug'])) {
                    $ref = array('origin' => 'pattern', 'reference' => $attrs['slug']);
                }
                $found = $ref ? self::find_reference($part, $ref, $fingerprint, $visited) : null;
                if ($found) { return $found; }
                $found = $walk((array) ($block['innerBlocks'] ?? array()));
                if ($found) { return $found; }
            }
            return null;
        };
        return $walk(parse_blocks($content));
    }

    private static function parent_reference(array $part, $post_id, $fingerprint)
    {
        $visited = array();
        $reference = self::find_reference($part, array('origin' => 'post', 'reference' => (int) $post_id), $fingerprint, $visited);
        if ($reference) { return $reference; }
        $template_id = $GLOBALS['_wp_current_template_id'] ?? '';
        return is_string($template_id) && '' !== $template_id
            ? self::find_reference($part, array('origin' => 'template', 'reference' => $template_id, 'template_type' => 'wp_template'), $fingerprint, $visited) : null;
    }

    private static function replace($output, array $definition, $post_id, $source, $reference = null)
    {
        if ('native' === ultracache_fragment_delivery_mode($definition)) {
            self::$unisolated = self::$unisolated || 'private' === ($definition['scope'] ?? '');
            return $output;
        }
        // A child owns its own delivery boundary. Replacing the enclosing
        // callback would discard that boundary and its document-wide state.
        // Woo Blocks headers are pending until their footer and module data
        // have rendered; leave their enclosing markup in the page as well.
        if (str_contains($output, '<!--ultracache-esi-start:v1:')
            || str_contains($output, '<!--uc-woo-block-header:')
            || str_contains($output, '<!--uc-woo-block-drawer-->')) {
            self::$unisolated = self::$unisolated || 'private' === ($definition['scope'] ?? '');
            return $output;
        }
        $part = self::$selected[$definition['id']];
        $hash = $reference['source'] ?? self::fingerprint($source);
        $reference = $reference ?: self::parent_reference($part, $post_id, $hash);
        // Only authored input is referenced by a shared parent. Runtime
        // attributes, personalized HTML and arbitrary callback arguments never
        // become a signed context simply because a hook was observed.
        if (!$reference || !ultracache_fragment_definition_is_enabled($definition)) {
            // Reconstruction/transport availability is not a privacy signal.
            // Preserve the native output under its declared scope.
            self::$unisolated = self::$unisolated || 'private' === ($definition['scope'] ?? '');
            do_action('ultracache_esi_part_context_unavailable', $definition['id']);
            return $output;
        }
        $markup = ultracache_get_varnish_esi_fragment_markup($definition['id'], array_merge($reference,
            array('post' => (int) $post_id, 'source' => $hash, 'page_uri' => ultracache_esi_parent_request_uri())));
        if (!str_contains($markup, '<!--ultracache-esi-start:v1:')) {
            self::$unisolated = self::$unisolated || 'private' === ($definition['scope'] ?? '');
            do_action('ultracache_esi_part_context_unavailable', $definition['id']);
            return $output;
        }
        return $markup;
    }


    public static function shortcode($output, $tag, $attributes, $match)
    {
        if (!self::document_context() || !is_string($output) || '' === $output) { return $output; }
        $definition = self::selected('shortcode', $tag);
        if (!$definition) { return $output; }
        $reference = self::shortcode_reference($tag, $attributes, $match);
        return self::replace($output, $definition, get_the_ID(), (string) $match[0], $reference);
    }

    /** WordPress owns the saved menu item; callback arguments are never serialized. */
    public static function begin_menu($output, $item, $depth, $args)
    {
        self::$menu_frames[] = array('id' => (int) $item->ID, 'depth' => (int) $depth, 'counts' => array());
        return $output;
    }

    public static function end_menu($output)
    {
        array_pop(self::$menu_frames);
        return $output;
    }

    private static function menu_source($id)
    {
        $post = self::public_post($id);
        if (!$post || 'nav_menu_item' !== $post->post_type) { return null; }
        return self::fingerprint(array($post->post_title, $post->post_content, $post->post_excerpt,
            get_post_meta($id, '_menu_item_url', true), get_post_meta($id, '_menu_item_object_id', true)));
    }

    /** Resolve the native Elementor element cache against its current public document. */
    private static function elementor_data($document_id, $element_id)
    {
        if (!self::public_post($document_id) || !class_exists('Elementor\\Plugin')) { return null; }
        $plugin = \Elementor\Plugin::$instance;
        $document = $plugin->documents->get($document_id);
        if (!$document) { return null; }
        $find = static function ($elements) use (&$find, $element_id) {
            foreach ((array) $elements as $element) {
                if (($element['id'] ?? '') === $element_id) { return $element; }
                $found = $find($element['elements'] ?? array());
                if ($found) { return $found; }
            }
            return null;
        };
        $data = $find($document->get_elements_data());
        $element = $data ? $plugin->elements_manager->create_element_instance($data) : null;
        return $element ? $element->get_raw_data() : null;
    }

    private static function shortcode_reference($tag, $attributes, array $match)
    {
        if (self::$menu_frames) {
            $index = count(self::$menu_frames) - 1;
            $frame =& self::$menu_frames[$index];
            $ordinal = $frame['counts'][$tag] ?? 0;
            $frame['counts'][$tag] = $ordinal + 1;
            $hash = self::menu_source($frame['id']);
            if ($hash) { return array('origin' => 'menu', 'reference' => $frame['id'], 'source' => $hash,
                'placement' => $ordinal, 'depth' => $frame['depth']); }
        }
        // A parameterless native invocation contains no caller/visitor values.
        if ('[' . $tag . ']' === $match[0]) {
            return array('origin' => 'bare-shortcode', 'reference' => $tag);
        }
        if ('elementor-element' === $tag && class_exists('Elementor\\Plugin')) {
            $document = \Elementor\Plugin::$instance->documents->get_current();
            $data = json_decode(base64_decode((string) ($attributes['data'] ?? ''), true) ?: '', true);
            $id = $document ? $document->get_main_id() : 0;
            $element_id = is_array($data) ? (string) ($data['id'] ?? '') : '';
            $authored = self::elementor_data($id, $element_id);
            if ($authored && self::fingerprint($authored) === self::fingerprint($data)) {
                return array('origin' => 'elementor', 'reference' => $id,
                    'element' => $element_id, 'source' => self::fingerprint($authored));
            }
        }
        return null;
    }

    /** Run the native menu lifecycle and extract this invocation under this visitor. */
    private static function render_menu(array $part, array $context)
    {
        if (self::menu_source($context['reference'] ?? 0) !== ($context['source'] ?? '')) {
            return new WP_Error('ultracache_esi_part_source_unavailable', 'The signed menu item changed.');
        }
        $item = wp_setup_nav_menu_item(get_post((int) $context['reference']));
        $result = null; $ordinal = 0;
        $capture = static function ($output, $tag) use (&$result, &$ordinal, $part, $context) {
            if ($tag === $part['name'] && $ordinal++ === (int) ($context['placement'] ?? 0)) { $result = $output; }
            return $output;
        };
        add_filter('do_shortcode_tag', $capture, PHP_INT_MAX, 2);
        try {
            $output = '';
            $args = (object) array('before' => '', 'after' => '', 'link_before' => '', 'link_after' => '', 'item_spacing' => 'preserve');
            (new Walker_Nav_Menu())->start_el($output, $item, (int) ($context['depth'] ?? 0), $args);
            return is_string($result) ? $result : new WP_Error('ultracache_esi_part_source_unavailable', 'The native menu invocation is unavailable.');
        } finally { remove_filter('do_shortcode_tag', $capture, PHP_INT_MAX); }
    }

    public static function block($output, $parsed, $instance)
    {
        if (!self::document_context() || !is_string($output) || '' === $output) { return $output; }
        $definition = self::selected('block', (string) ($parsed['blockName'] ?? ''));
        $post_id = $instance instanceof WP_Block ? ($instance->context['postId'] ?? get_the_ID()) : get_the_ID();
        return $definition ? self::replace($output, $definition, $post_id, $parsed) : $output;
    }

    /** Re-read public authored data and use the currently registered native renderer. */
    public static function render(array $context, array $definition)
    {
        return ultracache_esi_with_parent_request($context['page_uri'] ?? '', static fn() => self::render_native($context, $definition));
    }

    private static function render_native(array $context, array $definition)
    {
        $part = self::$selected[$definition['id']] ?? null;
        $post = self::public_post($context['post'] ?? 0);
        $content = self::source_content($context);
        $source = $part && is_string($content) ? self::source($part, $content, (string) ($context['source'] ?? '')) : null;
        $origin = $context['origin'] ?? '';
        if ($part && 'shortcode' === $part['kind']) {
            if ('bare-shortcode' === $origin && $context['reference'] === $part['name']) {
                $candidate = '[' . $part['name'] . ']';
                if (self::fingerprint($candidate) === ($context['source'] ?? '')) { $source = $candidate; }
            } elseif ('elementor' === $origin && 'elementor-element' === $part['name']) {
                $data = self::elementor_data($context['reference'] ?? 0, $context['element'] ?? '');
                if ($data && self::fingerprint($data) === ($context['source'] ?? '')) {
                    $source = '[elementor-element k="' . esc_attr(apply_filters('elementor/element_cache/unique_id', ''))
                        . '" data="' . esc_attr(base64_encode(wp_json_encode($data))) . '"]';
                }
            }
        }
        if (self::$rendering || !$part || (null === $source && 'menu' !== $origin)) {
            return new WP_Error('ultracache_esi_part_source_unavailable', 'The selected registered part no longer has the signed public source.');
        }
        $keys = array('post', 'product', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages');
        $saved = array();
        foreach ($keys as $key) { $saved[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null); }
        self::$rendering = true;
        $elementor_document = 'elementor' === $origin
            ? \Elementor\Plugin::$instance->documents->get((int) $context['reference']) : null;
        if ($elementor_document) { \Elementor\Plugin::$instance->documents->switch_to_document($elementor_document); }
        try {
            if ($post) { $GLOBALS['post'] = $post; setup_postdata($post); }
            if ($post && function_exists('wc_get_product') && in_array($post->post_type, array('product', 'product_variation'), true)) {
                $GLOBALS['product'] = wc_get_product($post->ID);
            }
            if ('menu' === $origin) { return self::render_menu($part, $context); }
            return $part['kind'] === 'block' ? render_block($source) : do_shortcode($source);
        } finally {
            if ($elementor_document) { \Elementor\Plugin::$instance->documents->restore_document(); }
            foreach ($saved as $key => $state) {
                if ($state[0]) { $GLOBALS[$key] = $state[1]; } else { unset($GLOBALS[$key]); }
            }
            self::$rendering = false;
        }
    }
}

add_action('wp_loaded', array('Ultra_Cache_ESI_WordPress_Parts', 'register_selected'), 5);
add_filter('do_shortcode_tag', array('Ultra_Cache_ESI_WordPress_Parts', 'shortcode'), PHP_INT_MAX, 4);
add_filter('render_block', array('Ultra_Cache_ESI_WordPress_Parts', 'block'), PHP_INT_MAX, 3);
add_filter('walker_nav_menu_start_el', array('Ultra_Cache_ESI_WordPress_Parts', 'begin_menu'), 0, 4);
add_filter('walker_nav_menu_start_el', array('Ultra_Cache_ESI_WordPress_Parts', 'end_menu'), PHP_INT_MAX);
