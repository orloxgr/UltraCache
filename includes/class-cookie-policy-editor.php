<?php
/** Site-owned cookie choices; the same resolver feeds PHP, early and static delivery. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/core/cookie-policy-rules.php';

final class Ultra_Cache_Cookie_Policy_Editor
{
    /** Admin-only review identity, never a scan or plugin inventory on visits. */
    public static function decision_context(array $settings)
    {
        if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
        $installed = get_plugins(); $versions = array();
        $active = array_unique(array_merge((array) get_option('active_plugins', array()),
            array_keys((array) get_site_option('active_sitewide_plugins', array()))));
        sort($active, SORT_STRING);
        foreach ($active as $file) {
            $versions[$file] = array($installed[$file]['Version'] ?? '',
                isset($installed[$file]) && is_file(WP_PLUGIN_DIR . '/' . $file) ? (int) filemtime(WP_PLUGIN_DIR . '/' . $file) : null);
        }
        foreach (get_mu_plugins() as $file => $plugin) {
            $versions['mu:' . $file] = array($plugin['Version'] ?? '',
                is_file(WPMU_PLUGIN_DIR . '/' . $file) ? (int) filemtime(WPMU_PLUGIN_DIR . '/' . $file) : null);
        }
        $theme = wp_get_theme();
        $parent = $theme->parent();
        $keys = array('fragmentDeliveryDefault', 'fragmentDeliveryModes', 'fragmentScopes', 'fragmentLifetime',
            'fragmentLifetimes', 'fragmentCacheEnabled', 'javascriptStrategy', 'deferJsExcludeList', 'deferJsForceList',
            'delayedLocalJsAutoStart', 'delayedJsAutostartAfterLoadEnabled', 'delayedJsAutostartMousemoveEnabled',
            'delayedJsAutostartClickEnabled', 'delayedJsAutostartTouchPointerEnabled', 'delayedJsAutostartKeyboardEnabled',
            'independentCookieDeliveryEnabled');
        return hash('sha256', serialize(array('scanner-decisions-v1', ULTRACACHE_VERSION, $GLOBALS['wp_version'] ?? '',
            $versions, $theme->get_stylesheet(), $theme->get('Version'), $parent ? $parent->get('Version') : null,
            array_intersect_key($settings, array_fill_keys($keys, true)),
            ultracache_cookie_policy_runtime_rules($settings['cookiePolicyPanelState']))));
    }
    private static function key(array $match)
    {
        return $match['kind'] . ':' . $match['value'];
    }

    /** A prefix row describes its entire match, not just the unsuffixed name. */
    private static function index(array $rules)
    {
        $index = array('matches' => array(), 'prefixes' => array());
        foreach ($rules as $rule) {
            $index['matches'][self::key($rule['match'])] = $rule;
            if ('prefix' === $rule['match']['kind']) { $index['prefixes'][] = $rule; }
        }
        return $index;
    }

    private static function covering_rule(array $match, array $index)
    {
        // The shared resolver already removes rules covered by an earlier prefix.
        $key = self::key($match);
        if (isset($index['matches'][$key])) { return $index['matches'][$key]; }
        foreach ($index['prefixes'] as $rule) {
            if (ultracache_cookie_policy_match_covers($rule['match'], $match)) { return $rule; }
        }
        return null;
    }

    public static function model()
    {
        $settings = Ultra_Cache_WP::get_dashboard_settings();
        $decision_context = self::decision_context($settings);
        $state = $settings['cookiePolicyPanelState'];
        $snapshot = ultracache_cookie_policy_runtime_snapshot($state);
        $effective = self::index(ultracache_cookie_policy_runtime_rules($state));
        $inherited = self::index(ultracache_resolve_cookie_policy_rules(array('schemaVersion' => 1,
            'central' => $snapshot['central'], 'site' => ultracache_normalize_cookie_policy_choices(null))));
        $rows = array(); $choices = array();
        $scan = Ultra_Cache_Rest_API::get_instance()->cookie_scan_latest_findings();
        if (is_array($scan)) {
            $scan['reviewRequired'] = !is_string($scan['decisionContext'] ?? null)
                || !hash_equals($decision_context, $scan['decisionContext']);
        }
        $findings = array_column($scan['result']['findings'] ?? array(), null, 'name');
        foreach ($snapshot['site']['rules'] as $rule) {
            $key = self::key($rule['match']); $choices[$key] = $rule;
            $rows[$key] = array('match' => $rule['match'], 'description' => $rule['description']);
        }
        foreach ($settings['cookieDeliveryDecisions'] as $name => $decision) {
            $match = array('kind' => 'exact', 'value' => $name); $key = self::key($match);
            if (!isset($rows[$key])) { $rows[$key] = array('match' => $match, 'description' => ''); }
        }
        // Only observed site names and saved custom selectors are primary rows.
        // Recognition remains guidance rather than a list of unobserved cookies.
        foreach ($findings as $name => $finding) {
            $match = array('kind' => 'exact', 'value' => $name);
            if (!ultracache_cookie_policy_valid_name($name)) { continue; }
            $key = self::key($match);
            $reviewed = ultracache_cookie_policy_for_name($name);
            $recognized = ultracache_cookie_recognition_for_name($name);
            $rows[$key] = array('match' => $match, 'description' => $reviewed['description'] ?? $reviewed['reason'] ?? '',
                'provider' => $reviewed['provider'] ?? $recognized['provider'] ?? '', 'category' => $recognized['category'] ?? '',
                'recognized' => null !== $recognized || null !== $reviewed, 'reviewed' => $reviewed, 'finding' => $finding);
        }
        foreach ($rows as $key => &$row) {
            $active = self::covering_rule($row['match'], $effective);
            $parent = self::covering_rule($row['match'], $inherited);
            $row['key'] = $key;
            $row['action'] = $choices[$key]['action'] ?? $parent['action'] ?? 'shared';
            $row['inheritedAction'] = $parent['action'] ?? 'shared';
            $row['effectiveAction'] = $active['action'] ?? 'shared';
            $row['source'] = isset($choices[$key]) ? 'site' : ($parent ? 'inherited' : (!empty($row['recognized']) ? 'recognition' : 'unknown'));
            $row['effectiveSource'] = $active['scope'] ?? 'public-default';
            $row['effectiveRule'] = $active ? array('match' => $active['match'], 'source' => $active['scope'] ?? '') : null;
            $row['override'] = isset($choices[$key]);
        }
        unset($row);
        usort($rows, static fn($a, $b) => strcasecmp($a['match']['value'], $b['match']['value']) ?: strcmp($a['key'], $b['key']));
        return array('scan' => $scan, 'revision' => hash('sha256', serialize($state)), 'rows' => array_values($rows),
            'deliveryChoices' => $settings['cookieDeliveryDecisions'],
            'deliveryRevision' => hash('sha256', serialize($settings['cookieDeliveryDecisions'])),
            'decisionContext' => $decision_context,
            'choices' => $snapshot['site'], 'runtime' => Ultra_Cache_Cookie_Policy_Control::runtime_status(),
            'inheritedSource' => ultracache_cookie_policy_is_managed($state) ? 'Imported defaults' : 'Bundled defaults');
    }

    public static function read()
    {
        $response = new WP_REST_Response(array('success' => true, 'policy' => self::model()), 200);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public static function save(WP_REST_Request $request)
    {
        try {
            $choices = ultracache_normalize_cookie_policy_choices($request->get_param('choices'));
            $delivery = $request->get_param('deliveryChoices');
            if (null !== $delivery) {
                $delivery = is_object($delivery) ? (array) $delivery : $delivery;
                if (!is_array($delivery) || count($delivery) !== count(Ultra_Cache_WP::sanitize_cookie_delivery_decisions($delivery))) {
                    throw new InvalidArgumentException('Choose valid literal cookie initialization decisions.');
                }
                $delivery = Ultra_Cache_WP::sanitize_cookie_delivery_decisions($delivery);
            }
            $result = Ultra_Cache_Cookie_Policy_Control::save_site_choices($choices, $request->get_param('revision'),
                $delivery, $request->get_param('deliveryRevision'));
            if (is_wp_error($result)) {
                $status = in_array($result->get_error_code(), array('cookie_policy_concurrent_save', 'cookie_policy_busy'), true) ? 409
                    : ('cookie_policy_action' === $result->get_error_code() ? 400 : 500);
                return new WP_REST_Response(array('success' => false, 'code' => $result->get_error_code(),
                    'message' => $result->get_error_message()), $status);
            }
            return self::read();
        } catch (InvalidArgumentException $error) {
            return new WP_REST_Response(array('success' => false, 'message' => $error->getMessage()), 400);
        } catch (Throwable $error) {
            Ultra_Cache_Error_History::record('cookie_policy', 'editor_save_failed', $error->getMessage(), array('stage' => 'save-site-choices'));
            return new WP_REST_Response(array('success' => false, 'message' => $error->getMessage()), 500);
        }
    }

    public static function clean_history()
    {
        try {
            $response = new WP_REST_Response(array('success' => true,
                'deleted' => Ultra_Cache_HTML_Route_Store::forget_history()), 200);
        } catch (Throwable $error) {
            Ultra_Cache_Error_History::record('cookie_policy', 'history_cleanup_failed', $error->getMessage(), array('stage' => 'clean-history'));
            $response = new WP_REST_Response(array('success' => false, 'message' => $error->getMessage()), 500);
        }
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
