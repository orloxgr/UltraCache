<?php
/** Provider configuration and coordinates shared by loaded and standalone lifecycle IO. */
if (!defined('ABSPATH')) { exit; }

/** Trusted wp-config constants only; never frontend filesystem form fields. */
function ultracache_configured_filesystem_credentials()
{
    $credentials = array();
    foreach (array('hostname' => 'FTP_HOST', 'username' => 'FTP_USER', 'password' => 'FTP_PASS',
        'public_key' => 'FTP_PUBKEY', 'private_key' => 'FTP_PRIKEY') as $key => $constant) {
        if (defined($constant)) { $credentials[$key] = constant($constant); }
    }
    if ($credentials) {
        if (isset($credentials['hostname'])) {
            $credentials['hostname'] = preg_replace('|\w+://|', '', (string) $credentials['hostname']);
            if (strpos($credentials['hostname'], ':') !== false) {
                list($hostname, $port) = explode(':', $credentials['hostname'], 2);
                if (is_numeric($port)) { $credentials['hostname'] = $hostname; $credentials['port'] = $port; }
            }
        }
        $credentials['connection_type'] = ((defined('FTP_SSH') && FTP_SSH) || (defined('FS_METHOD') && FS_METHOD === 'ssh2'))
            ? 'ssh' : ((defined('FTP_SSL') && FTP_SSL) ? 'ftps' : 'ftp');
    }
    return $credentials ?: false;
}

/**
 * Translate a guarded host path into the selected WordPress provider's coordinates.
 * FTP/SFTP roots may differ from PHP's absolute paths. Existing native paths and
 * providers without a path resolver keep their own contract; no method label is used.
 */
function ultracache_filesystem_provider_path($filesystem, $path)
{
    if (!is_object($filesystem) || !method_exists($filesystem, 'find_folder')) { return $path; }
    $normalized = wp_normalize_path((string) $path);
    $directory = dirname($normalized);
    static $provider_paths = null;
    if (null === $provider_paths) { $provider_paths = new WeakMap(); }
    $known = $provider_paths[$filesystem] ?? array();
    if (isset($known[$directory])) { return trailingslashit($known[$directory]) . basename($normalized); }
    // Honor explicit Core coordinates before guessing from an existing
    // native-looking directory in the selected provider's namespace.
    $configured_roots = array();
    foreach (array('FTP_PLUGIN_DIR' => 'WP_PLUGIN_DIR', 'FTP_CONTENT_DIR' => 'WP_CONTENT_DIR',
        'FTP_LANG_DIR' => 'WP_LANG_DIR', 'FTP_BASE' => 'ABSPATH') as $remote_constant => $local_constant) {
        if (defined($remote_constant) && defined($local_constant)) {
            $lookup = (string) constant($local_constant);
            $root = untrailingslashit(wp_normalize_path($lookup));
            if ('' !== $root && ($normalized === $root || str_starts_with($normalized, $root . '/'))) {
                $configured_roots[$root] = $lookup;
            }
        }
    }
    uksort($configured_roots, static function($a, $b) { return strlen($b) <=> strlen($a); });
    foreach ($configured_roots as $root => $lookup) {
        $remote = $filesystem->find_folder($lookup);
        if (!is_string($remote) || '' === $remote) { continue; }
        $resolved = untrailingslashit(wp_normalize_path($remote)) . substr($normalized, strlen($root));
        $known[$directory] = dirname($resolved);
        $provider_paths[$filesystem] = $known;
        return $resolved;
    }
    // Capability check also preserves custom/unnamed implementations of the
    // direct filesystem. A missing file does not imply a different path root.
    if (method_exists($filesystem, 'is_dir') && $filesystem->is_dir($directory)) {
        $known[$directory] = $directory;
        $provider_paths[$filesystem] = $known;
        return $path;
    }
    $roots = array(); $root_lookups = array();
    foreach (array('WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR', 'WP_CONTENT_DIR', 'ABSPATH') as $constant) {
        if (defined($constant)) {
            $lookup = wp_normalize_path((string) constant($constant)); $root = untrailingslashit($lookup);
            $roots[] = $root; $root_lookups[$root] = (string) constant($constant);
        }
    }
    if (function_exists('ultracache_uploads_base_info')) {
        $uploads = ultracache_uploads_base_info();
        if (!empty($uploads['basedir'])) {
            $lookup = wp_normalize_path($uploads['basedir']); $root = untrailingslashit($lookup); $roots[] = $root;
            if (!isset($root_lookups[$root])) { $root_lookups[$root] = $lookup; }
        }
    }
    usort($roots, static function($a, $b) { return strlen($b) <=> strlen($a); });
    foreach (array_unique($roots) as $root) {
        if ('' === $root || ($normalized !== $root && !str_starts_with($normalized, $root . '/'))) { continue; }
        // ABSPATH's trailing slash is part of Core's FTP_BASE exact match.
        $remote = $filesystem->find_folder($root_lookups[$root]);
        if (!is_string($remote) || '' === $remote) { continue; }
        $resolved = untrailingslashit(wp_normalize_path($remote)) . substr($normalized, strlen($root));
        $known[$directory] = dirname($resolved);
        $provider_paths[$filesystem] = $known;
        return $resolved;
    }
    $remote = $filesystem->find_folder($directory);
    if (is_string($remote) && '' !== $remote) {
        $known[$directory] = untrailingslashit(wp_normalize_path($remote));
        $provider_paths[$filesystem] = $known;
        return trailingslashit($remote) . basename($normalized);
    }
    // An existing private directory can be visible to the provider even when
    // its host-side parent has no remote counterpart. Resolve that actual
    // directory as a resource instead of treating every target as a file.
    $remote = $filesystem->find_folder($normalized);
    if (is_string($remote) && '' !== $remote && $filesystem->is_dir($remote)) {
        $resolved = wp_normalize_path($remote);
        $known[untrailingslashit($normalized)] = untrailingslashit($resolved);
        $provider_paths[$filesystem] = $known;
        return $resolved;
    }
    // Let the actual provider operation report its outcome. A failed path
    // lookup must not create a new blanket refusal or a cached negative result.
    return $path;
}
