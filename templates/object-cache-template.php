<?php
/**
 * UltraCache generated object-cache drop-in.
 * Marker: UltraCache generated object-cache drop-in
 * Drop-in Build: __ULTRACACHE_DROPIN_BUILD__
 * Safe to overwrite.
 * Storage format: redis-apcu-sqlite-disk-runtime-v5 with signed-payload-v1.
 */

defined('ABSPATH') || exit;

function ultracache_object_cache_loaded_build() {
	return '__ULTRACACHE_DROPIN_BUILD__';
}

function ultracache_object_cache_guard_normalize_path($path) {
	$path = is_string($path) ? trim($path) : '';
	if ('' === $path || false !== strpos($path, "\0")) {
		return '';
	}
	$path = str_replace('\\', '/', $path);
	$path = preg_replace('#/+#', '/', $path);
	return is_string($path) ? rtrim($path, '/') : '';
}

function ultracache_object_cache_guard_resolve_path($path, $must_exist = false) {
	$path = is_string($path) ? trim($path) : '';
	if ('' === $path || false !== strpos($path, "\0")) {
		return '';
	}
	$real = function_exists('realpath') ? realpath($path) : false;
	if (is_string($real) && '' !== $real) {
		return ultracache_object_cache_guard_normalize_path($real);
	}
	if ($must_exist) {
		return '';
	}
	$parent = dirname($path);
	$leaf = basename($path);
	if ('' === $leaf || '.' === $leaf || '..' === $leaf) {
		return '';
	}
	$real_parent = function_exists('realpath') ? realpath($parent) : false;
	if (is_string($real_parent) && '' !== $real_parent) {
		return ultracache_object_cache_guard_normalize_path(rtrim($real_parent, '/\\') . DIRECTORY_SEPARATOR . $leaf);
	}
	return ultracache_object_cache_guard_normalize_path($path);
}

function ultracache_object_cache_allowed_file_roots() {
	return array(__ULTRACACHE_OBJECT_CACHE_DIR__);
}

function ultracache_object_cache_is_allowed_file_path($path, $must_exist = false) {
	$resolved = ultracache_object_cache_guard_resolve_path($path, (bool) $must_exist);
	if ('' === $resolved) {
		return false;
	}
	foreach (ultracache_object_cache_allowed_file_roots() as $root) {
		$root = ultracache_object_cache_guard_resolve_path($root, false);
		if ('' === $root) {
			continue;
		}
		if ($resolved === $root || 0 === strpos($resolved, $root . '/')) {
			return true;
		}
	}
	return false;
}

function ultracache_object_cache_safe_file_get_contents($file) {
	return ultracache_object_cache_is_allowed_file_path($file, true) && is_readable($file) ? file_get_contents($file) : false;
}

function ultracache_object_cache_safe_fopen($file, $mode) {
	$file = is_string($file) ? trim($file) : '';
	$mode = is_string($mode) ? trim($mode) : '';
	if ('' === $file || '' === $mode || !ultracache_object_cache_is_allowed_file_path($file, false)) {
		return false;
	}
	// Opening an existing runtime must not reinstall storage removed by cleanup.
	if (!is_dir(dirname($file))) { return false; }
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A native handle is required for flock(); the file path is restricted by ultracache_object_cache_is_allowed_file_path().
	return @fopen($file, $mode);
}

