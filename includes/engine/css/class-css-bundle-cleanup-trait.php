<?php
/**
 * CSS bundle retirement, orphan, companion-file, and SQL registry cleanup.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_CSS_Bundle_Cleanup_Trait
{

/** Retain positive lifetimes that cannot fit, so the actual timestamp write reports the error. */
private function normalize_css_bundle_lifetime($value)
    {
        return is_numeric($value) && $value >= -1.0 * PHP_INT_MIN
            ? PHP_INT_MAX : max(0, (int) $value);
    }

private function get_css_bundle_cleanup_grace_seconds()
    {
        $settings = $this->get_settings();
        return isset($settings['css_bundle_cleanup_grace_seconds'])
            ? $this->normalize_css_bundle_lifetime($settings['css_bundle_cleanup_grace_seconds'])
            : ultracache_css_bundle_retention_seconds($settings);
    }

/** Start a retirement clock once; repeated flushes do not extend old generations. */
private function retire_css_bundle_file($file, $new_retirement = false, $previous_lifetime = 0)
    {
        if (!is_file($file)) { return true; }
        $lifetime = max($this->normalize_css_bundle_lifetime($previous_lifetime), $this->get_css_bundle_cleanup_grace_seconds());
        $saved = Ultra_Cache_CSS_Build_Store::retire($file, $lifetime, $new_retirement);
        if (is_wp_error($saved)) { return $this->report_css_store_failure($saved); }
        return true;
    }

private function delete_retired_css_bundle_file($file)
    {
        if (!ultracache_safe_unlink($file)) { return false; }
        $removed = Ultra_Cache_CSS_Build_Store::remove_asset($file);
        return is_wp_error($removed) ? $this->report_css_store_failure($removed) : true;
    }

private function get_css_bundle_cleanup_max_deletes_per_run()
    {
        $settings = $this->get_settings();
        $max = isset($settings['css_bundle_cleanup_delete_limit'])
            ? (int) $settings['css_bundle_cleanup_delete_limit']
            : 60;

        /**
         * Advanced server-side override. Dashboard value is the default; filter may
         * override it for hosts that need stricter filesystem cleanup limits.
         */
        $max = (int) apply_filters('ultracache_css_bundle_cleanup_max_deletes_per_run', $max);
        return max(0, $max);
    }

private function is_css_bundle_file_recently_protected($file, &$success = null)
    {
        $success = true;
        $file = (string) $file;
        if ('' === $file || !is_file($file)) {
            return false;
        }

        $retirement = ultracache_css_bundle_retirement($file);
        if (is_wp_error($retirement)) {
            $success = false; $this->report_css_store_failure($retirement); return true;
        }
        // Newly discovered orphan files start their clock now, never at filemtime.
        if (!$retirement) {
            if (!$this->retire_css_bundle_file($file)) { $success = false; return true; }
            $retirement = ultracache_css_bundle_retirement($file);
            if (is_wp_error($retirement)) {
                $success = false; $this->report_css_store_failure($retirement); return true;
            }
            if (!$retirement) { $success = false; return true; }
        }
        return time() < (int) $retirement['deleteAfter'];
    }

private function get_css_bundle_pair_basename($basename)
    {
        $basename = (string) $basename;
        if ('' === $basename) {
            return '';
        }

        return (string) preg_replace('/-delayed-fonts\.css$/i', '.css', $basename);
    }

private function get_css_bundle_companion_basename($basename)
    {
        $basename = (string) $basename;
        if ('' === $basename || !preg_match('/^bundle-[A-Za-z0-9_.-]+\.css$/', $basename)) {
            return '';
        }

        if (preg_match('/-delayed-fonts\.css$/i', $basename)) {
            return $this->get_css_bundle_pair_basename($basename);
        }

        return (string) preg_replace('/\.css$/i', '-delayed-fonts.css', $basename);
    }

