<?php
/** Resumable full inventory of the active persistent object-cache backend. */
defined('ABSPATH') || exit;

trait Ultra_Cache_Object_Cache_Full_Count_Trait {

	private static function full_count_target_identity($backend) {
		$settings = self::get_plugin_settings();
		$target = array('backend' => $backend);
		if ('disk' === $backend) { $target['path'] = ULTRACACHE_OBJECT_CACHE_DIR; }
		if ('sqlite' === $backend) { $target['path'] = self::get_sqlite_path(); }
		if ('apcu' === $backend) { $target['prefix'] = self::get_apcu_prefix(); }
		if ('redis' === $backend) {
			$target['prefix'] = self::get_redis_prefix();
			foreach (array('redis_host', 'redis_port', 'redis_database', 'redis_use_tls', 'redis_username') as $key) { $target[$key] = $settings[$key] ?? ''; }
		}
		return hash('sha256', wp_json_encode($target));
	}

	private static function full_count_failure($backend, $stage, $file = '') {
		$message = sprintf(__('The %1$s object-cache count could not finish during %2$s.', 'ultracache'), $backend, $stage);
		try { if (class_exists('Ultra_Cache_Error_History')) {
			Ultra_Cache_Error_History::record('object_count', 'scan_failed', $message,
				array('source_kind' => $backend, 'stage' => $stage, 'file' => $file));
		} } catch (Throwable $error) { /* Retain the original count failure. */ }
		return new WP_Error('object_cache_count_failed', $message);
	}

	/** State is held in the private dashboard job, never accepted from a client cursor. */
	public static function run_full_count_batch(array $state = array()) {
		$status = self::get_backend_status(); $backend = (string) ($status['active'] ?? self::get_selected_backend());
		if (!$state) {
			$state = array('backend' => $backend, 'identity' => self::full_count_target_identity($backend),
				'entries' => 0, 'bytes' => 0, 'startedAt' => time(), 'done' => false);
		}
		if ($backend !== ($state['backend'] ?? '') || self::full_count_target_identity($backend) !== ($state['identity'] ?? '')) {
			return self::full_count_failure($backend, 'target_changed');
		}
		$limit = max(1, (int) apply_filters('ultracache_object_cache_full_count_batch_size', 1000));
		$seconds = max(0.01, (float) apply_filters('ultracache_object_cache_full_count_batch_seconds', 0.25));
		$deadline = microtime(true) + $seconds;
		try {
			if (empty($state['done'])) {
				if ('disk' === $backend) { $result = self::advance_full_disk_count($state, $limit, $deadline); }
				elseif ('redis' === $backend) { $result = self::advance_full_redis_count($state, $limit, $deadline); }
				elseif ('apcu' === $backend) { $result = self::advance_full_apcu_count($state); }
				elseif ('sqlite' === $backend) {
					$counts = self::collect_sqlite_cache_stats();
					$result = !empty($counts['partial']) ? self::full_count_failure('sqlite', 'aggregate_read') : true;
					if (!is_wp_error($result)) { $state['entries'] = (int) $counts['entries']; $state['bytes'] = (int) $counts['bytes']; $state['done'] = true; }
				} else { $state['done'] = true; $result = true; }
				if (is_wp_error($result)) { return $result; }
			}
		} catch (Throwable $error) { return self::full_count_failure($backend, 'backend_read'); }
		$message = !empty($state['done'])
			? sprintf(__('Full object-cache count completed for %s.', 'ultracache'), $backend)
			: sprintf(__('Counting %1$s object cache: %2$d entries measured; continuing.', 'ultracache'), $backend, $state['entries']);
		$out = array('success' => true, 'done' => !empty($state['done']), 'state' => $state, 'message' => $message);
		if ($out['done']) {
			$counts = array('entries' => (int) $state['entries'], 'bytes' => (int) $state['bytes'], 'partial' => false, 'partialReason' => '', 'limit' => 0);
			$out['stats'] = self::get_stats(false, array($backend => $counts));
			$out['stats']['objectCacheStatsMode'] = 'full';
			$out['stats']['objectCacheStatsMeasuredBackend'] = $backend;
			$out['stats']['objectCacheStatsScanStartedAt'] = (int) $state['startedAt'];
			$out['stats']['objectCacheStatsScanCompletedAt'] = time();
		}
		return $out;
	}

