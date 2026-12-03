<?php
/** Native Woo Blocks render bundles, owned by the existing Woo ESI adapter. */
if (!defined('ABSPATH')) { exit; }

trait Ultra_Cache_Engine_WooCommerce_Blocks_ESI_Trait
{
    private $woocommerce_blocks_esi_native_callback;
    private $woocommerce_blocks_esi_wrapper;
    private $woocommerce_blocks_esi_plans = array();
    private $woocommerce_blocks_esi_bundles = array();
    private $woocommerce_blocks_esi_render_depth = 0;
    private $woocommerce_blocks_esi_footer_wrapped = false;
    private $woocommerce_blocks_esi_normal_rendered = false;
    private $woocommerce_blocks_esi_registered = false;
    private $woocommerce_blocks_esi_module_imports = array();
    private $woocommerce_blocks_esi_module_entries = array();
    private $woocommerce_blocks_esi_captured_bundle = null;
    private $woocommerce_blocks_esi_asset_mismatches = array();
    private $woocommerce_blocks_esi_asset_handles = array('scripts' => array(), 'styles' => array());
    private $woocommerce_blocks_esi_asset_observation_depth = 0;
    private $woocommerce_blocks_esi_finalized_tokens = array();
    private $woocommerce_blocks_esi_bundle_identities = array();

    private function register_woocommerce_blocks_esi_hooks()
    {
        add_filter('register_block_type_args', array($this, 'wrap_woocommerce_blocks_esi_callback'), PHP_INT_MAX, 2);
        add_action('init', array($this, 'register_woocommerce_blocks_esi_fragment'), 20);
        add_filter('ultracache_esi_nonce_actions', array($this, 'woocommerce_blocks_esi_nonce_actions'));
        add_filter('render_block', array($this, 'observe_woocommerce_blocks_esi_block_assets'), PHP_INT_MAX, 3);
    }

    public function woocommerce_blocks_esi_nonce_actions($actions)
    {
        if (function_exists('WC')) { $actions[] = 'wc_store_api private'; }
        return $actions;
    }

