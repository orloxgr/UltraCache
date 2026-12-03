<?php
/** Same-request current-state guard. Empty native state is NOT public HTML approval. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-native-files-session-provider.php';

final class Ultra_Cache_Native_Files_Session_Gate
{
    private $file;
    private string $path;
    private array $identity;
    private int $size;

    private function __construct($file, string $path, array $identity, int $size)
    {
        $this->file = $file; $this->path = $path; $this->identity = $identity; $this->size = $size;
    }

    /** Caller must separately validate the current public-object admission. */
    public static function acquire($id, array $expected_provider): array
    {
        if ($id === null) { return array('reason' => 'absent', 'io' => 0); }
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9,-]{1,256}\z/D', $id)) { return array('reason' => 'invalid-identity'); }
        if (!function_exists('session_status') || session_status() !== PHP_SESSION_NONE || session_id() !== '' || session_module_name() !== 'files') {
            return array('reason' => 'provider-unobserved');
        }
        $provider = Ultra_Cache_Native_Files_Session_Provider::describe((string) session_save_path(), session_name());
        if ($provider === null || !in_array($provider['serializer'], array('php', 'php_binary', 'php_serialize'), true)) {
            return array('reason' => 'provider-unobserved');
        }
        $actual = Ultra_Cache_Native_Files_Session_Provider::fingerprint($provider);
        ksort($actual); ksort($expected_provider);
        if ($expected_provider !== $actual) { return array('reason' => 'provider-changed'); }
        if (!function_exists('posix_geteuid') || !function_exists('posix_getuid')) { return array('reason' => 'file-owner-unobserved'); }
        if (strlen($id) <= $provider['depth']) { return array('reason' => 'invalid-identity'); }
        $path = $provider['root'];
        for ($index = 0; $index < $provider['depth']; $index++) { $path .= DIRECTORY_SEPARATOR . $id[$index]; }
        $path .= DIRECTORY_SEPARATOR . 'sess_' . $id;
        clearstatcache(true, $path);
        $before = self::io(static fn() => lstat($path));
        if ($before === false) { return array('reason' => 'missing'); }
        if (!self::regular($before)) { return array('reason' => 'file-identity-unobserved'); }
        // r+b never creates a missing path. Renewal must operate on this fd,
        // never touch(path), which can recreate a destroyed session.
        $file = self::io(static fn() => fopen($path, 'r+b'));
        if ($file === false) { return array('reason' => 'unreadable'); }
        $would_block = 0;
        $locked = self::io(static function () use ($file, &$would_block) { return flock($file, LOCK_EX | LOCK_NB, $would_block); });
        if (!$locked) {
            fclose($file); return array('reason' => $would_block ? 'writer-busy' : 'locking-unavailable');
        }
        $now = self::io(static fn() => fstat($file));
        if ($now === false || !self::same($before, $now)) { fclose($file); return array('reason' => 'file-replaced'); }
        $uid = posix_getuid(); $euid = posix_geteuid();
        if ($uid !== 0 && !in_array($now['uid'], array(0, $uid, $euid), true)) {
            fclose($file); return array('reason' => 'file-owner-unobserved');
        }
        if (time() - $now['mtime'] > (int) ini_get('session.gc_maxlifetime')) {
            fclose($file); return array('reason' => 'expired');
        }
        $empty = $provider['serializer'] === 'php_serialize' ? 'a:0:{}' : '';
        $data = self::io(static fn() => fread($file, strlen($empty) + 1));
        if ($data === false) { fclose($file); return array('reason' => 'read-unavailable'); }
        if ($now['size'] !== strlen($empty) || $data !== $empty) {
            fclose($file); return array('reason' => 'meaningful-state');
        }
        $guard = new self($file, $path, $now, strlen($empty));
        if (!$guard->current()) { $guard->release(); return array('reason' => 'file-replaced'); }
        return array('reason' => 'empty-live-state-only', 'guard' => $guard);
    }

    /** Keep the native writer excluded until delivery; release before origin fallback. */
    public function prepare_delivery(): string
    {
        if (!is_resource($this->file)) { return 'guard-released'; }
        if (!$this->current()) { $this->release(); return 'file-replaced'; }
        $file = $this->file;
        $before = self::io(static fn() => fstat($file));
        if ($before === false || time() - $before['mtime'] > (int) ini_get('session.gc_maxlifetime')) {
            $this->release(); return 'expired';
        }
        $file = $this->file; $size = $this->size;
        // Same-size fd truncation refreshes mtime on the verified native Linux
        // files provider without changing bytes or creating a replacement path.
        if (!self::io(static fn() => ftruncate($file, $size))) { $this->release(); return 'renewal-failed'; }
        $after = self::io(static fn() => fstat($file));
        // Linux inode timestamps use the kernel's coarse clock; PHP time()
        // can already be in the next second. Compare the same inode's before/
        // after state and actual native expiry, not a newer wall-clock floor.
        if ($after === false || $after['mtime'] < $before['mtime']
            || time() - $after['mtime'] > (int) ini_get('session.gc_maxlifetime')
            || $after['size'] !== $size || !$this->current()) {
            $this->release(); return 'renewal-unobserved';
        }
        return 'empty-live-state-only';
    }

    private function current(): bool
    {
        clearstatcache(true, $this->path);
        $linked = self::io(fn() => lstat($this->path));
        return is_resource($this->file) && $linked !== false && self::same($this->identity, $linked)
            && $linked['size'] === $this->size;
    }

    private static function regular(array $stat): bool { return ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1; }
    private static function same(array $a, array $b): bool
    {
        return self::regular($b) && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'] && $a['uid'] === $b['uid'];
    }

    /** Native warnings can contain the SID path; expose only the caller's fixed reason. */
    private static function io(callable $operation)
    {
        set_error_handler(static fn() => true);
        try { return $operation(); }
        finally { restore_error_handler(); }
    }

    public function release(): void
    {
        if (is_resource($this->file)) { fclose($this->file); }
        $this->file = null;
    }
    public function __destruct() { $this->release(); }
    public function __debugInfo(): array { return array('held' => is_resource($this->file)); }
    public function __serialize(): array { throw new LogicException('A request-local session guard cannot be persisted.'); }
    private function __clone() {}
}