function ultracache_object_cache_safe_file_put_contents($file, $data, $flags = 0, $context = '') {
    $file = is_string($file) ? trim($file) : '';
    if ('' === $file || !ultracache_object_cache_is_allowed_file_path($file, false)) {
        return false;
    }
    $dir = dirname($file);
    if ('' !== $dir && '.' !== $dir && !is_dir($dir)) {
        ultracache_object_cache_safe_mkdir($dir, 0700, true);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The path is restricted by ultracache_object_cache_is_allowed_file_path(); the drop-in runs before WP_Filesystem initialization.
    if ('' !== $dir && '.' !== $dir && (!is_dir($dir) || !is_writable($dir))) {
        if (is_dir($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Repairs permissions only on an UltraCache-allowed object-cache directory before WP_Filesystem initialization.
            @chmod($dir, 0700);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Rechecks the same UltraCache-allowed object-cache directory after the bounded permission repair.
        if (!is_dir($dir) || !is_writable($dir)) {
            return false;
        }
    }
    return @file_put_contents($file, $data, $flags);
}
function ultracache_object_cache_safe_unlink($file) {
	if (!ultracache_object_cache_is_allowed_file_path($file, false)) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes only a path accepted by ultracache_object_cache_is_allowed_file_path() before WP_Filesystem initialization.
	return !file_exists($file) ? true : @unlink($file);
}

function ultracache_object_cache_safe_rename($from, $to) {
	if (!ultracache_object_cache_is_allowed_file_path($from, true) || !ultracache_object_cache_is_allowed_file_path($to, false)) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic rename is restricted to two UltraCache-allowed object-cache paths before WP_Filesystem initialization.
	return @rename($from, $to);
}

function ultracache_object_cache_safe_mkdir($dir, $mode = 0700, $recursive = true) {
    $dir = is_string($dir) ? trim($dir) : '';
    if ('' === $dir || !ultracache_object_cache_is_allowed_file_path($dir, false)) {
        return false;
    }
    if (is_dir($dir)) {
        return true;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Creates only an UltraCache-allowed object-cache directory before WP_Filesystem initialization.
    return @mkdir($dir, $mode, $recursive) || is_dir($dir);
}

function ultracache_object_cache_safe_scandir($dir) {
	$dir = is_string($dir) ? trim($dir) : '';
	if ('' === $dir || !ultracache_object_cache_is_allowed_file_path($dir, true) || !is_dir($dir) || !is_readable($dir)) {
		return false;
	}
	return scandir($dir);
}

function ultracache_object_cache_safe_rmdir($dir) {
	$dir = is_string($dir) ? trim($dir) : '';
	if ('' === $dir || !ultracache_object_cache_is_allowed_file_path($dir, false)) {
		return false;
	}
	if (!file_exists($dir)) {
		return true;
	}
	if (!is_dir($dir) || is_link($dir)) {
		return false;
	}
	$items = ultracache_object_cache_safe_scandir($dir);
	if (is_array($items)) {
		foreach ($items as $item) {
			if ('.' === $item || '..' === $item) {
				continue;
			}
			return false;
		}
	}
	clearstatcache(true, $dir);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only an empty UltraCache-allowed object-cache directory before WP_Filesystem initialization.
	return @rmdir($dir) || !file_exists($dir);
}

/*__ULTRACACHE_OBJECT_CACHE_BACKEND_CLASSES__*/

if (!class_exists('WP_Object_Cache')) {
	class WP_Object_Cache {
		private $cache = array();
		private $global_groups = array();
		private $non_persistent_groups = array();
		private $cache_dir = __ULTRACACHE_OBJECT_CACHE_DIR__;
		private $multisite = false;
		private $blog_id = 1;
		private $stats = array(
			'hits'   => 0,
			'misses' => 0,
		);
		private $selected_backend = __ULTRACACHE_SELECTED_BACKEND__;
		private $fallback_backend_policy = __ULTRACACHE_FALLBACK_BACKEND__;
		private $active_backend = 'runtime';
		private $backend_adapter = null;
		private $backend_recovery_error = '';
        private $recovery_table = __ULTRACACHE_RECOVERY_TABLE__;
        private $recovery_storage = __ULTRACACHE_RECOVERY_STORAGE__;
        private $payload_namespace = '';
        private $recovery_sql_failed = false;
        private $recovery_lock_contended = false;
        private $recovery_deferred = false;
        private $recovery_sql_revision = 0;
        private $recovery_sql_incarnation = '';
		private static $backend_recovery_owners = array();
		private $persistent_read_failed = false;
		private $disk_error = '';
		private $redis = null;
		private $redis_enabled = false;
		private $apcu_enabled = false;
		private $apcu_prefix = '';
		private $apcu_namespace_fallback = '';
        private $apcu_option_epochs = array();
        private static $option_epoch_hooks_added = false;
		private $sqlite = null;
		private $sqlite_enabled = false;
		private $sqlite_path = __ULTRACACHE_SQLITE_PATH__;
		private $sqlite_error = '';
		private $sqlite_journal_mode = '';
		private $sqlite_database_max_bytes = __ULTRACACHE_SQLITE_DATABASE_MAX_BYTES__;
		private $sqlite_journal_target_bytes = 16777216;
		private $sqlite_last_checkpoint_at = 0;
		private $redis_host = __ULTRACACHE_REDIS_HOST__;
		private $redis_port = __ULTRACACHE_REDIS_PORT__;
		private $redis_username = __ULTRACACHE_REDIS_USERNAME__;
		private $redis_password = '';
		private $redis_database = __ULTRACACHE_REDIS_DATABASE__;
		private $redis_prefix = __ULTRACACHE_REDIS_PREFIX__;
		private $redis_use_tls = __ULTRACACHE_REDIS_USE_TLS__;
		private $redis_persistent = __ULTRACACHE_REDIS_PERSISTENT__;
		private $redis_connect_timeout = __ULTRACACHE_REDIS_CONNECT_TIMEOUT__;
		private $redis_error = '';
		private $redis_last_failure_context = array();
		private $redis_payload_skip_reason = '';
		private $redis_value_max_items = 64;
		private $redis_value_max_depth = 2;
		private $redis_value_max_string_bytes = 16384;
		private static $disk_lock_owners = array();
		private static $sqlite_recovery_owners = array();
		private static $sqlite_savepoint_sequence = 0;

		public function __construct() {
			// Bind native values to the completed storage embedded in this drop-in.
			// A request retaining an older drop-in must not publish into new storage.
			$this->payload_namespace = 'storage-' . hash('sha256',
				(string) $this->recovery_storage['revision'] . ':' . (string) $this->recovery_storage['incarnation']);
			$this->multisite = function_exists('is_multisite')
				? (bool) is_multisite()
				: (defined('MULTISITE') && MULTISITE);
			$this->blog_id = $this->multisite ? $this->detect_blog_id() : 1;
			$this->ensure_base_dir();
			$this->load_redis_credentials_from_constants();
			$this->bootstrap_backend();
			$this->reconcile_backend_recovery();
			$this->initialize_backend_adapter();
            $this->register_option_epoch_hooks();

		}

		public function get_backend() {
			return (string) $this->active_backend;
		}

		public function get_backend_status() {
			$configured_fallback = $this->sanitize_fallback_backend($this->fallback_backend_policy);
			$standby_fallback = ('none' === $configured_fallback ? 'runtime' : $configured_fallback);
			$fallback_backend = $standby_fallback;
			$fallback_active = ((string) $this->selected_backend !== (string) $this->active_backend);
			if ($fallback_active) {
				$fallback_backend = (string) $this->active_backend;
			}
			$fallback_persistent = $fallback_active && in_array((string) $this->active_backend, array('redis', 'apcu', 'sqlite', 'disk'), true);
			$active_runtime_only = ('runtime' === (string) $this->active_backend);
			$fallback_reason = '';
			$fallback_message = '';
			if ($fallback_active) {
				$fallback_label = $this->get_backend_label($fallback_backend);
				$selected_label = $this->get_backend_label($this->selected_backend);
				if ('redis' === (string) $this->selected_backend && '' !== (string) $this->redis_error) {
					$fallback_reason = (string) $this->redis_error;
				} elseif ('sqlite' === (string) $this->selected_backend && '' !== (string) $this->sqlite_error) {
					$fallback_reason = (string) $this->sqlite_error;
				} elseif ('disk' === (string) $this->selected_backend && '' !== $this->disk_error) {
					$fallback_reason = $this->disk_error;
				} else {
					$fallback_reason = $selected_label . ' was selected but did not become active during drop-in bootstrap.';
				}
				if ('' !== $this->backend_recovery_error) { $fallback_reason .= ' ' . $this->backend_recovery_error; }
				$fallback_message = $selected_label . ' selected, ' . $fallback_label . ' fallback active.' . ('' !== $fallback_reason ? ' Reason: ' . $fallback_reason : '');
			}

			return array(
				'selected' => (string) $this->selected_backend,
				'active'   => (string) $this->active_backend,
				'configuredFallback' => $configured_fallback,
				'fallback' => (string) $fallback_backend,
				'fallbackActive' => (bool) $fallback_active,
				'activeFallbackBackend' => $fallback_active ? (string) $this->active_backend : '',
				'activeFallbackKind' => $fallback_active ? ($active_runtime_only ? 'runtime-only' : 'persistent') : '',
				'fallbackPersistent' => (bool) $fallback_persistent,
				'activeBackendRuntimeOnly' => (bool) $active_runtime_only,
				'fallbackReason' => trim($fallback_reason),
				'backendRecoveryError' => $this->backend_recovery_error,
				'fallbackMessage' => $fallback_message,
				'apcu'     => array(
					'enabled'   => (bool) $this->apcu_enabled,
					'available' => (bool) $this->apcu_available(),
					'fallback_active' => (bool) ($fallback_active && 'apcu' === $fallback_backend),
				),
				'sqlite'   => array(
					'enabled'   => (bool) $this->sqlite_enabled,
					'available' => class_exists('SQLite3'),
					'path'      => (string) $this->sqlite_path,
					'journalMode' => (string) $this->sqlite_journal_mode,
					'databaseMaxBytes' => $this->sqlite_database_max_bytes,
					'databaseMaxMb' => (int) round(((float) $this->sqlite_database_max_bytes) / 1048576),
					'journalTargetBytes' => $this->sqlite_journal_target_bytes,
					'journalTargetMb' => (int) round(((float) $this->sqlite_journal_target_bytes) / 1048576),
					'error'     => (string) $this->sqlite_error,
					'fallback_active' => (bool) ($fallback_active && 'sqlite' === $fallback_backend),
				),
				'disk' => array('error' => $this->disk_error),
				'redis'    => array(
					'enabled'  => (bool) $this->redis_enabled,
					'available' => class_exists('Redis'),
					'host'     => (string) $this->redis_host,
					'port'     => (int) $this->redis_port,
					'database' => (int) $this->redis_database,
					'use_tls'  => (bool) $this->redis_use_tls,
					'persistent' => (bool) $this->redis_persistent,
					'error'    => (string) $this->redis_error,
					'payloadSkipReason' => (string) $this->redis_payload_skip_reason,
				),
			);
		}


		private function initialize_backend_adapter() {
			$context = new Ultra_Cache_Object_Cache_Backend_Context(array(
				'normalize_group' => function ($group) {
					return $this->normalize_group($group);
				},
				'normalize_key' => function ($key) {
					return $this->normalize_key($key);
				},
				'get_runtime_scope' => function ($group) {
					return $this->get_runtime_scope($group);
				},
				'should_suspend_cache_addition' => function () {
					return $this->should_suspend_cache_addition();
				},
				'is_non_persistent_group' => function ($group) {
					return $this->is_non_persistent_group($group);
				},
				'runtime_has' => function ($key, $group) {
					return $this->runtime_has($key, $group);
				},
				'runtime_get' => function ($key, $group) {
					$scope = $this->get_runtime_scope($group);
					return $this->copy_value($this->cache[$scope][$group][$key]);
				},
				'runtime_set' => function ($key, $group, $value) {
					$this->set_runtime_value($key, $group, $value);
					return true;
				},
				'runtime_delete' => function ($key, $group) {
					$scope = $this->get_runtime_scope($group);
					if (isset($this->cache[$scope][$group]) && array_key_exists($key, $this->cache[$scope][$group])) {
						unset($this->cache[$scope][$group][$key]);
					}
					return true;
				},
				'runtime_clear' => function ($persistent_only = false) {
					if ($persistent_only) { $this->discard_sqlite_transaction_runtime(); }
					else { $this->cache = array(); }
					return true;
				},
				'runtime_reset' => function () {
					$this->reset_runtime_values();
					return true;
				},
				'runtime_clear_group' => function ($group) {
					$scope = $this->get_runtime_scope($group);
					unset($this->cache[$scope][$group]);
					return true;
				},
				'build_payload' => function ($key, $group, $data, $expire) {
					return $this->build_payload($key, $group, $data, (int) $expire);
				},
				'persistent_read_failed' => function () {
					return $this->persistent_read_failed;
				},
				'record_hit' => function () {
					$this->record_cache_access('hits');
				},
				'record_miss' => function () {
					$this->record_cache_access('misses');
				},
				'delete_persistent_payload' => function ($key, $group) {
					$deleted = true;
					if ($this->is_redis_backend()) {
						$deleted = $this->delete_redis_payload($key, $group) && $deleted;
					}
					if ($this->apcu_enabled) {
						$deleted = $this->delete_apcu_payload($key, $group) && $deleted;
					}
					if ($this->sqlite_enabled) {
						$deleted = $this->delete_sqlite_payload($key, $group) && $deleted;
					}
					if ('disk' === $this->active_backend) {
						$deleted = $this->delete_disk_payload($key, $group) && $deleted;
					}
					return $deleted;
				},
				'flush_persistent_cache' => function () {
					$success = !$this->is_redis_backend() || $this->flush_redis_cache();
					$success = $this->flush_apcu_cache() && $success;
					$success = $this->flush_sqlite_cache() && $success;
					if ('disk' === $this->active_backend) {
						$success = $this->flush_disk_cache() && $success;
					}
					return $success;
				},
				'flush_persistent_group' => function ($group) {
					$success = true;
					if ($this->is_redis_backend()) {
						$success = $this->flush_redis_group($group);
					}
					if ($this->apcu_enabled) {
						$success = $this->flush_apcu_group($group) && $success;
					}
					if ($this->sqlite_enabled) {
						$success = $this->flush_sqlite_group($group) && $success;
					}
					if ('disk' === $this->active_backend) {
						$success = $this->flush_disk_group($group) && $success;
					}
					return $success;
				},
				'after_flush' => function () {
					if ('disk' === $this->active_backend) {
						$this->ensure_base_dir();
					}
				},
				'health' => function () {
					return $this->get_backend_status();
				},
				'read_redis_payload' => function ($key, $group) {
					return $this->read_redis_payload($key, $group);
				},
				'read_redis_payloads' => function ($keys, $group) {
					return $this->read_redis_payloads($keys, $group);
				},
				'write_redis_payload' => function ($key, $group, $payload, $expire) {
					return $this->write_redis_payload($key, $group, $payload, (int) $expire);
				},
				'add_redis_payload' => function ($key, $group, $payload, $expire) {
					return $this->add_redis_payload($key, $group, $payload, (int) $expire);
				},
				'replace_redis_payload' => function ($key, $group, $payload, $expire) {
					return $this->replace_redis_payload($key, $group, $payload, (int) $expire);
				},
				'mutate_redis_numeric_payload' => function ($key, $group, $offset, $decrement, $runtime_present, $runtime_value, $runtime_authoritative) {
					return $this->mutate_redis_numeric_payload(
						$key,
						$group,
						(int) $offset,
						(bool) $decrement,
						(bool) $runtime_present,
						$runtime_value,
						(bool) $runtime_authoritative
					);
				},
				'delete_redis_payload' => function ($key, $group) {
					return $this->delete_redis_payload($key, $group);
				},
				'read_apcu_payload' => function ($key, $group) {
					return $this->read_apcu_payload($key, $group);
				},
				'write_apcu_payload' => function ($key, $group, $payload, $expire) {
					return $this->write_apcu_payload($key, $group, $payload, (int) $expire);
				},
				'add_apcu_payload' => function ($key, $group, $payload, $expire) {
					return $this->add_apcu_payload($key, $group, $payload, (int) $expire);
				},
				'replace_apcu_payload' => function ($key, $group, $payload, $expire) {
					return $this->replace_apcu_payload($key, $group, $payload, (int) $expire);
				},
				'mutate_apcu_numeric_payload' => function ($key, $group, $offset, $decrement, $runtime_present, $runtime_value, $runtime_authoritative) {
					return $this->mutate_apcu_numeric_payload(
						$key,
						$group,
						(int) $offset,
						(bool) $decrement,
						(bool) $runtime_present,
						$runtime_value,
						(bool) $runtime_authoritative
					);
				},
				'read_sqlite_payload' => function ($key, $group) {
					return $this->read_sqlite_payload($key, $group);
				},
				'write_sqlite_payload' => function ($key, $group, $payload) {
					return $this->write_sqlite_payload($key, $group, $payload);
				},
				'add_sqlite_payload' => function ($key, $group, $payload) {
					return $this->add_sqlite_payload($key, $group, $payload);
				},
				'replace_sqlite_payload' => function ($key, $group, $payload) {
					return $this->replace_sqlite_payload($key, $group, $payload);
				},
				'mutate_sqlite_numeric_payload' => function ($key, $group, $offset, $decrement, $runtime_present, $runtime_value) {
					return $this->mutate_sqlite_numeric_payload(
						$key,
						$group,
						(int) $offset,
						(bool) $decrement,
						(bool) $runtime_present,
						$runtime_value
					);
				},
				'read_disk_payload' => function ($key, $group) {
					return $this->read_disk_payload($key, $group);
				},
				'write_disk_payload' => function ($key, $group, $payload) {
					return 'stored' === $this->set_disk_payload($key, $group, $payload);
				},
				'set_disk_payload' => function ($key, $group, $payload) {
					return $this->set_disk_payload($key, $group, $payload);
				},
				'add_disk_payload' => function ($key, $group, $payload) {
					return $this->add_disk_payload($key, $group, $payload);
				},
				'replace_disk_payload' => function ($key, $group, $payload) {
					return $this->replace_disk_payload($key, $group, $payload);
				},
				'mutate_disk_numeric_payload' => function ($key, $group, $offset, $decrement, $runtime_present, $runtime_value, $runtime_authoritative) {
					return $this->mutate_disk_numeric_payload(
						$key,
						$group,
						(int) $offset,
						(bool) $decrement,
						(bool) $runtime_present,
						$runtime_value,
						(bool) $runtime_authoritative
					);
				},
				'delete_disk_payload_status' => function ($key, $group) {
					return $this->delete_disk_payload_status($key, $group);
				},
			));

			$classes = array(
				'redis' => 'Ultra_Cache_Object_Cache_Redis_Backend',
				'sqlite' => 'Ultra_Cache_Object_Cache_SQLite_Backend',
				'apcu' => 'Ultra_Cache_Object_Cache_APCu_Backend',
				'disk' => 'Ultra_Cache_Object_Cache_Disk_Backend',
				'runtime' => 'Ultra_Cache_Object_Cache_Runtime_Backend',
			);
			$class_name = isset($classes[$this->active_backend]) ? $classes[$this->active_backend] : $classes['runtime'];
			$this->backend_adapter = new $class_name($context);
		}

		private function load_redis_credentials_from_constants() {
			if (!defined('WP_REDIS_PASSWORD')) {
				return;
			}

			$value = constant('WP_REDIS_PASSWORD');
			if (is_array($value)) {
				if (array_key_exists(1, $value) && is_scalar($value[1])) {
					$this->redis_password = (string) $value[1];
				} elseif (isset($value['password']) && is_scalar($value['password'])) {
					$this->redis_password = (string) $value['password'];
				}
				return;
			}

			if (is_scalar($value)) {
				$this->redis_password = (string) $value;
			}
		}

		private function sanitize_fallback_backend($value) {
			$value = strtolower(trim((string) $value));
			if ('none' === $value || 'runtime' === $value || '' === $value) {
				return 'none';
			}
			return in_array($value, array('apcu', 'sqlite', 'disk'), true) ? $value : 'apcu';
		}

		private function get_backend_label($backend) {
			$labels = array(
				'redis' => 'Redis',
				'apcu' => 'APCu',
				'sqlite' => 'SQLite',
				'disk' => 'Disk',
				'runtime' => 'runtime-only',
			);
			$backend = strtolower(trim((string) $backend));
			return $labels[$backend] ?? $backend;
		}

        private function uses_native_disk_recovery_coordination() {
            return 'disk' === $this->fallback_backend_policy && 'disk' !== $this->selected_backend;
        }

        private function uses_native_sqlite_recovery_coordination() {
            return 'sqlite' === $this->fallback_backend_policy && 'sqlite' !== $this->selected_backend;
        }

        /** Own actual SQLite mutations and recovery through the same database. */
        private function with_sqlite_write_transaction(callable $operation, $nonblocking = false) {
            $path = $this->sqlite_path;
            if (isset(self::$sqlite_recovery_owners[$path])) {
                self::$sqlite_recovery_owners[$path]['participants'][spl_object_id($this)] = $this;
                $previous = $this->sqlite;
                if ($this->is_sqlite_backend()) { $this->sqlite = self::$sqlite_recovery_owners[$path]['database']; }
                try { return $operation(self::$sqlite_recovery_owners[$path]['database']); }
                finally { $this->sqlite = $previous; }
            }
            if (!$this->is_cache_path($path)) { throw new RuntimeException('SQLite recovery database is outside owned storage.'); }
            $database = $this->sqlite instanceof SQLite3 ? $this->sqlite : new SQLite3($path, SQLITE3_OPEN_READWRITE);
            $database->enableExceptions(true);
            $database->busyTimeout($nonblocking ? 0 : 100);
            // BUSY is ownership contention, not a total-work deadline. Native
            // SQLite releases it when the actual transaction owner finishes.
            while (true) {
                try {
                    if (!$database->exec('BEGIN IMMEDIATE')) { throw new RuntimeException($database->lastErrorMsg()); }
                    break;
                } catch (Throwable $error) {
                    if (!in_array($database->lastErrorCode() & 255, array(5, 6), true)) { throw $error; }
                    if ($nonblocking) {
                        $this->recovery_lock_contended = true;
                        $database->busyTimeout(100);
                        throw $error;
                    }
                    usleep(1000);
                }
            }
            self::$sqlite_recovery_owners[$path] = array('database' => $database, 'mutations' => 0, 'checkpoint' => '',
                'participants' => array(spl_object_id($this) => $this));
            try {
                $result = $operation($database);
                if (!$database->exec('COMMIT')) { throw new RuntimeException($database->lastErrorMsg()); }
                return $result;
            } catch (Throwable $error) {
                try { $database->exec('ROLLBACK'); } catch (Throwable $ignored) { /* Preserve the actual operation failure. */ }
                // Other objects may have written or read uncommitted values
                // through this connection, including serialization callbacks.
                foreach (self::$sqlite_recovery_owners[$path]['participants'] as $participant) {
                    $participant->discard_sqlite_transaction_runtime();
                }
                throw $error;
            } finally {
                $database->busyTimeout(100);
                $checkpoint = self::$sqlite_recovery_owners[$path]['checkpoint'];
                unset(self::$sqlite_recovery_owners[$path]);
                if ('' !== $checkpoint && $this->is_sqlite_backend()) {
                    // The data and intent have their own commit outcome.
                    // WAL maintenance runs after releasing that transaction.
                    $this->checkpoint_sqlite_wal($checkpoint);
                }
            }
        }

        private function discard_sqlite_transaction_runtime() {
            foreach ($this->cache as $scope => $groups) {
                foreach (array_keys($groups) as $group) {
                    if (!$this->is_non_persistent_group($group)) { unset($this->cache[$scope][$group]); }
                }
                if (empty($this->cache[$scope])) { unset($this->cache[$scope]); }
            }
        }

        private function needs_sqlite_write_ownership() {
            return $this->is_sqlite_backend() && (!isset(self::$sqlite_recovery_owners[$this->sqlite_path])
                || self::$sqlite_recovery_owners[$this->sqlite_path]['database'] !== $this->sqlite
                || ($this->uses_native_sqlite_recovery_coordination() && 0 === self::$sqlite_recovery_owners[$this->sqlite_path]['mutations']));
        }

        private function mutate_sqlite_payload_with_ownership($method, array $args) {
            $this->sqlite_error = '';
            $recovery = $this->uses_native_sqlite_recovery_coordination() && 'sqlite' === $this->active_backend;
            try {
                return $this->with_sqlite_write_transaction(function (SQLite3 $database) use ($method, $args, $recovery) {
                    if ($recovery) { self::$sqlite_recovery_owners[$this->sqlite_path]['mutations']++; }
                    try {
                        if ($recovery) { $this->prepare_sqlite_fallback_interval($database); }
                        $result = $this->$method(...$args);
                        if (false === $result && '' !== $this->sqlite_error) { throw new RuntimeException($this->sqlite_error); }
                        return $result;
                    } finally {
                        if ($recovery) { self::$sqlite_recovery_owners[$this->sqlite_path]['mutations']--; }
                    }
                });
            } catch (Throwable $error) {
                $cause = $this->sqlite_error;
                $this->sqlite_error = $error->getMessage();
                if ('' !== $cause && $cause !== $this->sqlite_error) { $this->sqlite_error = $cause . ' ' . $this->sqlite_error; }
                $this->discard_sqlite_transaction_runtime();
                $this->queue_runtime_error($recovery ? 'sqlite_recovery_mutation_failed' : 'sqlite_mutation_failed', $this->sqlite_error, $this->sqlite_path, 'native-sqlite-mutation', $this->sqlite_error);
                return false;
            }
        }

        private function sqlite_recovery_record(SQLite3 $database) {
            // Primary SQLite payload writes need no separate recovery state.
            $database->exec('CREATE TABLE IF NOT EXISTS ultracache_object_cache_recovery (identity TEXT PRIMARY KEY NOT NULL, state TEXT NOT NULL, revision INTEGER NOT NULL, incarnation TEXT NOT NULL)');
            $identity = $this->get_backend_recovery_identity();
            $statement = $database->prepare('SELECT state, revision, incarnation FROM ultracache_object_cache_recovery WHERE identity = :identity');
            $statement->bindValue(':identity', $identity, SQLITE3_TEXT);
            $result = $statement->execute(); $record = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize(); $statement->close();
            if (is_array($record)) {
                if (!preg_match('/\A[a-f0-9]{32}\z/D', (string) $record['incarnation'])) { throw new RuntimeException('SQLite recovery row incarnation is invalid.'); }
                return $record;
            }
            // New native state has no old-file import. The clean storage
            // revision retires earlier recovery artifacts before activation.
            $dirty = $this->selected_backend === $this->active_backend;
            $incarnation = bin2hex(random_bytes(16));
            $statement = $database->prepare('INSERT INTO ultracache_object_cache_recovery (identity,state,revision,incarnation) VALUES (:identity,:state,:revision,:incarnation)');
            $statement->bindValue(':identity', $identity, SQLITE3_TEXT);
            $statement->bindValue(':state', $dirty ? 'dirty' : 'clean', SQLITE3_TEXT);
            $statement->bindValue(':revision', $dirty ? 1 : 0, SQLITE3_INTEGER);
            $statement->bindValue(':incarnation', $incarnation, SQLITE3_TEXT);
            $result = $statement->execute(); $result->finalize(); $statement->close();
            return array('state' => $dirty ? 'dirty' : 'clean', 'revision' => $dirty ? 1 : 0, 'incarnation' => $incarnation);
        }

        private function set_sqlite_recovery_state(SQLite3 $database, $state, $advance = false) {
            $statement = $database->prepare('UPDATE ultracache_object_cache_recovery SET state=:state'
                . ($advance ? ',revision=revision+1' : '') . ' WHERE identity=:identity');
            $statement->bindValue(':identity', $this->get_backend_recovery_identity(), SQLITE3_TEXT);
            $statement->bindValue(':state', $state, SQLITE3_TEXT);
            $result = $statement->execute(); $result->finalize(); $statement->close();
        }

        private function prepare_sqlite_fallback_interval(SQLite3 $database) {
            $record = $this->sqlite_recovery_record($database);
            if ('dirty' === $record['state']) { return; }
            if (!$this->flush_sqlite_cache()) { throw new RuntimeException('SQLite fallback invalidation failed: ' . $this->sqlite_error); }
            // Request-local groups do not belong to this persistent interval.
            $this->discard_sqlite_transaction_runtime();
            $this->set_sqlite_recovery_state($database, 'dirty', true);
        }

        private function sqlite_recovery_apcu_revision_key() {
            // Existing APCu generation metadata is pool-local. A different
            // healthy pool must also invalidate its own old primary namespace.
            return $this->apcu_prefix . 'group_version:recovery-primary:' . $this->get_backend_recovery_identity();
        }

        private function reconcile_sqlite_backend_recovery() {
            $primary = $this->selected_backend === $this->active_backend;
            if (!$primary && 'sqlite' !== $this->active_backend) { return; }
            if ($primary && !is_file($this->sqlite_path)) { return; }
            $flush_attempted = false; $flushed = false;
            $this->recovery_lock_contended = false;
            $fault_claimed = false;
            try {
                $this->with_sqlite_write_transaction(function (SQLite3 $database) use ($primary, &$flush_attempted, &$flushed, &$fault_claimed) {
                    if (!$primary) {
                        self::$sqlite_recovery_owners[$this->sqlite_path]['mutations']++;
                        try { $this->prepare_sqlite_fallback_interval($database); }
                        finally { self::$sqlite_recovery_owners[$this->sqlite_path]['mutations']--; }
                        return;
                    }
                    $record = $this->sqlite_recovery_record($database);
                    $apcu = 'apcu' === $this->active_backend;
                    $pool_found = false;
                    $pool_revision = $apcu ? apcu_fetch($this->sqlite_recovery_apcu_revision_key(), $pool_found) : null;
                    $fault_pending = $this->recovery_sql_fault_pending();
                    $acknowledgement = $record['incarnation'] . ':' . ($record['revision'] + ($fault_pending ? 1 : 0));
                    if (!$fault_pending && 'clean' === $record['state'] && (!$apcu || ($pool_found && (string) $pool_revision === $acknowledgement))) { return; }
                    if (!$this->claim_recovery_fault()) { throw new RuntimeException('Native recovery fault could not be claimed.'); }
                    $fault_claimed = true;
                    $flush_attempted = true;
                    if (!$this->flush_active_backend_for_recovery()) {
                        $this->note_backend_recovery_invalidation_failure($this->sqlite_path);
                        throw new RuntimeException('Native primary invalidation failed during SQLite recovery.');
                    }
                    $flushed = true;
                    if (self::$sqlite_recovery_owners[$this->sqlite_path]['mutations'] === 0) {
                        $this->set_sqlite_recovery_state($database, 'clean', $fault_pending);
                    }
                    if ($apcu && !apcu_store($this->sqlite_recovery_apcu_revision_key(), $acknowledgement)) {
                        $this->note_backend_recovery_completion_failure($this->sqlite_path);
                    }
                }, true);
                // Completion is authoritative only after SQLite COMMIT. A
                // crashed transaction leaves the claimed fence recoverable.
                if ($fault_claimed && (!$this->complete_recovery_fault_claim() || $this->recovery_sql_fault_pending())) {
                    $this->defer_backend_recovery();
                }
            } catch (Throwable $error) {
                if ($this->recovery_lock_contended) { $this->defer_backend_recovery(); return; }
                $this->queue_runtime_error('sqlite_recovery_failed', $error->getMessage(), $this->sqlite_path, 'native-sqlite-recovery');
                if ($primary && ($flushed || (!$flush_attempted && $this->flush_active_backend_for_recovery()))) {
                    $this->note_backend_recovery_completion_failure($this->sqlite_path);
                    return;
                }
                $this->use_runtime_backend_for_recovery('Native SQLite recovery could not complete: ' . $error->getMessage());
                if ($primary) { $this->bootstrap_configured_fallback(); }
            }
        }

        private function begin_sqlite_payload_transaction() {
            if (isset(self::$sqlite_recovery_owners[$this->sqlite_path])
                && self::$sqlite_recovery_owners[$this->sqlite_path]['database'] === $this->sqlite) {
                $name = 'ultracache_payload_' . ++self::$sqlite_savepoint_sequence;
                if (!$this->sqlite->exec('SAVEPOINT ' . $name)) { throw new RuntimeException($this->sqlite->lastErrorMsg()); }
                return $name;
            }
            if (!$this->sqlite->exec('BEGIN IMMEDIATE')) { throw new RuntimeException($this->sqlite->lastErrorMsg()); }
            return '';
        }

        private function finish_sqlite_payload_transaction($savepoint, $commit) {
            if (null === $savepoint) { return; }
            if ('' === $savepoint) {
                if (!$this->sqlite->exec($commit ? 'COMMIT' : 'ROLLBACK')) { throw new RuntimeException($this->sqlite->lastErrorMsg()); }
                return;
            }
            if (!$commit) {
                if (!$this->sqlite->exec('ROLLBACK TO SAVEPOINT ' . $savepoint)) { throw new RuntimeException($this->sqlite->lastErrorMsg()); }
                // Serialization callbacks can share these uncommitted values
                // with other retained objects. The outer transaction may still
                // commit, so its rollback handler cannot clear those copies.
                foreach (self::$sqlite_recovery_owners[$this->sqlite_path]['participants'] as $participant) {
                    $participant->discard_sqlite_transaction_runtime();
                }
            }
            if (!$this->sqlite->exec('RELEASE SAVEPOINT ' . $savepoint)) { throw new RuntimeException($this->sqlite->lastErrorMsg()); }
        }

        private function get_backend_recovery_identity() {
            return hash('sha256', implode('|', array($this->selected_backend, $this->redis_host, $this->redis_port,
                $this->redis_database, $this->redis_prefix, $this->sqlite_path, $this->apcu_prefix)));
        }

        private function get_legacy_backend_recovery_marker_path() {
            return $this->get_disk_lock_dir() . '/recovery-' . $this->get_backend_recovery_identity() . '.pending';
        }

        private function get_backend_recovery_marker_path() {
            if ($this->uses_native_sqlite_recovery_coordination()) { return $this->sqlite_path; }
            // Disk already serializes actual writes and flush through this
            // stable native resource. Recovery uses the same ownership.
            return $this->uses_native_disk_recovery_coordination() ? $this->get_disk_global_lock_path()
                : $this->get_legacy_backend_recovery_marker_path();
        }

        private function read_backend_recovery_state($handle) {
            $row = Ultra_Cache_Object_Cache_Recovery_Store::read($this->get_backend_recovery_identity(), $this->recovery_table, $this->recovery_storage);
            if (false === $row) {
                if (Ultra_Cache_Object_Cache_Recovery_Store::retired()) {
                    $this->use_runtime_backend_for_recovery(Ultra_Cache_Object_Cache_Recovery_Store::error());
                    return false;
                }
                $this->recovery_sql_failed = true;
                $this->mark_recovery_sql_failure();
                $this->queue_runtime_error('recovery_state_read_failed', Ultra_Cache_Object_Cache_Recovery_Store::error(), $this->recovery_table, 'recovery-read');
                return false;
            }
            $this->recovery_sql_revision = $row['revision'];
            $this->recovery_sql_incarnation = $row['incarnation'];
            return $row['state'] . "\n" . $row['interval'];
        }

        private function recovery_primary_pool_key() {
            return $this->apcu_prefix . 'group_version:sql-recovery-primary:' . $this->get_backend_recovery_identity();
        }

        private function primary_recovery_complete($state) {
            if ("clean\n" !== $state || '' === $this->recovery_sql_incarnation || $this->recovery_sql_fault_pending()) { return false; }
            if ('apcu' !== $this->active_backend) { return true; }
            $revision = apcu_fetch($this->recovery_primary_pool_key(), $found);
            return $found && (string) $revision === $this->recovery_sql_incarnation . ':' . $this->recovery_sql_revision;
        }

        /** Native zero-byte intent when SQL is unavailable or owned by recovery. */
        private function recovery_sql_fault_path($deferred = false) {
            return $this->get_disk_lock_dir() . '/sql-fault-' . $this->get_backend_recovery_identity()
                . ($deferred ? '-' . $this->payload_namespace : '');
        }

        private function recovery_fault_paths() {
            // SQL failure retains its existing fence. Contending local writers
            // are bound to their compiled storage, so a retired request cannot
            // invalidate a newly initialized generation.
            return array($this->recovery_sql_fault_path(), $this->recovery_sql_fault_path(true));
        }

        private function recovery_sql_fault_pending() {
            foreach ($this->recovery_fault_paths() as $path) {
                clearstatcache(true, $path); clearstatcache(true, $path . '.recovering');
                if (file_exists($path) || file_exists($path . '.recovering')) { return true; }
            }
            return false;
        }

        private function mark_recovery_sql_failure($deferred = false) {
            if (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS) { return false; }
            $path = $this->recovery_sql_fault_path($deferred);
            // Always publish to the pending path, even while an owner is
            // consuming an earlier fence. Never erase that owner's new work.
            clearstatcache(true, $path);
            if (!file_exists($path)
                && false === ultracache_object_cache_safe_file_put_contents($path, '')) {
                $this->queue_runtime_error('recovery_fault_fence_failed', 'Object-cache recovery intent could not be retained in its native fault fence.', $path, 'recovery-fault');
                return false;
            }
            return true;
        }

        /** Claim only work preceding this invalidation; later writers stay pending. */
        private function claim_recovery_fault() {
            foreach ($this->recovery_fault_paths() as $path) {
                clearstatcache(true, $path);
                if (!file_exists($path) || ultracache_object_cache_safe_rename($path, $path . '.recovering')) { continue; }
                $this->queue_runtime_error('recovery_fault_fence_failed', 'Recovery fault fence could not be claimed before primary invalidation.', $path, 'recovery-fault');
                return false;
            }
            return true;
        }

        private function complete_recovery_fault_claim() {
            foreach ($this->recovery_fault_paths() as $pending) {
                $path = $pending . '.recovering';
                clearstatcache(true, $path);
                if (!file_exists($path) || ultracache_object_cache_safe_unlink($path)) { continue; }
                $this->queue_runtime_error('recovery_fault_fence_failed', 'Primary invalidated and recovery completion saved; its claimed native fence could not be removed.', $path, 'recovery-fault');
                return false;
            }
            return true;
        }

        private function defer_backend_recovery() {
            $this->recovery_deferred = true;
            $this->use_runtime_backend_for_recovery('Another request owns cache recovery; this request uses local cache.');
        }

        private function acquire_backend_recovery_lock($path, $nonblocking = false) {
            $this->recovery_lock_contended = false;
            if (isset(self::$backend_recovery_owners[$path])) {
                self::$backend_recovery_owners[$path]['depth']++;
                return self::$backend_recovery_owners[$path]['handle'];
            }
            $native_disk = $this->uses_native_disk_recovery_coordination();
            $causes = array();
            set_error_handler(static function ($severity, $message) use (&$causes) {
                if (!in_array((string) $message, $causes, true)) { $causes[] = (string) $message; }
                return true;
            });
            try {
                $handle = $native_disk ? $this->acquire_disk_lock_handle($path, LOCK_EX, $nonblocking) : ultracache_object_cache_safe_fopen($path, 'c+b');
            } finally {
                restore_error_handler();
            }
            if ($this->recovery_lock_contended) { return false; }
            if (!$native_disk && !is_resource($handle) && $this->selected_backend !== $this->active_backend && is_file($path)
                && !isset(self::$disk_lock_owners[$path])) {
                // An already-durable outage needs no new marker write for a
                // fallback mutation. Keep the same exclusive ownership: primary
                // recovery must still wait until that mutation has finished.
                $reader = ultracache_object_cache_safe_fopen($path, 'rb');
                if (is_resource($reader)) {
                    $busy = 0;
                    if (@flock($reader, LOCK_EX | ($nonblocking ? LOCK_NB : 0), $busy)) {
                        if (0 === strpos($this->read_backend_recovery_state($reader), "dirty\n")) {
                            self::$backend_recovery_owners[$path] = array('handle' => $reader, 'depth' => 1, 'mutations' => 0);
                            return $reader;
                        }
                        @flock($reader, LOCK_UN);
                    }
                    @fclose($reader);
                    if ($busy) { $this->recovery_lock_contended = true; return false; }
                }
            }
            if (!is_resource($handle)) {
                $this->queue_runtime_error('recovery_lock_open_failed', 'Object-cache recovery file could not be opened.'
                    . ($causes ? ' ' . implode(' | ', $causes) : ''), $path, 'open');
                return false;
            }
            $busy = 0;
            if (!$native_disk && !@flock($handle, LOCK_EX | ($nonblocking ? LOCK_NB : 0), $busy)) {
                if ($busy) { $this->recovery_lock_contended = true; @fclose($handle); return false; }
                $this->queue_runtime_error('recovery_lock_failed', 'Object-cache recovery file could not be locked.', $path, 'lock');
                @fclose($handle); return false;
            }
            self::$backend_recovery_owners[$path] = array('handle' => $handle, 'depth' => 1, 'mutations' => 0);
            return $handle;
        }

        private function release_backend_recovery_lock($path, $handle) {
            if (!isset(self::$backend_recovery_owners[$path]) || self::$backend_recovery_owners[$path]['handle'] !== $handle) { return; }
            if (--self::$backend_recovery_owners[$path]['depth'] > 0) { return; }
            unset(self::$backend_recovery_owners[$path]);
            $this->release_disk_lock_handle($handle);
        }

        private function flush_active_backend_for_recovery() {
            if ('redis' === $this->active_backend) { return $this->flush_redis_cache(); }
            if ('apcu' === $this->active_backend) { return $this->flush_apcu_cache(); }
            if ('sqlite' === $this->active_backend) { return $this->flush_sqlite_cache(); }
            if ('disk' === $this->active_backend) { return $this->flush_disk_cache(); }
            return true;
        }

        private function note_backend_recovery_completion_failure($path) {
            $this->backend_recovery_error = 'Primary cache invalidated; recovery completion could not be recorded.';
            $this->queue_runtime_error('recovery_completion_not_recorded', $this->backend_recovery_error, $path, 'record-completion');
        }

        private function note_backend_recovery_invalidation_failure($path) {
            $cause = 'sqlite' === $this->active_backend ? $this->sqlite_error
                : ('redis' === $this->active_backend ? $this->redis_error
                    : ('disk' === $this->active_backend ? $this->disk_error : ''));
            $this->queue_runtime_error('recovery_invalidation_failed', 'Object-cache primary invalidation failed.'
                . ('' !== $cause ? ' ' . $cause : ''), $path, 'invalidate-primary');
        }

        private function use_runtime_backend_for_recovery($message) {
            $this->active_backend = 'runtime';
            $this->apcu_enabled = false;
            $this->sqlite_enabled = false;
            $this->backend_recovery_error = $message;
        }

        /** Buffer real failures until WordPress can record them outside cache IO. */
        private function queue_runtime_error($code, $message, $file, $stage, $identity = '', array $context = array()) {
            // Recording an error can itself use WordPress' object cache. Those
            // diagnostic calls must not recursively report their own failures.
            if (!empty($GLOBALS['ultracache_object_cache_error_delivery'])) { return; }
            $material = $code . '|' . $file . '|' . $stage . '|' . PHP_SAPI;
            if ('' !== $identity) { $material .= '|' . $identity; }
            $key = hash('sha256', $material);
            if (!isset($GLOBALS['ultracache_object_cache_errors'][$key])) {
                $GLOBALS['ultracache_object_cache_errors'][$key] = array(
                    'code' => $code, 'message' => $message, 'file' => $file,
                    'stage' => $stage, 'occurrences' => 0, 'first' => time(), 'last' => time(),
                );
            }
            $GLOBALS['ultracache_object_cache_errors'][$key]['occurrences']++;
            $GLOBALS['ultracache_object_cache_errors'][$key]['last'] = time();
            $GLOBALS['ultracache_object_cache_errors'][$key]['context'] = array_merge($context, array('phpSapi' => PHP_SAPI));
        }

        private function write_backend_recovery_state($handle, $state) {
            [$status, $interval] = array_pad(explode("\n", $state, 2), 2, '');
            $advance = 'clean' === $status && $this->recovery_sql_fault_pending();
            $written = Ultra_Cache_Object_Cache_Recovery_Store::write($this->get_backend_recovery_identity(),
                $this->selected_backend, $this->fallback_backend_policy, $status, $interval, $this->recovery_table, $advance, $this->recovery_storage);
            if (!$written) {
                if (Ultra_Cache_Object_Cache_Recovery_Store::retired()) {
                    $this->use_runtime_backend_for_recovery(Ultra_Cache_Object_Cache_Recovery_Store::error());
                    return false;
                }
                $this->recovery_sql_failed = true;
                $this->mark_recovery_sql_failure();
                $this->queue_runtime_error('recovery_state_write_failed', Ultra_Cache_Object_Cache_Recovery_Store::error(), $this->recovery_table, 'recovery-write');
                return false;
            }
            $this->recovery_sql_revision = Ultra_Cache_Object_Cache_Recovery_Store::revision();
            $this->recovery_sql_incarnation = Ultra_Cache_Object_Cache_Recovery_Store::incarnation();
            if ('clean' === $status && 'apcu' === $this->active_backend
                && !apcu_store($this->recovery_primary_pool_key(), $this->recovery_sql_incarnation . ':' . $this->recovery_sql_revision)) {
                $this->queue_runtime_error('recovery_primary_pool_failed', 'APCu primary recovery revision could not be recorded.', $this->recovery_table, 'recovery-primary-pool');
                return false;
            }
            if ('clean' === $status) {
                // The caller invalidated the actual primary under the same
                // native owner before confirming this clean SQL transition.
                if (!$this->complete_recovery_fault_claim()) { return false; }
            }
            return $written;
        }

        private function prepare_fallback_recovery_marker($handle) {
            $state = $this->read_backend_recovery_state($handle);
            if (false === $state) { return false; }
            $interval_key = 'apcu' === $this->active_backend
                ? $this->apcu_prefix . 'recovery-interval:' . $this->get_backend_recovery_identity() : '';
            if (0 === strpos($state, "dirty\n")) {
                if ('apcu' !== $this->active_backend) { return true; }
                // A pool's outage identity must survive a normal namespace
                // flush. Never restore a previous namespace to join an outage:
                // its old payloads may still exist after a successful Flush.
                $interval = substr($state, strlen("dirty\n"));
                if ('' !== $interval) {
                    $found = false;
                    if (apcu_fetch($interval_key, $found) === $interval && $found) { return true; }
                    if (!$this->flush_active_backend_for_recovery()
                        || !$this->publish_apcu_invalidation($interval_key, $interval)) {
                        $this->queue_runtime_error('recovery_invalidation_failed', 'APCu fallback could not join the current recovery interval.', $this->get_backend_recovery_marker_path(), 'invalidate-fallback');
                        return false;
                    }
                    if ($this->backend_adapter) { $this->backend_adapter->flush_runtime(true); }
                    else { $this->discard_sqlite_transaction_runtime(); }
                    return true;
                }
            }
            // A new outage must not resurrect data left in a previous fallback
            // interval. Other requests retain this interval's data once marked.
            if ('runtime' !== $this->active_backend) {
                if (!$this->flush_active_backend_for_recovery()) {
                    $this->queue_runtime_error('recovery_invalidation_failed', 'Object-cache fallback invalidation failed.', $this->get_backend_recovery_marker_path(), 'invalidate-fallback');
                    return false;
                }
                if ($this->backend_adapter) { $this->backend_adapter->flush_runtime(true); }
                else { $this->discard_sqlite_transaction_runtime(); }
            }
            $interval = 'apcu' === $this->active_backend ? $this->get_apcu_namespace() : '';
            if ('' !== $interval && !$this->publish_apcu_invalidation($interval_key, $interval)) {
                $this->queue_runtime_error('recovery_invalidation_failed', 'APCu fallback could not record its recovery interval.', $this->get_backend_recovery_marker_path(), 'invalidate-fallback');
                return false;
            }
            return $this->write_backend_recovery_state($handle, "dirty\n" . $interval);
        }

        private function reconcile_backend_recovery() {
            if ($this->uses_native_sqlite_recovery_coordination()) { $this->reconcile_sqlite_backend_recovery(); return; }
            $path = $this->get_backend_recovery_marker_path();
            clearstatcache(true, $path);
            $primary = $this->selected_backend === $this->active_backend;
            // A clean primary shares the actual mutation lock. A competing
            // bootstrap must not queue behind the recovery owner.
            if ($primary && !isset(self::$backend_recovery_owners[$path])) {
                if (!file_exists($path)) {
                    if ($this->primary_recovery_complete($this->read_backend_recovery_state(null))) { return; }
                } else {
                    $reader = ultracache_object_cache_safe_fopen($path, 'rb');
                    if (is_resource($reader)) {
                        $clean = false;
                        try {
                            $busy = 0;
                            if (@flock($reader, LOCK_SH | LOCK_NB, $busy)) {
                                $clean = $this->primary_recovery_complete($this->read_backend_recovery_state($reader));
                                @flock($reader, LOCK_UN);
                            }
                            if ($busy) { $this->defer_backend_recovery(); return; }
                        } finally { @fclose($reader); }
                        if ($clean) { return; }
                    }
                }
            }
            $handle = $this->acquire_backend_recovery_lock($path, true);
            if (!is_resource($handle)) {
                if ($this->recovery_lock_contended) { $this->defer_backend_recovery(); return; }
                // Failure to own recovery never authorizes an unsynchronized
                // primary flush. Local mutations still have to retain intent.
                $this->defer_backend_recovery();
                $this->backend_recovery_error = 'Cache recovery storage could not be opened or locked; request-local cache is active.';
                return;
            }
            try {
                if ($primary) {
                    @rewind($handle);
                    $mutation_active = self::$backend_recovery_owners[$path]['mutations'] > 0;
                    if (!$mutation_active && $this->primary_recovery_complete($this->read_backend_recovery_state($handle))) { return; }
                    if (!$this->claim_recovery_fault()) {
                        $this->defer_backend_recovery(); return;
                    }
                    // Mark the completed invalidation under the same stable lock.
                    // Do not unlink an inode another real owner may be waiting on.
                    // Dirty SQL intent still requires actual primary invalidation.
                    if ($this->flush_active_backend_for_recovery()) {
                        // A native serialization callback may open a primary
                        // cache while its caller is still writing the fallback.
                        // Invalidate now, but leave that actual mutation pending.
                        if ($mutation_active) { return; }
                        if ($this->write_backend_recovery_state($handle, "clean\n")) {
                            if ($this->recovery_sql_fault_pending()) { $this->defer_backend_recovery(); }
                            return;
                        }
                        $this->note_backend_recovery_completion_failure($path);
                        return;
                    } else {
                        $this->note_backend_recovery_invalidation_failure($path);
                    }
                    $this->use_runtime_backend_for_recovery('Primary cache invalidation after fallback failed; recovery remains pending.');
                    $this->bootstrap_configured_fallback();
                } else {
                    self::$backend_recovery_owners[$path]['mutations']++;
                    try { $prepared = $this->prepare_fallback_recovery_marker($handle); }
                    finally { self::$backend_recovery_owners[$path]['mutations']--; }
                    if (!$prepared) { $this->use_runtime_backend_for_recovery('Persistent fallback could not be initialized safely; request-local cache is active.'); }
                }
            } finally {
                $this->release_backend_recovery_lock($path, $handle);
            }
        }

        private function needs_disk_recovery_ownership() {
            if (!$this->uses_native_disk_recovery_coordination() || 'disk' !== $this->active_backend) { return false; }
            $path = $this->get_backend_recovery_marker_path();
            return !isset(self::$backend_recovery_owners[$path]) || 0 === self::$backend_recovery_owners[$path]['mutations'];
        }

        private function needs_apcu_recovery_ownership() {
            if ('apcu' !== $this->active_backend || $this->selected_backend === $this->active_backend) { return false; }
            $path = $this->get_backend_recovery_marker_path();
            return !isset(self::$backend_recovery_owners[$path]) || 0 === self::$backend_recovery_owners[$path]['mutations'];
        }

        private function mutate_payload_with_recovery($method, array $args, $failure) {
            // Clearing stale runtime entries may run application destructors.
            // Retain their references until the actual shared-storage owner exits.
            $retired_runtime = $this->cache;
            $path = $this->get_backend_recovery_marker_path();
            $handle = $this->acquire_backend_recovery_lock($path);
            if (!is_resource($handle)) { return $failure; }
            self::$backend_recovery_owners[$path]['mutations']++;
            try {
                if (!$this->prepare_fallback_recovery_marker($handle)) { return $failure; }
                return $this->$method(...$args);
            } finally {
                self::$backend_recovery_owners[$path]['mutations']--;
                $this->release_backend_recovery_lock($path, $handle);
                unset($retired_runtime);
            }
        }

        private function call_backend_mutation($method, array $args, $group = null) {
            if ($this->recovery_deferred) {
                // Retained local writers can outlive the recovery owner. Their
                // mutations must leave durable intent for the next primary,
                // without joining the owner's SQL or filesystem wait queue.
                $retained = (null !== $group && $this->is_non_persistent_group($group))
                    || $this->mark_recovery_sql_failure(true);
                $local = $this->backend_adapter->$method(...$args);
                // Keep current values local even on actual intent-storage
                // failure, but do not acknowledge the mutation as successful.
                // Repeated local reads must not amplify the storage failure
                // into another database read for every cache access.
                return $retained ? $local : false;
            }
            if ('runtime' === $this->active_backend && $this->recovery_sql_failed) {
                return $this->backend_adapter->$method(...$args);
            }
            // CLI can have no APCu segment while the web uses APCu. Native WP
            // options changes use their DB event channel, not a persistent
            // fallback-file prerequisite for request-local option cache fills.
            if ('apcu' === $this->selected_backend && 'runtime' === $this->active_backend
                && null !== $group && null !== $this->option_epoch_identity($group)) {
                return $this->backend_adapter->$method(...$args);
            }
            // These operations never touch shared storage. Use the caller's
            // existing group declaration before entering persistent recovery;
            // a local set must not invalidate a primary or clear fallback data.
            if ((null !== $group && $this->is_non_persistent_group($group))
                || $this->selected_backend === $this->active_backend) {
                return $this->backend_adapter->$method(...$args);
            }
            if ($this->uses_native_sqlite_recovery_coordination() || $this->uses_native_disk_recovery_coordination() || 'apcu' === $this->active_backend) {
                // Actual native storage mutations own recovery intent.
                // Application callbacks need no shared write ownership.
                return $this->backend_adapter->$method(...$args);
            }
            $path = $this->get_backend_recovery_marker_path();
            $handle = $this->acquire_backend_recovery_lock($path);
            if (!is_resource($handle)) {
                // Never acknowledge a shared fallback mutation without durable
                // invalidation intent. Already runtime-only objects stay local.
                return 'runtime' === $this->active_backend ? $this->backend_adapter->$method(...$args) : false;
            }
            self::$backend_recovery_owners[$path]['mutations']++;
            try {
                if (!$this->prepare_fallback_recovery_marker($handle) && 'runtime' !== $this->active_backend) { return false; }
                // Retained in-flight fallback objects must recreate the marker
                // after recovery, while the mutation and recovery are serialized.
                return $this->backend_adapter->$method(...$args);
            } finally {
                self::$backend_recovery_owners[$path]['mutations']--;
                $this->release_backend_recovery_lock($path, $handle);
            }
        }

		private function queue_backend_initialization_error($backend, $role) {
			$reason = 'Backend initialization did not complete.';
			$file = '';
			if ('sqlite' === $backend) {
				$reason = $this->sqlite_error ?: $reason;
				$file = $this->sqlite_path;
			} elseif ('redis' === $backend) {
				$reason = $this->redis_error ?: $reason;
			} elseif ('apcu' === $backend) {
				$reason = function_exists('apcu_enabled') && !apcu_enabled()
					? 'APCu is disabled for this PHP runtime.' : 'Required APCu functions are unavailable.';
			}
			$label = 'primary' === $role ? 'Selected' : 'Configured fallback';
			$this->queue_runtime_error('backend_initialization_failed', $label . ' ' . $this->get_backend_label($backend)
				. ' object-cache backend failed to initialize. ' . $reason, $file, $role . '-' . $backend, '',
                'redis' === $backend ? $this->redis_last_failure_context : array());
		}

		private function bootstrap_backend() {
			$this->active_backend = 'runtime';
			$this->fallback_backend_policy = $this->sanitize_fallback_backend($this->fallback_backend_policy);
			$this->apcu_prefix = $this->build_apcu_prefix();

			if ('redis' === $this->selected_backend) {
				$this->bootstrap_redis_backend();
				if ($this->is_redis_backend()) {
					return;
				}
				$this->queue_backend_initialization_error('redis', 'primary');
				$this->bootstrap_configured_fallback();
				return;
			}

			if ('apcu' === $this->selected_backend) {
				if ($this->bootstrap_apcu_backend()) {
					return;
				}
				$this->queue_backend_initialization_error('apcu', 'primary');
				$this->bootstrap_configured_fallback();
				return;
			}

			if ('sqlite' === $this->selected_backend) {
				if ($this->bootstrap_sqlite_backend()) {
					return;
				}
				$this->queue_backend_initialization_error('sqlite', 'primary');
				$this->bootstrap_configured_fallback();
				return;
			}

			if ('disk' === $this->selected_backend) {
				$this->active_backend = 'disk';
			}
		}

		private function bootstrap_configured_fallback() {
			if ($this->fallback_backend_policy === $this->selected_backend) {
				return false;
			}
			if ('apcu' === $this->fallback_backend_policy) {
				if ($this->bootstrap_apcu_backend()) { return true; }
				$this->queue_backend_initialization_error('apcu', 'fallback');
			}
			if ('sqlite' === $this->fallback_backend_policy) {
				if ($this->bootstrap_sqlite_backend()) { return true; }
				$this->queue_backend_initialization_error('sqlite', 'fallback');
			}
			if ('disk' === $this->fallback_backend_policy) {
				$this->active_backend = 'disk';
				return true;
			}
			return false;
		}

		private function bootstrap_redis_backend() {
			if (!class_exists('Redis')) {
				$this->redis_error = 'PHP Redis extension not loaded.';
				return false;
			}

			try {
				$redis = new Redis();
				$connection_host = $this->get_redis_connection_host();
				$port = (int) $this->redis_port;
				$timeout = (float) $this->redis_connect_timeout;

				if (!$this->is_redis_socket_target_allowed($connection_host, $port)) {
					$this->redis_error = 'Blocked invalid Redis endpoint. Use a valid explicitly configured Redis host and port.';
					return false;
				}

				$connected = false;
				if ($this->redis_persistent) {
					$persistent_id = 'ultracache:' . md5(implode('|', array($connection_host, $port, (string) $this->redis_database, (string) $this->redis_prefix)));
					$connected = $this->with_redis_error_handler(function () use ($redis, $connection_host, $port, $timeout, $persistent_id) {
						return $redis->pconnect($connection_host, $port, $timeout, $persistent_id);
					}, false);
				} else {
					$connected = $this->with_redis_error_handler(function () use ($redis, $connection_host, $port, $timeout) {
						return $redis->connect($connection_host, $port, $timeout);
					}, false);
				}

				if (!$connected) {
					if ('' === $this->redis_error) {
						$this->redis_error = 'Could not connect to Redis.';
					}
					return false;
				}

				if (defined('Redis::OPT_SERIALIZER') && defined('Redis::SERIALIZER_NONE')) {
					$this->with_redis_error_handler(function () use ($redis) {
						$redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
						return true;
					}, true);
				}

				if ('' !== (string) $this->redis_password || '' !== (string) $this->redis_username) {
					$authed = $this->with_redis_error_handler(function () use ($redis) {
						if ('' !== (string) $this->redis_username) {
							return $redis->auth(array((string) $this->redis_username, (string) $this->redis_password));
						}
						return $redis->auth($this->redis_password);
					}, false);
					if (!$authed) {
						if ('' === $this->redis_error) {
							$this->redis_error = $redis->getLastError() ?: ('' !== (string) $this->redis_username ? 'Redis ACL authentication failed.' : 'Redis authentication failed.');
						}
						return false;
					}
				}

				if (0 !== (int) $this->redis_database) {
					$selected = $this->with_redis_error_handler(function () use ($redis) {
						return $redis->select((int) $this->redis_database);
					}, false);
					if (!$selected) {
						if ('' === $this->redis_error) {
							$this->redis_error = $redis->getLastError() ?: 'Redis database select failed.';
						}
						return false;
					}
				}

				$this->redis = $redis;
				$this->redis_enabled = true;
				$this->active_backend = 'redis';
				return true;
			} catch (Throwable $e) {
				$this->redis_error = $e->getMessage();
				$this->redis = null;
				$this->redis_enabled = false;
				$this->active_backend = 'runtime';
				return false;
			}
		}

		private function apcu_available() {
			if (!function_exists('apcu_fetch') || !function_exists('apcu_store') || !function_exists('apcu_delete') || !function_exists('apcu_add') || !function_exists('apcu_cas')) {
				return false;
			}
			if (function_exists('apcu_enabled') && !apcu_enabled()) {
				return false;
			}
			return true;
		}

		private function bootstrap_apcu_backend() {
			if (!$this->apcu_available()) {
				$this->apcu_enabled = false;
				return false;
			}
			$this->apcu_enabled = true;
			$this->active_backend = 'apcu';
			return true;
		}

        /** WordPress settings have a DB authority shared by independent APCu pools. */
        private function register_option_epoch_hooks() {
            if (self::$option_epoch_hooks_added || !function_exists('add_action')) { return; }
            self::$option_epoch_hooks_added = true;
            foreach (array('added_option', 'updated_option', 'deleted_option') as $hook) {
                add_action($hook, array(__CLASS__, 'option_database_changed'), 10, 1);
            }
            foreach (array('add_site_option', 'update_site_option', 'delete_site_option') as $hook) {
                add_action($hook, array(__CLASS__, 'site_option_database_changed'), 10, 1);
            }
        }

        public static function option_database_changed($option) {
            if (0 === strpos((string) $option, 'ultracache_apcu_epoch_')) { return; }
            $cache = $GLOBALS['wp_object_cache'] ?? null;
            if ($cache instanceof self) { $cache->publish_option_epoch('options'); }
        }

        public static function site_option_database_changed($option) {
            $cache = $GLOBALS['wp_object_cache'] ?? null;
            if ($cache instanceof self) { $cache->publish_option_epoch('site-options'); }
        }

        private function option_epoch_identity($group) {
            global $wpdb;
            if ((defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS)
                || !in_array($group, array('options', 'site-options'), true) || !($wpdb instanceof wpdb)) { return null; }
            // The base options table is common to all blogs and native SAPIs.
            return array('table' => $wpdb->base_prefix . 'options',
                'name' => 'ultracache_apcu_epoch_' . str_replace('-', '_', $group . '_' . $this->get_redis_scope($group)));
        }

        private function option_epoch_query($identity, $sql, $read = false) {
            global $wpdb;
            $previous = $wpdb->suppress_errors(true);
            try {
                $value = $read ? $wpdb->get_var($sql) : $wpdb->query($sql);
                if ('' !== $wpdb->last_error) {
                    $this->queue_runtime_error('apcu_option_epoch_' . ($read ? 'read' : 'write') . '_failed',
                        'APCu settings invalidation ' . ($read ? 'read' : 'write') . ' failed: ' . $wpdb->last_error,
                        $identity['table'] . ':' . $identity['name'], $read ? 'read-option-epoch' : 'write-option-epoch');
                    return false;
                }
                return $value;
            } catch (Throwable $error) {
                $this->queue_runtime_error('apcu_option_epoch_failed', 'APCu settings invalidation failed: ' . $error->getMessage(),
                    $identity['table'] . ':' . $identity['name'], $read ? 'read-option-epoch' : 'write-option-epoch');
                return false;
            } finally { $wpdb->suppress_errors($previous); }
        }

        private function remember_option_epoch($identity, $value) {
            $this->apcu_option_epochs[$identity['name']] = (string) $value;
            if ($this->apcu_available()) { @apcu_store($this->apcu_prefix . $identity['name'], (string) $value); }
            return (string) $value;
        }

        private function get_option_epoch($group) {
            global $wpdb;
            $identity = $this->option_epoch_identity($group);
            if (null === $identity) { return ''; }
            if (isset($this->apcu_option_epochs[$identity['name']])) { return $this->apcu_option_epochs[$identity['name']]; }
            $sql = $wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $identity['table'], $identity['name']);
            $value = $this->option_epoch_query($identity, $sql, true);
            if (null === $value) {
                $token = sha1(uniqid('ultracache-options-', true));
                $inserted = $this->option_epoch_query($identity, $wpdb->prepare(
                    'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)', $identity['table'], $identity['name'], $token, 'off'));
                $value = 1 === $inserted ? $token : (false === $inserted ? false : $this->option_epoch_query($identity, $sql, true));
            }
            if (false !== $value && null !== $value) { return $this->remember_option_epoch($identity, $value); }
            // A failed coordination IO is an actual reported failure, not a
            // reason to disable a usable backend or an entire cache group.
            $found = false; $last = $this->apcu_available() ? apcu_fetch($this->apcu_prefix . $identity['name'], $found) : '';
            return $this->apcu_option_epochs[$identity['name']] = $found ? (string) $last : '';
        }

        private function uses_apcu_option_epochs() {
            return 'apcu' === $this->selected_backend || 'apcu' === $this->active_backend || 'apcu' === $this->fallback_backend_policy;
        }

        private function publish_option_epoch($group) {
            global $wpdb;
            $identity = $this->option_epoch_identity($group);
            if (null === $identity) { return true; }
            $token = sha1(uniqid('ultracache-options-', true));
            // Keep existing epochs current while another backend is selected;
            // entering APCu initializes a missing epoch before caching data.
            if ($this->uses_apcu_option_epochs()) {
                $sql = $wpdb->prepare('INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)',
                    $identity['table'], $identity['name'], $token, 'off');
            } else {
                $sql = $wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s', $identity['table'], $token, $identity['name']);
            }
            $result = $this->option_epoch_query($identity, $sql);
            if (false === $result) { return false; }
            if ($result > 0) { $this->remember_option_epoch($identity, $token); }
            return true;
        }

        /** Shared options invalidation accompanies a real explicit cache flush. */
        public function invalidate_option_epochs($group = null, $force = false) {
            global $wpdb;
            if (!$force && !$this->uses_apcu_option_epochs()) { return true; }
            if (null !== $group) { return $this->publish_option_epoch($this->normalize_group($group)); }
            $identity = $this->option_epoch_identity('options');
            if (null === $identity) { return true; }
            $sql = $wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name LIKE %s', $identity['table'],
                sha1(uniqid('ultracache-options-flush-', true)), $wpdb->esc_like('ultracache_apcu_epoch_') . '%');
            $result = $this->option_epoch_query($identity, $sql);
            if (false !== $result) { $this->apcu_option_epochs = array(); }
            return false !== $result;
        }

		private function harden_sqlite_file_permissions() {
			foreach (array($this->sqlite_path, $this->sqlite_path . '-wal', $this->sqlite_path . '-shm') as $path) {
				if (is_string($path) && '' !== $path && file_exists($path) && $this->is_cache_path($path)) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Hardens only validated SQLite files inside the UltraCache object-cache directory.
					@chmod($path, 0600);
				}
			}
		}

		private function get_sqlite_file_size($path) {
			if (!is_string($path) || '' === $path || !file_exists($path)) {
				return 0;
			}
			clearstatcache(true, $path);
			$size = filesize($path);
			return false === $size ? 0 : max(0, (int) $size);
		}

		private function acquire_sqlite_maintenance_lock() {
			$lock_path = $this->sqlite_path . '.maintenance.lock';
			if (!$this->is_cache_path($lock_path)) {
				return false;
			}

			$handle = ultracache_object_cache_safe_fopen($lock_path, 'c+');
			if (!is_resource($handle)) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Hardens a validated UltraCache SQLite maintenance lock before WP_Filesystem initialization.
			@chmod($lock_path, 0600);
			if (!@flock($handle, LOCK_EX | LOCK_NB)) {
				$this->release_sqlite_maintenance_lock($handle);
				return false;
			}

			return $handle;
		}

		private function release_sqlite_maintenance_lock($handle) {
			if (!is_resource($handle)) {
				return;
			}
			@flock($handle, LOCK_UN);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the validated native SQLite maintenance lock handle.
			@fclose($handle);
		}

		private function run_sqlite_checkpoint(SQLite3 $sqlite, $mode = 'PASSIVE') {
			$mode = strtoupper(trim((string) $mode));
			if (!in_array($mode, array('PASSIVE', 'TRUNCATE'), true)) {
				$mode = 'PASSIVE';
			}
			$result = $sqlite->querySingle('PRAGMA wal_checkpoint(' . $mode . ')', true);
			$columns = is_array($result) ? array_values($result) : array();
			$complete = count($columns) === 3 && 0 === (int) $columns[0] && (int) $columns[1] === (int) $columns[2];
			if ($complete) {
				$this->sqlite_last_checkpoint_at = time();
			}
			$this->harden_sqlite_file_permissions();
			return $complete;
		}

		private function checkpoint_sqlite_wal($mode = 'PASSIVE', $maintenance_lock = null) {
			if (!$this->sqlite_enabled || !($this->sqlite instanceof SQLite3)) {
				return false;
			}
			if (isset(self::$sqlite_recovery_owners[$this->sqlite_path])
				&& self::$sqlite_recovery_owners[$this->sqlite_path]['database'] === $this->sqlite) {
				$pending = &self::$sqlite_recovery_owners[$this->sqlite_path]['checkpoint'];
				if ('TRUNCATE' !== $pending) { $pending = $mode; }
				return false;
			}

			$owns_lock = !is_resource($maintenance_lock);
			$lock = $owns_lock ? $this->acquire_sqlite_maintenance_lock() : $maintenance_lock;
			if (!is_resource($lock)) {
				return false;
			}

			try {
				return $this->run_sqlite_checkpoint($this->sqlite, $mode);
			} catch (Throwable $e) {
				return false;
			} finally {
				if ($owns_lock) {
					$this->release_sqlite_maintenance_lock($lock);
				}
			}
		}

		private function get_sqlite_page_usage(SQLite3 $sqlite) {
			$page_size = max(512, (int) $sqlite->querySingle('PRAGMA page_size'));
			$page_count = max(0, (int) $sqlite->querySingle('PRAGMA page_count'));
			$free_pages = max(0, (int) $sqlite->querySingle('PRAGMA freelist_count'));
			$max_pages = max(1.0, floor(((float) $this->sqlite_database_max_bytes) / $page_size));

			return array(
				'page_size' => $page_size,
				'page_count' => $page_count,
				'free_pages' => min($page_count, $free_pages),
				'used_pages' => max(0, $page_count - $free_pages),
				'max_pages' => $max_pages,
			);
		}

		private function apply_sqlite_max_page_count(SQLite3 $sqlite) {
			$usage = $this->get_sqlite_page_usage($sqlite);
			$requested = sprintf('%.0f', (float) $usage['max_pages']);
			$applied = (float) $sqlite->querySingle('PRAGMA max_page_count=' . $requested);
			return $applied > 0 && $applied <= ((float) $usage['max_pages'] + 1.0);
		}

		private function ensure_sqlite_database_limit(SQLite3 $sqlite) {
			$usage = $this->get_sqlite_page_usage($sqlite);
			if ((float) $usage['page_count'] <= (float) $usage['max_pages']) {
				return $this->apply_sqlite_max_page_count($sqlite);
			}

			$lock = $this->acquire_sqlite_maintenance_lock();
			if (!is_resource($lock)) {
				$this->sqlite_error = 'SQLite database resize maintenance is already in progress.';
				return false;
			}

			try {
				if (!$sqlite->exec('DELETE FROM ultracache_object_cache')) {
					throw new RuntimeException('SQLite cache entries could not be cleared before reducing the database limit.');
				}
				$this->run_sqlite_checkpoint($sqlite, 'TRUNCATE');
				if (!$sqlite->exec('VACUUM')) {
					throw new RuntimeException('SQLite database could not be rebuilt for the reduced size limit.');
				}
				if (!$this->apply_sqlite_max_page_count($sqlite)) {
					throw new RuntimeException('SQLite maximum database size could not be applied after rebuilding the cache database.');
				}
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				$this->release_sqlite_maintenance_lock($lock);
			}
		}

		private function maintain_sqlite_capacity_before_write($incoming_bytes = 0) {
			if (!$this->is_sqlite_backend()) {
				return false;
			}

			$journal_size = $this->get_sqlite_file_size($this->sqlite_path . '-wal');
			if (
				$journal_size > (float) $this->sqlite_journal_target_bytes
				&& (time() - (int) $this->sqlite_last_checkpoint_at) >= 5
			) {
				$this->checkpoint_sqlite_wal('PASSIVE');
			}

			$usage = $this->get_sqlite_page_usage($this->sqlite);
			$incoming_pages = max(0.0, ceil(max(0.0, (float) $incoming_bytes) / max(1, (int) $usage['page_size']))) + 8.0;
			if (((float) $usage['used_pages'] + $incoming_pages) < (float) $usage['max_pages']) {
				return true;
			}

			$native_owner = isset(self::$sqlite_recovery_owners[$this->sqlite_path])
				&& self::$sqlite_recovery_owners[$this->sqlite_path]['database'] === $this->sqlite;
			// The actual SQLite write transaction already owns reclamation.
			// Its payload write must not depend on a second file mutex.
			$lock = $native_owner ? null : $this->acquire_sqlite_maintenance_lock();
			if (!$native_owner && !is_resource($lock)) {
				return true;
			}

			try {
				$now = time();
				$this->sqlite->exec('DELETE FROM ultracache_object_cache WHERE expires_at > 0 AND expires_at <= ' . $now);
				$usage = $this->get_sqlite_page_usage($this->sqlite);
				$write_safe_watermark = max(1.0, floor((float) $usage['max_pages'] - $incoming_pages - 8.0));
				$low_watermark = $write_safe_watermark;

				while ((float) $usage['used_pages'] > $low_watermark) {
					if (!$this->sqlite->exec('DELETE FROM ultracache_object_cache WHERE cache_id IN (SELECT cache_id FROM ultracache_object_cache ORDER BY updated_at ASC LIMIT 500)')) {
						break;
					}
					if ($this->sqlite->changes() < 1) {
						break;
					}
					$usage = $this->get_sqlite_page_usage($this->sqlite);
				}

				$this->checkpoint_sqlite_wal('PASSIVE', $lock);
				$usage = $this->get_sqlite_page_usage($this->sqlite);
				if (((float) $usage['used_pages'] + $incoming_pages) >= (float) $usage['max_pages']) {
					$this->sqlite_error = 'SQLite object-cache database capacity reached after cleanup.';
					return false;
				}

				$this->sqlite_error = '';
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				$this->release_sqlite_maintenance_lock($lock);
			}
		}

		private function configure_sqlite_runtime(SQLite3 $sqlite) {
			if (
				!$sqlite->exec('PRAGMA synchronous=NORMAL')
				|| !$sqlite->exec('PRAGMA temp_store=MEMORY')
				|| !$sqlite->exec('PRAGMA secure_delete=ON')
				|| !$sqlite->exec('PRAGMA wal_autocheckpoint=1000')
			) {
				return false;
			}

			$sqlite->querySingle('PRAGMA journal_size_limit=' . sprintf('%.0f', (float) $this->sqlite_journal_target_bytes));
			return true;
		}

		private function bootstrap_sqlite_backend() {
			if (isset(self::$sqlite_recovery_owners[$this->sqlite_path])) {
				self::$sqlite_recovery_owners[$this->sqlite_path]['participants'][spl_object_id($this)] = $this;
				$this->sqlite = self::$sqlite_recovery_owners[$this->sqlite_path]['database'];
				$this->sqlite_enabled = true; $this->sqlite_error = ''; $this->sqlite_journal_mode = 'wal';
				$this->active_backend = 'sqlite';
				return true;
			}
			$this->sqlite = null;
			$this->sqlite_enabled = false;
			$this->sqlite_journal_mode = '';

			if (!class_exists('SQLite3')) {
				$this->sqlite_error = 'PHP SQLite3 extension not loaded.';
				return false;
			}
			if (!$this->is_cache_path($this->sqlite_path)) {
				$this->sqlite_error = 'SQLite database path is outside the UltraCache object-cache directory.';
				return false;
			}

			$this->ensure_base_dir();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The cache directory is fixed by the generated drop-in configuration and validated by is_cache_path().
			if (!is_dir($this->cache_dir) || !is_writable($this->cache_dir)) {
				$this->sqlite_error = 'UltraCache object-cache directory is not writable.';
				return false;
			}

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped handler converts SQLite open warnings into exceptions and is restored immediately.
			set_error_handler(function ($severity, $message, $file = null, $line = null) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception context is not rendered as HTML output.
				throw new ErrorException($message, 0, $severity, (string) $file, (int) $line);
			});
			try {
				$sqlite = new SQLite3($this->sqlite_path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
				$sqlite->enableExceptions(true);
				$sqlite->busyTimeout(100);
				$journal_mode = strtolower((string) $sqlite->querySingle('PRAGMA journal_mode=WAL'));
				if ('wal' !== $journal_mode) {
					throw new RuntimeException('SQLite WAL journal mode could not be enabled.');
				}
				if (!$this->configure_sqlite_runtime($sqlite)) {
					throw new RuntimeException('SQLite runtime configuration failed.');
				}
				$schema_version = (int) $sqlite->querySingle('PRAGMA user_version');
				if ($schema_version < 1) {
					if (!$sqlite->exec('CREATE TABLE IF NOT EXISTS ultracache_object_cache (cache_id TEXT PRIMARY KEY NOT NULL, cache_scope TEXT NOT NULL, cache_group TEXT NOT NULL, payload BLOB NOT NULL, expires_at INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL)')) {
						throw new RuntimeException('SQLite object-cache table creation failed.');
					}
					if (!$sqlite->exec('CREATE INDEX IF NOT EXISTS ultracache_object_cache_scope_group ON ultracache_object_cache (cache_scope, cache_group)') || !$sqlite->exec('CREATE INDEX IF NOT EXISTS ultracache_object_cache_expiry ON ultracache_object_cache (expires_at)')) {
						throw new RuntimeException('SQLite object-cache index creation failed.');
					}
					if (!$sqlite->exec('PRAGMA user_version=1')) {
						throw new RuntimeException('SQLite object-cache schema version could not be stored.');
					}
				}
				if (!$this->ensure_sqlite_database_limit($sqlite)) {
					throw new RuntimeException('' !== (string) $this->sqlite_error ? (string) $this->sqlite_error : 'SQLite maximum database size could not be applied.');
				}
				$this->sqlite = $sqlite;
				$this->sqlite_enabled = true;
				$this->sqlite_journal_mode = $journal_mode;
				$this->sqlite_error = '';
				$this->active_backend = 'sqlite';
				$this->harden_sqlite_file_permissions();
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				if (isset($sqlite) && $sqlite instanceof SQLite3) {
					$sqlite->close();
				}
				$this->sqlite = null;
				$this->sqlite_enabled = false;
				$this->active_backend = 'runtime';
				return false;
			} finally {
				restore_error_handler();
			}
		}

		private function get_redis_connection_host() {
			$host = (string) $this->redis_host;
			if ($this->redis_use_tls && 0 !== strpos($host, 'tls://')) {
				$host = 'tls://' . ltrim($host, '/');
			}
			return $host;
		}

		private function is_redis_socket_target_allowed($host, $port) {
			$host = preg_replace('#^(?:tcp|tls|ssl)://#i', '', trim((string) $host));
			$host = trim((string) $host, " \t\n\r\0\x0B[]");
			$host_lc = strtolower($host);
			$port = (int) $port;

			// The drop-in only connects to the Redis endpoint saved in UltraCache settings.
			// External Redis infrastructure and custom ports are valid production setups.
			return '' !== $host_lc && $port > 0 && $port <= 65535 && false === strpos($host_lc, '/');
		}

		private function with_redis_error_handler($callback, $default = false, $failure_keys = null, $failure_group = '') {
			$started = microtime(true);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped handler converts Redis connection warnings into exceptions and is restored immediately.
			$previous = set_error_handler(function ($severity, $message, $file = null, $line = null) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception context is not rendered as HTML output.
				throw new ErrorException($message, 0, $severity, (string) $file, (int) $line);
			});
			try {
				return $callback();
			} catch (Throwable $e) {
				$this->redis_error = $e->getMessage();
                $operation = '';
                // Exception frames already exist. Read only the native method
                // name; command arguments may contain credentials or values.
                foreach ($e->getTrace() as $frame) {
                    if (in_array($frame['class'] ?? '', array('Redis', 'RedisCluster'), true)) {
                        $operation = strtoupper((string) ($frame['function'] ?? ''));
                        break;
                    }
                }
                $this->redis_last_failure_context = array(
                    'operation' => $operation,
                    'elapsedMs' => round((microtime(true) - $started) * 1000, 2),
                    'connectTimeoutMs' => (int) round($this->redis_connect_timeout * 1000),
                );
                if (null !== $failure_keys) {
                    // Failed reads need correlation, never raw keys or cached values.
                    $keys = (array) $failure_keys;
                    $this->redis_last_failure_context['keyCount'] = count($keys);
                    $this->redis_last_failure_context['keyHash'] = hash('sha256', implode("\0", $keys));
                    $this->redis_last_failure_context['groupHash'] = hash('sha256', (string) $failure_group);
                }
			} finally {
				restore_error_handler();
			}
			// A disconnected native client otherwise reconnects and waits again
			// on every cache operation. Command errors on a live connection (for
			// example a GET-only ACL rejecting MGET) keep their normal handling.
			if ($this->backend_adapter && $this->is_redis_backend() && !$this->redis->isConnected()) {
				$this->redis_enabled = false;
				$this->active_backend = 'runtime';
				$this->queue_runtime_error('redis_connection_lost', $this->redis_error, '', 'runtime-redis', '', $this->redis_last_failure_context);
				$this->bootstrap_configured_fallback();
				$this->reconcile_backend_recovery();
				$this->initialize_backend_adapter();
			}
			// Preserve this failed operation's result. An interrupted mutation
			// must not be replayed when its remote commit outcome is unknown.
			return $default;
		}

        private function record_cache_access($kind) {
            $this->stats[$kind]++;
        }



		public function add($key, $data, $group = 'default', $expire = 0) {
			if (!$this->validate_key($key, 'add')) {
				return false;
			}
			return $this->call_backend_mutation('add', array($key, $data, $group, $expire), $this->normalize_group($group));
		}

		public function replace($key, $data, $group = 'default', $expire = 0) {
			if (!$this->validate_key($key, 'replace')) {
				return false;
			}
			return $this->call_backend_mutation('replace', array($key, $data, $group, $expire), $this->normalize_group($group));
		}

		public function set($key, $data, $group = 'default', $expire = 0) {
			if (!$this->validate_key($key, 'set')) {
				return false;
			}
			return $this->call_backend_mutation('set', array($key, $data, $group, $expire), $this->normalize_group($group));
		}

		public function get($key, $group = 'default', $force = false, &$found = null) {
			if (!$this->validate_key($key, 'get')) {
				return false;
			}
            if ($force) {
                $identity = $this->option_epoch_identity($this->normalize_group($group));
                if (null !== $identity) { unset($this->apcu_option_epochs[$identity['name']]); }
            }
			return $this->backend_adapter->get($key, $group, $force, $found);
		}

		public function delete($key, $group = 'default', $deprecated = false) {
			if (!$this->validate_key($key, 'delete')) {
				return false;
			}
            $local = $this->call_backend_mutation('delete', array($key, $group), $this->normalize_group($group));
            if ($this->is_non_persistent_group($this->normalize_group($group))) { return $local; }
            $shared = $this->invalidate_option_epochs($group);
            return $local && $shared;
		}

		public function flush() {
            $local = $this->call_backend_mutation('flush', array());
            $shared = $this->invalidate_option_epochs();
            return $local && $shared;
		}

		public function flush_group($group) {
            $local = $this->call_backend_mutation('flush_group', array($group), $this->normalize_group($group));
            if ($this->is_non_persistent_group($this->normalize_group($group))) { return $local; }
            $shared = $this->invalidate_option_epochs($group);
            return $local && $shared;
		}

		public function incr($key, $offset = 1, $group = 'default') {
			if (!$this->validate_key($key, 'incr')) {
				return false;
			}
			return $this->call_backend_mutation('incr', array($key, $offset, $group), $this->normalize_group($group));
		}

		public function decr($key, $offset = 1, $group = 'default') {
			if (!$this->validate_key($key, 'decr')) {
				return false;
			}
			return $this->call_backend_mutation('decr', array($key, $offset, $group), $this->normalize_group($group));
		}



		private function should_suspend_cache_addition() {
			return function_exists('wp_suspend_cache_addition') && wp_suspend_cache_addition();
		}





		public function flush_runtime() {
            $this->apcu_option_epochs = array();
			return $this->backend_adapter->flush_runtime();
		}




		public function reset() {
			return $this->backend_adapter->reset_runtime();
		}

		private function reset_runtime_values() {
			foreach ($this->cache as $scope => $groups) {
				if (!is_array($groups)) {
					unset($this->cache[$scope]);
					continue;
				}
				foreach (array_keys($groups) as $group) {
					if (!$this->is_global_group($group)) {
						unset($this->cache[$scope][$group]);
					}
				}
				if (empty($this->cache[$scope])) {
					unset($this->cache[$scope]);
				}
			}
		}

		public function switch_to_blog($blog_id) {
			if ($this->multisite) {
				$this->blog_id = max(1, (int) $blog_id);
			}
			return true;
		}

		public function add_global_groups($groups) {
			foreach ((array) $groups as $group) {
				$group = $this->normalize_group($group);
				if (!in_array($group, $this->global_groups, true)) {
					$this->global_groups[] = $group;
				}
			}
		}

		public function add_non_persistent_groups($groups) {
			foreach ((array) $groups as $group) {
				$group = $this->normalize_group($group);
				if (!in_array($group, $this->non_persistent_groups, true)) {
					$this->non_persistent_groups[] = $group;
				}
			}
		}

		public function get_multiple($keys, $group = 'default', $force = false) {
			if ($this->is_redis_backend()) {
				$valid = array();
				$values = array();
				foreach ((array) $keys as $key) {
					if ($this->validate_key($key, 'get')) { $valid[] = $key; }
					$values[$key] = false;
				}
				foreach ($this->backend_adapter->get_multiple($valid, $group, $force) as $key => $value) {
					$values[$key] = $value;
				}
				return $values;
			}
			$values = array();
			foreach ((array) $keys as $key) {
				$found = false;
				$values[$key] = $this->get($key, $group, $force, $found);
			}
			return $values;
		}

		public function set_multiple($data, $group = 'default', $expire = 0) {
			$results = array();
			foreach ((array) $data as $key => $value) {
				$results[$key] = $this->set($key, $value, $group, $expire);
			}
			return $results;
		}

		public function add_multiple($data, $group = 'default', $expire = 0) {
			$results = array();
			foreach ((array) $data as $key => $value) {
				$results[$key] = $this->add($key, $value, $group, $expire);
			}
			return $results;
		}

		public function delete_multiple($keys, $group = 'default') {
			$results = array();
			foreach ((array) $keys as $key) {
				$results[$key] = $this->delete($key, $group);
			}
			return $results;
		}

		public function stats() {
			echo '<p>UltraCache Object Cache — Backend: ' . esc_html($this->active_backend) . ' — Hits: ' . (int) $this->stats['hits'] . ' Misses: ' . (int) $this->stats['misses'] . '</p>';
		}

		public function supports($feature) {
			return in_array((string) $feature, array(
				'get_multiple',
				'set_multiple',
				'add_multiple',
				'delete_multiple',
				'flush_group',
				'flush_runtime',
			), true);
		}

		public function is_valid_key($key) {
			return is_int($key) || (is_string($key) && '' !== trim($key));
		}

		private function validate_key($key, $method) {
			if ($this->is_valid_key($key)) {
				return true;
			}

			if (function_exists('_doing_it_wrong')) {
				$message = is_string($key)
					? 'Cache key must not be an empty string.'
					: 'Cache key must be an integer or a non-empty string, ' . gettype($key) . ' given.';
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.Security.EscapeOutput.OutputNotEscaped -- Core _doing_it_wrong() owns diagnostic rendering; values are fixed method/type descriptions, not direct HTML output.
				_doing_it_wrong('WP_Object_Cache::' . (string) $method, $message, '6.1.0');
			}

			return false;
		}


		private function detect_blog_id() {
			if (function_exists('get_current_blog_id')) {
				$blog_id = (int) get_current_blog_id();
				return $blog_id > 0 ? $blog_id : 1;
			}
			global $blog_id;
			return !empty($blog_id) ? (int) $blog_id : 1;
		}

		private function normalize_group($group) {
			$group = (string) $group;
			return '' === $group ? 'default' : $group;
		}

		private function normalize_key($key) {
			if (is_object($key) || is_array($key)) {
				$key = serialize($key);
			}
			return (string) $key;
		}

		private function is_non_persistent_group($group) {
			// Cleanup still uses Core's cache API after removing persistent data.
			return (defined('ULTRACACHE_UNINSTALL_IN_PROGRESS') && ULTRACACHE_UNINSTALL_IN_PROGRESS)
				|| in_array($group, $this->non_persistent_groups, true);
		}

		private function is_global_group($group) {
			return in_array($group, $this->global_groups, true);
		}

		private function get_group_blog_id($group) {
			return $this->is_global_group($group) ? 0 : (int) $this->blog_id;
		}

		private function get_scope_dir($group) {
			$scope = $this->is_global_group($group) ? 'global' : 'blog-' . (int) $this->blog_id;
			return rtrim($this->cache_dir, '/\\') . '/' . $this->payload_namespace . '/' . $scope;
		}

		private function get_group_dir($group) {
			$group = (string) $group;
			$group_slug = preg_replace('/[^A-Za-z0-9_.-]/', '-', $group);
			$group_slug = trim((string) $group_slug, '-');
			if ('' === $group_slug) {
				$group_slug = 'default';
			}
			$group_slug = substr($group_slug, 0, 80);
			$group_hash = function_exists('hash') ? hash('sha256', $group) : md5($group);
			return $this->get_scope_dir($group) . '/' . $group_slug . '-' . substr((string) $group_hash, 0, 12);
		}

		private function get_file_path($key, $group, $create_directory = true) {
			$dir = $this->get_group_dir($group);
			if (!$this->is_cache_path($dir)) {
				return false;
			}
			if (!$create_directory && !is_dir($dir)) {
				return false;
			}
			if (!is_dir($dir) && !ultracache_object_cache_safe_mkdir($dir, 0700, true) && !is_dir($dir)) {
				return false;
			}
			return $dir . '/' . sha1($key) . '.cache';
		}

		private function normalize_cache_dir($dir) {
			$dir = is_string($dir) ? trim($dir) : '';
			if ('' === $dir) {
				return '';
			}
			$normalized = str_replace('\\', '/', $dir);
			$normalized = preg_replace('#/+#', '/', $normalized);
			return rtrim((string) $normalized, '/');
		}

		private function resolve_path_for_comparison($path, $must_exist) {
			$path = is_string($path) ? trim($path) : '';
			if ('' === $path) {
				return '';
			}

			if (function_exists('realpath')) {
				$real = @realpath($path);
				if (is_string($real) && '' !== $real) {
					return $this->normalize_cache_dir($real);
				}
				if (!$must_exist) {
					$parent = dirname($path);
					$leaf = basename($path);
					$real_parent = @realpath($parent);
					if (is_string($real_parent) && '' !== $real_parent && '' !== $leaf && '.' !== $leaf && '..' !== $leaf) {
						return $this->normalize_cache_dir(rtrim($real_parent, '/\\') . DIRECTORY_SEPARATOR . $leaf);
					}
				}
				if ($must_exist) {
					return '';
				}
			}

			return $this->normalize_cache_dir($path);
		}

		private function is_path_within_base($path, $base, $must_exist) {
			$resolved_path = $this->resolve_path_for_comparison($path, (bool) $must_exist);
			$resolved_base = $this->resolve_path_for_comparison($base, true);
			if ('' === $resolved_path || '' === $resolved_base) {
				return false;
			}
			return $resolved_path === $resolved_base || 0 === strpos($resolved_path, $resolved_base . '/');
		}

		private function is_cache_path($path) {
			$path = is_string($path) ? trim($path) : '';
			if ('' === $path) {
				return false;
			}
			return $this->is_path_within_base($path, $this->cache_dir, false);
		}

		private function ensure_base_dir() {
			if (!is_dir($this->cache_dir)) {
				ultracache_object_cache_safe_mkdir($this->cache_dir, 0700, true);
			}
			$locks = $this->get_disk_lock_dir();
			if (!is_dir($locks)) { ultracache_object_cache_safe_mkdir($locks, 0700, true); }
			$index = rtrim($this->cache_dir, '/\\') . '/index.php';
			if (!file_exists($index)) {
				ultracache_object_cache_safe_file_put_contents($index, "<?php\n// Silence is golden.\n");
			}
			$htaccess = rtrim($this->cache_dir, '/\\') . '/.htaccess';
			if (!file_exists($htaccess)) {
				ultracache_object_cache_safe_file_put_contents($htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
			}
			$web_config = rtrim($this->cache_dir, '/\\') . '/web.config';
			if (!file_exists($web_config)) {
				ultracache_object_cache_safe_file_put_contents($web_config, '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs=""/><add accessType="Deny" users="*"/></authorization></security></system.webServer></configuration>');
			}
		}

		private function set_runtime_value($key, $group, $value) {
			$scope = $this->get_runtime_scope($group);
			if (!isset($this->cache[$scope]) || !is_array($this->cache[$scope])) {
				$this->cache[$scope] = array();
			}
			if (!isset($this->cache[$scope][$group]) || !is_array($this->cache[$scope][$group])) {
				$this->cache[$scope][$group] = array();
			}
			$this->cache[$scope][$group][$key] = $this->copy_value($value);
		}

		private function get_runtime_scope($group) {
			return $this->get_redis_scope($group);
		}

		private function runtime_has($key, $group) {
			$scope = $this->get_runtime_scope($group);
			return isset($this->cache[$scope][$group]) && array_key_exists($key, $this->cache[$scope][$group]);
		}

		private function copy_value($value) {
			return is_object($value) ? clone $value : $value;
		}

		private function is_redis_backend() {
			return 'redis' === $this->active_backend && $this->redis_enabled && $this->redis instanceof Redis;
		}

		private function is_apcu_backend() {
			return 'apcu' === $this->active_backend && $this->apcu_enabled && $this->apcu_available();
		}

		private function is_sqlite_backend() {
			return 'sqlite' === $this->active_backend && $this->sqlite_enabled && $this->sqlite instanceof SQLite3;
		}

		private function build_apcu_prefix() {
			$seed = __ULTRACACHE_SITE_NAMESPACE_SEED__ . '|' . (string) $this->redis_prefix;
			$hash = function_exists('hash') ? hash('sha256', 'ultracache-apcu|' . $seed) : md5('ultracache-apcu|' . $seed);
			return 'ultracache_apcu:' . substr((string) $hash, 0, 16) . ':';
		}

		private function get_apcu_namespace() {
			if (!$this->apcu_available()) {
				return '';
			}
			$key = $this->apcu_prefix . 'namespace';
			$success = false;
			$namespace = apcu_fetch($key, $success);
			if ($success && is_string($namespace) && '' !== $namespace) {
				return $namespace;
			}
			if ('' === $this->apcu_namespace_fallback) {
				$this->apcu_namespace_fallback = sha1(uniqid('ultracache-apcu-', true));
			}
			$namespace = $this->apcu_namespace_fallback;
			@apcu_add($key, $namespace);
			$stored = apcu_fetch($key, $success);
			return ($success && is_string($stored) && '' !== $stored) ? $stored : $namespace;
		}

		private function get_apcu_group_version($group) {
			if (!$this->apcu_available()) {
				return '1';
			}
			$key = $this->apcu_prefix . 'group_version:' . $this->get_redis_scope($group) . ':' . $this->get_redis_group_slug($group);
			$success = false;
			$version = apcu_fetch($key, $success);
			if ($success && is_scalar($version) && '' !== (string) $version) {
				return (string) $version;
			}
			@apcu_add($key, '1');
			return '1';
		}

		private function get_apcu_key($key, $group) {
            $epoch = in_array($group, array('options', 'site-options'), true) ? hash('sha256', $this->get_option_epoch($group)) . ':' : '';
			return $this->apcu_prefix . 'record-v2:' . $this->get_apcu_namespace() . ':' . $epoch . $this->get_apcu_group_version($group) . ':' . $this->get_redis_scope($group) . ':' . $this->get_redis_group_slug($group) . ':' . sha1($key);
		}

		private function prepare_apcu_payload_data($payload) {
			if (!$this->is_apcu_backend() || !is_array($payload)) {
				return false;
			}

			$value = $payload['value'] ?? null;
			if ($this->payload_contains_complex_types($value)) {
				return false;
			}

			try {
				$serialized = serialize($payload);
			} catch (Throwable $e) {
				$this->report_payload_serialization_error($e);
				return false;
			}
			if (!is_string($serialized) || '' === $serialized) {
				return false;
			}

			$envelope = $this->build_signed_envelope($serialized);
			if (!is_array($envelope)) {
				return false;
			}
			try {
				$data = serialize($envelope);
			} catch (Throwable $e) {
				return false;
			}
			return (is_string($data) && '' !== $data) ? $data : false;
		}

        /** APCu CAS operates on integers; signed value revisions remain immutable. */
        private function get_apcu_record_head($data_key) {
            $found = false;
            $revision = apcu_fetch($data_key, $found);
            if (!$found) { return null; }
            if (is_int($revision) && $revision > 0) { return $revision; }
            $this->queue_runtime_error('apcu_record_invalid', 'APCu value head is not a native integer revision.', $data_key, 'read-head');
            return false;
        }

        private function create_apcu_revision($data_key, $previous = null) {
            try {
                do { $revision = random_int(1, PHP_INT_MAX); } while ($revision === $previous);
                return $revision;
            } catch (Throwable $error) {
                $this->queue_runtime_error('apcu_revision_failed', $error->getMessage(), $data_key, 'create-revision');
                return false;
            }
        }

        private function get_apcu_revision_key($data_key, $revision) {
            return $data_key . ':value:' . (string) $revision;
        }

        private function read_apcu_record($data_key, $key, $group, $restore_objects = true) {
            while (true) {
                $revision = $this->get_apcu_record_head($data_key);
                if (false === $revision) { return array('revision' => false, 'payload' => false); }
                if (null === $revision) { return array('revision' => $revision, 'payload' => false); }
                $found = false;
                $data = apcu_fetch($this->get_apcu_revision_key($data_key, $revision), $found);
                $payload = $found ? $this->decode_signed_cache_payload($data, $key, $group, $restore_objects) : false;
                if (is_array($payload) && !empty($payload['expires_at']) && (int) $payload['expires_at'] <= time()) { $payload = false; }
                // A writer may have retired the revision between our two reads.
                // Retry that real change instead of treating it as an absent key.
                if (false === $payload && $this->get_apcu_record_head($data_key) !== $revision) { continue; }
                return array('revision' => $revision, 'payload' => $payload);
            }
        }

        /** Publish exactly the version read, without a live-worker lease or lock. */
        private function publish_apcu_record($data_key, $expected, $data, $ttl) {
            if (!function_exists('apcu_cas')) { return 'unavailable'; }
            // Allocate a unique head before the value. The final CAS cannot
            // expunge its body or reuse a head from a cleared cache incarnation.
            if (null === $expected) {
                $initial = $this->create_apcu_revision($data_key);
                if (false === $initial) { return 'unavailable'; }
                if (!@apcu_add($data_key, $initial, 0)) {
                    $current = $this->get_apcu_record_head($data_key);
                    if (null !== $current && false !== $current) { return 'conflict'; }
                    $this->queue_runtime_error('apcu_head_write_failed', 'APCu could not allocate the value head.', $data_key, 'allocate-head');
                    return 'unavailable';
                }
                $expected = $initial;
            }
            do {
                $revision = $this->create_apcu_revision($data_key, $expected);
                if (false === $revision) { return 'unavailable'; }
                $body_key = $this->get_apcu_revision_key($data_key, $revision);
                $staged = @apcu_add($body_key, $data, max(0, (int) $ttl));
                if (!$staged && !apcu_exists($body_key)) {
                    $this->queue_runtime_error('apcu_revision_write_failed', 'APCu could not store the complete signed value revision.', $data_key, 'stage-revision');
                    return 'unavailable';
                }
            } while (!$staged);
            $published = @apcu_cas($data_key, $expected, $revision);
            if (!$published) {
                @apcu_delete($body_key);
                $current = $this->get_apcu_record_head($data_key);
                if (null === $current) { return 'evicted'; }
                if (false === $current || $current === $expected) {
                    $this->queue_runtime_error('apcu_head_write_failed', 'APCu could not publish the value revision.', $data_key, 'publish-head');
                    return 'unavailable';
                }
                return 'conflict';
            }
            if (is_int($expected) && $expected > 0) { @apcu_delete($this->get_apcu_revision_key($data_key, $expected)); }
            return 'stored';
        }

        /** Healthy conflicts continue; actual failed publications use the selected three attempts. */
        private function retry_apcu_publication(&$result, &$failures, $data_key) {
            if ('conflict' === $result) { return true; }
            if (!in_array($result, array('evicted', 'unavailable'), true)) { return false; }
            if (++$failures < 3) { return true; }
            if ('evicted' === $result) {
                $this->queue_runtime_error('apcu_record_evicted', 'APCu removed the value head during three actual publication attempts.', $data_key, 'publish-head');
            }
            $result = 'unavailable';
            return false;
        }

        private function write_apcu_payload($key, $group, $payload, $expire, $data = null) {
            if (null === $data) { $data = $this->prepare_apcu_payload_data($payload); }
            if (!is_string($data) || '' === $data) { return false; }
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $expire, $data), false);
            }
            $data_key = $this->get_apcu_key($key, $group);
            $publication_failures = 0;
            do {
                $head = $this->get_apcu_record_head($data_key);
                if (false === $head) { return false; }
                $result = $this->publish_apcu_record($data_key, $head, $data, $expire);
            } while ($this->retry_apcu_publication($result, $publication_failures, $data_key));
            return 'stored' === $result;
        }

        private function add_apcu_payload($key, $group, $payload, $expire, $data = null) {
            if (!$this->is_apcu_backend()) { return 'unavailable'; }
            if (null === $data) { $data = $this->prepare_apcu_payload_data($payload); }
            if (!is_string($data) || '' === $data) { return 'unsupported'; }
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $expire, $data), 'contended');
            }
            $data_key = $this->get_apcu_key($key, $group);
            $publication_failures = 0;
            do {
                $record = $this->read_apcu_record($data_key, $key, $group, false);
                if (false === $record['revision']) { return 'unavailable'; }
                if (is_array($record['payload'])) { return 'exists'; }
                $result = $this->publish_apcu_record($data_key, $record['revision'], $data, $expire);
            } while ($this->retry_apcu_publication($result, $publication_failures, $data_key));
            return $result;
        }

        private function replace_apcu_payload($key, $group, $payload, $expire, $data = null) {
            if (!$this->is_apcu_backend()) { return 'unavailable'; }
            if (null === $data) { $data = $this->prepare_apcu_payload_data($payload); }
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $expire, $data), 'contended');
            }
            $data_key = $this->get_apcu_key($key, $group);
            $publication_failures = 0;
            do {
                $record = $this->read_apcu_record($data_key, $key, $group, false);
                if (false === $record['revision']) { return 'unavailable'; }
                if (!is_array($record['payload'])) { return 'missing'; }
                if (!is_string($data) || '' === $data) {
                    return $this->delete_apcu_payload($key, $group) ? 'unsupported_existing' : 'unavailable';
                }
                $result = $this->publish_apcu_record($data_key, $record['revision'], $data, $expire);
            } while ($this->retry_apcu_publication($result, $publication_failures, $data_key));
            return $result;
        }

        private function mutate_apcu_numeric_payload($key, $group, $offset, $decrement, $runtime_present = false, $runtime_value = null, $runtime_authoritative = false) {
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), array('status' => 'contended'));
            }
            if (!$this->is_apcu_backend()) { return array('status' => 'unavailable'); }
            $data_key = $this->get_apcu_key($key, $group);
            $publication_failures = 0;
            do {
                $record = $this->read_apcu_record($data_key, $key, $group, false);
                if (false === $record['revision']) { return array('status' => 'unavailable'); }
                $payload = $record['payload'];
                $persistent_exists = is_array($payload) && array_key_exists('value', $payload);
                if (!$persistent_exists && !($runtime_present && $runtime_authoritative)) { return array('status' => 'missing'); }
                $base_value = $runtime_present && $runtime_authoritative ? $runtime_value : $payload['value'];
                if (!is_numeric($base_value)) { $base_value = 0; }
                $value = max(0, $decrement ? $base_value - (int) $offset : $base_value + (int) $offset);
                if (!$persistent_exists) { $payload = $this->build_payload($key, $group, $runtime_value, 0); }
                $expires_at = (int) ($payload['expires_at'] ?? 0);
                $ttl = $expires_at > 0 ? $expires_at - time() : 0;
                if ($expires_at > 0 && $ttl <= 0) { return array('status' => 'missing'); }
                $payload['value'] = $value;
                $data = $this->prepare_apcu_payload_data($payload);
                if (!is_string($data) || '' === $data) { return array('status' => 'unsupported'); }
                $result = $this->publish_apcu_record($data_key, $record['revision'], $data, $ttl);
            } while ($this->retry_apcu_publication($result, $publication_failures, $data_key));
            return 'stored' === $result ? array('status' => 'stored', 'value' => $value) : array('status' => $result);
        }

        private function read_apcu_payload($key, $group) {
            $this->persistent_read_failed = true;
            if (!$this->is_apcu_backend() || !$this->apcu_available()) { return false; }
            $record = $this->read_apcu_record($this->get_apcu_key($key, $group), $key, $group);
            $this->persistent_read_failed = false === $record['revision'];
            return $record['payload'];
        }

        private function delete_apcu_payload($key, $group) {
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), false);
            }
            if (!$this->apcu_enabled) { return true; }
            if (!$this->apcu_available() || !function_exists('apcu_cas')) { return false; }
            $data_key = $this->get_apcu_key($key, $group);
            while (true) {
                $head = $this->get_apcu_record_head($data_key);
                if (false === $head) { return false; }
                if (null === $head) { return true; }
                // An empty revision is a unique tombstone. Reusing zero would
                // allow ABA across a real cache expunge and a later deletion.
                $empty = $this->create_apcu_revision($data_key, $head);
                if (false === $empty) { return false; }
                if (@apcu_cas($data_key, $head, $empty)) {
                    @apcu_delete($this->get_apcu_revision_key($data_key, $head));
                    return true;
                }
                if ($this->get_apcu_record_head($data_key) === $head) {
                    $this->queue_runtime_error('apcu_delete_failed', 'APCu could not remove the value revision.', $data_key, 'delete-head');
                    return false;
                }
            }
        }

		private function flush_apcu_group($group) {
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), false);
            }
			if (!$this->apcu_enabled) {
				return true;
			}
			if (!$this->apcu_available()) {
				return false;
			}
			$key = $this->apcu_prefix . 'group_version:' . $this->get_redis_scope($group) . ':' . $this->get_redis_group_slug($group);
			return $this->publish_apcu_invalidation($key, sha1(uniqid('ultracache-apcu-group-', true)));
		}

		private function flush_apcu_cache() {
            if ($this->needs_apcu_recovery_ownership()) {
                return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), false);
            }
			if (!$this->apcu_enabled) {
				return true;
			}
			if (!$this->apcu_available()) {
				return false;
			}
			return $this->publish_apcu_invalidation($this->apcu_prefix . 'namespace', sha1(uniqid('ultracache-apcu-flush-', true)));
		}

		private function publish_apcu_invalidation($key, $version) {
			if (!@apcu_store($key, $version)) {
				return false;
			}
			$found = false;
			return apcu_fetch($key, $found) === $version && $found;
		}

		private function get_redis_scope($group) {
			return $this->payload_namespace . ':' . ($this->is_global_group($group) ? 'global' : 'blog-' . (int) $this->blog_id);
		}

		private function get_redis_group_slug($group) {
			// Versioned identity: lossy slugs let distinct groups evict/flush each other.
			// New readers deliberately miss legacy keys rather than reuse collisions.
			return 'group-v2-' . hash('sha256', (string) $group);
		}

		private function get_redis_key($key, $group) {
			return $this->redis_prefix . $this->get_redis_scope($group) . ':' . $this->get_redis_group_slug($group) . ':' . sha1($key);
		}

		private function get_redis_group_match($group) {
			return $this->escape_redis_match_literal($this->redis_prefix . $this->get_redis_scope($group) . ':' . $this->get_redis_group_slug($group) . ':') . '*';
		}

		private function escape_redis_match_literal($value) {
			return strtr((string) $value, array('\\' => '\\\\', '*' => '\\*', '?' => '\\?', '[' => '\\[', ']' => '\\]'));
		}

		private function get_redis_prefix_match() {
			// Retained requests own only their compiled storage incarnation.
			// An older flush must never erase a freshly initialized generation.
			return $this->escape_redis_match_literal($this->redis_prefix . $this->payload_namespace . ':') . '*';
		}

		private function build_payload($key, $group, $data, $expire) {
			$expires_at = ((int) $expire > 0) ? (time() + (int) $expire) : 0;
			return array(
				'key'        => $key,
				'group'      => $group,
				'blog_id'    => $this->get_group_blog_id($group),
				'expires_at' => $expires_at,
				'value'      => $data,
			);
		}

		private function payload_contains_complex_types($value) {
			// PHP serialization supports deep arrays, shared references and cycles.
			// Visit each actual array reference once instead of guessing from depth.
			// Objects retain their native serialization hooks in the caller.
			$pending = array($value);
			$seen = array();
			while ($pending) {
				$current = array_pop($pending);
				if (is_resource($current) || $current instanceof Closure) {
					$this->report_unserializable_payload_type($current); return true;
				}
				if (!is_array($current)) { continue; }
				foreach ($current as $key => $item) {
					if (is_resource($item) || $item instanceof Closure) {
						$this->report_unserializable_payload_type($item); return true;
					}
					if (!is_array($item)) { continue; }
					$reference = ReflectionReference::fromArrayElement($current, $key);
					if (null !== $reference) {
						$id = $reference->getId();
						if (isset($seen[$id])) { continue; }
						$seen[$id] = true;
					}
					$pending[] = $item;
				}
			}
			return false;
		}


		private function report_unserializable_payload_type($value) {
			$resource = is_resource($value);
			$message = $resource
				? 'Object-cache payload was not persisted: PHP resource (' . get_resource_type($value) . ') cannot be preserved by serialization.'
				: 'Object-cache payload was not persisted: PHP cannot serialize a Closure.';
			$this->queue_runtime_error($resource ? 'payload_unsupported_resource' : 'payload_unsupported_closure', $message, '', 'serialize');
		}

		private function report_payload_serialization_error(Throwable $error) {
			$message = $error->getMessage();
			$this->queue_runtime_error('payload_serialization_failed',
				'Object-cache payload was not persisted: ' . get_class($error) . ': ' . $message,
				$error->getFile(), 'serialize', get_class($error) . '|' . $error->getLine() . '|' . $message);
			return $message;
		}

		private function get_sqlite_cache_id($key, $group) {
			$scope = $this->get_redis_scope($group);
			$material = $scope . "\0" . $group . "\0" . $key;
			return function_exists('hash') ? hash('sha256', $material) : md5($material);
		}

		private function prepare_sqlite_payload_data($payload) {
			if (!$this->is_sqlite_backend() || !is_array($payload)) {
				return false;
			}
			if ($this->payload_contains_complex_types($payload['value'] ?? null)) {
				$this->sqlite_error = 'SQLite payload skipped: unsupported resource or closure.';
				return false;
			}
			try {
				$serialized = serialize($payload);
			} catch (Throwable $e) {
				$this->sqlite_error = $this->report_payload_serialization_error($e);
				return false;
			}
			if (!is_string($serialized) || '' === $serialized) {
				$this->sqlite_error = 'SQLite payload serialization failed.';
				return false;
			}
			$envelope = $this->build_signed_envelope($serialized);
			if (!is_array($envelope)) {
				$this->sqlite_error = 'SQLite payload skipped: envelope signing failed.';
				return false;
			}
			$data = serialize($envelope);
			if (!is_string($data) || '' === $data) {
				$this->sqlite_error = 'SQLite envelope serialization failed.';
				return false;
			}

			return array(
				'data'       => $data,
				'expires_at' => (int) ($payload['expires_at'] ?? 0),
			);
		}

		private function write_sqlite_payload($key, $group, $payload, $prepared = null) {
			// Run application serialization before acquiring shared write ownership.
			if (null === $prepared) { $prepared = $this->prepare_sqlite_payload_data($payload); }
			if (!is_array($prepared)) {
				return false;
			}
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, array($key, $group, $payload, $prepared));
			}

			if (!$this->maintain_sqlite_capacity_before_write(strlen($prepared['data']))) {
				return false;
			}

			$statement = null;
			$result = null;
			try {
				$statement = $this->sqlite->prepare('INSERT OR REPLACE INTO ultracache_object_cache (cache_id, cache_scope, cache_group, payload, expires_at, updated_at) VALUES (:cache_id, :cache_scope, :cache_group, :payload, :expires_at, :updated_at)');
				$statement->bindValue(':cache_id', $this->get_sqlite_cache_id($key, $group), SQLITE3_TEXT);
				$statement->bindValue(':cache_scope', $this->get_redis_scope($group), SQLITE3_TEXT);
				$statement->bindValue(':cache_group', $group, SQLITE3_TEXT);
				$statement->bindValue(':payload', $prepared['data'], SQLITE3_BLOB);
				$statement->bindValue(':expires_at', (int) $prepared['expires_at'], SQLITE3_INTEGER);
				$statement->bindValue(':updated_at', time(), SQLITE3_INTEGER);
				$result = $statement->execute();
				$stored = false !== $result && $this->sqlite->changes() > 0;
				if (!$stored) {
					throw new RuntimeException('SQLite object-cache write did not persist the cache entry.');
				}
				$this->sqlite_error = '';
				$this->harden_sqlite_file_permissions();
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
		}

		private function add_sqlite_payload($key, $group, $payload, $prepared = null) {
			// Run application serialization before acquiring shared write ownership.
			if (null === $prepared) { $prepared = $this->prepare_sqlite_payload_data($payload); }
			if (!is_array($prepared)) {
				return false;
			}
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, array($key, $group, $payload, $prepared));
			}

			if (!$this->maintain_sqlite_capacity_before_write(strlen($prepared['data']))) {
				return false;
			}

			$delete_statement = null;
			$delete_result = null;
			$insert_statement = null;
			$insert_result = null;
			$transaction = null;
			try {
				$transaction = $this->begin_sqlite_payload_transaction();

				$cache_id = $this->get_sqlite_cache_id($key, $group);
				$delete_statement = $this->sqlite->prepare('DELETE FROM ultracache_object_cache WHERE cache_id = :cache_id AND expires_at > 0 AND expires_at <= :now');
				$delete_statement->bindValue(':cache_id', $cache_id, SQLITE3_TEXT);
				$delete_statement->bindValue(':now', time(), SQLITE3_INTEGER);
				$delete_result = $delete_statement->execute();
				if ($delete_result instanceof SQLite3Result) {
					$delete_result->finalize();
					$delete_result = null;
				}
				$delete_statement->close();
				$delete_statement = null;

				$insert_statement = $this->sqlite->prepare('INSERT OR IGNORE INTO ultracache_object_cache (cache_id, cache_scope, cache_group, payload, expires_at, updated_at) VALUES (:cache_id, :cache_scope, :cache_group, :payload, :expires_at, :updated_at)');
				$insert_statement->bindValue(':cache_id', $cache_id, SQLITE3_TEXT);
				$insert_statement->bindValue(':cache_scope', $this->get_redis_scope($group), SQLITE3_TEXT);
				$insert_statement->bindValue(':cache_group', $group, SQLITE3_TEXT);
				$insert_statement->bindValue(':payload', $prepared['data'], SQLITE3_BLOB);
				$insert_statement->bindValue(':expires_at', (int) $prepared['expires_at'], SQLITE3_INTEGER);
				$insert_statement->bindValue(':updated_at', time(), SQLITE3_INTEGER);
				$insert_result = $insert_statement->execute();
				$stored = false !== $insert_result && $this->sqlite->changes() > 0;
				if ($insert_result instanceof SQLite3Result) {
					$insert_result->finalize();
					$insert_result = null;
				}
				$insert_statement->close();
				$insert_statement = null;

				$this->finish_sqlite_payload_transaction($transaction, true); $transaction = null;

				$this->sqlite_error = '';
				$this->harden_sqlite_file_permissions();
				return $stored;
			} catch (Throwable $e) {
				try {
					$this->finish_sqlite_payload_transaction($transaction, false);
				} catch (Throwable $rollback_error) {
					// The original SQLite exception remains the actionable error.
				}
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($delete_result instanceof SQLite3Result) {
					$delete_result->finalize();
				}
				if ($delete_statement instanceof SQLite3Stmt) {
					$delete_statement->close();
				}
				if ($insert_result instanceof SQLite3Result) {
					$insert_result->finalize();
				}
				if ($insert_statement instanceof SQLite3Stmt) {
					$insert_statement->close();
				}
			}
		}

		private function replace_sqlite_payload($key, $group, $payload, $prepared = null) {
			// Run application serialization before acquiring shared write ownership.
			if (null === $prepared) { $prepared = $this->prepare_sqlite_payload_data($payload); }
			if (!is_array($prepared)) {
				return false;
			}
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, array($key, $group, $payload, $prepared));
			}

			if (!$this->maintain_sqlite_capacity_before_write(strlen($prepared['data']))) {
				return false;
			}

			$statement = null;
			$result = null;
			try {
				$statement = $this->sqlite->prepare('UPDATE ultracache_object_cache SET cache_scope = :cache_scope, cache_group = :cache_group, payload = :payload, expires_at = :expires_at, updated_at = :updated_at WHERE cache_id = :cache_id AND (expires_at = 0 OR expires_at > :now)');
				$statement->bindValue(':cache_scope', $this->get_redis_scope($group), SQLITE3_TEXT);
				$statement->bindValue(':cache_group', $group, SQLITE3_TEXT);
				$statement->bindValue(':payload', $prepared['data'], SQLITE3_BLOB);
				$statement->bindValue(':expires_at', (int) $prepared['expires_at'], SQLITE3_INTEGER);
				$statement->bindValue(':updated_at', time(), SQLITE3_INTEGER);
				$statement->bindValue(':cache_id', $this->get_sqlite_cache_id($key, $group), SQLITE3_TEXT);
				$statement->bindValue(':now', time(), SQLITE3_INTEGER);
				$result = $statement->execute();
				$stored = false !== $result && $this->sqlite->changes() > 0;
				$this->sqlite_error = '';
				$this->harden_sqlite_file_permissions();
				return $stored;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
		}

		private function mutate_sqlite_numeric_payload($key, $group, $offset, $decrement, $runtime_present = false, $runtime_value = null) {
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, func_get_args());
			}
			if (!$this->maintain_sqlite_capacity_before_write()) {
				return false;
			}

			$statement = null;
			$result = null;
			$transaction = null;
			try {
				$transaction = $this->begin_sqlite_payload_transaction();

				// Numeric updates do not need application hooks inside BEGIN IMMEDIATE.
				$payload = $this->read_sqlite_payload($key, $group, false);
				$persistent_exists = is_array($payload) && array_key_exists('value', $payload);
				if (!$persistent_exists) {
					$this->finish_sqlite_payload_transaction($transaction, false); $transaction = null;
					return false;
				}

				// BEGIN IMMEDIATE protects the latest committed value, not a stale
				// request-local copy retained before another worker updated/deleted it.
				$base_value = $payload['value'];
				if (!is_numeric($base_value)) {
					$base_value = 0;
				}
				$value = $decrement
					? $base_value - (int) $offset
					: $base_value + (int) $offset;
				if ($value < 0) {
					$value = 0;
				}

				$payload['value'] = $value;
				$prepared = $this->prepare_sqlite_payload_data($payload);
				if (!is_array($prepared)) {
					$this->finish_sqlite_payload_transaction($transaction, false); $transaction = null;
					return false;
				}

				$statement = $this->sqlite->prepare('INSERT OR REPLACE INTO ultracache_object_cache (cache_id, cache_scope, cache_group, payload, expires_at, updated_at) VALUES (:cache_id, :cache_scope, :cache_group, :payload, :expires_at, :updated_at)');
				$statement->bindValue(':cache_id', $this->get_sqlite_cache_id($key, $group), SQLITE3_TEXT);
				$statement->bindValue(':cache_scope', $this->get_redis_scope($group), SQLITE3_TEXT);
				$statement->bindValue(':cache_group', $group, SQLITE3_TEXT);
				$statement->bindValue(':payload', $prepared['data'], SQLITE3_BLOB);
				$statement->bindValue(':expires_at', (int) $prepared['expires_at'], SQLITE3_INTEGER);
				$statement->bindValue(':updated_at', time(), SQLITE3_INTEGER);
				$result = $statement->execute();
				if (false === $result || $this->sqlite->changes() < 1) {
					throw new RuntimeException('SQLite numeric mutation did not update the cache entry.');
				}
				if ($result instanceof SQLite3Result) {
					$result->finalize();
					$result = null;
				}
				$statement->close();
				$statement = null;
				$this->finish_sqlite_payload_transaction($transaction, true); $transaction = null;

				$this->sqlite_error = '';
				$this->harden_sqlite_file_permissions();
				$this->set_runtime_value($key, $group, $value);
				return $value;
			} catch (Throwable $e) {
				try {
					$this->finish_sqlite_payload_transaction($transaction, false);
				} catch (Throwable $rollback_error) {
					// The original SQLite exception remains the actionable error.
				}
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
		}

		private function read_sqlite_payload($key, $group, $restore_objects = true) {
			if ($this->is_sqlite_backend() && isset(self::$sqlite_recovery_owners[$this->sqlite_path])
				&& self::$sqlite_recovery_owners[$this->sqlite_path]['database'] !== $this->sqlite) {
				return $this->with_sqlite_write_transaction(function () use ($key, $group, $restore_objects) {
					return $this->read_sqlite_payload($key, $group, $restore_objects);
				});
			}
			$this->persistent_read_failed = true;
			if (!$this->is_sqlite_backend()) {
				return false;
			}
			$statement = null;
			$result = null;
			try {
				$statement = $this->sqlite->prepare('SELECT payload, expires_at FROM ultracache_object_cache WHERE cache_id = :cache_id LIMIT 1');
				$statement->bindValue(':cache_id', $this->get_sqlite_cache_id($key, $group), SQLITE3_TEXT);
				$result = $statement->execute();
				$row = $result->fetchArray(SQLITE3_ASSOC);
				// SQLITE_DONE (101) is a normal exhausted SELECT, not an error.
				$this->persistent_read_failed = false === $row && !in_array($this->sqlite->lastErrorCode(), array(0, 101), true);
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
			if (!is_array($row)) {
				return false;
			}
			if (!empty($row['expires_at']) && (int) $row['expires_at'] <= time()) {
				$this->delete_sqlite_payload($key, $group);
				return false;
			}
			return $this->decode_signed_cache_payload($row['payload'] ?? '', $key, $group, $restore_objects);
		}

		private function delete_sqlite_payload($key, $group) {
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, func_get_args());
			}
			if (!$this->sqlite_enabled || !($this->sqlite instanceof SQLite3)) {
				return true;
			}
			$statement = null;
			$result = null;
			try {
				$statement = $this->sqlite->prepare('DELETE FROM ultracache_object_cache WHERE cache_id = :cache_id');
				$statement->bindValue(':cache_id', $this->get_sqlite_cache_id($key, $group), SQLITE3_TEXT);
				$result = $statement->execute();
				if (false === $result) {
					throw new RuntimeException('SQLite cache deletion failed: ' . $this->sqlite->lastErrorMsg());
				}
				$this->sqlite_error = '';
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
		}

		private function flush_sqlite_group($group) {
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, func_get_args());
			}
			if (!$this->sqlite_enabled || !($this->sqlite instanceof SQLite3)) {
				return !$this->sqlite_enabled;
			}
			$statement = null;
			$result = null;
			try {
				$statement = $this->sqlite->prepare('DELETE FROM ultracache_object_cache WHERE cache_scope = :cache_scope AND cache_group = :cache_group');
				$statement->bindValue(':cache_scope', $this->get_redis_scope($group), SQLITE3_TEXT);
				$statement->bindValue(':cache_group', $group, SQLITE3_TEXT);
				$result = $statement->execute();
				if (false === $result) {
					throw new RuntimeException('SQLite group flush failed: ' . $this->sqlite->lastErrorMsg());
				}
				$this->sqlite_error = '';
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			} finally {
				if ($result instanceof SQLite3Result) {
					$result->finalize();
				}
				if ($statement instanceof SQLite3Stmt) {
					$statement->close();
				}
			}
		}

		private function flush_sqlite_cache() {
			if ($this->needs_sqlite_write_ownership()) {
				return $this->mutate_sqlite_payload_with_ownership(__FUNCTION__, func_get_args());
			}
			if (!$this->sqlite_enabled || !($this->sqlite instanceof SQLite3)) {
				return !$this->sqlite_enabled;
			}
			try {
				if (!$this->sqlite->exec('DELETE FROM ultracache_object_cache')) {
					throw new RuntimeException('SQLite full flush failed: ' . $this->sqlite->lastErrorMsg());
				}
				// Deletion is committed independently of best-effort WAL maintenance.
				$this->checkpoint_sqlite_wal('TRUNCATE');
				$this->sqlite->exec('PRAGMA optimize');
				$this->sqlite_error = '';
				$this->harden_sqlite_file_permissions();
				return true;
			} catch (Throwable $e) {
				$this->sqlite_error = $e->getMessage();
				return false;
			}
		}

		private function get_disk_lock_dir() {
			return rtrim($this->cache_dir, '/\\') . '/.locks';
		}

		private function get_disk_global_lock_path() {
			return $this->get_disk_lock_dir() . '/global.lock';
		}

		/** Share the actual Disk writer/flush owner with resource maintenance. */
		public function with_disk_cache_ownership(callable $operation) {
			$handle = $this->acquire_disk_lock_handle($this->get_disk_global_lock_path(), LOCK_EX);
			if (!is_resource($handle)) { throw new RuntimeException('Disk maintenance ownership could not be acquired.'); }
			try { return $operation(); }
			finally { $this->release_disk_lock_handle($handle); }
		}

		private function get_disk_group_lock_path($group) {
			$material = $this->get_redis_scope($group) . "\0" . (string) $group;
			$hash = function_exists('hash') ? hash('sha256', $material) : md5($material);
			return $this->get_disk_lock_dir() . '/group-' . (string) $hash . '.lock';
		}

		private function get_disk_key_lock_path($key, $group) {
			$material = $this->get_redis_scope($group) . "\0" . (string) $group . "\0" . (string) $key;
			$hash = function_exists('hash') ? hash('sha256', $material) : md5($material);
			return $this->get_disk_lock_dir() . '/key-' . substr((string) $hash, 0, 3) . '.lock';
		}

        /** React to the actual shared Disk resource failure, without a startup probe. */
        private function handle_disk_lock_failure($code, $message, $path, $stage) {
            $this->queue_runtime_error($code, $message, $path, $stage);
            if ('disk' !== $this->selected_backend || 'disk' !== $this->active_backend
                || $path !== $this->get_disk_global_lock_path()) { return; }
            $this->disk_error = $message;
            // Constructor recovery already chooses the fallback after a real
            // invalidation failure; retain its native cause for that path too.
            if (!$this->backend_adapter) { return; }
            // Recovery may clear stale runtime objects. Release application
            // destructors only after that existing recovery ownership ends.
            $retired_runtime = $this->cache;
            $this->active_backend = 'runtime';
            $this->bootstrap_configured_fallback();
            $this->reconcile_backend_recovery();
            $this->initialize_backend_adapter();
            unset($retired_runtime);
        }

        /** Native ownership waits for the actual writer, without a work deadline. */
        private function acquire_disk_lock_handle($path, $operation, $nonblocking = false) {
            $operation = (int) $operation;
            if (isset(self::$disk_lock_owners[$path])) {
                $owner = &self::$disk_lock_owners[$path];
                // Native unserialization callbacks may use the same cache again.
                // Reuse this request's real handle instead of waiting on itself.
                if (LOCK_EX === $operation && LOCK_EX !== $owner['operation']) {
                    // A failed flock conversion can drop the existing SH lock.
                    // A bootstrap inside a reader callback must leave that
                    // reader's ownership intact and use local recovery instead.
                    if ($nonblocking) { $this->recovery_lock_contended = true; return false; }
                    $busy = 0;
                    if (!@flock($owner['handle'], LOCK_EX | ($nonblocking ? LOCK_NB : 0), $busy)) {
                        if ($busy) { $this->recovery_lock_contended = true; }
                        return false;
                    }
                    $owner['operation'] = LOCK_EX;
                }
                $owner['depth']++;
                return $owner['handle'];
            }
            $causes = array(); $locked = false;
            $disk_primary = 'disk' === $this->selected_backend && 'disk' === $this->active_backend;
            // A Disk fallback's recovery caller can own a read-only dirty file
            // through rb. Leave its native warning/result with that caller.
            if ($disk_primary) {
                set_error_handler(static function ($severity, $message) use (&$causes) {
                    if (!in_array((string) $message, $causes, true)) { $causes[] = (string) $message; }
                    return true;
                });
            }
            try {
                $handle = ultracache_object_cache_safe_fopen($path, 'c+b');
                // flock ownership does not require writing a readable existing
                // lock. Recovery state writes still report their actual result.
                if (!is_resource($handle) && is_file($path)) { $handle = ultracache_object_cache_safe_fopen($path, 'rb'); }
                $busy = 0;
                if (is_resource($handle)) { $locked = @flock($handle, $operation | ($nonblocking ? LOCK_NB : 0), $busy); }
            } finally { if ($disk_primary) { restore_error_handler(); } }
            $cause = $causes ? ' ' . implode(' | ', $causes) : '';
            if (!is_resource($handle)) {
                if ($disk_primary) { $this->handle_disk_lock_failure('disk_lock_open_failed', 'Disk object-cache lock could not be opened.' . $cause, $path, 'open-lock'); }
                return false;
            }
            if (!$locked) {
                @fclose($handle);
                if ($busy) { $this->recovery_lock_contended = true; return false; }
                if ($disk_primary) { $this->handle_disk_lock_failure('disk_lock_failed', 'Disk object-cache lock could not be acquired.' . $cause, $path, 'lock'); }
                return false;
            }
            self::$disk_lock_owners[$path] = array('handle' => $handle, 'depth' => 1, 'operation' => $operation);
            return $handle;
        }

        private function release_disk_lock_handle($handle) {
            if (!is_resource($handle)) { return; }
            foreach (self::$disk_lock_owners as $path => &$owner) {
                if ($owner['handle'] !== $handle) { continue; }
                if (--$owner['depth'] > 0) { return; }
                unset(self::$disk_lock_owners[$path]);
                break;
            }
            @flock($handle, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases the actual owned disk-cache handle.
            @fclose($handle);
        }

		private function acquire_disk_key_locks($key, $group, $key_operation = LOCK_EX) {
			$locks = array();
			$global = $this->acquire_disk_lock_handle($this->get_disk_global_lock_path(), LOCK_SH);
			if (!is_resource($global)) {
				return false;
			}
			$locks[] = $global;

			$group_lock = $this->acquire_disk_lock_handle($this->get_disk_group_lock_path($group), LOCK_SH);
			if (!is_resource($group_lock)) {
				$this->release_disk_locks($locks);
				return false;
			}
			$locks[] = $group_lock;

			$key_lock = $this->acquire_disk_lock_handle($this->get_disk_key_lock_path($key, $group), (int) $key_operation);
			if (!is_resource($key_lock)) {
				$this->release_disk_locks($locks);
				return false;
			}
			$locks[] = $key_lock;
			return $locks;
		}

		private function release_disk_locks($locks) {
			$locks = is_array($locks) ? array_reverse($locks) : array();
			foreach ($locks as $handle) {
				$this->release_disk_lock_handle($handle);
			}
		}

		private function prepare_disk_payload_data($payload) {
			if (!is_array($payload) || $this->payload_contains_complex_types($payload['value'] ?? null)) {
				return false;
			}
			try {
				$serialized = serialize($payload);
			} catch (Throwable $e) {
				$this->report_payload_serialization_error($e);
				return false;
			}
			if (!is_string($serialized) || '' === $serialized) {
				return false;
			}
			$envelope = $this->build_signed_envelope($serialized);
			if (!is_array($envelope)) {
				return false;
			}
			try {
				$data = serialize($envelope);
			} catch (Throwable $e) {
				return false;
			}
			return (is_string($data) && '' !== $data) ? $data : false;
		}

		private function write_disk_payload_data_unlocked($path, $data) {
			if (!is_string($path) || '' === trim($path) || !$this->is_cache_path($path) || !is_string($data) || '' === $data) {
				return false;
			}
			$dir = dirname($path);
			if (!is_dir($dir) && !ultracache_object_cache_safe_mkdir($dir, 0700, true) && !is_dir($dir)) {
				return false;
			}
			try {
				$suffix = bin2hex(random_bytes(8));
			} catch (Throwable $e) {
				$suffix = str_replace('.', '-', uniqid('', true));
			}
			$tmp = $path . '.tmp-' . $suffix;
			$result = ultracache_object_cache_safe_file_put_contents($tmp, $data, LOCK_EX);
			if (strlen($data) !== $result) {
				ultracache_object_cache_safe_unlink($tmp);
				return false;
			}
			if (!ultracache_object_cache_safe_rename($tmp, $path)) {
				ultracache_object_cache_safe_unlink($tmp);
				return false;
			}
			return true;
		}

		private function delete_disk_path_unlocked($path) {
			if (!$path || !$this->is_cache_path($path)) {
				return false;
			}
			return !file_exists($path) || ultracache_object_cache_safe_unlink($path);
		}

		private function read_live_disk_payload_unlocked($key, $group, &$exists = false, $cleanup_invalid = true) {
			$exists = false;
			$this->persistent_read_failed = false;
			$path = $this->get_file_path($key, $group);
			if (!$path || !file_exists($path)) {
				return false;
			}
			// Conditional mutations need identity/expiry and scalar numeric data,
			// never application objects executing callbacks under storage ownership.
			$payload = $this->decode_signed_cache_payload($this->read_disk_payload_data($path), $key, $group, false);
			if ($this->persistent_read_failed) { return false; }
			if (!is_array($payload) || !array_key_exists('value', $payload)) {
				if ($cleanup_invalid) {
					$this->delete_disk_path_unlocked($path);
				}
				return false;
			}
			if (!empty($payload['expires_at']) && (int) $payload['expires_at'] <= time()) {
				if ($cleanup_invalid) {
					$this->delete_disk_path_unlocked($path);
				}
				return false;
			}
			$exists = true;
			return $payload;
		}

		private function cleanup_invalid_disk_payload($key, $group, $invalid_data) {
			$locks = $this->acquire_disk_key_locks($key, $group, LOCK_EX);
			if (!is_array($locks)) {
				return false;
			}
			try {
				$path = $this->get_file_path($key, $group, false);
				if (!$path || !file_exists($path)) {
					return true;
				}
				// A callback or concurrent writer may have replaced the invalid snapshot.
				// Compare bytes without invoking application objects again under the lock.
				$current_data = $this->read_disk_payload_data($path);
				if ($this->persistent_read_failed || $current_data !== $invalid_data) {
					return false;
				}
				return $this->delete_disk_path_unlocked($path);
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function set_disk_payload($key, $group, $payload, $data = null) {
			if (null === $data) { $data = $this->prepare_disk_payload_data($payload); }
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $data), 'unavailable');
			}
			$locks = $this->acquire_disk_key_locks($key, $group);
			if (!is_array($locks)) {
				return 'unavailable';
			}
			try {
				$path = $this->get_file_path($key, $group);
				if (!$path) {
					return 'unavailable';
				}
				if (!is_string($data) || '' === $data) {
					return $this->delete_disk_path_unlocked($path) ? 'unsupported' : 'unavailable';
				}
				return $this->write_disk_payload_data_unlocked($path, $data) ? 'stored' : 'unavailable';
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function add_disk_payload($key, $group, $payload, $data = null) {
			if (null === $data) { $data = $this->prepare_disk_payload_data($payload); }
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $data), 'unavailable');
			}
			$locks = $this->acquire_disk_key_locks($key, $group);
			if (!is_array($locks)) {
				return 'unavailable';
			}
			try {
				$exists = false;
				$this->read_live_disk_payload_unlocked($key, $group, $exists);
				if ($this->persistent_read_failed) { return 'unavailable'; }
				if ($exists) {
					return 'exists';
				}
				if (!is_string($data) || '' === $data) {
					return 'unsupported';
				}
				$path = $this->get_file_path($key, $group);
				return $path && $this->write_disk_payload_data_unlocked($path, $data) ? 'stored' : 'unavailable';
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function replace_disk_payload($key, $group, $payload, $data = null) {
			if (null === $data) { $data = $this->prepare_disk_payload_data($payload); }
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, array($key, $group, $payload, $data), 'unavailable');
			}
			$locks = $this->acquire_disk_key_locks($key, $group);
			if (!is_array($locks)) {
				return 'unavailable';
			}
			try {
				$exists = false;
				$this->read_live_disk_payload_unlocked($key, $group, $exists);
				if ($this->persistent_read_failed) { return 'unavailable'; }
				if (!$exists) {
					return 'missing';
				}
				$path = $this->get_file_path($key, $group);
				if (!$path) {
					return 'unavailable';
				}
				if (!is_string($data) || '' === $data) {
					return $this->delete_disk_path_unlocked($path) ? 'unsupported_existing' : 'unavailable';
				}
				return $this->write_disk_payload_data_unlocked($path, $data) ? 'stored' : 'unavailable';
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function mutate_disk_numeric_payload($key, $group, $offset, $decrement, $runtime_present = false, $runtime_value = null, $runtime_authoritative = false) {
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), array('status' => 'unavailable'));
			}
			$locks = $this->acquire_disk_key_locks($key, $group);
			if (!is_array($locks)) {
				return array('status' => 'unavailable');
			}
			try {
				$exists = false;
				$payload = $this->read_live_disk_payload_unlocked($key, $group, $exists);
				if ($this->persistent_read_failed) { return array('status' => 'unavailable'); }
				if (!$exists && !($runtime_present && $runtime_authoritative)) {
					return array('status' => 'missing');
				}

				$base_value = ($runtime_present && ($runtime_authoritative || !$exists))
					? $runtime_value
					: $payload['value'];
				if (!is_numeric($base_value)) {
					$base_value = 0;
				}
				$value = $decrement ? ($base_value - (int) $offset) : ($base_value + (int) $offset);
				if ($value < 0) {
					$value = 0;
				}

				if (!$exists) {
					$payload = $this->build_payload($key, $group, $runtime_value, 0);
				}
				$payload['value'] = $value;
				$data = $this->prepare_disk_payload_data($payload);
				if (!is_string($data) || '' === $data) {
					return array('status' => 'unavailable');
				}
				$path = $this->get_file_path($key, $group);
				if (!$path || !$this->write_disk_payload_data_unlocked($path, $data)) {
					return array('status' => 'unavailable');
				}
				return array('status' => 'stored', 'value' => $value);
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function delete_disk_payload_status($key, $group) {
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), 'unavailable');
			}
			$locks = $this->acquire_disk_key_locks($key, $group);
			if (!is_array($locks)) {
				return 'unavailable';
			}
			try {
				// Explicit deletion needs only the owned key path, not its old value.
				$path = $this->get_file_path($key, $group, false);
				if (!$path) { return 'unavailable'; }
				if (!file_exists($path)) { return 'missing'; }
				return $path && $this->delete_disk_path_unlocked($path) ? 'deleted' : 'unavailable';
			} finally {
				$this->release_disk_locks($locks);
			}
		}

		private function write_disk_payload_for_key($key, $group, $payload) {
			return 'stored' === $this->set_disk_payload($key, $group, $payload);
		}

		private function delete_disk_payload($key, $group) {
			return 'unavailable' !== $this->delete_disk_payload_status($key, $group);
		}

		private function prepare_redis_payload_data($payload) {
			if (!is_array($payload)) {
				return false;
			}

			try {
				$value = $payload['value'] ?? null;
				if ($this->payload_contains_complex_types($value)) {
					$this->redis_payload_skip_reason = 'Redis payload skipped: unsupported resource or closure.';
					return false;
				}

				$serialized = serialize($payload);
				if (!is_string($serialized) || '' === $serialized) {
					$this->redis_payload_skip_reason = 'Redis payload skipped: serialization failed.';
					return false;
				}

				$envelope = $this->build_signed_envelope($serialized);
				if (!is_array($envelope)) {
					$this->redis_payload_skip_reason = 'Redis payload skipped: envelope signing failed.';
					return false;
				}
				$data = serialize($envelope);
				if (!is_string($data) || '' === $data) {
					$this->redis_payload_skip_reason = 'Redis payload skipped: envelope serialization failed.';
					return false;
				}

				return $data;
			} catch (Throwable $e) {
				$this->redis_payload_skip_reason = 'Redis payload skipped: ' . $this->report_payload_serialization_error($e);
				return false;
			}
		}

		private function write_redis_payload($key, $group, $payload, $expire) {
			if (!$this->is_redis_backend()) {
				return false;
			}

			$data = $this->prepare_redis_payload_data($payload);
			if (!is_string($data) || '' === $data) {
				return false;
			}

			$redis_key = $this->get_redis_key($key, $group);

			try {
				if ((int) $expire > 0) {
					$stored = (bool) $this->with_redis_error_handler(function () use ($redis_key, $expire, $data) {
						return $this->redis->setEx($redis_key, (int) $expire, $data);
					}, false);
				} else {
					$stored = (bool) $this->with_redis_error_handler(function () use ($redis_key, $data) {
						return $this->redis->set($redis_key, $data);
					}, false);
				}
				if ($stored) {
					$this->redis_error = '';
					$this->redis_payload_skip_reason = '';
				}
				return $stored;
			} catch (Throwable $e) {
				$this->redis_error = $e->getMessage();
				return false;
			}
		}

		private function add_redis_payload($key, $group, $payload, $expire) {
			return $this->write_redis_payload_conditionally($key, $group, $payload, (int) $expire, 'nx');
		}

		private function replace_redis_payload($key, $group, $payload, $expire) {
			return $this->write_redis_payload_conditionally($key, $group, $payload, (int) $expire, 'xx');
		}

		private function write_redis_payload_conditionally($key, $group, $payload, $expire, $condition) {
			if (!$this->is_redis_backend()) {
				return 'unavailable';
			}

			$data = $this->prepare_redis_payload_data($payload);
			if (!is_string($data) || '' === $data) {
				return 'unsupported';
			}

			$condition = 'xx' === strtolower((string) $condition) ? 'xx' : 'nx';
			$options = array($condition);
			if ((int) $expire > 0) {
				$options['ex'] = (int) $expire;
			}

			$redis_key = $this->get_redis_key($key, $group);
			$this->redis_error = '';
			$stored = $this->with_redis_error_handler(function () use ($redis_key, $data, $options) {
				return $this->redis->set($redis_key, $data, $options);
			}, false);

			if (true === $stored) {
				$this->redis_error = '';
				$this->redis_payload_skip_reason = '';
				return 'stored';
			}
			if ('' !== (string) $this->redis_error) {
				return 'unavailable';
			}
			$this->redis_payload_skip_reason = '';
			return 'nx' === $condition ? 'exists' : 'missing';
		}

		private function reset_redis_transaction_state() {
			if (!$this->redis instanceof Redis) {
				return;
			}
			$preserved_error = (string) $this->redis_error;
			if (method_exists($this->redis, 'discard')) {
				$this->with_redis_error_handler(function () {
					return $this->redis->discard();
				}, false);
			}
			if (method_exists($this->redis, 'unwatch')) {
				$this->with_redis_error_handler(function () {
					return $this->redis->unwatch();
				}, false);
			}
			$this->redis_error = $preserved_error;
		}

        private function redis_numeric_mutation_failure($redis_key, $stage, $message = '') {
            $cause = '' !== (string) $this->redis_error ? (string) $this->redis_error : (string) $message;
            $this->redis_error = $cause;
            $this->reset_redis_transaction_state();
            $this->queue_runtime_error('redis_numeric_mutation_failed',
                'Redis numeric mutation failed at ' . $stage . '. ' . $cause, $redis_key, $stage, $cause);
            return array('status' => 'unavailable');
        }

        private function mutate_redis_numeric_payload($key, $group, $offset, $decrement, $runtime_present = false, $runtime_value = null, $runtime_authoritative = false) {
            if (!$this->is_redis_backend() || !method_exists($this->redis, 'watch')
                || !method_exists($this->redis, 'multi') || !method_exists($this->redis, 'exec')) {
                return array('status' => 'unavailable');
            }
            $redis_key = $this->get_redis_key($key, $group);
            // A real WATCH abort asks us to read the other writer's value again.
            // It is not a failed resource and consumes no healthy-work budget.
            while (true) {
                $this->redis_error = '';
                $watched = $this->with_redis_error_handler(function () use ($redis_key) {
                    return $this->redis->watch($redis_key);
                }, false);
                if (!$watched || '' !== (string) $this->redis_error) {
                    return $this->redis_numeric_mutation_failure($redis_key, 'watch', 'WATCH did not succeed.');
                }
                $serialized = $this->with_redis_error_handler(function () use ($redis_key) {
                    return $this->redis->get($redis_key);
                }, false);
                if ('' !== (string) $this->redis_error) {
                    return $this->redis_numeric_mutation_failure($redis_key, 'read');
                }
                $payload = false;
                $exists = is_string($serialized) && '' !== $serialized;
                if ($exists) {
                    $payload = $this->decode_signed_cache_payload($serialized, $key, $group, false);
                    if (!is_array($payload) || !array_key_exists('value', $payload)) {
                        $this->reset_redis_transaction_state();
                        return array('status' => 'invalid');
                    }
                }
                $expires_at = is_array($payload) ? (int) ($payload['expires_at'] ?? 0) : 0;
                $live = $exists && (0 === $expires_at || $expires_at > time());
                if (!$live && !($runtime_present && $runtime_authoritative)) {
                    // An ordinary runtime copy cannot recreate a deleted/expired
                    // shared value. Do not DEL an expired snapshot after UNWATCH:
                    // a real newer writer may already have replaced that key.
                    $this->reset_redis_transaction_state();
                    return array('status' => 'missing');
                }
                if (!$live) {
                    $payload = $this->build_payload($key, $group, $runtime_value, 0);
                    $expires_at = 0;
                }
                $base_value = $runtime_present && $runtime_authoritative ? $runtime_value : $payload['value'];
                if (!is_numeric($base_value)) { $base_value = 0; }
                $value = max(0, $decrement ? $base_value - (int) $offset : $base_value + (int) $offset);
                $payload['value'] = $value;
                $data = $this->prepare_redis_payload_data($payload);
                if (!is_string($data) || '' === $data) {
                    $this->reset_redis_transaction_state();
                    return array('status' => 'unsupported');
                }
                $options = array($exists ? 'xx' : 'nx');
                if ($expires_at > 0) {
                    $remaining_ttl = $expires_at - time();
                    if ($remaining_ttl <= 0) { $this->reset_redis_transaction_state(); continue; }
                    $options['ex'] = $remaining_ttl;
                }
                $transaction = $this->with_redis_error_handler(function () {
                    return $this->redis->multi();
                }, false);
                if (!$transaction || '' !== (string) $this->redis_error) {
                    return $this->redis_numeric_mutation_failure($redis_key, 'multi', 'MULTI did not succeed.');
                }
                $queued = $this->with_redis_error_handler(function () use ($redis_key, $data, $options) {
                    return $this->redis->set($redis_key, $data, $options);
                }, false);
                if (!$queued || '' !== (string) $this->redis_error) {
                    return $this->redis_numeric_mutation_failure($redis_key, 'queue', 'The conditional SET was not queued.');
                }
                $committed = $this->with_redis_error_handler(function () {
                    return $this->redis->exec();
                }, false);
                if ('' !== (string) $this->redis_error) {
                    return $this->redis_numeric_mutation_failure($redis_key, 'exec');
                }
                if (false === $committed) { continue; }
                if (is_array($committed) && 1 === count($committed)) {
                    $stored = reset($committed);
                    if (true === $stored) {
                        $this->redis_error = '';
                        $this->redis_payload_skip_reason = '';
                        return array('status' => 'stored', 'value' => $value);
                    }
                    // Some compatible server versions report conditional expiry
                    // as SET=false rather than WATCH abort; re-read actual state.
                    if (false === $stored) { continue; }
                }
                return $this->redis_numeric_mutation_failure($redis_key, 'exec', 'EXEC returned an unexpected conditional-write result.');
            }
        }

		private function read_redis_payload($key, $group) {
			$this->persistent_read_failed = true;
			if (!$this->is_redis_backend()) {
				return false;
			}

			$remote = $this->get_redis_key($key, $group);
			$serialized = $this->with_redis_error_handler(function () use ($remote) {
				return $this->redis->get($remote);
			}, null, $remote, $group);
			$this->persistent_read_failed = null === $serialized;
			return $this->decode_signed_cache_payload($serialized, $key, $group);
		}

		/** Fetch the complete WordPress batch in one native Redis round trip. */
		private function read_redis_payloads($keys, $group) {
			if (!$this->is_redis_backend()) { return false; }
			$remote = array();
			foreach ($keys as $key) { $remote[] = $this->get_redis_key($key, $group); }
			$serialized = $this->with_redis_error_handler(function () use ($remote) {
				return $this->redis->mGet($remote);
			}, null, $remote, $group);
			if (!is_array($serialized) || count($serialized) !== count($keys)) { return false; }
			$payloads = array();
			foreach ($keys as $index => $key) {
				$payloads[$key] = $this->decode_signed_cache_payload($serialized[$index], $key, $group);
			}
			// Valid MGET nils are confirmed misses, not failed storage reads.
			$this->persistent_read_failed = false;
			return $payloads;
		}

		private function delete_redis_payload($key, $group) {
			if (!$this->is_redis_backend()) {
				return false;
			}

			return $this->with_redis_error_handler(function () use ($key, $group) {
				$result = $this->redis->del($this->get_redis_key($key, $group));
				return is_int($result) && $result >= 0;
			}, false);
		}

		private function flush_redis_group($group) {
			if (!$this->is_redis_backend()) {
				return false;
			}
			return $this->delete_redis_keys_by_pattern($this->get_redis_group_match($group));
		}

		private function flush_redis_cache() {
			if (!$this->is_redis_backend()) {
				return false;
			}
			return $this->delete_redis_keys_by_pattern($this->get_redis_prefix_match());
		}

		private function delete_redis_keys_by_pattern($pattern) {
			if (!$this->is_redis_backend()) {
				return false;
			}

			$cursor = '0';
			do {
				// Keep Redis's explicit cursor+keys reply: phpredis scan() may return
				// false for a valid empty batch as well as for a command failure.
				$reply = $this->with_redis_error_handler(function () use ($cursor, $pattern) {
					return $this->redis->rawCommand('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', 500);
				}, false);
				if (!is_array($reply) || count($reply) !== 2 || !isset($reply[0], $reply[1])
					|| !preg_match('/^\d+$/D', (string) $reply[0]) || !is_array($reply[1])) {
					return false;
				}
				$cursor = (string) $reply[0];
				if ($reply[1] && !$this->with_redis_error_handler(function () use ($reply) {
					$deleted = $this->redis->del($reply[1]);
					return is_int($deleted) && $deleted >= 0;
				}, false)) {
					return false;
				}
			} while ('0' !== $cursor);
			return true;
		}

		private function write_file_payload($path, $payload) {
			$data = $this->prepare_disk_payload_data($payload);
			return is_string($data) && '' !== $data && $this->write_disk_payload_data_unlocked($path, $data);
		}

		private function read_disk_payload($key, $group) {
			$this->persistent_read_failed = false;
			// A miss can linearize before a concurrent writer publishes. Existing
			// payloads still take the normal locks and are rechecked under them.
			$path = $this->get_file_path($key, $group, false);
			if (!$path || !is_file($path)) {
				return false;
			}
			$locks = $this->acquire_disk_key_locks($key, $group, LOCK_SH);
			if (!is_array($locks)) {
				$this->persistent_read_failed = true;
				return false;
			}
			$data = false;
			$file_exists = false;
			try {
				$path = $this->get_file_path($key, $group, false);
				$file_exists = $path && file_exists($path);
				if ($file_exists) {
					$data = $this->read_disk_payload_data($path);
				}
			} finally {
				$this->release_disk_locks($locks);
			}
			// Decode the immutable snapshot after releasing read ownership: object
			// callbacks may synchronously invoke another cache-writing request.
			$payload = $this->decode_signed_cache_payload($data, $key, $group);
			if (!is_array($payload) || !array_key_exists('value', $payload) || (!empty($payload['expires_at']) && (int) $payload['expires_at'] <= time())) {
				$payload = false;
			}
			if (false === $payload && $file_exists && !$this->persistent_read_failed) {
				$this->cleanup_invalid_disk_payload($key, $group, $data);
			}
			return $payload;
		}

		private function read_disk_payload_data($path) {
			if (!is_string($path) || '' === trim($path) || !$this->is_cache_path($path)) {
				$this->persistent_read_failed = true;
				return false;
			}
			$data = ultracache_object_cache_safe_file_get_contents($path);
			if (false === $data || '' === $data) {
				$this->persistent_read_failed = false === $data;
				if ($this->persistent_read_failed) {
					$this->queue_runtime_error('disk_payload_read_failed', 'Disk object-cache payload could not be read; check access to this file.', $path, 'read-payload');
				}
				return false;
			}
			return $data;
		}

		private function decode_signed_cache_payload($data, $key, $group, $restore_objects = true) {
			$envelope = $this->deserialize_signed_envelope($data);
			if (!is_array($envelope)) {
				return false;
			}
			$serialized = $this->decode_envelope_payload($envelope);
			if (false === $serialized || !$this->verify_signature($serialized, (string) $envelope['sig'])) {
				return false;
			}
			try {
				$payload = @unserialize($serialized, array('allowed_classes' => $restore_objects));
			} catch (Throwable $e) {
				return false;
			}
			if (!is_array($payload) || !$this->is_valid_cache_payload($payload, $key, $group)) {
				return false;
			}
			return $payload;
		}

		private function is_valid_cache_payload($payload, $key, $group) {
			if (!is_array($payload)) {
				return false;
			}

			$required_keys = array('key', 'group', 'blog_id', 'expires_at', 'value');
			if (count($payload) !== count($required_keys)) {
				return false;
			}

			foreach ($required_keys as $required_key) {
				if (!array_key_exists($required_key, $payload)) {
					return false;
				}
			}

			if (!is_string($payload['key']) || !is_string($payload['group'])) {
				return false;
			}

			if (!is_int($payload['blog_id']) && !ctype_digit((string) $payload['blog_id'])) {
				return false;
			}

			if (!is_int($payload['expires_at']) && !ctype_digit((string) $payload['expires_at'])) {
				return false;
			}

			$expected_key = $this->normalize_key($key);
			$expected_group = $this->normalize_group($group);
			$expected_blog_id = $this->get_group_blog_id($expected_group);

			if ($payload['key'] !== $expected_key || $payload['group'] !== $expected_group) {
				return false;
			}

			if ((int) $payload['blog_id'] !== (int) $expected_blog_id) {
				return false;
			}

			if ((int) $payload['expires_at'] < 0) {
				return false;
			}

			return true;
		}

		private function build_signed_envelope($serialized) {
			$signature = $this->sign_payload($serialized);
			if ('' === $signature) {
				return false;
			}
			return array(
				'v'       => 1,
				'payload' => base64_encode($serialized),
				'sig'     => $signature,
			);
		}

		private function deserialize_signed_envelope($data) {
			if (!is_string($data) || '' === $data) {
				return false;
			}
			try {
				$envelope = @unserialize($data, array('allowed_classes' => false));
			} catch (Throwable $e) {
				return false;
			}
			return $this->is_valid_signed_envelope($envelope) ? $envelope : false;
		}

		private function is_valid_signed_envelope($envelope) {
			if (!is_array($envelope)) {
				return false;
			}
			if (!isset($envelope['v'], $envelope['payload'], $envelope['sig'])) {
				return false;
			}
			if (count($envelope) !== 3 || 1 !== (int) $envelope['v']) {
				return false;
			}
			if (!is_string($envelope['payload']) || '' === $envelope['payload']) {
				return false;
			}
			if (!is_string($envelope['sig']) || !preg_match('/^[a-f0-9]{64}$/i', $envelope['sig'])) {
				return false;
			}
			return true;
		}

		private function decode_envelope_payload($envelope) {
			if (!$this->is_valid_signed_envelope($envelope)) {
				return false;
			}
			$payload = (string) $envelope['payload'];
			$serialized = base64_decode($payload, true);
			if (false === $serialized || !is_string($serialized) || '' === $serialized) {
				return false;
			}
			return $serialized;
		}

		private function verify_signature($serialized, $signature) {
			$expected = $this->sign_payload($serialized);
			if ('' === $expected || '' === (string) $signature) {
				return false;
			}
			if (function_exists('hash_equals')) {
				return hash_equals($expected, (string) $signature);
			}
			return $expected === (string) $signature;
		}

		private function sign_payload($serialized) {
			if (!is_string($serialized) || '' === $serialized || !function_exists('hash_hmac')) {
				return '';
			}
			$key = $this->get_integrity_key();
			if ('' === $key) {
				return '';
			}
			return hash_hmac('sha256', $serialized, $key);
		}

		private function get_integrity_key() {
			static $key = null;
			if (null !== $key) {
				return $key;
			}
			$material = array(
				defined('AUTH_KEY') ? AUTH_KEY : '',
				defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '',
				defined('LOGGED_IN_KEY') ? LOGGED_IN_KEY : '',
				defined('NONCE_KEY') ? NONCE_KEY : '',
				defined('AUTH_SALT') ? AUTH_SALT : '',
				defined('SECURE_AUTH_SALT') ? SECURE_AUTH_SALT : '',
				defined('LOGGED_IN_SALT') ? LOGGED_IN_SALT : '',
				defined('NONCE_SALT') ? NONCE_SALT : '',
				defined('DB_NAME') ? DB_NAME : '',
				defined('DB_USER') ? DB_USER : '',
				defined('ABSPATH') ? ABSPATH : '',
				$this->cache_dir,
			);
			$seed = implode('|', $material);
			if ('' === trim(str_replace('|', '', $seed))) {
				$key = md5('ultracache-object-cache|' . $this->cache_dir);
				return $key;
			}
			$key = function_exists('hash')
				? hash('sha256', 'ultracache-object-cache|' . $seed)
				: md5('ultracache-object-cache|' . $seed);
			return (string) $key;
		}

		private function flush_disk_group($group) {
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), false);
			}
			$global = $this->acquire_disk_lock_handle($this->get_disk_global_lock_path(), LOCK_SH);
			if (!is_resource($global)) {
				return false;
			}
			$group_lock = $this->acquire_disk_lock_handle($this->get_disk_group_lock_path($group), LOCK_EX);
			if (!is_resource($group_lock)) {
				$this->release_disk_lock_handle($global);
				return false;
			}
			try {
				$path = $this->get_group_dir($group);
				if ($path && is_dir($path)) {
					return $this->recursive_delete($path);
				}
				return $path && !file_exists($path) && !is_link($path);
			} finally {
				$this->release_disk_lock_handle($group_lock);
				$this->release_disk_lock_handle($global);
			}
		}

		private function flush_disk_cache() {
			if ($this->needs_disk_recovery_ownership()) {
				return $this->mutate_payload_with_recovery(__FUNCTION__, func_get_args(), false);
			}
			$global = $this->acquire_disk_lock_handle($this->get_disk_global_lock_path(), LOCK_EX);
			if (!is_resource($global)) {
				return false;
			}
			try {
				if (!is_dir($this->cache_dir) || !$this->is_cache_path($this->cache_dir)) {
					return false;
				}
				$items = ultracache_object_cache_safe_scandir($this->cache_dir);
				if (!is_array($items)) {
					return false;
				}
				$success = true;
				foreach ($items as $item) {
					if ('.' === $item || '..' === $item || $this->should_preserve_cache_root_entry($item)) {
						continue;
					}
					$path = $this->cache_dir . DIRECTORY_SEPARATOR . $item;
					if (is_link($path) || !$this->is_cache_path($path)) {
						$success = false;
						continue;
					}
					if (is_dir($path)) {
						$success = $this->recursive_delete($path, true) && $success;
					} else {
						$success = ultracache_object_cache_safe_unlink($path) && $success;
					}
				}
				return $success;
			} finally {
				$this->release_disk_lock_handle($global);
			}
		}

		private function should_preserve_cache_root_entry($item) {
			$item = is_string($item) ? trim($item) : '';
			if ('' === $item) {
				return false;
			}
			$sqlite_name = basename($this->sqlite_path);
			return in_array($item, array('index.php', '.htaccess', 'web.config', '.locks', $sqlite_name, $sqlite_name . '-wal', $sqlite_name . '-shm', $sqlite_name . '.maintenance.lock'), true);
		}

		private function recursive_delete($dir, $remove_root = true) {
			if (!is_string($dir) || '' === trim($dir) || !is_dir($dir) || is_link($dir) || !$this->is_cache_path($dir)) {
				return false;
			}
			$items = ultracache_object_cache_safe_scandir($dir);
			if (!is_array($items)) {
				return false;
			}
			$success = true;
			foreach ($items as $item) {
				if ('.' === $item || '..' === $item) {
					continue;
				}
				$path = $dir . DIRECTORY_SEPARATOR . $item;
				if (is_link($path) || !$this->is_cache_path($path)) {
					$success = false;
					continue;
				}
				if (is_dir($path)) {
					$success = $this->recursive_delete($path, true) && $success;
				} else {
					$success = ultracache_object_cache_safe_unlink($path) && $success;
				}
			}
			if ($remove_root) {
				$success = ultracache_object_cache_safe_rmdir($dir) && $success;
			}
			return $success;
		}
	}
}

