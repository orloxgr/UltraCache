<?php
/**
 * Redis backend for the generated UltraCache object-cache drop-in.
 */

defined('ABSPATH') || exit;

final class Ultra_Cache_Object_Cache_Redis_Backend extends Ultra_Cache_Object_Cache_Abstract_Backend {
	private $runtime_dirty = array();

	public function __construct(Ultra_Cache_Object_Cache_Backend_Context $context) {
		parent::__construct('redis', $context);
	}

	private function get_runtime_dirty_id($key, $group) {
		return $this->context->get_runtime_scope($group) . "\0" . (string) $group . "\0" . (string) $key;
	}

	private function mark_runtime_dirty($key, $group) {
		$this->runtime_dirty[$this->get_runtime_dirty_id($key, $group)] = true;
	}

	private function clear_runtime_dirty($key, $group) {
		unset($this->runtime_dirty[$this->get_runtime_dirty_id($key, $group)]);
	}

	private function clear_runtime_dirty_group($group) {
		$prefix = $this->context->get_runtime_scope($group) . "\0" . (string) $group . "\0";
		foreach (array_keys($this->runtime_dirty) as $dirty_id) {
			if (0 === strpos((string) $dirty_id, $prefix)) {
				unset($this->runtime_dirty[$dirty_id]);
			}
		}
	}

	private function clear_runtime_dirty_local_scopes() {
		foreach (array_keys($this->runtime_dirty) as $dirty_id) {
			if (0 !== strpos((string) $dirty_id, "global\0")) {
				unset($this->runtime_dirty[$dirty_id]);
			}
		}
	}

	private function is_runtime_dirty($key, $group) {
		return !empty($this->runtime_dirty[$this->get_runtime_dirty_id($key, $group)]);
	}

	protected function read_persistent_payload($key, $group) {
		return $this->context->read_redis_payload($key, $group);
	}

	public function get_multiple($keys, $group = 'default', $force = false) {
		$group = $this->context->normalize_group($group);
		if ($this->context->is_non_persistent_group($group)) {
			return parent::get_multiple($keys, $group, $force);
		}
		$pending = array();
		foreach ((array) $keys as $key) {
			$key = $this->context->normalize_key($key);
			if ($force || !$this->context->runtime_has($key, $group)) {
				$pending[$key] = $key;
			}
		}
		$payloads = $pending ? $this->context->read_redis_payloads(array_values($pending), $group) : array();
		if (!is_array($payloads)) {
			// A real MGET failure (for example an existing GET-only ACL) must not
			// cancel the requested reads. Perform their original native GETs.
			return parent::get_multiple($keys, $group, $force);
		}
		$values = array();
		foreach ((array) $keys as $key) {
			$normalized = $this->context->normalize_key($key);
			$found = false;
			if ((!$force && $this->context->runtime_has($normalized, $group)) || !array_key_exists($normalized, $payloads)) {
				$values[$key] = $this->get($key, $group, $force, $found);
			} else {
				$values[$key] = $this->get_persistent_result($normalized, $group, $force, $payloads[$normalized], $found);
			}
		}
		return $values;
	}

	protected function preserve_runtime_on_forced_miss($key, $group) {
		return $this->is_runtime_dirty($key, $group) || parent::preserve_runtime_on_forced_miss($key, $group);
	}

	protected function write_persistent_payload($key, $group, $payload, $expire) {
		if ($this->context->write_redis_payload($key, $group, $payload, (int) $expire)) {
			$this->clear_runtime_dirty($key, $group);
			return true;
		}
		$invalidated = $this->context->delete_redis_payload($key, $group);
		if ($invalidated) {
			$this->mark_runtime_dirty($key, $group);
		}
		// Request-only fallback is successful only if no old remote value survives.
		return $invalidated;
	}

	public function add($key, $data, $group = 'default', $expire = 0) {
		$group = $this->context->normalize_group($group);
		$key = $this->context->normalize_key($key);

		if ($this->context->should_suspend_cache_addition()) {
			return false;
		}

		if ($this->context->runtime_has($key, $group)) {
			return false;
		}

		if ($this->context->is_non_persistent_group($group)) {
			$this->context->runtime_set($key, $group, $data);
			return true;
		}

		$payload = $this->context->build_payload($key, $group, $data, (int) $expire);
		if (!is_array($payload)) {
			return false;
		}

		$status = $this->context->add_redis_payload($key, $group, $payload, (int) $expire);
		if ('stored' === $status) {
			$this->clear_runtime_dirty($key, $group);
			$this->context->runtime_set($key, $group, $data);
			return true;
		}
		if ('exists' === $status) {
			return false;
		}
		if ('unavailable' === $status) {
			// Preserve the existing request-local fallback when Redis cannot be reached.
			$this->mark_runtime_dirty($key, $group);
			$this->context->runtime_set($key, $group, $data);
			return true;
		}
		if ('unsupported' !== $status) {
			return false;
		}

		// Unsupported values remain request-local, but still respect an existing Redis key.
		$found = false;
		$this->get($key, $group, true, $found);
		if ($found) {
			return false;
		}
		$this->mark_runtime_dirty($key, $group);
		$this->context->runtime_set($key, $group, $data);
		return true;
	}

