<?php
/** Native provider configuration only; does not start or replace a session. */
if (!defined('ABSPATH')) { exit; }

final class Ultra_Cache_Native_Files_Session_Provider
{
    public static function describe(string $path, string $name): ?array
    {
        $parts = explode(';', $path, 3); $depth = 0; $mode = 0600;
        if (count($parts) > 1) {
            if (!ctype_digit($parts[0])) { return null; }
            $depth = (int) $parts[0];
            if (count($parts) === 3) {
                if (!preg_match('/\A[0-7]{3,4}\z/D', $parts[1])) { return null; }
                $mode = octdec($parts[1]);
            }
            $path = $parts[count($parts) - 1];
        }
        if ($path === '') { $path = sys_get_temp_dir(); }
        clearstatcache(true, $path);
        $root = realpath($path);
        if ($root === false || !is_dir($root)) { return null; }
        return array('root' => $root, 'depth' => $depth, 'fileMode' => $mode, 'name' => $name,
            'serializer' => (string) ini_get('session.serialize_handler'));
    }

    public static function fingerprint(array $provider): array
    {
        $provider['rootHash'] = hash('sha256', $provider['root']);
        unset($provider['root']);
        return $provider;
    }
}