	private static function advance_full_disk_count(array &$state, $limit, $deadline) {
		$root = trailingslashit(ULTRACACHE_OBJECT_CACHE_DIR);
		if (!isset($state['directories'])) { $state['directories'] = is_dir($root) ? array(array('path' => '', 'after' => '')) : array(); }
		$work = 0;
		while ($state['directories'] && $work < $limit && (0 === $work || microtime(true) < $deadline)) {
			$index = count($state['directories']) - 1; $frame = $state['directories'][$index]; $dir = $root . $frame['path'];
			if (!is_dir($dir)) { array_pop($state['directories']); continue; }
			$names = @scandir($dir, SCANDIR_SORT_NONE);
			if (!is_array($names)) {
				if (!is_dir($dir)) { array_pop($state['directories']); continue; }
				return self::full_count_failure('disk', 'directory_read', $dir);
			}
			sort($names, SORT_STRING);
			// Find the first remaining name without replaying a numeric offset
			// that changes when earlier files disappear between requests.
			$low = 0; $high = count($names);
			while ($low < $high) { $mid = intdiv($low + $high, 2); if (strcmp($names[$mid], $frame['after']) <= 0) { $low = $mid + 1; } else { $high = $mid; } }
			for ($position = $low; $position < count($names) && $work < $limit && (0 === $work || microtime(true) < $deadline); $position++) {
				$name = $names[$position]; $state['directories'][$index]['after'] = $name; $work++;
				if ('.' === $name || '..' === $name) { continue; }
				$path = $dir . '/' . $name;
				if (is_dir($path) && !is_link($path)) {
					$state['directories'][] = array('path' => ltrim($frame['path'] . '/' . $name, '/'), 'after' => '');
					break;
				}
				if (!is_file($path) || 'cache' !== strtolower(pathinfo($name, PATHINFO_EXTENSION))) { continue; }
				$size = ultracache_safe_filesize($path, 'object_cache_full_count');
				if (false === $size) {
					if (!is_file($path)) { continue; }
					return self::full_count_failure('disk', 'entry_size', $path);
				}
				$state['entries']++; $state['bytes'] += (int) $size;
			}
			if ($position >= count($names) && count($state['directories']) - 1 === $index) { array_pop($state['directories']); }
		}
		$state['done'] = !$state['directories'];
		return true;
	}

	private static function advance_full_redis_count(array &$state, $limit, $deadline) {
		$redis = self::connect_redis();
		if (!$redis instanceof Redis) { return self::full_count_failure('redis', 'connect'); }
		if (!isset($state['redis'])) { $state['redis'] = array('cursor' => '0', 'started' => false, 'pending' => array(), 'offset' => 0, 'seen' => array()); }
		$scan = &$state['redis']; $work = 0; $pattern = self::escape_redis_match_literal(self::get_redis_prefix()) . '*';
		while ($work < $limit && (0 === $work || microtime(true) < $deadline)) {
			if ($scan['offset'] >= count($scan['pending'])) {
				if ($scan['started'] && '0' === $scan['cursor']) { $state['done'] = true; break; }
				$reply = self::with_redis_error_handler_static(static function () use ($redis, $scan, $pattern) { return $redis->rawCommand('SCAN', $scan['cursor'], 'MATCH', $pattern, 'COUNT', 250); }, false);
				if (!is_array($reply) || count($reply) !== 2 || !preg_match('/^\d+$/D', (string) ($reply[0] ?? '')) || !is_array($reply[1] ?? null)) { return self::full_count_failure('redis', 'cursor_read'); }
				$scan['cursor'] = (string) $reply[0]; $scan['pending'] = array_values($reply[1]); $scan['offset'] = 0; $scan['started'] = true; $work++;
				if (!$scan['pending']) { continue; }
			}
			$key = (string) $scan['pending'][$scan['offset']]; $hash = hash('sha256', $key);
			if (!isset($scan['seen'][$hash])) {
				$size = self::with_redis_error_handler_static(static function () use ($redis, $key) { return $redis->strlen($key); }, false);
				if (!is_int($size) && !ctype_digit((string) $size)) { return self::full_count_failure('redis', 'entry_size'); }
				$state['entries']++; $state['bytes'] += (int) $size; $scan['seen'][$hash] = true;
			}
			$scan['offset']++; $work++;
		}
		return true;
	}

	private static function advance_full_apcu_count(array &$state) {
		if (!self::apcu_supported()) { return self::full_count_failure('apcu', 'provider_unavailable'); }
		$pattern = '/^' . preg_quote(self::get_apcu_prefix(), '/') . '(?!namespace$|group_version:|lock:)/';
		if (class_exists('APCUIterator')) {
			$iterator = new APCUIterator($pattern, APC_ITER_KEY | APC_ITER_MEM_SIZE, 128);
			$state['entries'] = (int) $iterator->getTotalCount(); $state['bytes'] = (int) $iterator->getTotalSize();
		} else {
			$info = apcu_cache_info(false);
			if (!is_array($info['cache_list'] ?? null)) { return self::full_count_failure('apcu', 'inventory_read'); }
			foreach ($info['cache_list'] as $entry) {
				$key = (string) ($entry['info'] ?? $entry['key'] ?? '');
				if (preg_match($pattern, $key)) { $state['entries']++; $state['bytes'] += (int) ($entry['mem_size'] ?? 0); }
			}
		}
		$state['done'] = true;
		return true;
	}
}
