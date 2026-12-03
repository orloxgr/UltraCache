<?php
/**
 * Ultra Cache Media Html Rewrite Trait for UltraCache media converter.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Media_Html_Rewrite_Trait
{

		public function maybe_start_final_html_buffer() {
			if ($this->final_buffering) {
				return;
			}

			if (!$this->is_media_optimization_enabled()) {
				return;
			}

			if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
				return;
			}

			if ((defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || is_feed() || is_robots() || is_trackback()) {
				return;
			}

			if (!isset($_SERVER['REQUEST_METHOD'])) {
				return;
			}

			$method = strtoupper(ultracache_server_value('REQUEST_METHOD'));
			if (!in_array($method, array('GET', 'HEAD'), true)) {
				return;
			}

			// UltraCache 2.56.219: final full-page media rewriting is now part of the
			// engine-owned unified final output pipeline. Keeping a separate template
			// enhancement callback here made final HTML transforms diverge between
			// browser output, warm output, and cached storage. Content/image filters
			// above still run normally; the full HTML pass is called explicitly by the
			// engine finalizer.
			return;
		}

		public function final_html_rewrite_callback($html) {
			if (!is_string($html) || '' === $html) {
				return $html;
			}

			return $this->rewrite_html_image_urls($html);
		}

		/** Prepare native image selection before LCP discovery and lazy loading. */
		public function rewrite_picture_image_markup_with_context($html, array $context = array()) {
			if (!is_string($html) || '' === $html) { return $html; }
			return $this->with_media_rewrite_context($context, function () use ($html) {
				if (!$this->is_media_optimization_enabled()) { return $html; }
				if (!$this->media_rewrite_cache_storage_context && function_exists('ultracache_should_bypass_frontend_optimizations')
					&& ultracache_should_bypass_frontend_optimizations()) { return $html; }
				return $this->rewrite_native_picture_markup($html);
			});
		}

		/**
		 * Rewrite one final HTML document with the explicit cache-storage context.
		 *
		 * Background warm/cron/CLI workers do not inherit the public page's
		 * REQUEST_URI. Keep the page scoped to this rewrite so missing image
		 * variants are queued against the correct affected page. Codec selection
		 * belongs to browser-native markup, never the request Accept header.
		 *
		 * @param string $html    Full frontend HTML.
		 * @param array  $context Cache-storage context.
		 * @return string
		 */
		public function rewrite_html_image_urls_with_context($html, array $context = array()) {
			$rewritten = $this->with_media_rewrite_context($context, fn() => $this->rewrite_html_image_urls($html));
			return is_string($rewritten) ? $rewritten : $html;
		}

        /** Registered fragment delivery bypasses the full-document finalizer. */
        public function rewrite_fragment_image_urls($html, array $context = array()) {
            if (!is_string($html) || !$this->is_media_optimization_enabled() || !$this->html_contains_local_image_candidate($html)) { return $html; }
            $page = !empty($context['post']) ? get_permalink((int) $context['post']) : '';
            return $this->rewrite_html_image_urls_with_context($html, array(
                'source' => 'frontend', 'url' => is_string($page) ? $page : '',
            ));
        }

		private function with_media_rewrite_context(array $context, callable $process) {
			$previous_generation_context = $this->media_generation_context;
			$previous_page_url = $this->media_rewrite_page_url_context;
			$previous_cache_storage_context = $this->media_rewrite_cache_storage_context;

			// Warm workers can be authenticated administrators while finalizing
			// anonymous public cache output. Only an explicit warm/storage caller may
			// override the normal logged-in frontend bypass; regular frontend/store
			// callbacks and runtime scans keep their existing authentication policy.
			$this->media_rewrite_cache_storage_context = !empty($context['public_cache_storage']);
			$this->media_generation_context = $this->normalize_media_rewrite_generation_context(
				(string) ($context['source'] ?? '')
			);
			$this->media_rewrite_page_url_context = $this->normalize_media_rewrite_page_url_context(
				(string) ($context['url'] ?? ($context['request_url'] ?? ''))
			);
			$this->reset_media_discovery_scope_for_page($this->media_rewrite_page_url_context);

			try {
				$rewritten = $process();
			} finally {
				$this->media_generation_context = $previous_generation_context;
				$this->media_rewrite_page_url_context = $previous_page_url;
				$this->media_rewrite_cache_storage_context = $previous_cache_storage_context;
			}

			return $rewritten;
		}

		private function reset_media_discovery_scope_for_page($page_url) {
			$page_url = esc_url_raw((string) $page_url);
			if ('' === $page_url || $page_url === (string) $this->media_rewrite_discovery_page_context) {
				return;
			}

			$this->media_rewrite_discovery_page_context = $page_url;
			$this->on_demand_queue_discovery_seen = array();
			$this->on_demand_queue_discovery_count = 0;
		}

		private function normalize_media_rewrite_generation_context($source) {
			$source = sanitize_key((string) $source);
			if (in_array($source, array('warm', 'warm_url', 'warm-after-flush', 'targeted-purge', 'affected-save'), true)) {
				return 'warm';
			}
			if (in_array($source, array('cron', 'scheduled-cleanup'), true)) {
				return 'cron';
			}
			if (in_array($source, array('stale', 'revalidate'), true)) {
				return 'stale';
			}
			if (in_array($source, array('manual', 'cli'), true)) {
				return 'manual';
			}

			return 'frontend';
		}

		private function normalize_media_rewrite_page_url_context($url) {
			$url = trim((string) $url);
			if ('' === $url) {
				return '';
			}
			if (0 === strpos($url, '/') && 0 !== strpos($url, '//')) {
				$url = home_url($url);
			}
			if (method_exists($this, 'normalize_on_demand_affected_page_url')) {
				$url = $this->normalize_on_demand_affected_page_url($url);
			} else {
				$url = remove_query_arg(
					array('ultracache_action', '_wpnonce', 'ultracache_odq_test', 'ultracache_cache_bust', 'ultracache_revalidate', 'ultracache_rt', 'ultracache_rv'),
					$url
				);
				$url = esc_url_raw($url);
			}
			if ('' === $url) {
				return '';
			}
			if (function_exists('ultracache_is_strict_frontend_loopback_url') && !ultracache_is_strict_frontend_loopback_url($url)) {
				return '';
			}

			return $url;
		}

		/**
		 * Rewrite canonical local image URLs in full frontend HTML/cache-storage output.
		 *
		 * Full-document cache rewrites use a request-local replacement map so builder
		 * markup, scripts, and JSON-like payloads keep their original structure.
		 * Content/render filters use rewrite_filtered_content_image_urls() instead,
		 * where every rewritten attribute value is escaped for its output context.
		 *
		 * @param string $html Existing frontend HTML.
		 * @return string HTML with validated UltraCache image URL replacements.
		 */
		public function rewrite_html_image_urls($html) {
			if (!$this->is_media_optimization_enabled()) {
				return $html;
			}

			if (!is_string($html) || '' === $html) {
				return $html;
			}

			if (!$this->html_contains_local_image_candidate($html)) {
				return $html;
			}

			// Full-document output uses the same tag-aware policy as filtered fragments.
			// Do not apply a global URL map: identical local image URLs can legitimately
			// appear in image markup, download links, social metadata, and JSON with
			// different semantics. Only explicitly supported media attributes and CSS
			// background declarations inside real <style> blocks change.
			$rewritten = $this->rewrite_html_image_urls_with_tag_processor($html);
			$rewritten = $this->finalize_native_media_provider_markup($rewritten);
			return $this->rewrite_inline_style_block_image_urls($rewritten);
		}

        /** Shared provider finalization for ordinary output and collector markup. */
        private function finalize_native_media_provider_markup($html) {
            $html = $this->finalize_slider_revolution_image_lists($html);
            if (false !== strpos($html, 'data-ultracache-sr-images=') && class_exists('Ultra_Cache_Engine') && class_exists('Ultra_Cache_WP')) {
                $html = Ultra_Cache_Engine::get_instance()->prepare_sr7_stylesheet_preload_compatibility($html, Ultra_Cache_WP::get_settings());
            }
            return $html;
        }

		/**
		 * Rewrite image URLs returned by WordPress content/block filters.
		 *
		 * These callbacks return markup that WordPress renders immediately, so each
		 * UltraCache-generated replacement is inserted through tag/attribute-aware
		 * paths. Full-document and filtered-fragment output share this same semantic policy.
		 *
		 * @param string $html Existing filtered HTML fragment.
		 * @return string HTML fragment with context-escaped image URL replacements.
		 */
		public function rewrite_filtered_content_image_urls($html) {
			if ((function_exists('ultracache_should_bypass_frontend_optimizations') && ultracache_should_bypass_frontend_optimizations()) || !$this->is_media_optimization_enabled()) {
				return $html;
			}

			if (!is_string($html) || '' === $html) {
				return $html;
			}

			if (!$this->html_contains_local_image_candidate($html)) {
				return $html;
			}

			$rewritten = $this->rewrite_html_image_urls_with_tag_processor($html);
			return $this->rewrite_inline_style_block_image_urls($rewritten);
		}

		private function html_contains_local_image_candidate($html) {
			$html = (string) $html;
			if ('' === $html || !preg_match('~\.(?:jpe?g|png|webp|avif)(?:[?#][^\s<>"\']*)?(?:[\s<>"\'(),;]|$)~iu', $html)) {
				return false;
			}

			$markers = array();
			if (function_exists('ultracache_uploads_public_path')) {
				$markers[] = ultracache_uploads_public_path();
			}
			if (function_exists('ultracache_plugins_public_path')) {
				$markers[] = ultracache_plugins_public_path();
			}
			if (function_exists('ultracache_mu_plugins_public_path')) {
				$markers[] = ultracache_mu_plugins_public_path();
			}
			if (function_exists('ultracache_wordpress_includes_public_path')) {
				$markers[] = ultracache_wordpress_includes_public_path();
			}
			if (function_exists('ultracache_theme_public_root_mappings')) {
				foreach (ultracache_theme_public_root_mappings() as $mapping) {
					$markers[] = (string) ($mapping['public_path'] ?? '');
				}
			}

			$decoded_html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			foreach (array_unique(array_filter(array_map('strval', $markers))) as $marker) {
				$marker = rtrim(str_replace('\\', '/', $marker), '/');
				if ('' !== $marker && (false !== strpos($html, $marker . '/') || false !== strpos($decoded_html, $marker . '/'))) {
					return true;
				}
			}

			return false;
		}



		private function rewrite_html_image_urls_with_tag_processor($html) {
			$html = $this->rewrite_native_picture_markup($html);
			$html = $this->rewrite_image_preload_links($html);
			$processor = new WP_HTML_Tag_Processor($html);
			$srcset_attributes = array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset');
			$background_attributes = array('data-bg', 'data-background', 'data-bg-image', 'data-background-image');
			$lightbox_attributes = array('data-lg-src', 'data-mfp-src');
			$image_tags = array('AMP-IMG');
			$slider_image_attributes = array('data-dbsrc', 'data-lazyload', 'data-image', 'data-origin');
			$srcset_tags = array('AMP-IMG');
			$background_excluded_tags = array('META', 'LINK', 'SCRIPT', 'STYLE');

			while ($processor->next_tag()) {
				$tag = strtoupper((string) $processor->get_tag());
				$single_url_attributes = array();
				$native_picture = null !== $processor->get_attribute('data-ultracache-picture-image')
					|| null !== $processor->get_attribute('data-ultracache-picture-source');

				if ('SCRIPT' === $tag && null !== $processor->get_attribute('data-ultracache-lcp-picture-preload')) {
					$this->rewrite_ultracache_lcp_picture_preload_tag($processor);
				}

				if (in_array($tag, $image_tags, true) && !$native_picture) {
					$single_url_attributes = array('src', 'data-src', 'data-lazy-src', 'data-lazyload', 'data-image', 'data-origin');
				} elseif ('INPUT' === $tag && 'image' === strtolower(trim((string) $processor->get_attribute('type')))) {
					$single_url_attributes = array('src');
				} elseif ('VIDEO' === $tag) {
					$single_url_attributes = array('poster');
				} elseif (preg_match('/^(?:SR7|RS)-/', $tag)) {
					$single_url_attributes = $slider_image_attributes;
				}

				foreach ($single_url_attributes as $attribute) {
					$this->rewrite_tag_processor_single_url_attribute($processor, $attribute);
				}

				if (in_array($tag, $srcset_tags, true) && !$native_picture) {
					$attributes = array();
					foreach (array_merge($srcset_attributes, array('type')) as $attribute) {
						$attributes[$attribute] = $processor->get_attribute($attribute);
					}
					foreach ($this->rewrite_image_srcset_attributes($attributes, 'SOURCE' === $tag) as $attribute => $value) {
						if ($attributes[$attribute] !== $value) { $processor->set_attribute($attribute, $value); }
					}
				}

				if (!in_array($tag, $background_excluded_tags, true)) {
					foreach ($lightbox_attributes as $attribute) {
						$this->rewrite_tag_processor_single_url_attribute($processor, $attribute);
					}
				}

				if (!in_array($tag, $background_excluded_tags, true)) {
					foreach ($background_attributes as $attribute) {
						$this->rewrite_tag_processor_single_url_attribute($processor, $attribute);
					}

				}
			}

			return $processor->get_updated_html();
		}


		/** Resolve the document/base URL; workers need an explicit page context. */
		private function get_media_inline_css_base_url($html) {
			$page = (string) $this->media_rewrite_page_url_context;
			if ('' === $page) {
				$uri = ultracache_server_value('REQUEST_URI');
				$home = wp_parse_url(home_url('/'));
				if ('' !== $uri && '/' === $uri[0] && is_array($home) && !empty($home['host'])) {
					$page = $home['scheme'] . '://' . $home['host'] . (!empty($home['port']) ? ':' . (int) $home['port'] : '') . $uri;
				}
			}
			if ('' === $page) { return ''; }
			$processor = new WP_HTML_Tag_Processor($html);
			while ($processor->next_tag('BASE')) {
				$href = $processor->get_attribute('href');
				if (!is_string($href)) { continue; }
				$page = WP_Http::make_absolute_url($href, $page);
				break;
			}
			return preg_match('~^https?://~i', $page) ? $page : '';
		}

		/**
		 * Rewrite inline media CSS together with its enforcing CSP authorization.
		 *
		 * Page builders such as WPBakery emit row and category backgrounds in
		 * document-level <style> elements instead of style attributes or linked
		 * stylesheets. Those declarations must use the same generated media
		 * variants as the rest of the final cached document.
		 *
		 * @param string $html Full frontend HTML.
		 * @return string
		 */
		private function rewrite_inline_style_block_image_urls($html, &$response_headers = null) {
			if (!is_string($html) || '' === $html || false === stripos($html, 'style') || (false === stripos($html, 'url(') && false === stripos($html, 'image-set'))) {
				return $html;
			}

			$source_url = $this->get_media_inline_css_base_url($html);
			$processor = new WP_HTML_Tag_Processor($html);
			$policies = array(); $policy_updates = array();
			$live_headers = null === $response_headers;
			if ($live_headers) { $response_headers = (defined('REST_REQUEST') && REST_REQUEST) ? array() : headers_list(); }
			$original_headers = $response_headers; $header_policies = array(); $header_policy_keys = array();
			foreach ($response_headers as $index => $line) {
				$colon = strpos($line, ':');
				if (false === $colon || 0 !== strcasecmp(substr($line, 0, $colon), 'Content-Security-Policy')) { continue; }
				$content = ltrim(substr($line, $colon + 1), " \t");
				$header_policies[$index] = array('name' => substr($line, 0, $colon), 'policy' => $content);
				$header_policy_keys[$content] = true;
				$policies[$content] = array('original' => $content, 'updated' => $content,
					'sources' => $this->media_inline_csp_sources($content), 'attribute_sources' => $this->media_inline_csp_sources($content, true));
			}
			$source_html = $html;
			while ($processor->next_tag()) {
				if ('META' === $processor->get_tag()) {
					if (0 === strcasecmp((string) $processor->get_attribute('http-equiv'), 'Content-Security-Policy')) {
						$content = (string) $processor->get_attribute('content');
						if (!isset($policies[$content])) { $policies[$content] = array('original' => $content, 'updated' => $content,
							'sources' => $this->media_inline_csp_sources($content), 'attribute_sources' => $this->media_inline_csp_sources($content, true)); }
					}
					continue;
				}
				$attribute = 'STYLE' !== $processor->get_tag();
				if ($attribute && in_array($processor->get_tag(), array('LINK', 'SCRIPT'), true)) { continue; }
				// Tag-looking data inside SCRIPT, TEXTAREA, comments and attributes
				// belongs to that container, not the stylesheet transformer.
				if (!$attribute) {
					$type = $processor->get_attribute('type');
					$type = is_string($type) ? strtolower(trim($type)) : '';
					if ('' !== $type && 'text/css' !== $type) { continue; }
				}
				$css = $attribute ? $processor->get_attribute('style') : $processor->get_modifiable_text();
				if (!is_string($css) || '' === $css || (false === stripos($css, 'url(') && false === stripos($css, 'image-set'))) { continue; }
				$source_key = $attribute ? 'attribute_sources' : 'sources';
				$nonce = $attribute ? '' : (string) $processor->get_attribute('nonce');
				$hashes = array(); $authorized = true;
				foreach ($policies as $policy) {
					if (!$this->media_inline_csp_allows($policy[$source_key], $nonce, $css, $hashes, $attribute)) { $authorized = false; break; }
				}
				// A transformed style must not turn an originally denied source into
				// an authorized one merely by matching another hash in the policy.
				if (!$authorized) { continue; }
				$stats = array();
				$rewritten_css = $attribute ? $this->rewrite_inline_style_urls($css, $source_url)
					: $this->rewrite_css_image_urls_for_stylesheet($css, $source_url, $stats);
				if (is_string($rewritten_css) && $rewritten_css !== $css && ($attribute || !empty($stats['cssImageUrlsRewritten']))) {
					$locked_headers = $live_headers && headers_sent();
					if ($locked_headers) {
						foreach ($header_policies as $owner) {
							$output_hashes = array();
							if (!$this->media_inline_csp_allows($policies[$owner['policy']][$source_key], $nonce, $rewritten_css, $output_hashes, $attribute)) {
								$this->report_media_csp_header_sent();
								continue 2;
							}
						}
					}
					if ($attribute) { $processor->set_attribute('style', $rewritten_css); }
					else { $processor->set_modifiable_text($rewritten_css); }
					foreach ($policies as &$policy) {
						if ($locked_headers && isset($header_policy_keys[$policy['original']])) { continue; }
						$policy['updated'] = $this->media_inline_csp_add_hashes($policy['updated'], $policy[$source_key], $hashes, $rewritten_css, $attribute);
						if ($policy['updated'] !== $policy['original']) { $policy_updates[$policy['original']] = $policy['updated']; }
					}
					unset($policy);
				}
			}
			$html = $processor->get_updated_html();
			foreach ($header_policies as $index => $owner) {
				if (isset($policy_updates[$owner['policy']])) { $response_headers[$index] = $owner['name'] . ': ' . $policy_updates[$owner['policy']]; }
			}
			if ($live_headers && $response_headers !== $original_headers) {
				if (headers_sent()) { $this->report_media_csp_header_sent(); return $source_html; }
				header_remove('Content-Security-Policy');
				foreach ($header_policies as $index => $owner) { header($response_headers[$index], false); }
			}
			if (!$policy_updates) { return $html; }
			$processor = new WP_HTML_Tag_Processor($html);
			while ($processor->next_tag('META')) {
				if (0 !== strcasecmp((string) $processor->get_attribute('http-equiv'), 'Content-Security-Policy')) { continue; }
				$content = (string) $processor->get_attribute('content');
				if (isset($policy_updates[$content])) { $processor->set_attribute('content', $policy_updates[$content]); }
			}
			return $processor->get_updated_html();
		}

		private function report_media_csp_header_sent() {
			$message = 'Inline media CSS retained its original bytes because its CSP header had already been sent.';
			try {
				if (!Ultra_Cache_Error_History::record('media', 'inline_css_csp_header_sent', $message,
					array('stage' => 'inline-css', 'url' => $this->media_rewrite_page_url_context))) { error_log($message); }
			} catch (\Throwable $error) { error_log($message . ' History delivery failed: ' . $error->getMessage()); }
		}

		/** Effective inline CSS sources; CSP uses the first occurrence of a directive. */
		private function media_inline_csp_sources($policy, $attribute = false) {
			$directives = array();
			foreach (explode(';', $policy) as $index => $part) {
				$words = preg_split('/[\x09\x0a\x0c\x0d\x20]+/', $part, -1, PREG_SPLIT_NO_EMPTY);
				if (!$words) { continue; }
				$name = strtolower(array_shift($words));
				if (!isset($directives[$name])) { $directives[$name] = array('name' => $name, 'index' => $index, 'tokens' => $words); }
			}
			foreach (array($attribute ? 'style-src-attr' : 'style-src-elem', 'style-src', 'default-src') as $name) {
				if (isset($directives[$name])) { return $directives[$name]; }
			}
			return null;
		}

		private function media_inline_csp_hash($token, $css, &$hashes) {
			if (!preg_match("~^'(sha256|sha384|sha512)-([A-Za-z0-9+/_-]+={0,2})'$~i", $token, $match)) { return false; }
			$algorithm = strtolower($match[1]);
			if (!isset($hashes[$algorithm])) { $hashes[$algorithm] = hash($algorithm, str_replace(array("\r\n", "\r"), "\n", $css), true); }
			$digest = base64_decode(strtr($match[2], '-_', '+/'), true);
			return is_string($digest) && hash_equals($hashes[$algorithm], $digest);
		}

		private function media_inline_csp_allows($sources, $nonce, $css, &$hashes, $attribute = false) {
			if (null === $sources) { return true; }
			$unsafe_inline = false; $has_nonce_or_hash = false; $matched = false;
			$allow_hashes = !$attribute || in_array("'unsafe-hashes'", array_map('strtolower', $sources['tokens']), true);
			foreach ($sources['tokens'] as $token) {
				if (0 === strcasecmp($token, "'unsafe-inline'")) { $unsafe_inline = true; }
				if (preg_match("~^'nonce-([A-Za-z0-9+/_-]+={0,2})'$~i", $token, $match)) {
					$has_nonce_or_hash = true;
					if (!$attribute && '' !== $nonce && hash_equals($match[1], $nonce)) { $matched = true; }
				} elseif (preg_match("~^'(sha256|sha384|sha512)-[A-Za-z0-9+/_-]+={0,2}'$~i", $token)) {
					$has_nonce_or_hash = true;
					if ($allow_hashes && $this->media_inline_csp_hash($token, $css, $hashes)) { $matched = true; }
				}
			}
			return $matched || ($unsafe_inline && !$has_nonce_or_hash);
		}

		/** Add only hashes derived from actually authorized original inline CSS. */
		private function media_inline_csp_add_hashes($policy, $sources, $hashes, $css, $attribute = false) {
			if (null === $sources) { return $policy; }
			$additions = array();
			foreach ($sources['tokens'] as $token) {
				if (!preg_match("~^'(sha256|sha384|sha512)-([A-Za-z0-9+/_-]+={0,2})'$~i", $token, $match)) { continue; }
				$algorithm = strtolower($match[1]); $digest = base64_decode(strtr($match[2], '-_', '+/'), true);
				if (!is_string($digest) || !isset($hashes[$algorithm]) || !hash_equals($hashes[$algorithm], $digest)) { continue; }
				$encoded = base64_encode(hash($algorithm, str_replace(array("\r\n", "\r"), "\n", $css), true));
				if (strpbrk($match[2], '-_') !== false) { $encoded = strtr($encoded, '+/', '-_'); }
				if (false === strpos($match[2], '=')) { $encoded = rtrim($encoded, '='); }
				$added = "'" . $match[1] . '-' . $encoded . "'";
				if (false === strpos($policy, $added)) { $additions[$added] = true; }
			}
			if (!$additions) { return $policy; }
			$effective = $this->media_inline_csp_sources($policy, $attribute); $parts = explode(';', $policy);
			if ($attribute && 'style-src-attr' !== $effective['name']) {
				// Attribute hashes must not authorize additional STYLE elements.
				$parts[] = ' style-src-attr ' . implode(' ', $sources['tokens']) . ' ' . implode(' ', array_keys($additions));
			} elseif ('default-src' === $effective['name']) {
				// Keep default-src's script and other resource permissions intact.
				$parts[] = ' style-src ' . implode(' ', $effective['tokens']) . ' ' . implode(' ', array_keys($additions));
			} else { $parts[$effective['index']] .= ' ' . implode(' ', array_keys($additions)); }
			return implode(';', $parts);
		}


		/** Shared selection inputs for visible markup and our native PICTURE preloader. */
		private function rewrite_image_srcset_attributes(array $attributes, $is_source) {
			$rewrites = array();
			foreach (array('srcset', 'data-srcset', 'data-lazy-srcset', 'data-lazyload-srcset') as $attribute) {
				$current = $attributes[$attribute] ?? null;
				if (is_string($current) && '' !== $current) { $rewrites[$attribute] = $this->rewrite_srcset_string($current); }
			}
			$type = $attributes['type'] ?? null;
			if ($is_source && is_string($type) && '' !== trim($type) && !empty($rewrites)) {
				$mimes = array();
				foreach ($rewrites as $srcset) {
					foreach (ultracache_extract_srcset_urls($srcset) as $url) {
						$extension = strtolower((string) pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
						$mime = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif')[$extension] ?? '';
						$mimes[$mime] = true;
					}
				}
				// Preserve the existing mixed/unknown SOURCE type behavior.
				if (1 !== count($mimes) || isset($mimes['']) || 0 !== stripos(trim($type), 'image/')) { return $attributes; }
				$attributes['type'] = (string) key($mimes);
			}
			return array_replace($attributes, $rewrites);
		}

		private function rewrite_ultracache_lcp_picture_preload_tag($processor) {
			$raw = $processor->get_attribute('data-ultracache-lcp-picture-data');
			$data = is_string($raw) ? json_decode($raw, true) : null;
			if (!is_array($data) || !is_array($data['sources'] ?? null) || !is_array($data['image'] ?? null)) { return; }
			$data = $this->picture_preload_selection($data);
			$json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
			if (false === $json) {
				Ultra_Cache_Error_History::record('media', 'picture_preload_encoding_failed', json_last_error_msg());
				return;
			}
			$processor->set_attribute('data-ultracache-lcp-picture-data', $json);
			$processor->set_attribute('data-ultracache-lcp-picture-preload', hash('sha256', $json));
		}

		private function is_image_preload_tag($processor) {
			$rel = strtolower(trim((string) $processor->get_attribute('rel')));
			$as = strtolower(trim((string) $processor->get_attribute('as')));
			if ('image' !== $as || '' === $rel) {
				return false;
			}

			return in_array('preload', preg_split('/\\s+/', $rel), true);
		}

        /** Keep authored hints on the exact same native image chain as their IMG. */
        private function rewrite_image_preload_links($html) {
            if (!class_exists('Ultra_Cache_Engine')) { return $html; }
            $nonce = ''; $edits = array();
            foreach (ultracache_scan_raw_html_tags($html, array('script')) as $tag) {
                if ($tag['closing']) { continue; }
                $processor = new WP_HTML_Tag_Processor($tag['raw'] . '</script>');
                if ($processor->next_tag('SCRIPT') && is_string($processor->get_attribute('nonce'))) {
                    $nonce = $processor->get_attribute('nonce'); break;
                }
            }
            foreach (ultracache_scan_raw_html_tags($html, array('link')) as $tag) {
                if ($tag['closing']) { continue; }
                $processor = new WP_HTML_Tag_Processor($tag['raw']);
                if (!$processor->next_tag('LINK') || !$this->is_image_preload_tag($processor)) { continue; }
                // Keep authored byte integrity and callback/event semantics intact.
                if (null !== $processor->get_attribute('integrity') || null !== $processor->get_attribute('onload')
                    || null !== $processor->get_attribute('onerror') || null !== $processor->get_attribute('disabled')) { continue; }
                $image = array();
                foreach (array('href' => 'src', 'imagesrcset' => 'srcset', 'imagesizes' => 'sizes',
                    'crossorigin' => 'crossorigin', 'referrerpolicy' => 'referrerpolicy', 'fetchpriority' => 'fetchpriority') as $from => $to) {
                    $value = $processor->get_attribute($from);
                    if (is_string($value)) { $image[$to] = $value; }
                }
                if (!$image) { continue; }
                if (!isset($image['fetchpriority'])) { $image['fetchpriority'] = 'auto'; }
                $data = array('sources' => array(), 'image' => $image, 'media' => (string) $processor->get_attribute('media'));
                $selection = $this->picture_preload_selection($data);
                // Retain priority, which is a fetch policy rather than a PICTURE selector.
                if (isset($image['fetchpriority'])) { $selection['image']['fetchpriority'] = $image['fetchpriority']; }
                if ($selection === $data) { continue; }
                $attributes = array('data-ultracache-image-preload' => '1');
                if ('' !== $nonce) { $attributes['nonce'] = $nonce; }
                if (is_string($processor->get_attribute('nonce'))) { $attributes['nonce'] = $processor->get_attribute('nonce'); }
                if (is_string($processor->get_attribute('id'))) { $attributes['id'] = $processor->get_attribute('id'); }
                $replacement = Ultra_Cache_Engine::get_instance()->build_native_picture_preload_tag($selection, $attributes);
                if ('' !== $replacement) { $edits[] = array('offset' => $tag['offset'], 'length' => $tag['end'] - $tag['offset'], 'replacement' => $replacement); }
            }
            foreach (array_reverse($edits) as $edit) { $html = substr_replace($html, $edit['replacement'], $edit['offset'], $edit['length']); }
            return $html;
        }

		private function get_rewritten_image_mime_type_from_url($url) {
			$path = strtolower((string) wp_parse_url((string) $url, PHP_URL_PATH));
			$extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

			switch ($extension) {
				case 'avif':
					return 'image/avif';
				case 'webp':
					return 'image/webp';
				case 'jpg':
				case 'jpeg':
					return 'image/jpeg';
				case 'png':
					return 'image/png';
				case 'gif':
					return 'image/gif';
				case 'svg':
					return 'image/svg+xml';
			}

			return '';
		}

		private function rewrite_tag_processor_single_url_attribute($processor, $attribute) {
			$current = $processor->get_attribute($attribute);
			if (!is_string($current) || '' === $current) {
				return;
			}

			$replacement = $this->get_scalar_image_fallback_url($current);
			$replacement = $this->sanitize_rewritten_public_url_raw($replacement);
			if ($replacement && $replacement !== $current) {
				$processor->set_attribute($attribute, $replacement);
			}
		}


		private function sanitize_rewritten_public_url_raw($url) {
			$url = trim((string) $url);
			if ('' === $url) {
				return '';
			}

			$url = html_entity_decode(str_replace('\/', '/', $url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$url = trim($url);
			if ('' === $url || false === strpos($url, '/ultracache/images/')) {
				return '';
			}

			$url = esc_url_raw($url);
			if ('' === $url || false === strpos($url, '/ultracache/images/')) {
				return '';
			}

			if (preg_match("/[\x00-\x1F\x7F\s<>\"']/", $url)) {
				return '';
			}

			return $url;
		}

        /** A verified lookup can also return the real source when it already has the requested format. */
        private function sanitize_media_format_candidate($candidate, $original, $format) {
            $url = $this->sanitize_rewritten_public_url_raw($candidate);
            if ('' === $url && is_string($candidate) && $candidate === $original) {
                $url = esc_url_raw($candidate);
            }
            return '' !== $url && preg_match('~\.' . preg_quote($format, '~') . '(?:[?#]|$)~i', $url) ? $url : '';
        }

		private function escape_rewritten_public_url_for_css_url($url) {
			$url = $this->sanitize_rewritten_public_url_raw($url);
			if ('' === $url || preg_match("/[\x00-\x1F\x7F\s()\"']/", $url)) {
				return '';
			}

			return $url;
		}


		private function rewrite_inline_style_urls($style, $source_url = '') {
			// Inline and stylesheet backgrounds share native format selection.
			// The temporary declaration block never enters the document.
			$stats = array();
			$css = $this->rewrite_css_image_urls_for_stylesheet('x{' . (string) $style . '}', $source_url, $stats);
			return substr($css, 2, -1);
		}


		/**
		 * Rewrite local upload background-image URLs inside a stylesheet body.
		 *
		 * External CSS is shared across cache variants, so every output mode keeps the
		 * original declaration followed by typed image-set() when variants are available.
		 * Browsers choose a supported candidate; older CSS engines retain the original.
		 * Authored image-set() options gain generated formats at the same density while retaining their original option.
		 *
		 * @param string $css        CSS content.
		 * @param string $source_url Public URL of the source stylesheet.
		 * @param array  $stats      Optional stats array passed by reference.
		 * @param callable|null $capture_source Optional source snapshot for persisted CSS builds.
		 * @return string
		 */
		public function rewrite_css_image_urls_for_stylesheet($css, $source_url = '', &$stats = array(), $capture_source = null) {
			$css = (string) $css;
			if (!$this->is_media_optimization_enabled() || '' === $css || (false === stripos($css, 'url(') && false === stripos($css, 'image-set'))) {
				return $css;
			}

			if (!is_array($stats)) {
				$stats = array();
			}
			foreach (array('cssImageUrlsScanned', 'cssImageUrlsRewritten', 'cssImageUrlsImageSet', 'cssImageUrlsSkipped') as $key) {
				if (!isset($stats[$key])) {
					$stats[$key] = 0;
				}
			}

			// Shared CSS must keep an original declaration for older CSS engines.
			// Skip literals when locating declarations; image references use the shared lexer.
			$literal_skip = <<<'REGEX'
(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|/\*[\s\S]*?\*/)(*SKIP)(*F)|
REGEX;
			$declaration = <<<'REGEX'
((?:^|(?<=[{;]))\s*background(?:-image)?\s*:\s*)((?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|/\*[\s\S]*?\*/|[^;{}"'])*)(;?)
REGEX;
			$marker = '/*ultracache-image-chain*/';
			$rewritten = preg_replace_callback('~' . $literal_skip . $declaration . '~is', function ($captures) use ($css, $marker, $source_url, &$stats, $capture_source) {
                $end = $captures[0][1] + strlen($captures[0][0]);
                if (substr($css, $end, strlen($marker)) === $marker) { return $captures[0][0]; }
                $matches = array_map(static fn($capture) => $capture[0], $captures);
                $prefix = (string) ($matches[1] ?? '');
                $value = (string) ($matches[2] ?? '');
                $suffix = (string) ($matches[3] ?? '');
                if ('' === $prefix) { return $matches[0]; }
                $changed = false;
                $new_value = $value;
                foreach (array_reverse(ultracache_css_image_units($value)) as $unit) {
                    ++$stats['cssImageUrlsScanned'];
                    $original = substr($value, $unit['start'], $unit['length']);
                    $candidate = $this->resolve_css_image_url_candidate($unit['url'], $source_url);
                    if ('' === $candidate) { ++$stats['cssImageUrlsSkipped']; continue; }
                    // Persist the source version observed before choosing its generated outputs.
                    $source_snapshot = is_callable($capture_source) ? $capture_source($candidate) : null;
                    $variants = $this->get_css_image_variant_urls($candidate);
                    $avif = $variants['avif']; $webp = $variants['webp'];
                    if (is_callable($capture_source)) { $stats['imageVariantUrls'][$candidate] = $variants; }
                    $replacement = ($avif || $webp) ? $this->build_css_image_set_value($avif, $webp, $candidate) : '';
                    if ('' !== $replacement && !empty($unit['typed'])) {
                        $replacement = $this->expand_authored_css_image_set_option($original, $replacement, $candidate);
                    }
                    if ('' === $replacement) { ++$stats['cssImageUrlsSkipped']; continue; }
                    if (is_array($source_snapshot)) { $stats['imageSourceFingerprints'][] = $source_snapshot; }
                    $new_value = substr_replace($new_value, $replacement, $unit['start'], $unit['length']);
                    $changed = true;
                    ++$stats['cssImageUrlsRewritten'];
                    ++$stats['cssImageUrlsImageSet'];
                }
                if (!$changed) { return $matches[0]; }
				$ending = '' !== $suffix ? $suffix : ';';
				return $prefix . $value . $ending . $marker . $prefix . $new_value . $ending;
			}, $css, -1, $count, PREG_OFFSET_CAPTURE);
			return is_string($rewritten) ? $rewritten : $css;
					}


        /** The same actual lookups select CSS outputs and validate their reusable mapping. */
        public function get_css_image_variant_urls($url) {
            return array(
                'avif' => $this->is_media_optimization_enabled() && $this->media_output_mode_allows('avif') ? $this->get_avif_url_from_public_url($url) : false,
                'webp' => $this->is_media_optimization_enabled() && $this->media_output_mode_allows('webp') ? $this->get_webp_url_from_public_url($url) : false,
            );
        }

        /** Expand one authored option without nesting image-set or changing density. */
        private function expand_authored_css_image_set_option($original, $replacement, $original_url) {
            $quoted = isset($original[0]) && in_array($original[0], array('"', "'"), true);
            $reference_end = ultracache_css_image_token_end($original, $quoted ? 0 : strpos($original, '('));
            $descriptor = substr($original, $reference_end);
            $density = $descriptor;
            $literal_skip = '(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|/\\*[\\s\\S]*?\\*/)(*SKIP)(*F)|';
            if (preg_match_all('~' . $literal_skip . '\btype\s*\(~i', $descriptor, $types, PREG_OFFSET_CAPTURE)) {
                foreach (array_reverse($types[0]) as [$token, $start]) {
                    $end = ultracache_css_image_token_end($descriptor, $start + strlen($token) - 1);
                    $type = substr($descriptor, $start, $end - $start);
                    // Keep an authored unsupported MIME gate, rather than making
                    // a previously ineligible option paint in another browser.
                    if (!preg_match('/^type\s*\(\s*["\']image\/(?:png|jpeg|webp|avif)["\']\s*\)$/i', $type)) { return ''; }
                    $density = substr_replace($density, '', $start, $end - $start);
                }
            }
            $density = trim($density);
            $inner = substr($replacement, strlen('image-set('), -1);
            $options = ultracache_css_image_units($inner, true);
            $expanded = array();
            foreach ($options as $option) {
                // Keep authored bytes only when original is the selected fallback.
                $expanded[] = $option['url'] === $original_url ? $original
                    : substr($inner, $option['start'], $option['length']) . ('' === $density ? '' : ' ' . $density);
            }
            return implode(', ', $expanded);
        }

		private function resolve_css_image_url_candidate($inner, $source_url = '') {
			$raw = trim((string) $inner);
			if ('' === $raw) {
				return '';
			}

			$quote_tokens = array('&quot;', '&#039;', '&#39;', '&#x27;', '&#X27;', '"', "'");
			foreach ($quote_tokens as $token) {
				$length = strlen($token);
				if ($length > 0 && strlen($raw) >= ($length * 2) && 0 === strpos($raw, $token) && substr($raw, -$length) === $token) {
					$raw = substr($raw, $length, -$length);
					break;
				}
			}

			$candidate = html_entity_decode(str_replace('\/', '/', $raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$candidate = trim($candidate);
			if ('' === $candidate || false !== strpos($candidate, '/ultracache/images/')) {
				return '';
			}

			$lower = strtolower($candidate);
			foreach (array('data:', 'blob:', 'about:', 'javascript:', '#') as $prefix) {
				if (0 === strpos($lower, $prefix)) {
					return '';
				}
			}

			if (!preg_match('~\.(?:jpe?g|png|webp|avif)(?:[?#].*)?$~iu', $candidate)) {
				return '';
			}

			if (preg_match('~^https?://~i', $candidate) || 0 === strpos($candidate, '/')) {
				return $candidate;
			}

			if (0 === strpos($candidate, '//')) {
				$scheme = (string) wp_parse_url((string) $source_url, PHP_URL_SCHEME);
				if ('' === $scheme) {
					$scheme = is_ssl() ? 'https' : 'http';
				}
				return $scheme . ':' . $candidate;
			}

			if ('' === (string) $source_url) { return ''; }
			$base = (string) $source_url;
			$parts = wp_parse_url($base);
			if (!is_array($parts) || empty($parts['host'])) {
				return '';
			}

			$scheme = !empty($parts['scheme']) ? (string) $parts['scheme'] : (is_ssl() ? 'https' : 'http');
			$host = (string) $parts['host'];
			$port = !empty($parts['port']) ? ':' . (int) $parts['port'] : '';
			$path = !empty($parts['path']) ? (string) $parts['path'] : '/';
			$dir = preg_replace('~/[^/]*$~', '/', $path);
			$dir = is_string($dir) && '' !== $dir ? $dir : '/';
			$combined = $this->normalize_css_path_segments($dir . $candidate);

			return $scheme . '://' . $host . $port . $combined;
		}

		private function normalize_css_path_segments($path) {
			$path = '/' . ltrim(str_replace('\\', '/', (string) $path), '/');
			$segments = explode('/', $path);
			$out = array();
			foreach ($segments as $segment) {
				if ('' === $segment || '.' === $segment) {
					continue;
				}
				if ('..' === $segment) {
					array_pop($out);
					continue;
				}
				$out[] = $segment;
			}

			return '/' . implode('/', $out);
		}

		private function sanitize_css_image_original_url($url) {
			$url = esc_url_raw((string) $url);
			if ('' === $url || preg_match("/[\x00-\x1F\x7F\s()\"']/", $url)) {
				return '';
			}
			return $url;
		}

		private function build_css_image_set_value($avif_url, $webp_url, $original_url) {
			$candidates = array();
			$avif_url = $this->sanitize_css_image_original_url($this->sanitize_media_format_candidate($avif_url, $original_url, 'avif'));
			$webp_url = $this->sanitize_css_image_original_url($this->sanitize_media_format_candidate($webp_url, $original_url, 'webp'));
			$original_url = $this->sanitize_css_image_original_url($original_url);

			if ('' !== $avif_url) {
				$candidates[] = 'url("' . $avif_url . '") type("image/avif")';
			}
			if ('' !== $webp_url && $webp_url !== $avif_url) {
				$candidates[] = 'url("' . $webp_url . '") type("image/webp")';
			}
			if ('' !== $original_url && ('webp' !== $this->get_media_fallback_format() || '' === $webp_url)) {
				$extension = strtolower((string) pathinfo((string) wp_parse_url($original_url, PHP_URL_PATH), PATHINFO_EXTENSION));
				$mime = 'png' === $extension ? 'image/png' : ('webp' === $extension ? 'image/webp' : ('avif' === $extension ? 'image/avif' : 'image/jpeg'));
				$candidates[] = 'url("' . $original_url . '") type("' . $mime . '")';
			}

			if (!$candidates || ('' === $avif_url && '' === $webp_url)) {
				return '';
			}

			return 'image-set(' . implode(', ', $candidates) . ')';
		}


		private function rewrite_srcset_string($srcset) {
			$srcset = (string) $srcset;
			if ('' === trim($srcset)) {
				return $srcset;
			}

			return ultracache_rewrite_srcset_urls(
				$srcset,
				function ($url) {
					$replacement = $this->get_scalar_image_fallback_url($url);
					$replacement = $this->sanitize_rewritten_public_url_raw($replacement);
					return '' !== $replacement ? $replacement : false;
				}
			);
		}


		private function is_media_optimization_enabled() {
			if (!empty($this->manual_media_discovery)) { return true; }
			if (!$this->media_rewrite_cache_storage_context && function_exists('ultracache_is_first_visit_background_response')
                && ultracache_is_first_visit_background_response()) { return false; }
			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
				return !empty($settings['media_optimization_enabled']);
			}

			$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
			return !empty($settings['mediaOptimizationEnabled']);
		}

		private function get_media_output_mode() {
			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
				$mode = isset($settings['media_output_mode']) ? strtolower(trim((string) $settings['media_output_mode'])) : 'webp';
			} else {
				$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
				$mode = isset($settings['mediaOutputMode']) ? strtolower(trim((string) $settings['mediaOutputMode'])) : 'webp';
			}

			return in_array($mode, array('avif', 'webp'), true) ? $mode : 'webp';
		}

		private function get_media_fallback_format() {
			$mode = $this->get_media_output_mode();
			if ('avif' !== $mode) {
				return 'original';
			}

			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
				$fallback = isset($settings['media_fallback_format']) ? strtolower(trim((string) $settings['media_fallback_format'])) : 'webp';
			} else {
				$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
				$fallback = isset($settings['mediaFallbackFormat']) ? strtolower(trim((string) $settings['mediaFallbackFormat'])) : 'webp';
			}

			return ('webp' === $fallback) ? 'webp' : 'original';
		}

		private function is_generate_on_upload_enabled() {
			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
				if (array_key_exists('media_generate_on_upload', $settings)) {
					return !empty($settings['media_generate_on_upload']);
				}
			}

			$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
			if (array_key_exists('mediaGenerateOnUploadEnabled', $settings)) {
				return !empty($settings['mediaGenerateOnUploadEnabled']);
			}
			return true;
		}

		private function is_generate_on_demand_enabled() {
			if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_settings')) {
				$settings = Ultra_Cache_WP::get_settings();
				if (array_key_exists('media_generate_on_demand', $settings)) {
					return !empty($settings['media_generate_on_demand']);
				}
			}

			$settings = get_option(defined('ULTRACACHE_SETTINGS_KEY') ? ULTRACACHE_SETTINGS_KEY : 'ultracache_settings', array());
			if (array_key_exists('mediaGenerateOnDemandEnabled', $settings)) {
				return !empty($settings['mediaGenerateOnDemandEnabled']);
			}
			return true;
		}

		private function media_output_mode_allows($format) {
			$format = strtolower((string) $format);
			$mode = $this->get_media_output_mode();

			if ('avif' === $format) {
				return 'avif' === $mode;
			}

			if ('webp' === $format) {
				if ('webp' === $mode) {
					return true;
				}

				return 'avif' === $mode && 'webp' === $this->get_media_fallback_format();
			}

			return false;
		}

		private function get_media_generation_context() {
			$context = strtolower((string) $this->media_generation_context);
			if (in_array($context, array('warm', 'cron', 'stale', 'manual'), true)) {
				return $context;
			}

			if ('' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_WARM'))) {
				return 'warm';
			}

			if ('' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_CRON_WARM'))) {
				return 'cron';
			}

			if ('' !== trim((string) ultracache_server_value('HTTP_X_ULTRACACHE_REVALIDATE'))) {
				return 'stale';
			}

			return 'frontend';
		}

		private function is_frontend_on_demand_request() {
			if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
				return false;
			}

			if ((defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || is_feed() || is_robots() || is_trackback()) {
				return false;
			}

			$method = strtoupper(ultracache_server_value('REQUEST_METHOD'));
			return in_array($method, array('GET', 'HEAD'), true);
		}

}
