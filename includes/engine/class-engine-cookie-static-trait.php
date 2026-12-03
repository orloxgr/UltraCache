<?php
/** Published public-cookie choices, compiled to per-family Apache rewrites. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__) . '/storage/class-html-route-store.php';

trait Ultra_Cache_Engine_Cookie_Static_Trait
{
    /** Retain a real visitor's input, separately from the issuer-resolved publication. */
    public function remember_public_cookie_request($url)
    {
        $settings = $this->get_settings();
        $values = ultracache_page_cache_public_cookie_values((array) ($settings['cookie_policy_rules'] ?? array()),
            (array) ($_COOKIE ?? array()), ultracache_server_value('HTTP_COOKIE'), false);
        if (!$values) { return; }
        $this->remember_public_cookie_context($this->get_cache_path($url, $values), $values, $url);
    }

    private function public_cookie_family_path($file)
    {
        $directory = wp_normalize_path(dirname($file));
        return preg_match('~/[.]cookie-[a-f0-9]{64}$~', $directory) ? dirname($directory) : null;
    }

    /** Same SQL owner as static routing; only real published inputs, never proof or bodies. */
    private function remember_public_cookie_context($file, array $values, $url)
    {
        $family = $this->public_cookie_family_path($file);
        if (null === $family || !$values) { return; }
        try {
            if (basename(dirname($file)) !== '.cookie-' . ultracache_page_cache_cookie_variant_key($values)) {
                throw new RuntimeException('The observed cookie context does not match its publication directory.');
            }
            Ultra_Cache_HTML_Route_Store::observe($family, $values);
        }
        catch (Throwable $error) {
            // Publication already succeeded. Losing a future Warm target must
            // not invalidate HTML or add a new prerequisite to an ordinary HIT.
            $this->record_page_cache_publication_failure($file, 'public-context', $url, $error->getMessage());
        }
    }

    /** Caller holds the existing directory publication/purge lock. */
    private function update_cookie_static_router($alias, $values, array $settings, $url)
    {
        $directory = wp_normalize_path(dirname($alias));
        if (!preg_match('~/[.]cookie-([a-f0-9]{64})$~', $directory, $match)) { return true; }
        $key = $match[1]; $family = dirname($directory); $path = $family . '/.htaccess';
        $existing = file_exists($path) ? $this->read_page_cache_data_file($path, 'cookie_static_router') : '';
        if (!is_string($existing)) { $this->record_apache_static_alias_failure($path, 'cookie-router-read', $url); return false; }
        try { $entries = Ultra_Cache_HTML_Route_Store::entries($family); }
        catch (Throwable $error) { $this->record_apache_static_alias_failure($path, 'cookie-router-read', $url, $error->getMessage()); return false; }
        if (null === $values || hash_equals($key, ultracache_page_cache_cookie_variant_key($values))) {
            try { Ultra_Cache_HTML_Route_Store::change($family, $key, $values); }
            catch (Throwable $error) { $this->record_apache_static_alias_failure($path, 'cookie-router-write', $url, $error->getMessage()); return false; }
            if (null === $values) { unset($entries[$key]); }
            else { $entries[$key] = $values; }
        }
        elseif (!isset($entries[$key])) {
            $this->record_apache_static_alias_failure($path, 'cookie-router-source', $url, 'The public cookie choice does not match its published directory.');
            return false;
        }
        ksort($entries, SORT_STRING);
        $unmanaged = preg_replace('/^# BEGIN UltraCache Public Cookies\R.*?^# END UltraCache Public Cookies\R?/ms', '', $existing);
        $lines = array();
        if ($entries) {
            $lines = array('# BEGIN UltraCache Public Cookies', '<IfModule mod_rewrite.c>', 'RewriteEngine On',
                'RewriteRule ^[.]htaccess$ - [F,L]',
                // Keep the native root's time authority across this additional
                // internal redirect. A direct alias request cannot invent it.
                'RewriteCond %{ENV:REDIRECT_UC_STATIC_REQUEST} ^1$',
                'RewriteRule ^ - [E=UC_STATIC_REQUEST:1]');
            foreach ($entries as $identity => $cookies) {
                $lines[] = 'RewriteCond %{ENV:UC_COOKIE_SELECTED} ^$';
                // Reject any additional selected name; tracking/automatic rules
                // keep their resolved priority and do not split this choice.
                foreach (ultracache_cookie_policy_action_patterns((array) ($settings['cookie_policy_rules'] ?? array()), 'variant', array_keys($cookies)) as $additional) {
                    $lines[] = 'RewriteCond %{HTTP:Cookie} "!' . $additional . '" [NV]';
                }
                foreach ($cookies as $name => $encoded) {
                    $name = ultracache_cookie_policy_regex_literal((string) $name);
                    $value = ultracache_cookie_policy_regex_literal(base64_decode($encoded, true));
                    $prefix = '(?:^|;)[[:space:]]*' . $name . '[[:space:]]*=';
                    $lines[] = 'RewriteCond %{HTTP:Cookie} "' . $prefix . $value . '(?:;|$)" [NV]';
                    // Conflicting duplicate names need PHP's first-value parser.
                    $lines[] = 'RewriteCond %{HTTP:Cookie} "!' . $prefix . '(?!' . $value . '(?:;|$))" [NV]';
                }
                $lines[] = 'RewriteRule ^index[.]html$ - [E=UC_COOKIE_SELECTED:' . $identity . ']';
            }
            $encodings = array();
            if (!empty($settings['brotli_enabled'])) { $encodings[] = 'br'; }
            if (!empty($settings['gzip_enabled'])) { $encodings[] = 'gzip'; }
            if ($encodings) { $lines = array_merge($lines, Ultra_Cache_WP::get_apache_static_encoding_quality_rules($encodings)); }
            $relative = '.cookie-%{ENV:UC_COOKIE_SELECTED}/index.html';
            $absolute = str_replace('"', '\\"', $family) . '/' . $relative;
            $front = trailingslashit((string) wp_parse_url(ultracache_get_configured_site_base(), PHP_URL_PATH)) . 'index.php';
            $append_encoding = static function ($extension, array $conditions) use (&$lines, $absolute, $relative, $front) {
                $pattern = '^index[.]html$';
                $base = array_merge(array('RewriteCond %{ENV:UC_COOKIE_SELECTED} !^$'), $conditions);
                $lines = array_merge($lines, $base, array('RewriteCond "' . $absolute . '" -f',
                    'RewriteCond "' . $absolute . '.' . $extension . '" !-f',
                    'RewriteRule ' . $pattern . ' - [E=UC_STATIC_REBUILD:1]',
                    'RewriteCond %{ENV:UC_STATIC_REBUILD} ^1$', 'RewriteRule ' . $pattern . ' ' . $front . ' [L]'));
                $lines = array_merge($lines, $base, array('RewriteCond "' . $absolute . '.' . $extension . '" -f',
                    'RewriteRule ' . $pattern . ' ' . $relative . '.' . $extension . ' [L]'));
            };
            if (in_array('br', $encodings, true)) {
                $conditions = array('RewriteCond expr "env(\'UC_STATIC_Q_BR\') > \'0\'"');
                if (in_array('gzip', $encodings, true)) {
                    $conditions[] = 'RewriteCond expr "env(\'UC_STATIC_Q_BR\') >= env(\'UC_STATIC_Q_GZIP\')" [OR]';
                    $conditions[] = 'RewriteCond "' . $absolute . '.gz" !-f';
                }
                $append_encoding('br', $conditions);
            }
            if (in_array('gzip', $encodings, true)) { $append_encoding('gz', array('RewriteCond expr "env(\'UC_STATIC_Q_GZIP\') > \'0\'"')); }
            $lines = array_merge($lines, array('RewriteCond %{ENV:UC_COOKIE_SELECTED} !^$', 'RewriteCond "' . $absolute . '" -f',
                'RewriteRule ^index[.]html$ ' . $relative . ' [L]',
                'RewriteRule ^index[.]html$ - [E=UC_STATIC_REBUILD:1]',
                'RewriteRule ^index[.]html$ ' . $front . ' [L]',
                '</IfModule>', '# END UltraCache Public Cookies'));
        }
        $contents = rtrim($unmanaged) . ('' !== trim($unmanaged) && $lines ? "\n" : '') . implode("\n", $lines) . ($lines ? "\n" : '');
        $success = '' === trim($contents) ? $this->delete_page_cache_data_path($path, false, 'cookie_static_router_delete')
            : $this->write_cache_variant_atomically($path, $contents);
        if (!$success) { $this->record_apache_static_alias_failure($path, 'cookie-router-write', $url); }
        return $success;
    }

    /** Retire orphan rewrites while keeping observed inputs for the next Warm. */
    public function cleanup_orphan_html_routes()
    {
        $deleted = 0;
        if (false === Ultra_Cache_Storage_Lifecycle::request_write_is_current()) {
            return array('success' => true, 'deleted' => 0, 'skipped' => true, 'reason' => 'storage_retired');
        }
        try {
            $root = ultracache_normalize_filesystem_path_for_guard(ULTRACACHE_CACHE_DIR);
            foreach (Ultra_Cache_HTML_Route_Store::rows() as $row) {
                $family = (string) $row['family_path']; $key = $row['variant_key'];
                if (!hash_equals($row['family_key'], hash('sha256', $family))) { throw new RuntimeException('The stored HTML route path identity is invalid.'); }
                if (!ultracache_normalized_path_has_dir_prefix(ultracache_normalize_filesystem_path_for_guard($family), $root)) {
                    // Retired configured namespace: discard only our SQL route, never touch the other path.
                    Ultra_Cache_HTML_Route_Store::forget($family, $key); ++$deleted; continue;
                }
                if (empty($row['active_route'])) { continue; }
                $alias = $family . '/.cookie-' . $key . '/index.html';
                $owner = $this->acquire_page_cache_variant_family_lock($alias);
                if (empty($owner['acquired'])) { throw new RuntimeException('Static HTML route cleanup ownership is unavailable.'); }
                try {
                    $cause = '';
                    $present = !$this->page_cache_data_path_is_absent($alias, $cause);
                    if ('' !== $cause) { throw new RuntimeException($cause); }
                    if (!$present) {
                        if (!$this->update_cookie_static_router($alias, null, $this->get_settings(), '')) { throw new RuntimeException('The orphan static HTML route could not be removed.'); }
                        ++$deleted;
                    }
                } finally { $this->release_page_cache_variant_family_lock($owner); }
            }
            return array('success' => true, 'deleted' => $deleted);
        } catch (Throwable $error) {
            $this->record_apache_static_alias_failure('', 'cookie-router-cleanup', '', $error->getMessage());
            return array('success' => false, 'deleted' => $deleted, 'retryNeeded' => true, 'message' => $error->getMessage());
        }
    }
}
