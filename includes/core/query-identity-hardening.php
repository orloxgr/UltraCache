<?php
/**
 * Query-identity hardening for public page-cache requests and the generated
 * advanced-cache drop-in.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Apply the canonical query-identity v2 contract to the generated early
 * advanced-cache drop-in.
 *
 * The drop-in runs before WordPress/core helpers are available, so it keeps a
 * deliberately self-contained mirror. Generation is fail-closed: if an exact
 * expected source marker cannot be found, return an empty result rather than
 * publishing an old query-identity contract.
 *
 * @param string $dropin Advanced-cache template source.
 * @return string
 */
function ultracache_harden_advanced_cache_query_identity_template($dropin)
{
    // Source line endings do not change the query-identity contract. The
    // template and the PHP heredoc source can originate from different tools.
    $dropin = str_replace("\r\n", "\n", (string) $dropin);
    if ('' === $dropin) {
        return '';
    }

    $replacements = array();

    $replacements[<<<'OLD'
        'ultracache-query-cache-policy-v1',
OLD
    ] = <<<'NEW'
        'ultracache-query-cache-policy-v2',
NEW;

    $replacements[<<<'OLD'
        'version' => 1,
        'enabled' => $enabled,
        'configured_allowlist' => $configured_allowlist,
OLD
    ] = <<<'NEW'
        'version' => 2,
        'enabled' => $enabled,
        'configured_allowlist' => $configured_allowlist,
NEW;

    $replacements[<<<'OLD'
        'canonical_structured_value_order' => true,
        'rfc3986_encoding' => true,
OLD
    ] = <<<'NEW'
        'canonical_structured_value_order' => true,
        'preserve_numeric_list_order' => true,
        'rfc3986_encoding' => true,
NEW;

    $replacements[<<<'OLD'
        'canonical_structured_value_order' => false,
        'rfc3986_encoding' => false,
OLD
    ] = <<<'NEW'
        'canonical_structured_value_order' => false,
        'preserve_numeric_list_order' => false,
        'rfc3986_encoding' => false,
NEW;

    $replacements[<<<'OLD'
        'canonical_structured_value_order',
        'rfc3986_encoding',
OLD
    ] = <<<'NEW'
        'canonical_structured_value_order',
        'preserve_numeric_list_order',
        'rfc3986_encoding',
NEW;

    $replacements[<<<'OLD'
        'ultracache-litespeed-query-key-proof-v2',
OLD
    ] = <<<'NEW'
        'ultracache-litespeed-query-key-proof-v3',
NEW;

    $replacements[<<<'OLD'
        'version' => 2,
        'status' => $status,
        'verified' => false,
OLD
    ] = <<<'NEW'
        'version' => 3,
        'status' => $status,
        'verified' => false,
NEW;

    $replacements[<<<'OLD'
    if (array_keys($value) === range(0, count($value) - 1)) {
        usort($value, static function ($a, $b) {
            return strcmp((string) json_encode($a), (string) json_encode($b));
        });
        return $value;
    }
OLD
    ] = <<<'NEW'
    if (array_keys($value) === range(0, count($value) - 1)) {
        return array_values($value);
    }
NEW;

    foreach ($replacements as $search => $replacement) {
        $search = str_replace("\r\n", "\n", $search);
        $replacement = str_replace("\r\n", "\n", $replacement);
        if (1 !== substr_count($dropin, $search)) {
            return '';
        }
        $dropin = str_replace($search, $replacement, $dropin);
    }

    return $dropin;
}