if (!function_exists('wp_cache_init')) {
	function wp_cache_init() {
		$GLOBALS['wp_object_cache'] = new WP_Object_Cache();
	}
}

if (!function_exists('wp_cache_add')) {
	function wp_cache_add($key, $data, $group = '', $expire = 0) {
		global $wp_object_cache;
		return $wp_object_cache->add($key, $data, $group, (int) $expire);
	}
}

if (!function_exists('wp_cache_set')) {
	function wp_cache_set($key, $data, $group = '', $expire = 0) {
		global $wp_object_cache;
		return $wp_object_cache->set($key, $data, $group, (int) $expire);
	}
}

if (!function_exists('wp_cache_replace')) {
	function wp_cache_replace($key, $data, $group = '', $expire = 0) {
		global $wp_object_cache;
		return $wp_object_cache->replace($key, $data, $group, (int) $expire);
	}
}

if (!function_exists('wp_cache_get')) {
	function wp_cache_get($key, $group = '', $force = false, &$found = null) {
		global $wp_object_cache;
		return $wp_object_cache->get($key, $group, $force, $found);
	}
}

if (!function_exists('wp_cache_delete')) {
	function wp_cache_delete($key, $group = '') {
		global $wp_object_cache;
		return $wp_object_cache->delete($key, $group);
	}
}

