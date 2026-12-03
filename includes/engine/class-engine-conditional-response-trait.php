<?php
/**
 * Conditional response validators for UltraCache HTML cache delivery.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Engine_Conditional_Response_Trait
{
    /**
     * Describe the exact selected response bytes, independently of path replacement.
     *
     * A caller which already read/rendered HTML supplies that same snapshot. The
     * standalone path remains available for internal metadata callers.
     *
     * @param string      $file_path       Validated cache payload path.
     * @param string      $encoding_bucket Selected representation encoding.
     * @param string|null $html            Exact response snapshot, or read it once.
     * @return array
     */
    private function get_cached_html_validator_metadata($file_path, $encoding_bucket = 'identity', $html = null, $snapshot = null)
    {
        if (null === $snapshot && null === $html) { $snapshot = ultracache_page_cache_open_snapshot($file_path); }
        if (null === $html && is_array($snapshot)) { $html = ultracache_page_cache_read_snapshot($snapshot); }
        return ultracache_page_cache_validator_metadata($html, $encoding_bucket, is_array($snapshot) ? $snapshot : array());
    }

    /**
     * Send the ETag for a validated cached representation.
     *
     * @param array $metadata Validator metadata.
     * @return void
     */
    private function send_cached_html_validator_headers(array $metadata)
    {
        if (headers_sent()) {
            return;
        }

        if (!empty($metadata['etag'])) {
            header('ETag: ' . (string) $metadata['etag'], true);
            if (!empty($metadata['date'])) { header('Date: ' . gmdate('D, d M Y H:i:s', $metadata['date']) . ' GMT', true); }
            if (!empty($metadata['last_modified'])) { header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $metadata['last_modified']) . ' GMT', true); }
            else { header_remove('Last-Modified'); }
        }
    }

    /**
     * Normalize an entity-tag for weak comparison.
     *
     * @param string $etag Entity-tag value.
     * @return string
     */
    private function normalize_cached_html_etag_for_comparison($etag)
    {
        $etag = trim((string) $etag);
        if (0 === stripos($etag, 'W/')) {
            $etag = trim(substr($etag, 2));
        }

        return $etag;
    }

    /**
     * Whether an If-None-Match value weakly matches the selected validator.
     *
     * @param string $request_value Request header value.
     * @param string $current_etag  Current response ETag.
     * @return bool
     */
    private function cached_html_if_none_match_matches($request_value, $current_etag)
    {
        $request_value = trim((string) $request_value);
        $current_etag = $this->normalize_cached_html_etag_for_comparison($current_etag);
        if ('' === $request_value || '' === $current_etag) {
            return false;
        }

        if ('*' === $request_value) {
            return true;
        }

        foreach (explode(',', $request_value) as $candidate) {
            $candidate = $this->normalize_cached_html_etag_for_comparison($candidate);
            if ('' !== $candidate && hash_equals($current_etag, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this GET/HEAD request may receive a 304 response.
     *
     * ETags take precedence. Publication dates and their captured response Date
     * keep an older response from validating a newer same-second publication.
     *
     * @param array $metadata Validator metadata.
     * @return bool
     */
    private function cached_html_request_is_not_modified(array $metadata)
    {
        $method = strtoupper((string) ultracache_server_value('REQUEST_METHOD'));
        if ('' === $method) {
            $method = 'GET';
        }
        if (!in_array($method, array('GET', 'HEAD'), true)) {
            return false;
        }

        $if_none_match = (string) ultracache_server_value('HTTP_IF_NONE_MATCH');
        if ('' !== trim($if_none_match)) {
            return $this->cached_html_if_none_match_matches($if_none_match, (string) ($metadata['etag'] ?? ''));
        }

        return ultracache_page_cache_if_modified_since_matches((string) ultracache_server_value('HTTP_IF_MODIFIED_SINCE'), $metadata);
    }

    /**
     * Send a bodyless 304 response after normal cache metadata headers are set.
     *
     * @return void
     */
    private function send_cached_html_not_modified_status()
    {
        if (headers_sent()) {
            return;
        }

        if (function_exists('header_remove')) {
            header_remove('Content-Type');
            header_remove('Content-Encoding');
            header_remove('Content-Length');
        }

        status_header(304);
    }
}