private function get_css_bundle_cached_html_ref_basenames($max_files = 800)
    {
        // 2.57.167: generated CSS refs are tracked in an UltraCache DB table during cache STORE.
        // Do not scan cached HTML here; this runs in cleanup/warm flows and must stay bounded.
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'get_protected_generated_css_basenames')) {
            $complete = false;
            $protected = Ultra_Cache_WP::get_protected_generated_css_basenames('css-bundles', $complete);
            return $complete && is_array($protected) ? $protected : null;
        }

        return null;
    }

/** Run directory-wide retirement work in scheduled maintenance, not while building a page. */
public function cleanup_retired_css_bundles()
    {
        $max_deletes = $this->get_css_bundle_cleanup_max_deletes_per_run();
        // Zero is the selected number of CSS deletions, independent of other cleanup work.
        if (0 === $max_deletes) {
            return array('success' => true, 'deleted' => 0, 'maxDelete' => 0,
                'backlogLikely' => false, 'retryNeeded' => false);
        }
        $success = false; $deleted = 0;
        $owner = $this->acquire_page_cache_variant_family_lock($this->get_css_bundle_registry_identity());
        if (!empty($owner['acquired'])) {
            try {
                $references = Ultra_Cache_CSS_Build_Store::references();
                if (is_wp_error($references)) { $this->report_css_store_failure($references); }
                else {
                    $collected = Ultra_Cache_CSS_Build_Store::collect_unreferenced_nodes();
                    if (is_wp_error($collected)) { $this->report_css_store_failure($collected); }
                    else {
                        $active = array_fill_keys(array_column($references, 'basename'), true);
                        $deleted = $this->cleanup_orphan_frontpage_css_bundles($active, $success);
                    }
                }
            } finally { $this->release_page_cache_variant_family_lock($owner); }
        }
        return array('success' => (bool) $success, 'deleted' => $deleted, 'maxDelete' => $max_deletes,
            'backlogLikely' => $deleted >= $max_deletes, 'retryNeeded' => !$success);
    }

private function cleanup_orphan_frontpage_css_bundles(array $active, &$success = null)
    {
        $success = true;
        $dir = $this->get_frontpage_css_dir();
        if (!is_dir($dir)) {
            return 0;
        }
        if (!is_readable($dir)) {
            $success = false;
            ultracache_filesystem_failure('CSS bundle cleanup directory is not readable', array('dir' => $dir, 'context' => 'css-bundle-cleanup'));
            return 0;
        }

        $cached_html_refs = $this->get_css_bundle_cached_html_ref_basenames();
        if (!is_array($cached_html_refs)) { $success = false; return 0; }
        $deleted = 0;
        $protected_by_ref_index = 0;
        $max_deletes = $this->get_css_bundle_cleanup_max_deletes_per_run();
        $files = glob(trailingslashit($dir) . '*.css');
        if (false === $files) {
            $success = false;
            ultracache_filesystem_failure('CSS bundle cleanup directory listing failed', array('dir' => $dir, 'context' => 'css-bundle-cleanup'));
            return 0;
        }

        foreach ($files as $file) {
            $file = (string) $file;
            if ('' === $file || !is_file($file)) {
                continue;
            }

            $basename = basename($file);
            $pair_basename = $this->get_css_bundle_pair_basename($basename);
            if (isset($active[$basename]) || ('' !== $pair_basename && isset($active[$pair_basename]))) {
                continue;
            }

            $companion_basename = $this->get_css_bundle_companion_basename($basename);
            if (isset($cached_html_refs[$basename]) || ('' !== $pair_basename && isset($cached_html_refs[$pair_basename])) || ('' !== $companion_basename && isset($cached_html_refs[$companion_basename]))) {
                $protected_by_ref_index++;
                continue;
            }

            // Proxy-stale-safe lifecycle: Varnish/browser/CDN can still serve older cached HTML
            // after the selected build changed. Keep recent bundle files around long enough for stale
            // HTML refs to keep working instead of returning 404 and breaking CSS.
            if ($this->is_css_bundle_file_recently_protected($file, $retirement_saved)) {
                if (!$retirement_saved) { $success = false; }
                continue;
            }

            if ($this->delete_retired_css_bundle_file($file)) {
                $deleted++;
            } else { $success = false; }

            if ($deleted >= $max_deletes) {
                break;
            }
        }

        if ($deleted > 0 || $protected_by_ref_index > 0) {
            $this->record_cache_event('page-css-bundle-cleanup', array(
                'deleted' => $deleted,
                'max' => $max_deletes,
                'grace_seconds' => $this->get_css_bundle_cleanup_grace_seconds(),
                'protected_by_ref_index' => $protected_by_ref_index,
            ));
        }

        return $deleted;
    }