if (!function_exists('wp_cache_flush')) {
	function wp_cache_flush() {
		global $wp_object_cache;
		return $wp_object_cache->flush();
	}
}

if (!function_exists('wp_cache_flush_runtime')) {
	function wp_cache_flush_runtime() {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'flush_runtime') ? $wp_object_cache->flush_runtime() : false;
	}
}

if (!function_exists('wp_cache_flush_group')) {
	function wp_cache_flush_group($group) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'flush_group') ? $wp_object_cache->flush_group($group) : false;
	}
}

if (!function_exists('wp_cache_incr')) {
	function wp_cache_incr($key, $offset = 1, $group = '') {
		global $wp_object_cache;
		return $wp_object_cache->incr($key, $offset, $group);
	}
}

if (!function_exists('wp_cache_decr')) {
	function wp_cache_decr($key, $offset = 1, $group = '') {
		global $wp_object_cache;
		return $wp_object_cache->decr($key, $offset, $group);
	}
}

if (!function_exists('wp_cache_add_global_groups')) {
	function wp_cache_add_global_groups($groups) {
		global $wp_object_cache;
		$wp_object_cache->add_global_groups($groups);
	}
}

if (!function_exists('wp_cache_add_non_persistent_groups')) {
	function wp_cache_add_non_persistent_groups($groups) {
		global $wp_object_cache;
		$wp_object_cache->add_non_persistent_groups($groups);
	}
}