    /** Observe the actual registered callback; never construct a duplicate provider. */
    public function wrap_woocommerce_blocks_esi_callback($args, $name)
    {
        if ('woocommerce/mini-cart' !== $name || !is_array($args)) { return $args; }
        $callback = $args['render_callback'] ?? null;
        if (!is_array($callback) || count($callback) !== 2 || !is_object($callback[0])
            || 'Automattic\\WooCommerce\\Blocks\\BlockTypes\\MiniCart' !== get_class($callback[0])
            || 'render_callback' !== $callback[1] || !is_callable($callback)
            || !is_callable(array($callback[0], 'render_mini_cart_overlay'))
            || !function_exists('wp_interactivity_process_directives') || !function_exists('wp_script_modules')) {
            return $this->unsupported_woocommerce_blocks_esi_callback($args, $callback);
        }
        // Signature inspection is read-only: private provider state is never reset or mutated.
        foreach (array('render_callback' => 3, 'render_mini_cart_overlay' => 0) as $method => $count) {
            $signature = new ReflectionMethod($callback[0], $method);
            if (!$signature->isPublic() || count($signature->getParameters()) !== $count) {
                return $this->unsupported_woocommerce_blocks_esi_callback($args, $callback);
            }
        }
        $this->woocommerce_blocks_esi_native_callback = $callback;
        $args['render_callback'] = $this->woocommerce_blocks_esi_wrapper = function ($attributes = array(), $content = '', $block = null) use ($callback) {
            if ($this->woocommerce_blocks_esi_render_depth > 0) { return call_user_func($callback, $attributes, $content, $block); }
            $before_assets = $this->describe_woocommerce_blocks_esi_assets();
            $this->woocommerce_blocks_esi_asset_observation_depth++;
            try { $output = call_user_func($callback, $attributes, $content, $block); }
            finally { $this->woocommerce_blocks_esi_asset_observation_depth--; }
            $this->observe_woocommerce_blocks_esi_assets($before_assets);
            if ('' === $output) { return $output; } // Native coming-soon/route behavior remains authoritative.
            $this->woocommerce_blocks_esi_normal_rendered = true;
            if (!$this->woocommerce_blocks_esi_capture_enabled()) {
                if (function_exists('ultracache_varnish_esi_private_is_enabled') && ultracache_varnish_esi_private_is_enabled()
                    && !$this->woocommerce_async_cart_enabled() && $this->get_woocommerce_semantic_esi_provider() === 'varnish') {
                    Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false, $this->woocommerce_blocks_esi_capture_refusal(), 'native-callback');
                }
                return $output;
            }
            $this->enqueue_woocommerce_blocks_fragment_runtime();
            if (is_user_logged_in() || Ultra_Cache_WooCommerce_Application_State::has_active_cart()
                || !($block instanceof WP_Block) || !empty($attributes['metadata']['bindings'])) {
                Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false,
                    is_user_logged_in() || Ultra_Cache_WooCommerce_Application_State::has_active_cart() ? 'personal-native-context' : 'unreproducible-block-context', 'native-callback');
                return $output; // A cold personal document keeps its REAL native veto.
            }
            $parsed = $block->parsed_block; $parsed['attrs'] = $attributes;
            $spec = array('parsed' => $parsed, 'context' => $block->context);
            if (false === json_encode($spec)) {
                Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false, 'block-context-json', 'native-callback'); return $output;
            }
            $index = count($this->woocommerce_blocks_esi_plans);
            $this->woocommerce_blocks_esi_plans[] = $spec;
            $original = array($callback[0], 'render_mini_cart_overlay'); $priority = has_action('wp_footer', $original);
            if (!$this->woocommerce_blocks_esi_footer_wrapped) {
                if (false === $priority) {
                    Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false, 'native-footer-callback-missing', 'native-callback'); return $output;
                }
                remove_action('wp_footer', $original, $priority);
                add_action('wp_footer', function () use ($original) {
                    $before_assets = $this->describe_woocommerce_blocks_esi_assets();
                    $this->woocommerce_blocks_esi_asset_observation_depth++;
                    try { echo '<!--uc-woo-block-drawer-->'; call_user_func($original); echo '<!--/uc-woo-block-drawer-->'; }
                    finally { $this->woocommerce_blocks_esi_asset_observation_depth--; }
                    $this->observe_woocommerce_blocks_esi_assets($before_assets);
                }, $priority);
                $this->woocommerce_blocks_esi_footer_wrapped = true;
            } elseif (false !== $priority) {
                // A subsequent native header sees its original callback absent
                // and schedules it again. The original wrapper already owns it.
                remove_action('wp_footer', $original, $priority);
            }
            return '<!--uc-woo-block-header:' . $index . '-->' . $output . '<!--/uc-woo-block-header:' . $index . '-->';
        };
        return $args;
    }

    private function unsupported_woocommerce_blocks_esi_callback($args, $callback)
    {
        if (is_callable($callback)) {
            $args['render_callback'] = function (...$arguments) use ($callback) {
                if (function_exists('ultracache_varnish_esi_private_is_enabled') && ultracache_varnish_esi_private_is_enabled()
                    && !$this->woocommerce_async_cart_enabled() && $this->get_woocommerce_semantic_esi_provider() === 'varnish') {
                    Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false, 'unsupported-native-callback', 'native-callback');
                }
                return call_user_func_array($callback, $arguments);
            };
        }
        return $args;
    }

    private function woocommerce_blocks_esi_capture_enabled()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-block-mini-cart');
        if (!is_array($definition) || is_admin() || wp_doing_ajax() || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)) { return false; }
        if ('ajax' === ultracache_fragment_delivery_mode($definition)) { return ultracache_fragment_definition_is_enabled($definition); }
        return !$this->woocommerce_async_cart_enabled() && !is_admin() && !wp_doing_ajax() && !wp_doing_cron()
            && !(defined('REST_REQUEST') && REST_REQUEST)
            && function_exists('ultracache_varnish_esi_private_is_enabled') && ultracache_varnish_esi_private_is_enabled()
            && ultracache_varnish_esi_is_enabled() && $this->get_woocommerce_semantic_esi_provider() === 'varnish'
            && is_array($definition) && ultracache_varnish_esi_private_definition_is_enabled($definition);
    }

    private function woocommerce_blocks_esi_capture_refusal()
    {
        if ($this->woocommerce_async_cart_enabled()) { return 'async-cart-mode'; }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) { return 'non-document'; }
        if (!ultracache_varnish_esi_is_enabled()) { return 'esi-disabled'; }
        if (!ultracache_varnish_esi_private_is_enabled()) { return 'private-esi-disabled'; }
        if ($this->get_woocommerce_semantic_esi_provider() !== 'varnish') { return 'different-native-provider'; }
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-block-mini-cart');
        if (!is_array($definition)) { return 'block-definition-missing'; }
        if (!Ultra_Cache_Varnish_Delivery::is_declared()) { return 'batch-delivery-not-declared'; }
        if (!ultracache_varnish_esi_private_definition_is_enabled($definition)) { return 'block-private-transport-unverified'; }
        return 'capture-not-enabled';
    }

    public function register_woocommerce_blocks_esi_fragment()
    {
        if ($this->woocommerce_blocks_esi_registered || !function_exists('WC')) { return; }
        $result = ultracache_register_varnish_esi_fragment('woocommerce-block-mini-cart', array(
            'label' => __('WooCommerce Blocks mini-cart', 'ultracache'),
            'delivery_modes' => array('native', 'esi', 'ajax'),
            'native_parts' => array('block' => array('woocommerce/mini-cart')),
            'scope' => 'private', 'guest_public' => true, 'ttl' => Ultra_Cache_WooCommerce_Application_State::cache_ttl(),
            'cache_claim' => array('Ultra_Cache_WooCommerce_Application_State', 'cache_claim'),
            'cookie_names' => array('woocommerce_items_in_cart', 'woocommerce_cart_hash'),
            'cookie_prefixes' => array('wp_woocommerce_session_'),
            'renderer' => array($this, 'render_woocommerce_blocks_esi_fragment'), 'fallback' => '<template></template>',
            'context_keys' => array('plan', 'part'), 'needs_main_query' => true,
        ));
        $this->woocommerce_blocks_esi_registered = true === $result;
    }

    /** Only the native block actually rendered on this page requests its bridge. */
    private function enqueue_woocommerce_blocks_fragment_runtime()
    {
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-block-mini-cart');
        if (!is_array($definition) || 'ajax' !== ultracache_fragment_delivery_mode($definition)
            || Ultra_Cache_Varnish_Delivery::is_preparing()) { return; }
        $this->enqueue_fragment_delivery_runtime();
        $handle = 'ultracache-woocommerce-blocks-fragment-delivery';
        $this->ultracache_enqueue_frontend_js_helper($handle, 'woocommerce-blocks-fragment-delivery.js', array(), false);
        $this->ultracache_add_frontend_js_helper_data($handle, 'ultracacheWooBlocksFragmentConfig',
            array('namespaces' => $this->woocommerce_blocks_esi_owned_namespaces()));
    }

    /** One lossless plan for every header, the real footer and inline-data envelopes. */
    public function decode_woocommerce_blocks_esi_plan(array $context)
    {
        $encoded = $context['plan'] ?? null;
        $plan = is_string($encoded) ? json_decode($encoded, true) : null;
        $part = is_array($plan) ? $this->resolve_woocommerce_blocks_esi_part($context, $plan) : null;
        if (!is_array($plan) || array_keys($plan) !== array('version', 'blocks', 'parts', 'assets', 'public_data') || 1 !== $plan['version']
            || !is_string($plan['public_data']) || !is_object(json_decode($plan['public_data']))
            || str_contains($plan['public_data'], 'uc-esi-nonce-v1-') || str_contains($plan['public_data'], 'ultracache-esi-start:')
            || !is_array($plan['blocks']) || !$plan['blocks'] || !is_array($plan['parts'])
            || !is_array($plan['assets']) || array_keys($plan['assets']) !== array('scripts', 'styles', 'modules', 'module_imports', 'module_entries')
            || !is_array($plan['assets']['scripts']) || !is_array($plan['assets']['styles']) || !is_array($plan['assets']['modules'])
            || !is_array($plan['assets']['module_imports'])
            || !is_array($plan['assets']['module_entries'])
            || array_values(array_filter($plan['parts'], 'is_string')) !== $plan['parts']
            || count(array_unique($plan['parts'])) !== count($plan['parts']) || !in_array($part, $plan['parts'], true)
            || !in_array('drawer', $plan['parts'], true) || !in_array('data', $plan['parts'], true)) {
            return new WP_Error('ultracache_woo_blocks_plan', 'The native block render plan is incomplete.');
        }
        foreach ($plan['blocks'] as $index => $spec) {
            if (!is_int($index) || !is_array($spec) || array_keys($spec) !== array('parsed', 'context')
                || !is_array($spec['parsed']) || 'woocommerce/mini-cart' !== ($spec['parsed']['blockName'] ?? null)
                || !is_array($spec['context']) || !empty($spec['parsed']['attrs']['metadata']['bindings'])
                || !in_array('header:' . $index, $plan['parts'], true)) {
                return new WP_Error('ultracache_woo_blocks_plan', 'The native block instance context is unavailable.');
            }
        }
        foreach ($plan['parts'] as $selected) {
            if (!in_array($selected, array('drawer', 'data', 'inline:wc-settings', 'inline:wc-blocks-middleware'), true)
                && !(is_string($selected) && preg_match('/\Aheader:([0-9]+)\z/D', $selected, $match) && isset($plan['blocks'][(int) $match[1]]))) {
                return new WP_Error('ultracache_woo_blocks_plan', 'The native block bundle contains an unknown part.');
            }
        }
        foreach (array('scripts', 'styles', 'module_imports', 'module_entries') as $kind) {
            foreach ($plan['assets'][$kind] as $name => $identity) {
                if (!is_string($name) || !is_string($identity) || !preg_match('/\A[a-f0-9]{64}\z/D', $identity)) {
                    return new WP_Error('ultracache_woo_blocks_plan', 'The native asset identity is unavailable.');
                }
            }
        }
        if (array_values(array_filter($plan['assets']['modules'], 'is_string')) !== $plan['assets']['modules']) {
            return new WP_Error('ultracache_woo_blocks_plan', 'The native module identities are unavailable.');
        }
        $public = json_decode($plan['public_data']);
        foreach (get_object_vars($public) as $type => $value) {
            if (!in_array($type, array('state', 'config', 'derivedStateClosures'), true) || !($value instanceof stdClass)) {
                return new WP_Error('ultracache_woo_blocks_plan', 'The public namespace projection is unavailable.');
            }
        }
        return $plan;
    }

    /** New selectors share a compact ordinal; already signed names retain their meaning. */
    public function resolve_woocommerce_blocks_esi_part(array $context, array $plan)
    {
        $part = $context['part'] ?? null;
        return is_int($part) ? ($plan['parts'][$part] ?? null) : $part;
    }

    /** Public asset identities only; no inline data, provider secrets or private state. */
    public function describe_woocommerce_blocks_esi_assets($document = '', ?array $handles = null)
    {
        $result = array('scripts' => array(), 'styles' => array(), 'modules' => array(),
            'module_imports' => $this->woocommerce_blocks_esi_module_imports, 'module_entries' => $this->woocommerce_blocks_esi_module_entries);
        if ('' !== $document) {
            $imports = $this->woocommerce_blocks_esi_import_map($document); if (is_wp_error($imports)) { return $imports; }
            $result['module_imports'] = $imports;
            $result['module_entries'] = $this->woocommerce_blocks_esi_entry_modules($document);
        }
        foreach (array('scripts' => wp_scripts(), 'styles' => wp_styles()) as $kind => $registry) {
            $visit = function ($handle) use (&$visit, &$result, $kind, $registry) {
                if (isset($result[$kind][$handle])) { return; }
                if (!isset($registry->registered[$handle])) { return; } // Core emits no unregistered handle.
                $asset = $registry->registered[$handle];
                $source = $asset->src;
                // wp_maybe_inline_styles records the actual original source,
                // then sets src=false after providing its CSS in the document.
                if ('styles' === $kind && false === $source && is_string($registry->get_data($handle, 'inlined_src'))) {
                    $source = $registry->get_data($handle, 'inlined_src');
                }
                $result[$kind][$handle] = hash('sha256', serialize(array($source, $asset->ver, $asset->deps, $asset->args)));
                foreach ($asset->deps as $dependency) { $visit($dependency); }
            };
            $selected = null === $handles ? array_unique(array_merge($registry->queue, $registry->done)) : array_keys($handles[$kind] ?? array());
            foreach ($selected as $handle) { $visit($handle); }
            ksort($result[$kind]);
        }
        if (!is_callable(array(wp_script_modules(), 'get_queue'))) { return new WP_Error('ultracache_woo_blocks_assets', 'Native module asset observation is unavailable.'); }
        $result['modules'] = array_values(array_unique(wp_script_modules()->get_queue())); sort($result['modules']);
        return $result;
    }

    private function woocommerce_blocks_esi_import_map($html)
    {
        require_once dirname(__DIR__, 2) . '/core/class-html-selector-document.php';
        $document = new Ultra_Cache_HTML_Selector_Document($html); $nodes = $document->query_all('script[type="importmap"]');
        if ('' !== $document->get_error() || count($nodes) !== 1) { return new WP_Error('ultracache_woo_blocks_import_map', 'The actual native import map is unavailable.'); }
        $script = $document->get_source_block($nodes[0]);
        if (!preg_match('~\A<script\b[^>]*>(.*)</script>\z~sD', $script, $match)) { return new WP_Error('ultracache_woo_blocks_import_map', 'The native import map envelope is unavailable.'); }
        $value = json_decode($match[1], true);
        if (!is_array($value) || array_keys($value) !== array('imports') || !is_array($value['imports'])) {
            return new WP_Error('ultracache_woo_blocks_import_map', 'The native import map contains an unsupported resolution context.');
        }
        $imports = array();
        foreach ($value['imports'] as $id => $url) {
            if (!is_string($id) || !is_string($url)) { return new WP_Error('ultracache_woo_blocks_import_map', 'A native module URL is unavailable.'); }
            $imports[$id] = hash('sha256', $url);
        }
        ksort($imports); return $imports;
    }

    private function observe_woocommerce_blocks_esi_assets($before)
    {
        if (is_wp_error($before)) { return; }
        $after = $this->describe_woocommerce_blocks_esi_assets();
        if (is_wp_error($after)) { return; }
        foreach (array('scripts', 'styles') as $kind) {
            foreach ($after[$kind] as $handle => $identity) {
                if (($before[$kind][$handle] ?? null) !== $identity) { $this->woocommerce_blocks_esi_asset_handles[$kind][$handle] = true; }
            }
        }
    }

    /** Include already-queued dependencies of every block actually rendered in the native bundle. */
    public function observe_woocommerce_blocks_esi_block_assets($html, array $parsed, $instance = null)
    {
        if (!$this->woocommerce_blocks_esi_render_depth && !$this->woocommerce_blocks_esi_asset_observation_depth) { return $html; }
        $type = WP_Block_Type_Registry::get_instance()->get_registered($parsed['blockName'] ?? '');
        if ($type) {
            foreach (array('scripts' => array('script_handles', 'view_script_handles'), 'styles' => array('style_handles', 'view_style_handles')) as $kind => $fields) {
                foreach ($fields as $field) {
                    foreach ((array) ($type->$field ?? array()) as $handle) { $this->woocommerce_blocks_esi_asset_handles[$kind][$handle] = true; }
                }
            }
        }
        return $html;
    }

    private function woocommerce_blocks_esi_assets_are_covered(array $source, array $plan = array())
    {
        $this->woocommerce_blocks_esi_asset_mismatches = array();
        $handles = $this->woocommerce_blocks_esi_asset_handles;
        $type = WP_Block_Type_Registry::get_instance()->get_registered('woocommerce/mini-cart');
        if ($type) {
            foreach (array('scripts' => array('script_handles', 'view_script_handles'), 'styles' => array('style_handles', 'view_style_handles')) as $kind => $fields) {
                foreach ($fields as $field) { foreach ((array) ($type->$field ?? array()) as $handle) { $handles[$kind][$handle] = true; } }
            }
        }
        foreach (($plan['parts'] ?? array()) as $part) {
            if (str_starts_with($part, 'inline:')) { $handles['scripts'][substr($part, strlen('inline:'))] = true; }
        }
        // Required native handles retain their real WordPress dependencies.
        // Unrelated page-wide queues are not dependencies of this private bundle.
        $current = $this->describe_woocommerce_blocks_esi_assets('', $handles);
        if (is_wp_error($current)) {
            $this->woocommerce_blocks_esi_asset_mismatches[] = array('kind' => 'observation', 'name' => $current->get_error_code());
            return false;
        }
        foreach (array('scripts', 'styles', 'module_imports', 'module_entries') as $kind) {
            foreach ($current[$kind] as $name => $identity) {
                if (($source[$kind][$name] ?? null) !== $identity) {
                    $this->woocommerce_blocks_esi_asset_mismatches[] = array('kind' => $kind, 'name' => $name,
                        'reason' => isset($source[$kind][$name]) ? 'changed' : 'missing');
                }
            }
        }
        foreach (array_diff($current['modules'], $source['modules']) as $name) {
            $this->woocommerce_blocks_esi_asset_mismatches[] = array('kind' => 'modules', 'name' => $name, 'reason' => 'missing');
        }
        return !$this->woocommerce_blocks_esi_asset_mismatches;
    }

    private function woocommerce_blocks_esi_entry_modules($html)
    {
        require_once dirname(__DIR__, 2) . '/core/class-html-selector-document.php';
        $document = new Ultra_Cache_HTML_Selector_Document($html); $entries = array();
        foreach ($document->query_all('script[type="module"][id][src]') as $node) {
            $tag = new WP_HTML_Tag_Processor($document->get_source_block($node)); $tag->next_tag();
            $id = $tag->get_attribute('id'); $src = $tag->get_attribute('src');
            if (is_string($id) && is_string($src)) { $entries[$id] = hash('sha256', $src); }
        }
        ksort($entries); return $entries;
    }

    /** The Woo subset is private; other namespaces retain their public-source ownership. */
    private function woocommerce_blocks_esi_data_is_owned($html)
    {
        if (!preg_match('~\A\s*<script\b[^>]*>(.*)</script>\s*\z~sD', $html, $match)) { return false; }
        $data = json_decode($match[1], true);
        if (!is_array($data) || array_diff(array_keys($data), array('state', 'config', 'derivedStateClosures'))) { return false; }
        foreach (array('state', 'config', 'derivedStateClosures') as $type) {
            if (array_key_exists($type, $data) && !is_array($data[$type])) { return false; }
        }
        return !empty($data['state']['woocommerce']['cart']) && isset($data['state']['woocommerce/mini-cart']);
    }

    private function woocommerce_blocks_esi_owned_namespaces()
    {
        $native = 'Automattic\\WooCommerce\\Blocks\\BlockTypes\\MiniCart';
        return defined($native . '::MINI_CART_TEMPLATE_BLOCKS')
            ? array_merge(array('woocommerce', 'woocommerce/mini-cart'), constant($native . '::MINI_CART_TEMPLATE_BLOCKS')) : array();
    }

    /** Preserve JSON objects/arrays exactly, including serialized derived-state closures. */
    public function public_woocommerce_blocks_esi_data($html)
    {
        if (!$this->woocommerce_blocks_esi_data_is_owned($html)
            || !preg_match('~\A\s*<script\b[^>]*>(.*)</script>\s*\z~sD', $html, $match)) {
            return new WP_Error('ultracache_woo_blocks_data_owner', 'The actual native data envelope is unavailable.');
        }
        $value = json_decode($match[1]); $public = new stdClass(); $owned = $this->woocommerce_blocks_esi_owned_namespaces();
        foreach (get_object_vars($value) as $type => $namespaces) {
            foreach ((array) $namespaces as $name => $data) {
                if (!in_array($name, $owned, true)) {
                    if (!isset($public->$type)) { $public->$type = new stdClass(); }
                    $public->$type->$name = $data;
                }
            }
        }
        $encoded = wp_json_encode($public, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($encoded) && !str_contains($encoded, 'uc-esi-nonce-v1-') && !str_contains($encoded, 'ultracache-esi-start:')
            ? $encoded : new WP_Error('ultracache_woo_blocks_data_owner', 'Private source work cannot be frozen as public module data.');
    }

    private function woocommerce_blocks_esi_canonical_json($value)
    {
        $value = json_decode(wp_json_encode($value));
        $sort = static function ($item) use (&$sort) {
            if ($item instanceof stdClass) { $items = get_object_vars($item); ksort($items); foreach ($items as &$entry) { $entry = $sort($entry); } unset($entry); return (object) $items; }
            if (is_array($item)) { return array_map($sort, $item); }
            return $item;
        };
        return wp_json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function merge_woocommerce_blocks_esi_module_data(array $data, $encoded)
    {
        $baseline = json_decode($encoded); $owned = $this->woocommerce_blocks_esi_owned_namespaces();
        if (!($baseline instanceof stdClass) || array_diff(array_keys($data), array('state', 'config', 'derivedStateClosures'))) {
            return new WP_Error('ultracache_woo_blocks_data_owner', 'The public source data shape is unavailable.', array('reason' => 'source-data-shape'));
        }
        foreach (array('state', 'config', 'derivedStateClosures') as $type) {
            if (isset($data[$type]) && !is_array($data[$type])) {
                return new WP_Error('ultracache_woo_blocks_data_owner', 'The native namespace data shape changed.', array('reason' => 'namespace-data-shape', 'type' => $type));
            }
            $source = isset($baseline->$type) ? get_object_vars($baseline->$type) : array();
            foreach (($data[$type] ?? array()) as $name => $value) {
                if (in_array($name, $owned, true)) { continue; }
                if ('state' === $type && 'woocommerce/products' === $name && array_key_exists($name, $source)) {
                    $merged_products = $this->merge_woocommerce_blocks_esi_products($source[$name], $value);
                    if (is_wp_error($merged_products)) { return $merged_products; }
                    $data[$type][$name] = $merged_products;
                    continue;
                }
                if (!array_key_exists($name, $source)
                    || $this->woocommerce_blocks_esi_canonical_json($source[$name]) !== $this->woocommerce_blocks_esi_canonical_json($value)) {
                    $changed = array();
                    if ('woocommerce/products' === $name) {
                        $before = (array) ($source[$name] ?? array()); $after = (array) $value;
                        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
                            if ($this->woocommerce_blocks_esi_canonical_json($before[$field] ?? null) !== $this->woocommerce_blocks_esi_canonical_json($after[$field] ?? null)) {
                                $changed[$field] = array('source' => get_debug_type($before[$field] ?? null), 'current' => get_debug_type($after[$field] ?? null));
                            }
                        }
                    }
                    return new WP_Error('ultracache_woo_blocks_data_owner', 'A different provider has new or changed private module data.',
                        array('reason' => array_key_exists($name, $source) ? 'foreign-data-changed' : 'foreign-data-new', 'type' => $type, 'namespace' => $name,
                            'changedFields' => $changed,
                            'sourceFields' => 'woocommerce/products' === $name ? array_keys((array) ($source[$name] ?? array())) : array(),
                            'currentFields' => 'woocommerce/products' === $name ? array_keys((array) $value) : array()));
                }
            }
            foreach ($source as $name => $value) {
                if (in_array($name, $owned, true)) {
                    return new WP_Error('ultracache_woo_blocks_data_owner', 'Woo private data cannot be supplied by the public baseline.',
                        array('reason' => 'private-source-namespace', 'type' => $type, 'namespace' => $name));
                }
                if (!array_key_exists($name, $data[$type] ?? array())) { $data[$type][$name] = $value; }
            }
        }
        return $data;
    }

    /** Native ProductsStore shares ID-keyed catalog data with cart consumers. */
    private function merge_woocommerce_blocks_esi_products($source, $current)
    {
        if ((!is_array($source) && !($source instanceof stdClass))
            || (!is_array($current) && !($current instanceof stdClass))) {
            return new WP_Error('ultracache_woo_blocks_data_owner', 'The native products store shape changed.');
        }
        $source = (array) $source; $current = (array) $current;
        foreach ($current as $field => $value) {
            if (in_array($field, array('products', 'productVariations'), true)) {
                $public = $source[$field] ?? array();
                if ((!is_array($public) && !($public instanceof stdClass))
                    || (!is_array($value) && !($value instanceof stdClass))) {
                    return new WP_Error('ultracache_woo_blocks_data_owner', 'The native product ID map shape changed.');
                }
                // Retain products used by the public page and the actual cart's
                // current native rows. These merged bytes belong only to this
                // private data fragment; they never update the public plan.
                $merged = array_replace((array) $public, (array) $value);
                $source[$field] = !$merged && ($public instanceof stdClass || $value instanceof stdClass) ? new stdClass() : $merged;
            } elseif (!array_key_exists($field, $source)
                || $this->woocommerce_blocks_esi_canonical_json($source[$field]) !== $this->woocommerce_blocks_esi_canonical_json($value)) {
                return new WP_Error('ultracache_woo_blocks_data_owner', 'The native public product selection changed.',
                    array('reason' => 'product-selection-changed', 'field' => $field));
            }
        }
        return $source;
    }

    private function woocommerce_blocks_esi_script($html, $id)
    {
        require_once dirname(__DIR__, 2) . '/core/class-html-selector-document.php';
        $document = new Ultra_Cache_HTML_Selector_Document($html);
        $nodes = $document->query_all('script[id="' . $id . '"]');
        if ('' !== $document->get_error() || count($nodes) !== 1 || null === $nodes[0]['offset']) { return null; }
        $markup = $document->get_source_block($nodes[0]);
        return array('offset' => $nodes[0]['offset'], 'length' => strlen($markup), 'markup' => $markup);
    }

    /** Only a complete naturally rendered guest document can certify public source coverage. */
    private function apply_woocommerce_blocks_esi_placeholders($html)
    {
        if (!$this->woocommerce_blocks_esi_plans || $this->woocommerce_blocks_esi_render_depth > 0) { return $html; }
        // Core's template buffer, raw-v1 capture and the storage finalizer may
        // all visit the same document. Recognize our complete issued bundle;
        // absence of its original temporary markers is then expected.
        if ($this->woocommerce_blocks_esi_finalized_document_matches($html)) { return $html; }
        $fail = function ($reason) use ($html) {
            Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(false, $reason, 'source-finalization');
            return preg_replace('~<!--/?uc-woo-block-(?:header:[0-9]+|drawer)-->~', '', $html);
        };
        $ranges = array();
        foreach ($this->woocommerce_blocks_esi_plans as $index => $spec) {
            if (!preg_match('~<!--uc-woo-block-header:' . $index . '-->(.*?)<!--/uc-woo-block-header:' . $index . '-->~s', $html, $match, PREG_OFFSET_CAPTURE)) { return $fail('header-marker-missing'); }
            $ranges['header:' . $index] = array('offset' => $match[0][1], 'length' => strlen($match[0][0]), 'markup' => $match[1][0]);
        }
        if (!preg_match('~<!--uc-woo-block-drawer-->(.*?)<!--/uc-woo-block-drawer-->~s', $html, $match, PREG_OFFSET_CAPTURE)) { return $fail('drawer-marker-missing'); }
        $ranges['drawer'] = array('offset' => $match[0][1], 'length' => strlen($match[0][0]), 'markup' => $match[1][0]);
        $ranges['data'] = $this->woocommerce_blocks_esi_script($html, 'wp-script-module-data-@wordpress/interactivity');
        if (null === $ranges['data']) { return $fail('module-data-envelope-missing'); }
        if (!$this->woocommerce_blocks_esi_data_is_owned($ranges['data']['markup'])) { return $fail('module-data-shape'); }
        foreach (array('wc-settings', 'wc-blocks-middleware') as $handle) {
            $range = $this->woocommerce_blocks_esi_script($html, $handle . '-js-before');
            if (null !== $range) { $ranges['inline:' . $handle] = $range; }
            elseif (wp_scripts()->get_inline_script_data($handle, 'before') && wp_script_is($handle, 'done')) { return $fail('required-inline-envelope-missing-' . $handle); }
        }
        uasort($ranges, static function ($a, $b) { return $a['offset'] <=> $b['offset']; });
        $assets = $this->describe_woocommerce_blocks_esi_assets($html); if (is_wp_error($assets)) { return $fail($assets->get_error_code()); }
        $public = $this->public_woocommerce_blocks_esi_data($ranges['data']['markup']); if (is_wp_error($public)) { return $fail($public->get_error_code()); }
        $plan = array('version' => 1, 'blocks' => $this->woocommerce_blocks_esi_plans, 'parts' => array_keys($ranges), 'assets' => $assets, 'public_data' => $public);
        $encoded = json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) { return $fail('plan-json'); }
        $definition = Ultra_Cache_Varnish_ESI_Registry::instance()->get('woocommerce-block-mini-cart');
        $ajax = is_array($definition) && 'ajax' === ultracache_fragment_delivery_mode($definition);
        if ($ajax) {
            // Native modules need their real empty-cart state/config on first
            // evaluation. Only the existing qualified stateless native identity
            // may supply that common bootstrap, never an empty personal session.
            $claim = Ultra_Cache_WooCommerce_Application_State::cache_claim();
            if (!is_array($claim) || 'anonymous' !== ($claim['identityState'] ?? '')) { return $fail('personal-native-bootstrap'); }
        }
        $replacements = array(); $tokens = array(); $native = array(); $index = 0;
        foreach ($ranges as $part => $range) {
            $token = Ultra_Cache_Varnish_ESI_Registry::instance()->create_context_token('woocommerce-block-mini-cart', array('plan' => $encoded, 'part' => $index++));
            if (is_wp_error($token)) { return $fail($token->get_error_code()); }
            $tokens[$part] = $token; $native[$part] = $range['markup'];
            $markup = '<!--ultracache-esi-start:v1:' . $token . '-->' . $range['markup'] . '<!--ultracache-esi-end:v1:' . $token . '-->';
            if ($ajax && ('data' === $part || str_starts_with($part, 'inline:'))) { $markup = $range['markup'] . $markup; }
            $replacements[] = $range + array('replacement' => $markup);
        }
        foreach (array_reverse($replacements) as $range) { $html = substr_replace($html, $range['replacement'], $range['offset'], $range['length']); }
        $this->woocommerce_blocks_esi_finalized_tokens = $tokens;
        // Keep the actual output, not a second provider execution. A later
        // coherent batch in this PHP request must select this exact plan.
        $this->woocommerce_blocks_esi_captured_bundle = array('key' => hash('sha256', $encoded), 'parts' => $native,
            'identity' => $this->woocommerce_blocks_esi_native_identity());
        Ultra_Cache_WooCommerce_Application_State::observe_blocks_delivery(true);
        return $html;
    }

    /** Repeated finalization must still prove every original part occurs once. */
    private function woocommerce_blocks_esi_finalized_document_matches($html)
    {
        if (!$this->woocommerce_blocks_esi_finalized_tokens
            || preg_match('~<!--/?uc-woo-block-(?:header:[0-9]+|drawer)-->~', $html)) { return false; }
        foreach ($this->woocommerce_blocks_esi_finalized_tokens as $token) {
            $start = '<!--ultracache-esi-start:v1:' . $token . '-->';
            $end = '<!--ultracache-esi-end:v1:' . $token . '-->';
            $starts = substr_count($html, $start); $ends = substr_count($html, $end); $directives = 0; $ajax = 0;
            foreach ($this->ultracache_issued_esi_directives as $directive => $issued) {
                if ('woocommerce-block-mini-cart' === ($issued['fragmentId'] ?? '')
                    && str_contains(html_entity_decode($directive, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'ultracache_esi=' . $token . '&')) {
                    $directives += substr_count($html, $directive);
                }
            }
            foreach ($this->ultracache_issued_ajax_placeholders as $placeholder => $issued) {
                if ('woocommerce-block-mini-cart' === $issued['component'] && str_contains($issued['url'], 'ultracache_esi=' . $token . '&')) {
                    $ajax += substr_count($html, $placeholder);
                }
            }
            if (!(1 === $starts && 1 === $ends && 0 === $directives)
                && !(0 === $starts && 0 === $ends && 1 === $directives)
                && !(0 === $starts && 0 === $ends && 1 === $ajax)) { return false; }
        }
        return true;
    }

    /** Batch prepass validates complete occurrence coverage before any private renderer executes. */
    public function prepare_woocommerce_blocks_esi_batch(array $manifest)
    {
        $plans = array();
        foreach ($manifest['fragments'] as $url => $occurrences) {
            $decoded = Ultra_Cache_Varnish_Delivery::fragment($url); if (is_wp_error($decoded)) { return $decoded; }
            if ('woocommerce-block-mini-cart' !== $decoded['definition']['id']) { continue; }
            if (1 !== $occurrences) { return new WP_Error('ultracache_woo_blocks_coverage', 'A native block part must have one canonical occurrence.'); }
            $plan = $this->decode_woocommerce_blocks_esi_plan($decoded['context']); if (is_wp_error($plan)) { return $plan; }
            $key = hash('sha256', $decoded['context']['plan']);
            $locale = array($decoded['locale'], $decoded['language']);
            if (isset($plans[$key]['locale']) && $plans[$key]['locale'] !== $locale) { return new WP_Error('ultracache_woo_blocks_coverage', 'A global native block bundle cannot mix language contexts.'); }
            $plans[$key]['locale'] = $locale;
            $plans[$key]['plan'] = $plan; $plans[$key]['parts'][] = $this->resolve_woocommerce_blocks_esi_part($decoded['context'], $plan);
        }
        if (count($plans) > 1) { return new WP_Error('ultracache_woo_blocks_coverage', 'Different global native block plans cannot share one render lifecycle.'); }
        foreach ($plans as $entry) {
            $parts = $entry['parts']; sort($parts); $required = $entry['plan']['parts']; sort($required);
            if ($parts !== $required) { return new WP_Error('ultracache_woo_blocks_coverage', 'A native block bundle occurrence is missing or duplicated.'); }
        }
        return true;
    }

    /** Normalize the same native cart state without rendering a cached block bundle again. */
    public function prepare_woocommerce_blocks_esi_application()
    {
        $state = 'Automattic\\WooCommerce\\Blocks\\Utils\\BlocksSharedState';
        if (!is_callable(array($state, 'load_cart_state'))) {
            return false; // The endpoint retains the older renderer's native preparation.
        }
        try {
            if (!did_action('wp_enqueue_scripts')) { wp_enqueue_scripts(); }
            $state::load_cart_state('I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce');
            return true;
        } catch (Throwable $error) {
            return new WP_Error('ultracache_woo_blocks_state', 'The native Blocks cart state could not be initialized.');
        }
    }

    /** All parts share one real native render, rather than independently replaying global state. */
    public function render_woocommerce_blocks_esi_fragment(array $context = array(), array $definition = array())
    {
        if ($definition && !Ultra_Cache_Varnish_Delivery::is_preparing()) {
            return new WP_Error('ultracache_woo_blocks_batch_required', 'Native Blocks require the existing coherent delivery batch, not independent legacy fragment requests.');
        }
        $plan = $this->decode_woocommerce_blocks_esi_plan($context); if (is_wp_error($plan)) { return $plan; }
        $key = hash('sha256', $context['plan']);
        if (array_key_exists($key, $this->woocommerce_blocks_esi_bundle_identities)
            && (null === $this->woocommerce_blocks_esi_bundle_identities[$key]
                || $this->woocommerce_blocks_esi_bundle_identities[$key] !== $this->woocommerce_blocks_esi_native_identity())) {
            return new WP_Error('ultracache_woo_blocks_state_changed', 'Native application state changed after this bundle rendered.');
        }
        if (!array_key_exists($key, $this->woocommerce_blocks_esi_bundles)) {
            $this->woocommerce_blocks_esi_bundles[$key] = $this->materialize_woocommerce_blocks_esi_bundle($plan, $key);
            if (!is_wp_error($this->woocommerce_blocks_esi_bundles[$key])) {
                $this->woocommerce_blocks_esi_bundle_identities[$key] = $this->woocommerce_blocks_esi_native_identity();
            }
        }
        $bundle = $this->woocommerce_blocks_esi_bundles[$key];
        $part = $this->resolve_woocommerce_blocks_esi_part($context, $plan);
        return is_wp_error($bundle) ? $bundle : ($bundle[$part] ?? new WP_Error('ultracache_woo_blocks_part', 'The native block part is unavailable.'));
    }

    private function materialize_woocommerce_blocks_esi_bundle(array $plan, $key)
    {
        $type = WP_Block_Type_Registry::get_instance()->get_registered('woocommerce/mini-cart');
        if ($this->woocommerce_blocks_esi_normal_rendered) {
            $captured = $this->woocommerce_blocks_esi_captured_bundle;
            if (is_array($captured) && (null === $captured['identity'] || $captured['identity'] !== $this->woocommerce_blocks_esi_native_identity())) {
                return new WP_Error('ultracache_woo_blocks_state_changed', 'Native application state changed after the captured bundle rendered.');
            }
            if (is_array($captured) && hash_equals($captured['key'], $key)
                && $this->woocommerce_blocks_esi_assets_are_covered($plan['assets'], $plan)) { return $captured['parts']; }
            return new WP_Error('ultracache_woo_blocks_lifecycle', 'The already rendered native bundle does not match the selected complete plan.');
        }
        if (!is_callable($this->woocommerce_blocks_esi_native_callback)
            || $this->woocommerce_blocks_esi_bundles || !$type || $type->render_callback !== $this->woocommerce_blocks_esi_wrapper) {
            return new WP_Error('ultracache_woo_blocks_lifecycle', 'The native global block lifecycle has already rendered another context.');
        }
        $output = array(); $this->woocommerce_blocks_esi_render_depth++;
        try {
            // A prepare-only request has not printed wp_head. Run the real
            // public asset phase once, never replay it after ordinary output.
            if (!did_action('wp_enqueue_scripts')) { wp_enqueue_scripts(); }
            $before_assets = $this->describe_woocommerce_blocks_esi_assets();
            foreach ($plan['blocks'] as $index => $spec) {
                $block = new WP_Block($spec['parsed'], $spec['context']);
                $output['header:' . $index] = $block->render();
            }
            // Inspect the normal public emitter once, not private registry fields.
            // This request's output uses the already-supplied public import map.
            $level = ob_get_level(); ob_start();
            try { wp_script_modules()->print_import_map(); $map_output = ob_get_contents(); }
            finally { while (ob_get_level() > $level) { ob_end_clean(); } }
            $imports = $this->woocommerce_blocks_esi_import_map($map_output); if (is_wp_error($imports)) { return $imports; }
            $this->woocommerce_blocks_esi_module_imports = $imports;
            $level = ob_get_level(); ob_start();
            try { wp_script_modules()->print_enqueued_script_modules(); $entry_output = ob_get_contents(); }
            finally { while (ob_get_level() > $level) { ob_end_clean(); } }
            $this->woocommerce_blocks_esi_module_entries = $this->woocommerce_blocks_esi_entry_modules($entry_output);
            foreach ($plan['parts'] as $part) {
                if (str_starts_with($part, 'header:')) { continue; }
                if ('drawer' === $part) {
                    $level = ob_get_level(); ob_start();
                    try { call_user_func(array($this->woocommerce_blocks_esi_native_callback[0], 'render_mini_cart_overlay')); $output[$part] = ob_get_contents(); }
                    finally { while (ob_get_level() > $level) { ob_end_clean(); } }
                } elseif ('data' === $part) {
                    $data_error = null;
                    $merge = function ($data) use ($plan, &$data_error) {
                        $merged = $this->merge_woocommerce_blocks_esi_module_data($data, $plan['public_data']);
                        if (is_wp_error($merged)) { $data_error = $merged; return $data; }
                        return $merged;
                    };
                    add_filter('script_module_data_@wordpress/interactivity', $merge, PHP_INT_MAX);
                    $level = ob_get_level(); ob_start();
                    try { wp_script_modules()->print_script_module_data(); $printed = ob_get_contents(); }
                    finally { while (ob_get_level() > $level) { ob_end_clean(); } remove_filter('script_module_data_@wordpress/interactivity', $merge, PHP_INT_MAX); }
                    if (is_wp_error($data_error)) { return $data_error; }
                    $range = $this->woocommerce_blocks_esi_script($printed, 'wp-script-module-data-@wordpress/interactivity');
                    if (null === $range || !$this->woocommerce_blocks_esi_data_is_owned($range['markup'])) {
                        return new WP_Error('ultracache_woo_blocks_data_owner', 'Native module data includes an unsupported ownership context.');
                    }
                    $output[$part] = $range['markup'];
                } else {
                    $handle = substr($part, strlen('inline:'));
                    if ('wc-settings' === $handle) {
                        if (did_action('wp_print_footer_scripts')) { return new WP_Error('ultracache_woo_blocks_inline_lifecycle', 'Native inline settings already ran outside this block bundle.'); }
                        $registry = Automattic\WooCommerce\Blocks\Package::container()->get(Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry::class);
                        $registry->enqueue_asset_data();
                    }
                    $output[$part] = wp_scripts()->get_inline_script_tag($handle, 'before');
                    if ('' === $output[$part]) { return new WP_Error('ultracache_woo_blocks_inline', 'A required native inline asset was not emitted.'); }
                }
            }
            $this->observe_woocommerce_blocks_esi_assets($before_assets);
            if (!$this->woocommerce_blocks_esi_assets_are_covered($plan['assets'], $plan)) {
                return new WP_Error('ultracache_woo_blocks_asset_coverage', 'Private block assets were not supplied by the actual public source.',
                    array('assets' => $this->woocommerce_blocks_esi_asset_mismatches));
            }
            return $output;
        } catch (Throwable $error) {
            return new WP_Error('ultracache_woo_blocks_render', 'The native block bundle could not be rendered.');
        } finally { $this->woocommerce_blocks_esi_render_depth--; }
    }

    /** Only a digest stays in memory; no session values enter a public plan or logs. */
    private function woocommerce_blocks_esi_native_identity()
    {
        $generation = Ultra_Cache_WooCommerce_Application_State::native_render_generation();
        return null === $generation ? null : hash('sha256', serialize(array($generation,
            get_current_user_id(), wp_get_session_token(), ultracache_varnish_esi_get_current_locale(), ultracache_varnish_esi_get_current_language())));
    }
}
