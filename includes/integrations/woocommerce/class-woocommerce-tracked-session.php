<?php
/** Observe native Woo writes without replacing its persistence or cookie issuer. */
defined('ABSPATH') || exit;

class Ultra_Cache_WooCommerce_Tracked_Session extends WC_Session_Handler
{
    private $ultracache_observer;

    public function __construct($observer = null)
    {
        parent::__construct();
        $this->ultracache_observer = $observer instanceof Ultra_Cache_Varnish_Private_Mutations
            ? $observer : (class_exists('Ultra_Cache_Varnish_Private_Mutations', false)
                ? Ultra_Cache_Varnish_Private_Mutations::current() : null);
    }

    public function set($key, $value)
    {
        $key = sanitize_key($key);
        if (null === $value) { return $this->__unset($key); }
        $old = $this->_data[$key] ?? null;
        if ($old !== maybe_serialize($value) && maybe_unserialize($old) !== $value) { $this->ultracache_before(); }
        return parent::set($key, $value);
    }

    public function __unset($key)
    {
        if (isset($this->_data[sanitize_key($key)])) { $this->ultracache_before(); }
        parent::__unset($key);
    }

    public function save_data($old_session_key = '')
    {
        $entry = $this->_dirty && $this->has_session() ? $this->ultracache_before() : null;
        if ($this->_dirty && $this->has_session() && !empty($old_session_key)
            && $this->get_customer_id() !== $old_session_key && !is_object(get_user_by('id', $old_session_key))) {
            // Native login migration upserts the new user BEFORE deleting the
            // old guest. Fence both real owners before that first SQL statement.
            $this->ultracache_before($old_session_key);
        }
        try { return parent::save_data($old_session_key); }
        finally {
            if (is_array($entry)) {
                $this->ultracache_observer->after($entry,
                    Ultra_Cache_WooCommerce_Application_State::persistence_evidence(null, $this), 'save', true);
            }
        }
    }

    public function delete_session($customer_id)
    {
        $entry = $customer_id ? $this->ultracache_before($customer_id) : null;
        try { return parent::delete_session($customer_id); }
        finally {
            if (is_array($entry)) {
                $evidence = Ultra_Cache_WooCommerce_Application_State::session_mutation_deadline($customer_id, $this);
                if (is_array($evidence)) { $evidence['matches'] = !$evidence['found']; }
                $this->ultracache_observer->after($entry, $evidence, 'delete');
            }
        }
    }

    public function update_session_timestamp($customer_id, $timestamp)
    {
        // A native deadline extension changes neither the stored contents nor
        // the validity of already-cached objects bounded by the older deadline.
        // In particular, a background request must not purge an unchanged cart.
        $previous = $customer_id && is_numeric($timestamp)
            ? Ultra_Cache_WooCommerce_Application_State::session_mutation_deadline($customer_id, $this) : null;
        if (is_array($previous) && !empty($previous['known']) && !empty($previous['found'])
            && (int) $timestamp >= (int) $previous['expires']) {
            if ((int) $timestamp === (int) $previous['expires']) { return; }
            // Qualify the extension in the write itself: another request may
            // have renewed this row since the independent committed read.
            // A lost comparison follows the ordinary invalidating native path.
            $updated = $GLOBALS['wpdb']->update($this->_table,
                array('session_expiry' => $timestamp),
                array('session_key' => $customer_id, 'session_expiry' => (int) $previous['expires']),
                array('%d'), array('%s', '%d'));
            if (1 === $updated) { return; }
        }
        $entry = $customer_id ? $this->ultracache_before($customer_id, is_numeric($timestamp) ? (int) $timestamp : 0) : null;
        try { return parent::update_session_timestamp($customer_id, $timestamp); }
        finally {
            if (is_array($entry)) {
                $evidence = Ultra_Cache_WooCommerce_Application_State::session_mutation_deadline($customer_id, $this);
                if (is_array($evidence)) { $evidence['matches'] = $evidence['found'] && $evidence['expires'] === (int) $timestamp; }
                // Keep a coalesced pending data change for its real save. A
                // confirmed timestamp-only write can complete before capture.
                $this->ultracache_observer->after($entry, $evidence, 'expiry', !$this->_dirty);
            }
        }
    }

    private function ultracache_owner()
    {
        try {
            if ($this->ultracache_observer instanceof Ultra_Cache_Varnish_Private_Mutations) { return $this->ultracache_observer; }
            $owner = Ultra_Cache_Varnish_Private_Mutations::current();
            if (!$owner) {
                $connection = Ultra_Cache_WooCommerce_Application_State::native_write_connection();
                if (null === $connection) { return null; }
                if (!Ultra_Cache_Public_Selection_Registration::has_private_mutation_contract($connection)) { return null; }
                $owner = Ultra_Cache_Varnish_Private_Mutations::for_native_write($connection,
                    Ultra_Cache_Public_Selection_Registration::scope(), ultracache_varnish_private_reuse_policy());
            }
            if (is_wp_error($owner)) { return null; }
            return $this->ultracache_observer = $owner;
        } catch (Throwable $error) { return null; }
    }

    private function ultracache_before($customer_id = null, $incoming_expiry = null)
    {
        // In-memory changes without a real native session do not persist yet.
        // Explicit delete/renew APIs, however, can write another native row even
        // when THIS handler has no browser session, including CLI and cron.
        if (null === $customer_id && !$this->has_session()) { return null; }
        $customer_id = null === $customer_id ? $this->get_customer_id() : $customer_id;
        $owner = $this->ultracache_owner();
        if (!$owner) { return null; }
        try {
            if (!is_scalar($customer_id) || '' === (string) $customer_id) { return $owner->before('', 0); }
            $evidence = Ultra_Cache_WooCommerce_Application_State::session_mutation_deadline($customer_id, $this);
            if (!is_array($evidence) || empty($evidence['known'])) {
                return $owner->before('woocommerce|' . $customer_id, 0);
            }
            $expires = !empty($evidence['found']) ? (int) $evidence['expires'] : 0;
            if ($this->has_session() && (string) $customer_id === (string) $this->get_customer_id()) {
                $expires = max($expires, (int) $this->_session_expiration);
            }
            if (null !== $incoming_expiry) { $expires = max($expires, $incoming_expiry); }
            return $owner->before('woocommerce|' . $customer_id, $expires);
        } catch (Throwable $error) {
            try { return $owner->before('', 0); } catch (Throwable $ignored) { return null; }
        }
    }
}
