<?php
/**
 * Settings sanitization and validation.
 *
 * @package UltraCache
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_WP_Settings_Validation_Trait
{

    /** HTML inheritance is a policy, not a copied number that becomes stale. */
    public static function sanitize_fragment_lifetime($value)
    {
        return is_numeric($value) ? max(0, min(2147483647, (int) $value)) : 'html';
    }

    /** Resolve the same Fresh TTL setting used by the HTML storage owner. */
    public static function get_fragment_default_lifetime(array $settings)
    {
        $lifetime = self::sanitize_fragment_lifetime($settings['fragmentLifetime'] ?? 'html');
        return 'html' === $lifetime
            ? self::sanitize_bounded_integer_setting($settings['cacheFreshTtlMinutes'] ?? 1440, 1440, 1, 525600) * MINUTE_IN_SECONDS
            : $lifetime;
    }


    /**
     * Sanitize the registered settings option through the canonical settings map.
     *
     * @param mixed $value Submitted option value.
     * @return array<string,mixed>
     */
    public static function sanitize_registered_dashboard_settings($value)
    {
        if (!is_array($value)) {
            add_settings_error(
                ULTRACACHE_SETTINGS_KEY,
                'ultracache_settings_invalid_payload',
                __('UltraCache settings must be submitted as an array. The previously saved settings were kept.', 'ultracache'),
                'error'
            );
            $previous = get_option(ULTRACACHE_SETTINGS_KEY, array());
            return is_array($previous) && !empty($previous) ? $previous : self::get_dashboard_defaults();
        }

        if (
            array_key_exists('sqliteDatabaseSizeMb', $value)
            && !self::validate_sqlite_database_size_mb($value['sqliteDatabaseSizeMb'])
        ) {
            add_settings_error(
                ULTRACACHE_SETTINGS_KEY,
                'ultracache_invalid_sqlite_database_size',
                __('Maximum SQLite database size must be one of the available choices. The default value of 256 MB was used.', 'ultracache'),
                'error'
            );
            $value['sqliteDatabaseSizeMb'] = 256;
        }

        return self::sanitize_dashboard_settings($value, false);
    }



    public static function sanitize_uninstall_cleanup_policy($policy)
    {
        $policy = strtolower(trim((string) $policy));
        $allowed = array(
            'plugin_only',
            'keep_settings',
            'keep_settings_tables',
            'delete_everything',
        );

        return in_array($policy, $allowed, true) ? $policy : 'plugin_only';
    }



    private static function normalize_textarea_setting($value)
    {
        if (is_array($value)) {
            $value = implode("\n", array_map('strval', $value));
        }

        $value = str_replace(array("\r\n", "\r"), "\n", (string) $value);
        $lines = array_filter(array_map('trim', explode("\n", $value)), static function ($line) {
            return '' !== $line;
        });

        return implode("\n", array_values(array_unique($lines)));
    }



    private static function merge_textarea_settings($first, $second)
    {
        $lines = array_merge(self::parse_textarea_setting($first), self::parse_textarea_setting($second));
        return self::normalize_textarea_setting($lines);
    }



    private static function is_generic_root_js_safeguard_line($line)
    {
        return in_array(
            strtolower(trim((string) $line)),
            array('woocommerce', 'wordpress', 'frontend', 'main', 'plugin', 'plugins', 'script', 'scripts', 'data', 'params', 'cart', 'checkout', 'account'),
            true
        );
    }



    private static function js_safeguard_lines_overlap($left, $right)
    {
        $left = strtolower(trim((string) $left));
        $right = strtolower(trim((string) $right));
        if ('' === $left || '' === $right) {
            return false;
        }
        if (self::is_generic_root_js_safeguard_line($left) || self::is_generic_root_js_safeguard_line($right)) {
            return $left === $right;
        }
        return $left === $right || false !== strpos($right, $left) || false !== strpos($left, $right);
    }



    private static function remove_overlapping_js_safeguard_lines($value, $winning_value)
    {
        $lines = self::parse_textarea_setting($value);
        $winning_lines = self::parse_textarea_setting($winning_value);
        if (empty($lines) || empty($winning_lines)) {
            return self::normalize_textarea_setting($lines);
        }

        $kept = array();
        foreach ($lines as $line) {
            $overlaps = false;
            foreach ($winning_lines as $winning_line) {
                if (self::js_safeguard_lines_overlap($line, $winning_line)) {
                    $overlaps = true;
                    break;
                }
            }
            if (!$overlaps) {
                $kept[] = $line;
            }
        }

        return self::normalize_textarea_setting($kept);
    }



    private static function normalize_multiline_setting_with_callback($value, callable $callback)
    {
        $lines = self::parse_textarea_setting($value);
        $normalized = array();

        foreach ($lines as $line) {
            $sanitized = call_user_func($callback, $line);
            if (!is_string($sanitized) || '' === $sanitized) {
                continue;
            }

            $normalized[$sanitized] = $sanitized;
        }

        return implode("\n", array_values($normalized));
    }



    private static function sanitize_setting_key_line($value)
    {
        // These lists contain query names, not JavaScript object property names.
        return is_scalar($value) ? trim((string) $value) : '';
    }



    private static function sanitize_setting_key_list($value)
    {
        return self::normalize_multiline_setting_with_callback($value, array(__CLASS__, 'sanitize_setting_key_line'));
    }



    private static function sanitize_excluded_path_line($value)
    {
        $rule = html_entity_decode(trim((string) $value), ENT_QUOTES, 'UTF-8');
        if ('' === $rule) {
            return '';
        }

        $rule = str_replace('\\', '/', $rule);
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $rule)) {
            return '';
        }

        if (false !== strpos($rule, '?') || false !== strpos($rule, '#')) {
            return '';
        }

        if (preg_match('/[[:cntrl:]\s]/u', $rule)) {
            return '';
        }

        if ('/' !== substr($rule, 0, 1)) {
            return '';
        }

        if ('/' === $rule || '/*' === $rule) {
            return $rule;
        }

        if (false !== strpos($rule, '//')) {
            return '';
        }

        $wildcard = false;
        if (substr($rule, -2) === '/*') {
            $wildcard = true;
            $rule = substr($rule, 0, -2);
        } elseif (false !== strpos($rule, '*')) {
            return '';
        }

        if ('' === $rule || '/' === $rule) {
            return '';
        }

        foreach (explode('/', trim($rule, '/')) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return '';
            }
        }

        if ($wildcard) {
            $rule = rtrim($rule, '/') . '/*';
        }

        return $rule;
    }



    private static function sanitize_excluded_paths_setting($value)
    {
        return self::normalize_multiline_setting_with_callback($value, array(__CLASS__, 'sanitize_excluded_path_line'));
    }



    /** Parse without allowing PHP's out-of-range float-to-int wraparound. */
    private static function parse_non_negative_integer_setting($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : false;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^\+?\d+$/', $value)) {
                $digits = ltrim(ltrim($value, '+'), '0');
                $digits = '' === $digits ? '0' : $digits;
                $maximum = (string) PHP_INT_MAX;
                if (strlen($digits) > strlen($maximum)
                    || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
                    return false;
                }
                return (int) $digits;
            }
            // A JSON string retains decimal digits that a float would round.
            // Normalize an integral decimal/exponent notation before casting.
            if (!preg_match('/^(?<sign>[+-]?)(?:(?<whole>\d+)(?:\.(?<fraction>\d*))?|\.(?<leading_fraction>\d+))(?:[eE](?<exponent>[+-]?\d+))?$/D', $value, $parts)) {
                return false;
            }
            $fraction = isset($parts['leading_fraction']) && '' !== $parts['leading_fraction']
                ? $parts['leading_fraction'] : ($parts['fraction'] ?? '');
            $digits = ltrim(($parts['whole'] ?? '') . $fraction, '0');
            if ('' === $digits) {
                return 0;
            }
            if ('-' === $parts['sign']) {
                return false;
            }
            $digit_count = strlen($digits);
            $fraction_count = strlen($fraction);
            $native_digits = strlen((string) PHP_INT_MAX);
            $bound = max($digit_count, $fraction_count);
            $bound = $bound > PHP_INT_MAX - $native_digits ? PHP_INT_MAX : $bound + $native_digits;
            $exponent_text = $parts['exponent'] ?? '0';
            $exponent_digits = ltrim(ltrim($exponent_text, '+-'), '0');
            $exponent_digits = '' === $exponent_digits ? '0' : $exponent_digits;
            $bound_text = (string) $bound;
            // Beyond this value-derived bound, a nonzero quantity necessarily
            // overflows the native integer or has a nonzero fractional part.
            if (strlen($exponent_digits) > strlen($bound_text)
                || (strlen($exponent_digits) === strlen($bound_text) && strcmp($exponent_digits, $bound_text) > 0)) {
                return false;
            }
            $exponent = (int) $exponent_digits;
            $remove = 0;
            if (0 === strpos($exponent_text, '-')) {
                if ($exponent > $digit_count || $fraction_count > $digit_count - $exponent) {
                    return false;
                }
                $remove = $exponent + $fraction_count;
            } elseif ($exponent >= $fraction_count) {
                $append = $exponent - $fraction_count;
                if ($digit_count > $native_digits || $append > $native_digits - $digit_count) {
                    return false;
                }
                $digits .= str_repeat('0', $append);
            } else {
                $remove = $fraction_count - $exponent;
            }
            if ($remove > 0) {
                if ($remove >= $digit_count || strspn($digits, '0', $digit_count - $remove) !== $remove) {
                    return false;
                }
                $digits = substr($digits, 0, $digit_count - $remove);
            }
            return self::parse_non_negative_integer_setting($digits);
        }
        if (is_float($value) && is_finite($value) && $value >= 0 && floor($value) === $value
            && $value < -1.0 * PHP_INT_MIN) {
            return (int) $value;
        }
        return false;
    }

    /** Validate only a selected CSS setting, before its original write. */
    public static function validate_css_bundle_cleanup_setting($value, $field)
    {
        $parsed = self::parse_non_negative_integer_setting($value);
        if (false === $parsed) {
            return new WP_Error('ultracache_invalid_css_cleanup_integer',
                sprintf(self::maybe_translate('%s must be a non-negative whole number representable by this server. The previous settings were preserved.'), $field));
        }
        if ('cssBundleCleanupGraceHours' === $field
            && $parsed > intdiv(PHP_INT_MAX - time(), HOUR_IN_SECONDS)) {
            return new WP_Error('ultracache_css_cleanup_timestamp_out_of_range',
                self::maybe_translate('CSS bundle cleanup grace hours cannot be stored as a retirement timestamp on this server. The previous settings were preserved.'));
        }
        return true;
    }

    /** Normalize selected quantities; re-sending an unchanged legacy value is no new choice. */
    public static function normalize_css_bundle_cleanup_patch(array $patch, array $previous)
    {
        $enabling_custom = 'custom' === ($patch['cssBundleCleanupGraceMode'] ?? $previous['cssBundleCleanupGraceMode'] ?? 'automatic')
            && 'custom' !== ($previous['cssBundleCleanupGraceMode'] ?? 'automatic');
        if ($enabling_custom && !array_key_exists('cssBundleCleanupGraceHours', $patch)) {
            $patch['cssBundleCleanupGraceHours'] = $previous['cssBundleCleanupGraceHours'] ?? 48;
        }
        foreach (array('cssBundleCleanupGraceHours', 'cssBundleCleanupDeleteLimit') as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $value = $patch[$field];
            $old = $previous[$field] ?? null;
            // JSON numbers return through JavaScript as doubles, including old
            // PHP integers beyond the exact integer precision of a double.
            $unchanged = $value === $old
                || (is_float($value) && is_int($old) && $value === (float) $old)
                || (is_string($value) && is_int($old) && self::parse_non_negative_integer_setting($value) === $old);
            if ($unchanged && !($enabling_custom && 'cssBundleCleanupGraceHours' === $field)) {
                $patch[$field] = $old;
                continue;
            }
            $value = $unchanged ? $old : $value;
            $validation = self::validate_css_bundle_cleanup_setting($value, $field);
            if (is_wp_error($validation)) {
                return $validation;
            }
            $patch[$field] = self::parse_non_negative_integer_setting($value);
        }
        return $patch;
    }

    /** Normalize a selected background-operation rate without wrapping its integer. */
    public static function normalize_varnish_invalidation_rate_patch(array $patch, array $previous)
    {
        $field = 'varnishInvalidationsPerMinute';
        if (!array_key_exists($field, $patch)) {
            return $patch;
        }
        $value = $patch[$field];
        $old = $previous[$field] ?? null;
        if ($value === $old || (is_float($value) && is_int($old) && $value === (float) $old)) {
            $patch[$field] = $old;
            return $patch;
        }
        $parsed = self::parse_non_negative_integer_setting($value);
        if (false === $parsed) {
            return new WP_Error('ultracache_invalid_varnish_invalidation_rate',
                self::maybe_translate('Varnish invalidations per minute must be a non-negative whole number representable by this server. The previous settings were preserved.'));
        }
        $patch[$field] = $parsed;
        return $patch;
    }

    /** Preserve positive legacy overflow as unwritable, never as immediate expiry. */
    private static function sanitize_non_negative_integer_setting($value, $default)
    {
        $parsed = self::parse_non_negative_integer_setting($value);
        if (false !== $parsed) {
            return $parsed;
        }
        return is_numeric($value) && (float) $value >= -1.0 * PHP_INT_MIN
            ? PHP_INT_MAX : (int) $default;
    }

    private static function css_bundle_cleanup_hours_to_seconds($hours)
    {
        $hours = self::sanitize_non_negative_integer_setting($hours, 48);
        return $hours > intdiv(PHP_INT_MAX, HOUR_IN_SECONDS)
            ? PHP_INT_MAX : $hours * HOUR_IN_SECONDS;
    }

    private static function sanitize_positive_integer_setting($value, $default, $min = 1)
    {
        $default = max((int) $min, (int) $default);
        $min = max(0, (int) $min);

        if (is_string($value)) {
            $value = trim($value);
            if ('' === $value || !preg_match('/^\d+$/', $value)) {
                return $default;
            }
            $value = (int) $value;
        } elseif (is_int($value)) {
            $value = (int) $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        } else {
            return $default;
        }

        return max($min, $value);
    }



    private static function sanitize_bounded_integer_setting($value, $default, $min, $max)
    {
        $default = (int) $default;
        $min = (int) $min;
        $max = (int) $max;

        if ($min > $max) {
            $swap = $min;
            $min = $max;
            $max = $swap;
        }

        if ($default < $min || $default > $max) {
            $default = max($min, min($max, $default));
        }

        if (is_string($value)) {
            $value = trim($value);
            if ('' === $value || !preg_match('/^\d+$/', $value)) {
                return $default;
            }
            $value = (int) $value;
        } elseif (is_int($value)) {
            $value = (int) $value;
        } else {
            return $default;
        }

        if ($value < $min || $value > $max) {
            return $default;
        }

        return $value;
    }



    private static function sanitize_bounded_number_setting($value, $default, $min, $max)
    {
        $default = (float) $default;
        $min = (float) $min;
        $max = (float) $max;

        if ($min > $max) {
            $swap = $min;
            $min = $max;
            $max = $swap;
        }

        if ($default < $min || $default > $max) {
            $default = max($min, min($max, $default));
        }

        if (is_string($value)) {
            $value = trim($value);
            if ('' === $value || !preg_match('/^\d+(?:\.\d+)?$/', $value)) {
                return $default;
            }
            $value = (float) $value;
        } elseif (is_int($value) || is_float($value)) {
            $value = (float) $value;
        } else {
            return $default;
        }

        if ($value < $min || $value > $max) {
            return $default;
        }

        return (float) rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');
    }



    private static function parse_textarea_setting($value)
    {
        $normalized = self::normalize_textarea_setting($value);
        if ('' === $normalized) {
            return array();
        }

        return explode("\n", $normalized);
    }



    private static function manual_lcp_selector_line_is_image($line)
    {
        $line = trim((string) $line);
        if ('' === $line) {
            return false;
        }

        if (preg_match('/^image\s+\S+/i', $line)) {
            return true;
        }

        if (preg_match('#^(?:https?:)?//#i', $line) || preg_match('#^/#', $line)) {
            return true;
        }

        return (bool) preg_match('/\.(?:avif|webp|png|jpe?g|gif|svg)(?:[?#].*)?$/i', $line);
    }



    private static function normalize_manual_lcp_image_entry($line)
    {
        $line = trim((string) $line);
        if (preg_match('/^image\s+(.+)$/i', $line, $matches)) {
            $line = trim((string) $matches[1]);
        }

        return $line;
    }



    private static function split_manual_lcp_selector_setting($value)
    {
        $lines = self::parse_textarea_setting($value);
        $selectors = array();
        $images = array();

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ('' === $line) {
                continue;
            }

            if (self::manual_lcp_selector_line_is_image($line)) {
                $image = self::normalize_manual_lcp_image_entry($line);
                if ('' !== $image) {
                    $images[$image] = $image;
                }
                continue;
            }

            $selectors[$line] = $line;
        }

        return array(
            'selectors' => array_values($selectors),
            'images'    => array_values($images),
        );
    }




    private static function sanitize_object_cache_backend($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('redis', 'apcu', 'sqlite', 'disk'), true) ? $value : 'redis';
    }



    private static function sanitize_object_cache_fallback_backend($value)
    {
        $value = strtolower(trim((string) $value));
        if ('none' === $value || 'runtime' === $value || '' === $value) {
            return 'none';
        }
        return in_array($value, array('apcu', 'sqlite', 'disk'), true) ? $value : 'apcu';
    }



    private static function validate_sqlite_database_size_mb($value)
    {
        return true === rest_validate_value_from_schema($value,
            array('type' => 'integer', 'enum' => array(32, 64, 128, 256, 512, 1024, 2048)), 'sqliteDatabaseSizeMb');
    }



    private static function sanitize_sqlite_database_size_mb($value, $default = 256)
    {
        $default = self::validate_sqlite_database_size_mb($default) ? absint($default) : 256;
        return self::validate_sqlite_database_size_mb($value) ? absint($value) : $default;
    }



    private static function sanitize_homepage_css_bundle_mode($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('safe', 'aggressive', 'full'), true) ? $value : 'safe';
    }



    private static function sanitize_css_bundle_scope($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('homepage', 'shared', 'per-page'), true) ? $value : 'homepage';
    }



    private static function sanitize_redis_host($value)
    {
        $value = trim((string) $value);
        if ('' === $value) {
            return '127.0.0.1';
        }

        $value = preg_replace('/[\r\n\t\0\x0B]+/', '', $value);
        $value = trim((string) $value);
        if ('' === $value) {
            return '127.0.0.1';
        }

        if (strlen($value) > 255) {
            $value = substr($value, 0, 255);
        }

        return $value;
    }



    private static function sanitize_redis_timeout_ms($value)
    {
        if (is_string($value)) {
            $value = trim($value);
            return preg_match('/^-?\d+$/D', $value) ? (int) $value : 200;
        }
        return is_int($value) ? $value : 200;
    }

    private static function sanitize_redis_database($value)
    {
        if (is_string($value)) {
            $value = trim($value);
            return preg_match('/^-?\d+$/D', $value) ? (int) $value : 0;
        }
        return is_int($value) ? $value : 0;
    }



    private static function sanitize_redis_prefix($value)
    {
        $value = (string) $value;
        return '' === $value || ':' === substr($value, -1) ? $value : $value . ':';
    }



    private static function sanitize_varnish_mode($value)
    {
        return ('admin' === strtolower(trim((string) $value))) ? 'admin' : 'http';
    }



    private static function sanitize_varnish_invalidation_strategy($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('auto', 'ban', 'purge', 'soft'), true) ? $value : 'ban';
    }

    private static function sanitize_varnish_flush_scope($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('auto', 'html', 'host'), true) ? $value : 'auto';
    }



    private static function normalize_varnish_compare_host($host)
    {
        $host = strtolower(trim((string) $host));
        $host = trim($host, "[] \t\n\r\0\x0B.");
        if (0 === strpos($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host;
    }



    private static function validate_varnish_http_endpoint($terminal)
    {
        $terminal = trim((string) $terminal);
        if ('' === $terminal) {
            return array('valid' => false, 'message' => self::maybe_translate('Empty Varnish HTTP endpoint. Use host:port or an explicit http(s) URL, for example 127.0.0.1:82 or https://varnish.example.com:443.'));
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*)://#i', $terminal, $matches)) {
            $explicit_scheme = strtolower((string) $matches[1]);
            if (!in_array($explicit_scheme, array('http', 'https'), true)) {
                return array('valid' => false, 'message' => self::maybe_translate('Varnish HTTP endpoints must use http:// or https://.'));
            }
        }

        list($scheme, $host, $port) = self::parse_varnish_http_terminal($terminal);
        if (!in_array($scheme, array('http', 'https'), true) || '' === self::normalize_varnish_compare_host($host) || $port <= 0) {
            return array('valid' => false, 'message' => self::maybe_translate('Invalid Varnish HTTP endpoint. Use host:port or an explicit http(s) URL.'));
        }
        return array('valid' => true, 'message' => '', 'scheme' => $scheme, 'host' => $host, 'port' => $port);
    }



    private static function validate_varnish_settings(array $settings)
    {
        if (!self::is_varnish_runtime_enabled($settings)) {
            return true;
        }

        $mode = self::sanitize_varnish_mode($settings['varnishCliMode'] ?? 'http');
        if ('http' !== $mode) {
            return true;
        }

        $diagnostics = self::get_varnish_endpoint_diagnostics($settings['varnishCliServers'] ?? '', $mode);
        if (!empty($diagnostics['unsafe'])) {
            $message = !empty($diagnostics['messages'][0]) ? (string) $diagnostics['messages'][0] : self::maybe_translate('Unsafe Varnish HTTP endpoint blocked.');
            return new WP_Error('ultracache_unsafe_varnish_http_endpoint', $message);
        }

        return true;
    }



    private static function sanitize_varnish_servers_string($value, $mode = 'http')
    {
        $mode = self::sanitize_varnish_mode($mode);

        if (is_array($value)) {
            $value = implode("
", array_map('strval', $value));
        }

        $value = str_replace(array("
", "
", ",", ";", "	"), array("
", "
", "
", "
", "
"), (string) $value);
        $servers = preg_split('/\s+/', $value);
        if (!is_array($servers)) {
            return '';
        }

        $normalized = array();
        foreach ($servers as $server) {
            $server = trim((string) $server);
            if ('' === $server) {
                continue;
            }

            $scheme = '';
            if (preg_match('#^([a-z][a-z0-9+.-]*)://#i', $server, $matches)) {
                $scheme = strtolower((string) $matches[1]);
                $server = substr($server, strlen((string) $matches[0]));
            }

            $server = preg_replace('~[/?#].*$~', '', $server);
            $server = preg_replace('/[^A-Za-z0-9\.\-:\[\]]/', '', $server);
            if ('' === $server) {
                continue;
            }

            if ('http' === $mode && '' !== $scheme) {
                $normalized[] = $scheme . '://' . $server;
            } else {
                $normalized[] = $server;
            }
        }

        if (empty($normalized)) {
            $normalized[] = ('admin' === $mode) ? self::get_default_varnish_admin_endpoint() : self::get_default_varnish_http_endpoint();
        }

        return implode("
", array_values(array_unique($normalized)));
    }




    private static function sanitize_media_output_mode($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('avif', 'webp'), true) ? $value : 'webp';
    }



    private static function sanitize_media_fallback_format($value, $output_mode = 'avif')
    {
        $output_mode = self::sanitize_media_output_mode($output_mode);
        $value = strtolower(trim((string) $value));
        if (in_array($value, array('jpeg/png', 'jpeg_png', 'jpeg-png', 'jpg/png', 'jpg_png', 'jpg-png', 'jpeg', 'jpg', 'png', 'original'), true)) {
            $value = 'original';
        }

        if ('avif' === $output_mode && 'webp' === $value) {
            return 'webp';
        }

        return 'original';
    }



    private static function sanitize_media_quality($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('original', 'high', 'balanced', 'compact', 'smallest', 'smaller', 'minimum'), true) ? $value : 'compact';
    }



    public static function sanitize_javascript_strategy($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('off', 'defer', 'delay'), true) ? $value : 'off';
    }



    private static function sanitize_lcp_frontend_discovery_duration($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('1_hour', '4_hours', '8_hours', '1_day', '3_days', '1_week', 'indefinitely'), true)
            ? $value
            : 'indefinitely';
    }



    private static function sanitize_woocommerce_cart_fragments_delay_timing($value)
    {
        $value = strtolower(trim((string) $value));
        return in_array($value, array('delayed-js', '0.5', '1', '2', '3', '5'), true) ? $value : 'delayed-js';
    }



    private static function normalize_boolean_setting_value($value, $default = false)
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return in_array($value, array(0, 0.0, 1, 1.0), true) ? 1.0 === (float) $value : (bool) $default;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ('' === $normalized) {
                return (bool) $default;
            }

            if (in_array($normalized, array('1', 'true', 'yes', 'on', 'enabled'), true)) {
                return true;
            }

            if (in_array($normalized, array('0', 'false', 'no', 'off', 'disabled'), true)) {
                return false;
            }
        }

        if (null === $value) {
            return (bool) $default;
        }

        return (bool) $default;
    }

    /** Translate explicitly supplied legacy base flags before merging a patch. */
    public static function normalize_javascript_strategy_patch(array $patch, array $current = array())
    {
        if (array_key_exists('javascriptStrategy', $patch)) {
            $strategy = self::sanitize_javascript_strategy($patch['javascriptStrategy']);
        } elseif (array_key_exists('deferJsEnabled', $patch) || array_key_exists('delayAllJsEnabled', $patch)) {
            $strategy = self::sanitize_javascript_strategy($current['javascriptStrategy'] ?? 'off');
            $defer = array_key_exists('deferJsEnabled', $patch) ? self::normalize_boolean_setting_value($patch['deferJsEnabled'], false) : null;
            $delay = array_key_exists('delayAllJsEnabled', $patch) ? self::normalize_boolean_setting_value($patch['delayAllJsEnabled'], false) : null;
            if (true === $delay) { $strategy = 'delay'; }
            elseif (true === $defer) { $strategy = 'defer'; }
            elseif (('delay' === $strategy && false === $delay) || ('defer' === $strategy && false === $defer)) { $strategy = 'off'; }
        } else {
            return $patch;
        }
        $patch['javascriptStrategy'] = $strategy;
        $patch['deferJsEnabled'] = 'defer' === $strategy;
        $patch['delayAllJsEnabled'] = 'delay' === $strategy;
        return $patch;
    }


    /**
     * Keep the two server-level HTML delivery modes mutually exclusive.
     *
     * A patch that explicitly enables native LiteSpeed HTML Cache disables
     * Apache Static HTML Delivery. A patch that enables Apache Static HTML
     * Delivery disables native LiteSpeed HTML Cache. When both are explicitly
     * enabled, native LiteSpeed takes precedence.
     *
     * @param array $settings Settings patch or complete settings payload.
     * @return array
     */
    public static function normalize_page_delivery_mode_patch(array $settings)
    {
        $has_litespeed = array_key_exists('liteSpeedCacheEnabled', $settings);
        $has_apache_static = array_key_exists('apacheStaticHtmlDeliveryEnabled', $settings);
        $litespeed_enabled = $has_litespeed
            && self::normalize_boolean_setting_value($settings['liteSpeedCacheEnabled'], false);
        $apache_static_enabled = $has_apache_static
            && self::normalize_boolean_setting_value($settings['apacheStaticHtmlDeliveryEnabled'], false);

        if ($litespeed_enabled) {
            $settings['liteSpeedCacheEnabled'] = true;
            $settings['apacheStaticHtmlDeliveryEnabled'] = false;
        } elseif ($apache_static_enabled) {
            $settings['apacheStaticHtmlDeliveryEnabled'] = true;
            $settings['liteSpeedCacheEnabled'] = false;
        }

        return $settings;
    }


    private static function sanitize_local_url_textarea_setting($value, $limit = 25)
    {
        $limit = max(1, min(100, absint($limit)));
        $lines = preg_split('/[\r\n,]+/', (string) $value);
        $urls = array();
        $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));

        foreach ((array) $lines as $line) {
            $line = trim((string) $line);
            if ('' === $line) {
                continue;
            }
            if ('/' === substr($line, 0, 1)) {
                $line = home_url($line);
            }
            $line = preg_replace('/#.*$/', '', $line);
            $url = esc_url_raw((string) $line, array('http', 'https'));
            if ('' === $url) {
                continue;
            }

            $trusted = function_exists('ultracache_is_trusted_loopback_url')
                ? ultracache_is_trusted_loopback_url($url)
                : ('' !== $home_host && hash_equals($home_host, strtolower((string) wp_parse_url($url, PHP_URL_HOST))));
            if (!$trusted) {
                continue;
            }

            $urls[$url] = $url;
            if (count($urls) >= $limit) {
                break;
            }
        }

        return implode("\n", array_values($urls));
    }



    /** Literal site decisions; recognition never grants cookie creation. */
    public static function sanitize_cookie_delivery_decisions($value)
    {
        $decisions = array();
        foreach ((array) $value as $name => $raw) {
            $row = is_object($raw) ? (array) $raw : $raw;
            if (!is_string($name) || !ultracache_cookie_policy_valid_name($name) || !is_array($row)
                || count($row) !== 2 || !in_array($row['delivery'] ?? null, array('native', 'server'), true)
                || !is_string($row['reviewedContext'] ?? null)
                || !preg_match('/\A(?:[a-f0-9]{64})?\z/D', $row['reviewedContext'])) { continue; }
            $decisions[$name] = array('delivery' => $row['delivery'], 'reviewedContext' => $row['reviewedContext']);
        }
        ksort($decisions, SORT_STRING); return $decisions;
    }

    public static function sanitize_fragment_delivery_modes($value)
    {
        $modes = array();
        foreach ((array) $value as $id => $mode) {
            if (is_string($id) && '' !== $id && sanitize_key($id) === $id
                && in_array($mode, array('native', 'esi', 'ajax'), true)) { $modes[$id] = $mode; }
        }
        ksort($modes, SORT_STRING);
        return $modes;
    }

    public static function sanitize_fragment_ajax_timing($value)
    {
        $timings = array();
        foreach ((array) $value as $id => $raw) {
            $row = is_object($raw) ? (array) $raw : $raw;
            if (!is_string($id) || '' === $id || sanitize_key($id) !== $id || !is_array($row)
                || count($row) !== 2 || !in_array($row['trigger'] ?? null, array('immediate', 'load', 'viewport'), true)
                || !is_int($row['delayMs'] ?? null) || $row['delayMs'] < 0 || $row['delayMs'] > 2147483647) { continue; }
            $timings[$id] = array('trigger' => $row['trigger'], 'delayMs' => $row['delayMs']);
        }
        ksort($timings, SORT_STRING);
        return $timings;
    }

    public static function sanitize_fragment_policy_map($value, $kind)
    {
        $result = array();
        foreach ((array) $value as $id => $choice) {
            if (!is_string($id) || '' === $id || sanitize_key($id) !== $id) { continue; }
            if ($kind === 'scope' ? in_array($choice, array('public', 'private'), true)
                : (is_int($choice) && $choice >= 0 && $choice <= 2147483647)) { $result[$id] = $choice; }
        }
        ksort($result, SORT_STRING); return $result;
    }

    public static function sanitize_dashboard_settings(array $settings, $validate_support = true)
    {
        $raw_settings = $settings;
        // Upgrade old saved/imported choices once into the canonical controls.
        // Neither the removed toggle nor a second runtime policy is retained.
        if (!array_key_exists('buildCacheOnVisit', $settings)) {
            $settings['buildCacheOnVisit'] = self::normalize_boolean_setting_value($settings['pageCacheEnabled'] ?? false, false);
        }
        if (!array_key_exists('warmAfterSave', $settings)) {
            $settings['warmAfterSave'] = self::normalize_boolean_setting_value($settings['preRenderOnSave'] ?? false, false) ? 'related' : 'off';
        }
        unset($settings['preRenderOnSave']);
        $settings = self::normalize_javascript_strategy_patch($settings);

        $defaults = self::get_dashboard_defaults();
        $settings['cookieDeliveryDecisions'] = self::sanitize_cookie_delivery_decisions($settings['cookieDeliveryDecisions'] ?? array());
        $modes = (array) ($settings['fragmentDeliveryModes'] ?? array());
        if (!array_key_exists('woocommerce-mini-cart', $modes) && !empty($settings['woocommerceAsyncCartEnabled'])) {
            $modes['woocommerce-mini-cart'] = 'ajax';
        }
        unset($settings['woocommerceAsyncCartEnabled']);
        $settings['fragmentDeliveryModes'] = self::sanitize_fragment_delivery_modes($modes);
        $settings['fragmentAjaxTiming'] = self::sanitize_fragment_ajax_timing($settings['fragmentAjaxTiming'] ?? array());
        $settings['fragmentScopes'] = self::sanitize_fragment_policy_map($settings['fragmentScopes'] ?? array(), 'scope');
        $settings['fragmentLifetimes'] = self::sanitize_fragment_policy_map($settings['fragmentLifetimes'] ?? array(), 'lifetime');
        $settings['fragmentDeliveryDefault'] = in_array($settings['fragmentDeliveryDefault'] ?? null, array('native', 'esi', 'ajax'), true)
            ? $settings['fragmentDeliveryDefault'] : null;
        $settings['fragmentLifetime'] = self::sanitize_fragment_lifetime($settings['fragmentLifetime'] ?? 'html');
        $settings = wp_parse_args($settings, $defaults);
        $settings['dashboardMessagesRetention'] = ultracache_dashboard_messages_retention($settings);
        $settings['warmAfterSave'] = in_array($settings['warmAfterSave'], array('off', 'saved', 'related'), true)
            ? $settings['warmAfterSave'] : 'off';

        // Canonicalize every boolean dashboard setting before any runtime
        // mapping or !empty() checks. This prevents imported/CLI/direct
        // option values such as "false", "0", "off", or null from
        // being treated as enabled.
        foreach ($defaults as $setting_key => $default_value) {
            if (is_bool($default_value)) {
                $settings[$setting_key] = self::normalize_boolean_setting_value(
                    $settings[$setting_key] ?? $default_value,
                    $default_value
                );
            }
        }

        // Native LiteSpeed page caching and Apache Static HTML Delivery are
        // alternative server-level HTML delivery modes. Runtime consumers,
        // imports, profiles, and legacy saved options must never see both on.
        $settings = self::normalize_page_delivery_mode_patch($settings);
        // Broad icon-font auto-detection is no longer a hidden runtime rule.
        // The scanner can append discovered patterns to the visible font list.
        $settings['delayIconFontsAutoDetectEnabled'] = false;
        $session_generation = $settings['unusedPhpSessionPolicyGeneration'];
        $settings['unusedPhpSessionPolicyGeneration'] = is_string($session_generation)
            && preg_match('/\A[a-f0-9]{64}\z/D',$session_generation) ? $session_generation : '';

        // JavaScript Strategy is the canonical UI model for the two base
        // engine booleans. The other local/third-party/LCP delay controls
        // remain independent and are intentionally not changed here.
        $settings['javascriptStrategy'] = self::sanitize_javascript_strategy($settings['javascriptStrategy'] ?? $defaults['javascriptStrategy']);
        $settings['deferJsEnabled'] = ('defer' === $settings['javascriptStrategy']);
        $settings['delayAllJsEnabled'] = ('delay' === $settings['javascriptStrategy']);

        $settings['cronWarmPagesPerMinute']    = self::sanitize_positive_integer_setting($settings['cronWarmPagesPerMinute'], $defaults['cronWarmPagesPerMinute'], 0);
        $settings['warmMenuLocation']          = sanitize_key((string) $settings['warmMenuLocation']);
        $settings['warmMenuDepth']             = in_array((string) $settings['warmMenuDepth'], array('1', '2', '3', 'all'), true) ? (string) $settings['warmMenuDepth'] : '';
        $warm_full_site_sources = preg_split('/[\r\n,]+/', (string) $settings['warmFullSiteSources']);
        $warm_full_site_allowed = self::get_full_site_warm_source_order_keys();
        $warm_full_site_requested = array();
        foreach ((array) $warm_full_site_sources as $warm_full_site_source) {
            $warm_full_site_source = sanitize_key((string) $warm_full_site_source);
            if ('' !== $warm_full_site_source && in_array($warm_full_site_source, $warm_full_site_allowed, true)) {
                $warm_full_site_requested[$warm_full_site_source] = true;
            }
        }
        $warm_full_site_clean = array();
        foreach ($warm_full_site_allowed as $warm_full_site_source) {
            if (isset($warm_full_site_requested[$warm_full_site_source])) {
                $warm_full_site_clean[$warm_full_site_source] = true;
            }
        }
        $settings['warmFullSiteSources']       = implode(',', array_keys($warm_full_site_clean));
        $settings['scheduledWarmLimit']        = self::sanitize_positive_integer_setting($settings['scheduledWarmLimit'], $defaults['scheduledWarmLimit'], 1);
        $settings['varnishCliTimeoutSeconds']  = max(1, min(15, absint($settings['varnishCliTimeoutSeconds'])));
        $settings['cacheFreshTtlMinutes']      = self::sanitize_bounded_integer_setting($settings['cacheFreshTtlMinutes'], $defaults['cacheFreshTtlMinutes'], 1, 525600);
        $settings['cssBundleCleanupGraceMode'] = in_array((string) ($settings['cssBundleCleanupGraceMode'] ?? 'automatic'), array('automatic', 'custom'), true)
            ? (string) ($settings['cssBundleCleanupGraceMode'] ?? 'automatic') : 'automatic';
        $settings['cacheMaxStaleMinutes']      = self::sanitize_bounded_integer_setting($settings['cacheMaxStaleMinutes'], $defaults['cacheMaxStaleMinutes'], 1, 525600);
        $settings['cacheExceptionPaths']       = self::sanitize_excluded_paths_setting($settings['cacheExceptionPaths']);
        $settings['cacheExceptionQueryArgs']   = self::sanitize_setting_key_list($settings['cacheExceptionQueryArgs']);
        $settings['cacheQueryStringAllowlist'] = self::sanitize_setting_key_list($settings['cacheQueryStringAllowlist']);
        $settings['cacheQueryCombinationLevel'] = in_array((string) ($settings['cacheQueryCombinationLevel'] ?? $defaults['cacheQueryCombinationLevel']), array('1', '2', '3', '4', 'all'), true)
            ? (string) ($settings['cacheQueryCombinationLevel'] ?? $defaults['cacheQueryCombinationLevel'])
            : (string) $defaults['cacheQueryCombinationLevel'];
        $settings['delayedLocalJsAutoStart'] = in_array((string) ($settings['delayedLocalJsAutoStart'] ?? $defaults['delayedLocalJsAutoStart']), array('interaction', 'custom', 'infinite'), true) ? (string) $settings['delayedLocalJsAutoStart'] : $defaults['delayedLocalJsAutoStart'];
        $settings['delayedLocalJsAutoStartSeconds'] = self::sanitize_bounded_number_setting($settings['delayedLocalJsAutoStartSeconds'] ?? $defaults['delayedLocalJsAutoStartSeconds'], $defaults['delayedLocalJsAutoStartSeconds'], 0.05, 5);
        $settings['delayedJsMinimumReleaseSeconds'] = self::sanitize_bounded_integer_setting($settings['delayedJsMinimumReleaseSeconds'] ?? $defaults['delayedJsMinimumReleaseSeconds'], $defaults['delayedJsMinimumReleaseSeconds'], 0, 4);
        $delayed_js_trigger_keys = array('delayedJsAutostartAfterLoadEnabled', 'delayedJsAutostartMousemoveEnabled', 'delayedJsAutostartClickEnabled', 'delayedJsAutostartTouchPointerEnabled', 'delayedJsAutostartKeyboardEnabled');
        foreach ($delayed_js_trigger_keys as $delayed_js_trigger_key) {
            $settings[$delayed_js_trigger_key] = !empty($settings[$delayed_js_trigger_key]);
        }
        $settings['firstPartyJsParallelExecutionEnabled'] = !empty($settings['firstPartyJsParallelExecutionEnabled']);
        $settings['thirdPartyJsParallelExecutionEnabled'] = !empty($settings['thirdPartyJsParallelExecutionEnabled']);
        $settings['realCookieBannerCompatibilityEnabled'] = !empty($settings['realCookieBannerCompatibilityEnabled']);
        $settings['complianzCompatibilityEnabled'] = !empty($settings['complianzCompatibilityEnabled']);
        $settings['deferJsForceList']         = self::normalize_textarea_setting($settings['deferJsForceList']);
        $settings['deferJsExcludeList']       = self::merge_textarea_settings($settings['deferJsExcludeList'], $settings['delayNonCriticalJsExcludeList']);
        // Existing installs keep their saved visible JS Delay / Defer Exclusions.
        // Fresh installs receive the visible jQuery safety default in the
        // visible textarea; there are still no hidden safe-stage exclusions.
        $settings['deferJsExcludeList'] = self::normalize_textarea_setting($settings['deferJsExcludeList']);
        // Preserve both authored lists. The unified runtime policy gives Native
        // precedence without deleting a Defer rule that may become useful later.
        $settings['delayNonCriticalJsExcludeList'] = '';
        $settings['delaySafeThirdPartyJsPatterns'] = self::normalize_textarea_setting($settings['delaySafeThirdPartyJsPatterns']);
        $settings['delayFunctionalThirdPartyJsPatterns'] = self::normalize_textarea_setting($settings['delayFunctionalThirdPartyJsPatterns']);
        $settings['homepageCssBundleExcludeList'] = self::normalize_textarea_setting($settings['homepageCssBundleExcludeList']);
        $settings['criticalCssViewportWidth'] = self::sanitize_positive_integer_setting($settings['criticalCssViewportWidth'], 1350, 1);
        $settings['criticalCssViewportHeight'] = self::sanitize_positive_integer_setting($settings['criticalCssViewportHeight'], 940);
        foreach (array('cssMinificationExcludeList', 'removeUnusedStaticCssExcludeList', 'criticalCssIncludeSelectors', 'criticalCssKeepBlockingList', 'criticalCssExcludedUrls') as $key) {
            $settings[$key] = self::normalize_textarea_setting($settings[$key]);
        }
        $settings['delayIconFontsList'] = self::normalize_textarea_setting($settings['delayIconFontsList']);
        $settings['delayIconFontsExcludeList'] = self::normalize_textarea_setting($settings['delayIconFontsExcludeList']);
        $settings['homepageCssBundleMode'] = self::sanitize_homepage_css_bundle_mode($settings['homepageCssBundleMode']);
        $settings['cssBundleScope'] = self::sanitize_css_bundle_scope($settings['cssBundleScope'] ?? 'homepage');
        if (!empty($settings['pageAsyncBundleOnEntryEnabled'])) {
            $settings['pageCssBundleOnEntryEnabled'] = false;
        }
        $settings['asyncCssExcludeList']       = self::normalize_textarea_setting($settings['asyncCssExcludeList']);
        $settings['asyncExternalCssExcludeList'] = self::normalize_textarea_setting($settings['asyncExternalCssExcludeList'] ?? '');
        $settings['delayNonCriticalJsExcludeList'] = self::normalize_textarea_setting($settings['delayNonCriticalJsExcludeList']);
        $settings['assetCleanupExcludeList'] = self::normalize_textarea_setting($settings['assetCleanupExcludeList']);
        $settings['lazyLoadThirdPartyIframeExcludeList'] = self::normalize_textarea_setting($settings['lazyLoadThirdPartyIframeExcludeList']);
        $settings['lazyLoadThirdPartyIframePageExcludeList'] = self::normalize_textarea_setting($settings['lazyLoadThirdPartyIframePageExcludeList']);
        $settings['woocommerceCartFragmentsDelayTiming'] = self::sanitize_woocommerce_cart_fragments_delay_timing($settings['woocommerceCartFragmentsDelayTiming'] ?? $defaults['woocommerceCartFragmentsDelayTiming']);
        $settings['lcpFrontendDiscoveryDuration'] = self::sanitize_lcp_frontend_discovery_duration($settings['lcpFrontendDiscoveryDuration'] ?? $defaults['lcpFrontendDiscoveryDuration']);
        $settings['lcpFrontendDiscoveryStartedAt'] = absint($settings['lcpFrontendDiscoveryStartedAt'] ?? 0);
        $settings['lcpFrontendDiscoveryExpiresAt'] = absint($settings['lcpFrontendDiscoveryExpiresAt'] ?? 0);
        if (!empty($settings['woocommerceCartFragmentsSuppressEmptyEnabled'])) {
            $settings['woocommerceCartFragmentsDelayEnabled'] = false;
        }
        $settings['googleFontsAdditionalScanUrls'] = self::normalize_textarea_setting($settings['googleFontsAdditionalScanUrls']);
        $settings['manualLcpHeroSelector'] = self::normalize_textarea_setting($settings['manualLcpHeroSelector']);
        unset($settings['lcpImagePriorityOverride']);
        $settings['criticalResourcePreloadList'] = self::normalize_textarea_setting($settings['criticalResourcePreloadList']);
        $settings['delayJsIncludeList'] = self::normalize_textarea_setting($settings['delayJsIncludeList']);
        $settings['asyncCssIncludeList'] = self::normalize_textarea_setting($settings['asyncCssIncludeList']);
        $settings['mediaUploadConversionEnabled'] = !empty($settings['mediaUploadConversionEnabled']);
        $settings['imageUploadMaxSide'] = self::sanitize_bounded_integer_setting(
            $settings['imageUploadMaxSide'] ?? $defaults['imageUploadMaxSide'],
            $defaults['imageUploadMaxSide'],
            1,
            PHP_INT_MAX
        );
        $settings['mediaIgnoreColorProfilePreservation'] = !empty($settings['mediaIgnoreColorProfilePreservation']);
        $settings['mediaResponsiveImagesEnabled'] = !empty($settings['mediaResponsiveImagesEnabled']);
        $settings['mediaUploadFormat']         = self::sanitize_media_output_mode($settings['mediaUploadFormat'] ?? $defaults['mediaUploadFormat']);
        $raw_media_output_mode = strtolower(trim((string) ($raw_settings['mediaOutputMode'] ?? $settings['mediaOutputMode'] ?? $defaults['mediaOutputMode'])));
        $settings['mediaOutputMode']           = self::sanitize_media_output_mode($settings['mediaOutputMode']);
        if (!array_key_exists('mediaFallbackFormat', $raw_settings) && 'avif' === $raw_media_output_mode) {
            $settings['mediaFallbackFormat'] = 'webp';
        }
        $settings['mediaFallbackFormat']       = self::sanitize_media_fallback_format($settings['mediaFallbackFormat'] ?? $defaults['mediaFallbackFormat'], $settings['mediaOutputMode']);
        $settings['mediaReplacementFormat']    = self::sanitize_media_output_mode($settings['mediaReplacementFormat'] ?? $defaults['mediaReplacementFormat']);
        $settings['mediaQuality']              = self::sanitize_media_quality($settings['mediaQuality'] ?? $defaults['mediaQuality']);
        $settings['objectCacheBackend']        = self::sanitize_object_cache_backend($settings['objectCacheBackend']);
        $settings['flushAllIncludeElementor'] = !empty($settings['flushAllIncludeElementor']);
        $settings['objectCacheFallbackBackend'] = self::sanitize_object_cache_fallback_backend($settings['objectCacheFallbackBackend'] ?? 'apcu');
        $settings['sqliteDatabaseSizeMb']       = self::sanitize_sqlite_database_size_mb($settings['sqliteDatabaseSizeMb'] ?? $defaults['sqliteDatabaseSizeMb'], $defaults['sqliteDatabaseSizeMb']);
        $settings['redisHost']                 = self::sanitize_redis_host($settings['redisHost']);
        $settings['redisPort']                 = self::sanitize_bounded_integer_setting($settings['redisPort'], $defaults['redisPort'], 1, 65535);
        $settings['redisUsername']             = (string) ($settings['redisUsername'] ?? '');
        $settings['redisPassword']             = '';
        $settings['redisDatabase']             = self::sanitize_redis_database($settings['redisDatabase']);
        $settings['redisPrefix']               = self::sanitize_redis_prefix($settings['redisPrefix']);
        $settings['redisUseTls']               = !empty($settings['redisUseTls']);
        $settings['redisPersistent']           = !empty($settings['redisPersistent']);
        $settings['redisConnectTimeoutMs']     = self::sanitize_redis_timeout_ms($settings['redisConnectTimeoutMs'] ?? 200);
        unset($settings['redisReadTimeoutMs']);
        $settings['varnishCliEnabled']          = !empty($settings['varnishCliEnabled']);
        $settings['varnishConnectionConfigured'] = self::is_varnish_connection_configured($settings);
        $settings['varnishCliMode']            = self::sanitize_varnish_mode($settings['varnishCliMode']);
        $settings['varnishCliServers']         = self::sanitize_varnish_servers_string($settings['varnishCliServers'], $settings['varnishCliMode']);
        $settings['varnishCliKey']             = '';
        $settings['varnishCliMethod']          = ('PURGE' === strtoupper(trim((string) $settings['varnishCliMethod']))) ? 'PURGE' : 'BAN';
        if (!array_key_exists('varnishInvalidationStrategy', $raw_settings)) {
            $settings['varnishInvalidationStrategy'] = ('PURGE' === $settings['varnishCliMethod']) ? 'purge' : 'ban';
        } else {
            $settings['varnishInvalidationStrategy'] = self::sanitize_varnish_invalidation_strategy($settings['varnishInvalidationStrategy']);
        }
        $settings['varnishFlushScope']         = self::sanitize_varnish_flush_scope($settings['varnishFlushScope'] ?? $defaults['varnishFlushScope']);

        unset($settings['frontendSafeModeEnabled']);

        if ($validate_support) {
            ultracache_request_profile_checkpoint('sanitize_settings_support_checks_not_mutating_values');
        } else {
            ultracache_request_profile_checkpoint('sanitize_settings_support_checks_skipped_runtime');
        }

        $settings['cronWarmStartAfterCleanup'] = !empty($settings['cronWarmStartAfterCleanup']);
        $settings['cronWarmStartAfterManualPurge'] = !empty($settings['cronWarmStartAfterManualPurge']);
        $settings['warmCssBundlesEnabled'] = !empty($settings['warmCssBundlesEnabled']);
        $settings['alsoWarmTranslationPagesEnabled'] = !empty($settings['alsoWarmTranslationPagesEnabled']);
        $incoming_multilingual_policy = isset($settings['multilingualWarmPolicyV1']) && is_array($settings['multilingualWarmPolicyV1'])
            ? $settings['multilingualWarmPolicyV1']
            : array();
        if (function_exists('ultracache_multilingual_sanitize_warm_policy_store')) {
            // Lifecycle/migration metadata is runtime-owned. A stale dashboard
            // tab may update providerPolicies, but it must never roll back the
            // server's migration marker or known-language lifecycle state.
            $stored_settings = function_exists('get_option') && defined('ULTRACACHE_SETTINGS_KEY')
                ? get_option(ULTRACACHE_SETTINGS_KEY, array())
                : array();
            $stored_settings = is_array($stored_settings) ? $stored_settings : array();
            $stored_multilingual_policy = ultracache_multilingual_sanitize_warm_policy_store(
                $stored_settings['multilingualWarmPolicyV1'] ?? array()
            );
            $incoming_multilingual_policy['schemaVersion'] = 2;
            $incoming_multilingual_policy['migrationVersion'] = (int) ($stored_multilingual_policy['migrationVersion'] ?? 0);
            $incoming_multilingual_policy['providerStates'] = (array) ($stored_multilingual_policy['providerStates'] ?? array());
            $settings['multilingualWarmPolicyV1'] = ultracache_multilingual_sanitize_warm_policy_store($incoming_multilingual_policy);
        } else {
            $settings['multilingualWarmPolicyV1'] = array('schemaVersion' => 2, 'migrationVersion' => 0, 'providerPolicies' => array(), 'providerStates' => array());
        }
        $settings['uninstallCleanupPolicy'] = self::sanitize_uninstall_cleanup_policy($settings['uninstallCleanupPolicy'] ?? $defaults['uninstallCleanupPolicy']);

        // Keep the public settings payload canonical. Stored options may still contain
        // obsolete keys, but they must not leak back to CLI, REST, exports, or
        // runtime settings after sanitization.
        $settings = array_intersect_key($settings, $defaults);

        return $settings;
    }



    private static function setting_was_enabled_by_patch(array $current, array $previous, $key)
    {
        return !empty($current[$key]) && empty($previous[$key]);
    }



    private static function validate_critical_settings_support_before_persist(array $current, array $previous)
    {
        if (!empty($current['brotliEnabled']) || !empty($current['gzipEnabled'])) {
            $frontend = self::get_frontend_compression_probe_status(true);
            if (!empty($frontend['gzip']) || !empty($frontend['brotli'])) {
                return new WP_Error('ultracache_server_managed_compression', self::maybe_translate('The server already compresses HTML. Select Server managed; UltraCache Gzip and Brotli cannot be enabled at the same time.'));
            }
            $compression_support = self::get_compression_support_status();

            if (!empty($current['brotliEnabled']) && empty($compression_support['brotli'])) {
                return new WP_Error('ultracache_brotli_unavailable', self::maybe_translate('The PHP Brotli encoder is unavailable, so UltraCache Brotli HTML Compression was not enabled.'));
            }

            if (!empty($current['gzipEnabled']) && empty($compression_support['gzip'])) {
                return new WP_Error('ultracache_gzip_unavailable', self::maybe_translate('The PHP Gzip encoder is unavailable, so UltraCache Gzip HTML Compression was not enabled.'));
            }
        }

        // Apache selection commits through the existing managed-rule write and
        // readback transaction. Public delivery probes are explicit diagnostics,
        // not prerequisites for persisting the requested settings.

        if (self::setting_was_enabled_by_patch($current, $previous, 'objectCacheEnabled')) {
            $object_cache_support = self::get_object_cache_support_status(true);
            if (empty($object_cache_support['available'])) {
                $message = !empty($object_cache_support['message']) ? (string) $object_cache_support['message'] : self::maybe_translate('Object Cache cannot be enabled because the UltraCache object-cache drop-in helper is unavailable.');
                return new WP_Error('ultracache_object_cache_unavailable', $message);
            }
        }

        $sqlite_selected = !empty($current['objectCacheEnabled'])
            && (
                'sqlite' === strtolower((string) ($current['objectCacheBackend'] ?? ''))
                || 'sqlite' === strtolower((string) ($current['objectCacheFallbackBackend'] ?? ''))
            );
        $sqlite_selection_changed = self::setting_was_enabled_by_patch($current, $previous, 'objectCacheEnabled')
            || (string) ($current['objectCacheBackend'] ?? '') !== (string) ($previous['objectCacheBackend'] ?? '')
            || (string) ($current['objectCacheFallbackBackend'] ?? '') !== (string) ($previous['objectCacheFallbackBackend'] ?? '');

        if (
            $sqlite_selected
            && $sqlite_selection_changed
            && class_exists('Ultra_Cache_Object_Cache_Manager')
            && method_exists('Ultra_Cache_Object_Cache_Manager', 'get_sqlite_public_exposure_status')
        ) {
            $sqlite_exposure = Ultra_Cache_Object_Cache_Manager::get_sqlite_public_exposure_status();
            if (empty($sqlite_exposure['checked']) || !empty($sqlite_exposure['exposed'])) {
                $message = !empty($sqlite_exposure['message'])
                    ? (string) $sqlite_exposure['message']
                    : __('SQLite object cache cannot be enabled until database access protection is verified.', 'ultracache');
                $code = !empty($sqlite_exposure['exposed'])
                    ? 'ultracache_sqlite_publicly_exposed'
                    : 'ultracache_sqlite_exposure_unverified';
                return new WP_Error($code, $message);
            }
        }

        if (self::setting_was_enabled_by_patch($current, $previous, 'varnishCliEnabled')) {
            $varnish_support = self::get_varnish_support_status();
            if (empty($varnish_support['available'])) {
                $message = !empty($varnish_support['message']) ? (string) $varnish_support['message'] : self::maybe_translate('Varnish integration is not available on this server, so Varnish was not enabled.');
                return new WP_Error('ultracache_varnish_unavailable', $message);
            }
        }

        return true;
    }

}