private function delete_all_frontpage_css_bundle_files($force = false)
    {
        $dir = $this->get_frontpage_css_dir();
        if (!is_dir($dir) || !is_readable($dir)) {
            return 0;
        }

        $deleted = 0;
        $cached_html_refs = $force ? array() : $this->get_css_bundle_cached_html_ref_basenames();
        if (!is_array($cached_html_refs)) { return 0; }
        $max_deletes = $force ? PHP_INT_MAX : $this->get_css_bundle_cleanup_max_deletes_per_run();
        if (0 === $max_deletes) { return 0; }
        foreach ((array) glob(trailingslashit($dir) . '*.css') as $file) {
            $file = (string) $file;
            if ('' === $file || !is_file($file)) {
                continue;
            }
            if (!$force) {
                $basename = basename($file);
                $pair_basename = $this->get_css_bundle_pair_basename($basename);
                $companion_basename = $this->get_css_bundle_companion_basename($basename);
                if (isset($cached_html_refs[$basename]) || ('' !== $pair_basename && isset($cached_html_refs[$pair_basename])) || ('' !== $companion_basename && isset($cached_html_refs[$companion_basename]))) {
                    continue;
                }
                if ($this->is_css_bundle_file_recently_protected($file)) {
                    continue;
                }
            }
            if ($this->delete_retired_css_bundle_file($file)) {
                $deleted++;
            }
            if ($deleted >= $max_deletes) {
                break;
            }
        }
        return $deleted;
    }

private function delete_frontpage_css_bundle($url = '', $purge_all = false)
    {
        if ('' !== (string) $url) {
            // Retain retired assets for stale HTML; remove only this URL's selections.
            return false !== $this->commit_frontpage_css_manifest_entry($url, null);
        }
        // Purge and ordinary publication share the same native family owner.
        $owner = $this->acquire_page_cache_variant_family_lock($this->get_css_bundle_registry_identity());
        if (empty($owner['acquired'])) { return false; }
        try {
            if ($purge_all) {
                // A full purge deliberately withdraws every generation. There
                // is no retirement loop, grace period or bounded GC pass here.
                $cleared = Ultra_Cache_CSS_Build_Store::purge();
                $this->frontpage_css_manifest_freshness_cache_current_request = array();
                $dir = rtrim($this->get_frontpage_css_dir(), '/\\');
                $files_cleared = $this->recursive_delete($dir);
                if (is_wp_error($cleared)) { return $this->report_css_store_failure($cleared); }
                return $files_cleared;
            }
            $references = Ultra_Cache_CSS_Build_Store::references();
            if (is_wp_error($references)) { return $this->report_css_store_failure($references); }
            $active = array();
            foreach ($references as $reference) { $active[$reference['basename']] = $reference['html_lifetime']; }
            $retired = true;
            $files = glob($this->get_frontpage_css_dir() . '*.css');
            if (false === $files) {
                ultracache_filesystem_failure('CSS bundle purge directory listing failed', array('dir' => $this->get_frontpage_css_dir()));
                return false;
            }
            foreach ($files as $css) {
                $name = basename($css);
                if (!$this->retire_css_bundle_file($css, isset($active[$name]), $active[$name] ?? 0)) { $retired = false; }
            }
            $forgotten = Ultra_Cache_CSS_Build_Store::forget();
            if (is_wp_error($forgotten)) { return $this->report_css_store_failure($forgotten); }
            $this->frontpage_css_manifest_freshness_cache_current_request = array();
            $this->delete_all_frontpage_css_bundle_files(false);
            return $retired;
        } finally {
            $this->release_page_cache_variant_family_lock($owner);
        }
    }
}