	public function replace($key, $data, $group = 'default', $expire = 0) {
		$group = $this->context->normalize_group($group);
		$key = $this->context->normalize_key($key);
		$runtime_exists = $this->context->runtime_has($key, $group);

		if ($this->context->is_non_persistent_group($group)) {
			if (!$runtime_exists) {
				return false;
			}
			$this->context->runtime_set($key, $group, $data);
			return true;
		}

		$payload = $this->context->build_payload($key, $group, $data, (int) $expire);
		if (!is_array($payload)) {
			return false;
		}

		$status = $this->context->replace_redis_payload($key, $group, $payload, (int) $expire);
		if ('stored' === $status) {
			$this->clear_runtime_dirty($key, $group);
			$this->context->runtime_set($key, $group, $data);
			return true;
		}

		if ('missing' === $status || 'unavailable' === $status) {
			if (!$runtime_exists) {
				return false;
			}
			// A request-local value remains replaceable without recreating a concurrently deleted key.
			$this->mark_runtime_dirty($key, $group);
			$this->context->runtime_set($key, $group, $data);
			return true;
		}

		if ('unsupported' !== $status) {
			return false;
		}

		if (!$runtime_exists) {
			$found = false;
			$this->get($key, $group, true, $found);
			if (!$found) {
				return false;
			}
		}

		// Prevent a stale persistent value when the replacement cannot be stored in Redis.
		$this->mark_runtime_dirty($key, $group);
		$this->context->runtime_set($key, $group, $data);
		return $this->context->delete_redis_payload($key, $group);
	}

	private function mutate_numeric($key, $offset, $group, $decrement) {
		$group = $this->context->normalize_group($group);
		$key = $this->context->normalize_key($key);

		if ($this->context->is_non_persistent_group($group)) {
			return $decrement
				? parent::decr($key, (int) $offset, $group)
				: parent::incr($key, (int) $offset, $group);
		}

		$runtime_present = $this->context->runtime_has($key, $group);
		$runtime_value = $runtime_present ? $this->context->runtime_get($key, $group) : null;
		$result = $this->context->mutate_redis_numeric_payload(
			$key,
			$group,
			(int) $offset,
			(bool) $decrement,
			$runtime_present,
			$runtime_value,
			$runtime_present && $this->is_runtime_dirty($key, $group)
		);
		$status = isset($result['status']) ? (string) $result['status'] : 'unavailable';

		if ('stored' === $status && array_key_exists('value', $result)) {
			$this->clear_runtime_dirty($key, $group);
			$this->context->record_hit();
			$this->context->runtime_set($key, $group, $result['value']);
			return $result['value'];
		}

		if ('unavailable' === $status && $runtime_present) {
			$this->mark_runtime_dirty($key, $group);
			$value = is_numeric($runtime_value) ? $runtime_value : 0;
			$value = $decrement ? ($value - (int) $offset) : ($value + (int) $offset);
			if ($value < 0) {
				$value = 0;
			}
			$this->context->record_hit();
			$this->context->runtime_set($key, $group, $value);
			return $value;
		}

		if ('missing' === $status || ('unavailable' === $status && !$runtime_present)) {
			$this->context->record_miss();
		}
		return false;
	}

	public function incr($key, $offset = 1, $group = 'default') {
		return $this->mutate_numeric($key, (int) $offset, $group, false);
	}

	public function decr($key, $offset = 1, $group = 'default') {
		return $this->mutate_numeric($key, (int) $offset, $group, true);
	}

	public function flush() {
		$this->runtime_dirty = array();
		return parent::flush();
	}

	public function flush_runtime($persistent_only = false) {
		$this->runtime_dirty = array();
		return parent::flush_runtime($persistent_only);
	}

	public function reset_runtime() {
		$this->clear_runtime_dirty_local_scopes();
		return parent::reset_runtime();
	}

	public function flush_group($group) {
		$group = $this->context->normalize_group($group);
		$this->clear_runtime_dirty_group($group);
		return parent::flush_group($group);
	}

}
