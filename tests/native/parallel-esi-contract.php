<?php
/** Actual PHP control parser with synthetic HTTP replies; not a native pESI proof. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $value)); }
function absint($value) { return abs((int) $value); }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_response_message($response) { return 'Fixture'; }
function ultracache_safe_configured_infrastructure_remote_request($url, $args, $context) {
    if ($context !== 'configured_varnish_contract_request' || $args['method'] !== 'PURGE'
        || $args['headers']['X-UltraCache-Token'] !== 'owned-fixture-token') {
        throw new RuntimeException('Unexpected control transport.');
    }
    return $GLOBALS['parallel_reply'];
}
final class Ultra_Cache_Public_Selection_Registration { public static function scope() { return '/'; } }
require dirname(__DIR__, 2) . '/includes/integrations/varnish/class-varnish-contract-trait.php';
final class ParallelContractHarness {
    use Ultra_Cache_WP_Varnish_Contract_Trait;
    private static function normalize_varnish_metrics_endpoint_label($endpoint) { return 'owned-fixture'; }
    private static function sanitize_varnish_string($value) { return (string) $value; }
    private static function get_varnish_response_header($response, $name) { return $response['headers'][$name] ?? ''; }
    private static function record_varnish_endpoint_result(...$args) {}
    public static function probe($operation = 'capabilities') {
        return self::send_varnish_http_contract_request(array(), 'http://example.test/control', 'example.test',
            1, $operation, '', 'owned-fixture-token');
    }
    public static function clean($value) { return self::sanitize_varnish_parallel_esi_contract($value); }
}
$scenario = $argv[1] ?? '';
if (!in_array($scenario, array('lifecycle', 'rejection'), true)) { throw new RuntimeException('Select lifecycle or rejection.'); }
$prefix = 'x-ultracache-vcl-parallel-esi-';
$base = array('code' => 200, 'headers' => array('x-ultracache-vcl-contract' => '2', 'x-ultracache-vcl-adapter' => 'owned-fixture',
    'x-ultracache-vcl-auth' => 'token', 'x-ultracache-vcl-result' => 'ok', 'x-ultracache-vcl-operation' => 'capabilities'));
$active = $base;
foreach (array('version', 'installed', 'available', 'enabled', 'verified', 'effective') as $field) { $active['headers'][$prefix . $field] = '1'; }
$active['headers'][$prefix . 'fingerprint'] = hash('sha256', 'actual-module-config-fixture');
$active['headers'][$prefix . 'qualification'] = hash('sha256', 'actual-witness-fixture');
$checks = 0;
$expect = static function ($condition, $message) use (&$checks) { if (!$condition) { throw new RuntimeException($message); } ++$checks; };
$probe = static function ($response, $operation = 'capabilities') { $GLOBALS['parallel_reply'] = $response; return ParallelContractHarness::probe($operation); };
if ('lifecycle' === $scenario) {
    $result = $probe($active);
    $expect($result['ok'] && $result['parallelESI']['effective'] === true, 'Authenticated active capability did not survive.');
    $expect($result['parallelESI']['qualification'] === $active['headers'][$prefix . 'qualification'], 'Witness identity was changed.');
    $expect(ParallelContractHarness::clean($result['parallelESI']) === $result['parallelESI'], 'Stored optional shape changed.');
    $off = $active; $off['headers'][$prefix . 'enabled'] = '0'; $off['headers'][$prefix . 'effective'] = '0';
    $expect($probe($off)['parallelESI']['verified'] === true && $probe($off)['parallelESI']['effective'] === false,
        'Disabled module lost qualification or acquired activation.');
    $absent = $base; $absent['headers'][$prefix . 'version'] = '1';
    foreach (array('installed', 'available', 'enabled', 'verified', 'effective') as $field) { $absent['headers'][$prefix . $field] = '0'; }
    $result = $probe($absent);
    $expect($result['ok'] && $result['parallelESI']['installed'] === false && $result['parallelESI']['qualification'] === null,
        'Module removal retained an active capability or broke the base contract.');
    $result = $probe($base);
    $expect($result['ok'] && $result['parallelESI'] === null, 'Legacy serial-only peer was rejected or inherited pESI.');
} else {
    $bad = array();
    foreach (array('version' => '2', 'installed' => '0', 'available' => '0', 'enabled' => '0', 'verified' => '0',
        'effective' => 'true', 'fingerprint' => '', 'qualification' => '') as $field => $value) {
        $reply = $active; $reply['headers'][$prefix . $field] = $value; $bad[] = $reply;
    }
    $reply = $active; unset($reply['headers'][$prefix . 'enabled']); $bad[] = $reply;
    $reply = $active; $reply['headers'][$prefix . 'qualification'] = str_repeat('g', 64); $bad[] = $reply;
    foreach ($bad as $reply) {
        $result = $probe($reply);
        $expect($result['ok'] && null === $result['parallelESI'], 'Invalid optional state disabled serial contract or acquired authority.');
    }
    foreach (array('x-ultracache-vcl-auth' => 'none', 'x-ultracache-vcl-operation' => 'host-ban',
        'x-ultracache-vcl-contract' => '1', 'x-ultracache-vcl-result' => 'failed') as $field => $value) {
        $reply = $active; $reply['headers'][$field] = $value; $result = $probe($reply);
        $expect(!$result['ok'] && null === $result['parallelESI'], 'Unauthenticated/mismatched response acquired optional capability.');
    }
    $reply = $active; $reply['headers']['x-ultracache-vcl-operation'] = 'exact-purge';
    $result = $probe($reply, 'exact-purge');
    $expect($result['ok'] && null === $result['parallelESI'], 'Non-capabilities operation supplied pESI metadata.');
}
echo json_encode(array('passed' => true, 'scenario' => $scenario, 'checks' => $checks,
    'scope' => 'Actual PHP parser with synthetic control replies, not native runtime or panel qualification.')) . "\n";