if (!function_exists('wp_cache_switch_to_blog')) {
	function wp_cache_switch_to_blog($blog_id) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'switch_to_blog') ? $wp_object_cache->switch_to_blog($blog_id) : false;
	}
}

if (!function_exists('wp_cache_reset')) {
	function wp_cache_reset() {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'reset') ? $wp_object_cache->reset() : false;
	}
}

if (!function_exists('wp_cache_close')) {
	function wp_cache_close() {
		return true;
	}
}

if (!function_exists('wp_cache_get_multiple')) {
	function wp_cache_get_multiple($keys, $group = '', $force = false) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'get_multiple') ? $wp_object_cache->get_multiple($keys, $group, $force) : array();
	}
}

if (!function_exists('wp_cache_set_multiple')) {
	function wp_cache_set_multiple($data, $group = '', $expire = 0) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'set_multiple') ? $wp_object_cache->set_multiple($data, $group, $expire) : array();
	}
}

if (!function_exists('wp_cache_add_multiple')) {
	function wp_cache_add_multiple($data, $group = '', $expire = 0) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'add_multiple') ? $wp_object_cache->add_multiple($data, $group, $expire) : array();
	}
}

if (!function_exists('wp_cache_delete_multiple')) {
	function wp_cache_delete_multiple($keys, $group = '') {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'delete_multiple') ? $wp_object_cache->delete_multiple($keys, $group) : array();
	}
}

if (!function_exists('wp_cache_supports')) {
	function wp_cache_supports($feature) {
		global $wp_object_cache;
		return method_exists($wp_object_cache, 'supports') ? $wp_object_cache->supports($feature) : false;
	}
}
