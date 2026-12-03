<?php
/** Reviewed cookie policies shared by PHP and generated VCL. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/cookie-policy-rules.php';

/** Load generated, OPcacheable data; there is no per-request JSON or network scan. */
function ultracache_cookie_policy_catalogue()
{
    static $catalogue;
    if (null === $catalogue) {
        $catalogue = require dirname(__DIR__, 2) . '/resources/cookie-policies/catalogue.php';
    }
    return $catalogue;
}

/** Cookie names are case-sensitive tokens. Matching is not a delivery authorization. */
function ultracache_cookie_policy_for_name($name)
{
    foreach (ultracache_cookie_policy_catalogue()['policies'] as $policy) {
        $match = $policy['match'];
        if ($name === $match['value'] || ('prefix' === $match['kind'] && str_starts_with((string) $name, $match['value']))) {
            return $policy;
        }
    }
    return null;
}

/**
 * Recognition-only upstream metadata, for explicit diagnostics. It never
 * supplies cache eligibility, key construction, attributes or issuance rules.
 */
function ultracache_cookie_recognition_for_name($name)
{
    static $database;
    if (null === $database) {
        $database = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/cookie-policies/recognition.json'), true);
    }
    $prefix = null;
    foreach ((array) ($database['records'] ?? array()) as $record) {
        if ($record['name'] === $name) { return $record; }
        if (!empty($record['wildcard'])) {
            $value = rtrim($record['name'], '*');
            if (str_starts_with((string) $name, $value) && (!$prefix || strlen($value) > strlen(rtrim($prefix['name'], '*')))) { $prefix = $record; }
        }
    }
    return $prefix;
}

/** Values, session identifiers and request Cookie headers are never returned. */
function ultracache_describe_cookie_policy($name, $include_recognition = false)
{
    $catalogue = ultracache_cookie_policy_catalogue();
    $policy = ultracache_cookie_policy_for_name($name);
    $description = array('cookieName' => (string) $name, 'catalogueVersion' => $catalogue['version'],
        'policyId' => $policy['id'] ?? '', 'provider' => $policy['provider'] ?? '',
        'registeredHtmlEffect' => $policy['htmlEffect'] ?? 'unknown',
        'registeredCacheKey' => $policy['cacheKey'] ?? 'unchanged',
        'independentDeliverySupported' => !empty($policy['delivery']['supported']) && 'independent' === $policy['delivery']['mode'],
        'deliveryTransports' => $policy['delivery']['transports'] ?? array());
    if ($include_recognition) { $description['recognitionOnly'] = ultracache_cookie_recognition_for_name($name); }
    return $description;
}
