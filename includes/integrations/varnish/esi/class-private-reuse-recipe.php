<?php
/** Canonical metadata for the existing private fragment objects, never a body store or reuse grant. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Varnish_Private_Reuse_Recipe
{
    /** Require every actual manifest descriptor and its complete final renderer inputs. */
    public static function build(array $manifest, array $claims)
    {
        try {
            $required = $manifest['fragments'] ?? null;
            if (!is_array($required) || !$required || count($required) !== count($claims)
                || array_diff(array_keys($required), array_keys($claims))) { throw new RuntimeException('recipe-coverage'); }
            $inputs = array('cookieNames' => array(), 'cookiePrefixes' => array(), 'phpMaxInputVars' => null);
            $fragments = array();
            foreach ($required as $url => $count) {
                $claim = $claims[$url];
                if (!is_array($claim) || !is_string($claim['provider'] ?? null) || !is_array($claim['inputs'] ?? null)
                    || !is_array($claim['cache'] ?? null) || !is_int($claim['cache']['ttl'] ?? null) || $claim['cache']['ttl'] <= 0) {
                    throw new RuntimeException('recipe-final-claim-missing');
                }
                $declaration = ultracache_esi_cookie_input_projection($claim['inputs'], '');
                if (is_wp_error($declaration)) { throw new RuntimeException('recipe-inputs-unqualified'); }
                $actual = $declaration['inputs'];
                if (null !== $inputs['phpMaxInputVars'] && $inputs['phpMaxInputVars'] !== $actual['phpMaxInputVars']) {
                    throw new RuntimeException('recipe-parser-context-changed');
                }
                $inputs['phpMaxInputVars'] = $actual['phpMaxInputVars'];
                foreach (array('cookieNames', 'cookiePrefixes') as $kind) { $inputs[$kind] = array_merge($inputs[$kind], $actual[$kind]); }
                $fragments[] = array('url' => $url, 'provider' => $claim['provider'], 'occurrences' => $count);
            }
            $compiled = self::canonical($inputs, $fragments);
            return is_wp_error($compiled) ? $compiled : $compiled['recipe'];
        } catch (Throwable $error) { return self::error($error); }
    }

    /** Pure wire framing shared with native; actual trusted claims are checked by build(). */
    public static function canonical(array $inputs, array $fragments)
    {
        try {
            $declaration = ultracache_esi_cookie_input_projection($inputs, '');
            if (is_wp_error($declaration) || !array_is_list($fragments) || count($fragments) > 0xffffffff) {
                throw new RuntimeException('recipe-declaration');
            }
            $lp = static fn($bytes) => pack('N', strlen($bytes)) . $bytes;
            $rows = array(); $urls = array(); $total = 0;
            foreach ($fragments as $fragment) {
                if (!is_array($fragment) || count($fragment) !== 3 || array_diff(array_keys($fragment), array('url', 'provider', 'occurrences'))) {
                    throw new RuntimeException('recipe-fragment-schema');
                }
                $url = $fragment['url'] ?? null; $provider = $fragment['provider'] ?? null; $count = $fragment['occurrences'] ?? null;
                if (!is_string($url) || !str_starts_with($url, '/') || str_starts_with($url, '//')
                    || preg_match('/[\x00-\x20\x7F#]/', $url) || str_contains($url, chr(92)) || 1 !== preg_match('//u', $url)
                    || !is_string($provider) || '' === $provider || preg_match('/[\x00-\x1F\x7F]/', $provider)
                    || 1 !== preg_match('//u', $provider) || !is_int($count) || $count < 1 || $total > PHP_INT_MAX - $count
                    || isset($urls[$url])) { throw new RuntimeException('recipe-fragment-value'); }
                $descriptor = hash('sha256', $lp('ultracache-private-descriptor-v1') . $lp($url) . $lp($provider));
                if (isset($rows[$descriptor])) { throw new RuntimeException('recipe-descriptor-duplicate'); }
                $rows[$descriptor] = array('descriptor' => $descriptor, 'url' => $url, 'provider' => $provider, 'occurrences' => $count);
                $urls[$url] = true; $total += $count;
            }
            ksort($rows, SORT_STRING);
            $frame = $lp('ultracache-private-recipe-v1') . $lp($declaration['frame']) . pack('N', count($rows));
            foreach ($rows as $row) {
                $frame .= $lp($row['descriptor']) . $lp($row['url']) . $lp($row['provider']) . pack('J', $row['occurrences']);
            }
            return array('recipe' => array('digest' => hash('sha256', $frame), 'inputs' => $declaration['inputs'], 'fragments' => array_values($rows)),
                'frame' => $frame);
        } catch (Throwable $error) { return self::error($error); }
    }

    private static function error(Throwable $error)
    {
        return new WP_Error('ultracache_private_reuse_recipe', 'The complete private fragment recipe could not be qualified.', array('reason' => $error->getMessage()));
    }
}
