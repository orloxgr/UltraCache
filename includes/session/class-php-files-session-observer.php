<?php
/**
 * Request-local evidence for the native files provider.
 *
 * Loading this class installs nothing. Callers must explicitly install it before
 * session_start; no public HTML approval follows from these observations alone.
 */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-native-files-session-provider.php';

final class Ultra_Cache_PHP_Files_Session_Observer extends SessionHandler implements SessionUpdateTimestampHandlerInterface
{
    private array $expected;
    private ?array $current = null;
    private array $events = array();
    private array $sources = array();
    private ?array $cookie_parameters = null;
    private bool $failed = false;
    private bool $provider_changed = false;
    private ?Closure $on_close = null;
    private bool $notification_failed = false;

    private function __construct(array $descriptor) { $this->expected = $descriptor; }

    /**
     * Explicit controlled-render observer; changes session_module_name() to user.
     * The sink can run during native module shutdown. Bind any native statement
     * while WordPress is active; do not invoke WordPress query hooks from it.
     */
    public static function install(?callable $on_close = null): self|false
    {
        if (session_status() !== PHP_SESSION_NONE || session_id() !== '' || session_module_name() !== 'files') { return false; }
        $descriptor = self::descriptor((string) session_save_path(), (string) session_name());
        if ($descriptor === null || !in_array($descriptor['serializer'], array('php', 'php_binary', 'php_serialize'), true)) { return false; }
        $observer = new self($descriptor);
        $observer->on_close = $on_close === null ? null : Closure::fromCallable($on_close);
        // Keep native request-shutdown persistence. Do not insert an earlier
        // session_write_close shutdown callback ahead of application writers.
        return session_set_save_handler($observer, false) ? $observer : false;
    }

    private static function descriptor(string $path, string $name): ?array
    {
        return Ultra_Cache_Native_Files_Session_Provider::describe($path, $name);
    }

    private function path(string $id): string|false
    {
        $provider = $this->current ?? $this->expected;
        if (preg_match('/\A[A-Za-z0-9,-]{1,256}\z/D', $id) !== 1 || strlen($id) <= $provider['depth']) { return false; }
        $path = $provider['root'];
        for ($index = 0; $index < $provider['depth']; $index++) { $path .= DIRECTORY_SEPARATOR . $id[$index]; }
        return $path . DIRECTORY_SEPARATOR . 'sess_' . $id;
    }

    private function event(string $operation, string|false|null $data = null): void
    {
        $event = array('operation' => $operation);
        if ($data !== null) {
            $serializer = ($this->current ?? $this->expected)['serializer'];
            $event['empty'] = $data === '' || ($serializer === 'php_serialize' && $data === 'a:0:{}');
            if ($data === false) { $this->failed = true; }
        }
        $this->events[] = $event;
    }

    public function open(string $path, string $name): bool
    {
        $opened = parent::open($path, $name);
        $this->current = self::descriptor($path, $name);
        $this->provider_changed = $this->provider_changed || $this->current !== $this->expected;
        $this->failed = $this->failed || !$opened || $this->current === null;
        $parameters = session_get_cookie_params();
        $this->provider_changed = $this->provider_changed || ($this->cookie_parameters !== null && $this->cookie_parameters !== $parameters);
        $this->cookie_parameters = $parameters;
        $this->event('open');
        return $opened;
    }

    public function validateId(string $id): bool
    {
        $path = $this->path($id);
        if ($path === false) { return false; }
        clearstatcache(true, $path);
        return file_exists($path);
    }

    public function read(string $id): string|false
    {
        $data = parent::read($id);
        $this->event('read', $data);
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['function'] ?? '') === 'session_start' && isset($frame['file'], $frame['line'])) {
                $source = array('file' => $frame['file'], 'line' => (int) $frame['line']);
                if (!in_array($source, $this->sources, true)) { $this->sources[] = $source; }
                break;
            }
        }
        return $data;
    }

    public function write(string $id, string $data): bool
    {
        $this->event('write', $data);
        $written = parent::write($id, $data);
        $this->failed = $this->failed || !$written;
        return $written;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $this->event('timestamp', $data);
        // The public SessionHandler API does not expose native utime. touch()
        // could create a replacement if GC unlinks the active session path.
        // Controlled observation renders delegate unchanged bytes to the real
        // native writer instead; no observer runs on ordinary cache HITs.
        $updated = parent::write($id, $data);
        $this->failed = $this->failed || !$updated;
        return $updated;
    }

    public function destroy(string $id): bool
    {
        $this->event('destroy');
        $destroyed = parent::destroy($id);
        $this->failed = $this->failed || !$destroyed;
        return $destroyed;
    }

    public function close(): bool
    {
        $this->event('close');
        $closed = parent::close();
        $this->failed = $this->failed || !$closed;
        if ($this->on_close !== null) {
            try { ($this->on_close)($this->evidence()); }
            catch (Throwable $failure) {
                $this->notification_failed = true;
                // A failed evidence sink must not turn successful native session
                // persistence into an application failure or log personal data.
                error_log('UltraCache PHP-session observation sink failed.');
            }
        }
        return $closed;
    }

    public function evidence(): array
    {
        return array('provider' => $this->expected, 'cookieParameters' => $this->cookie_parameters, 'events' => $this->events, 'startSources' => $this->sources,
            'failed' => $this->failed, 'providerChanged' => $this->provider_changed,
            'notificationFailed' => $this->notification_failed,
            'timestampStrategy' => 'native-write-during-observation',
            'moduleName' => session_module_name());
    }

    public function __serialize(): array { return $this->evidence(); }
}
