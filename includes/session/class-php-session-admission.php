<?php
/** Combined per-URL evidence. No cookie is globally reclassified as Shared. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_PHP_Session_Admission
{
    /** Called only with the completed private probe, never request headers. */
    public static function prepare(array $probe, string $settings_identity)
    {
        if (empty(Ultra_Cache_WP::get_dashboard_settings()['unusedPhpSessionCacheEnabled'])) {
            return self::rejected('feature-disabled');
        }
        if (!hash_equals(Ultra_Cache_WP::get_frontend_settings_identity(Ultra_Cache_WP::get_dashboard_settings()), $settings_identity)) {
            return self::rejected('settings-changed');
        }
        if (($probe['admission'] ?? '') !== 'unapproved' || ($probe['sourceRequests'] ?? 0) !== 6
            || empty($probe['independentProviderIds']) || count($probe['evidence'] ?? array()) !== 6
            || count(array_unique($probe['evidence'])) !== 6 || !is_array($probe['provider'] ?? null)
            || !is_array($probe['cookieParameters'] ?? null) || !self::hash($probe['bodyHash'] ?? null)
            || !self::hash($probe['comparisonHash']??null)||!is_bool($probe['rawBodiesEqual']??null)
            || (!$probe['rawBodiesEqual']&&empty($probe['publicVariationVerified']))) {
            return self::rejected('independent-evidence-incomplete');
        }
        foreach ($probe['evidence'] as $key) { if (!self::hash($key)) { return self::rejected('independent-evidence-incomplete'); } }
        $sources = $probe['sourceInspection'] ?? null;
        if (!is_array($sources) || count($sources) !== 1) { return self::rejected('start-source-unobserved'); }
        $source = $sources[0];
        if (($source['reason'] ?? null) !== '' || empty($source['attributedStart']) || empty($source['simpleStart'])
            || (empty($source['guardedStart']) && empty($source['standaloneStart']))
            || count($source['startCalls'] ?? array()) !== 1 || !self::hash($source['sourceHash'] ?? null)
            || !self::hash($source['callerHash'] ?? null)) { return self::rejected('start-source-not-simple'); }
        foreach (array('stateAccess','providerCalls','indirectReferences','cookieReferences','dynamicEvaluation',
            'unguardedIdentityCalls','useStatements') as $field) {
            if (!isset($source[$field]) || !is_array($source[$field]) || $source[$field]) { return self::rejected('start-source-uses-session-state'); }
        }
        // Unqualified calls in a namespace can resolve to another implementation.
        // The currently supported evidence is the observed native global caller.
        if (!empty($source['namespacePresent'])) { return self::rejected('start-source-namespace-unobserved'); }
        return array('version'=>1, 'settings_identity'=>$settings_identity, 'provider'=>$probe['provider'],
            'cookie_parameters'=>$probe['cookieParameters'], 'source_hash'=>$source['sourceHash'],
            'caller_hash'=>$source['callerHash'], 'source_body_hash'=>$probe['bodyHash'],
            'comparison_hash'=>$probe['comparisonHash'],'public_variation_kinds'=>$probe['publicVariationKinds'],
            'evidence'=>$probe['evidence']);
    }

    private static function hash($value): bool { return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D',$value) === 1; }
    private static function rejected(string $reason): WP_Error {
        return new WP_Error('php_session_admission_rejected', 'PHP session public admission was rejected: '.$reason.'.', array('reason'=>$reason));
    }
}
