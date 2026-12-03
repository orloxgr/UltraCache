<?php
/** Observe the actual lifecycle removal; diagnostic transport is independent. */
if (!defined('ABSPATH')) { exit; }

/** Drain actual publishers/GC before removing their named cache namespace. */
function ultracache_lifecycle_hold_publication($cache_dir, $relative = 'locks/page-cache-publication.lock')
{
    if (''===trim((string)$cache_dir)) { return new WP_Error('ultracache_cleanup_publication_path','The configured cache directory could not be resolved.'); }
    if (!in_array($relative,array('locks/page-cache-publication.lock','owner'),true)) { return new WP_Error('ultracache_cleanup_publication_path','The native coordination resource is not supported.'); }
    $path=rtrim((string)$cache_dir,'/\\').'/'.$relative;$cause='';
    $native=static function (callable $operation) use (&$cause) {
        $cause='';set_error_handler(static function ($severity,$message) use (&$cause) { $cause.=(string)$message;return true; });
        try { return $operation(); }
        catch (Throwable $error) { $cause.=$error->getMessage();return false; }
        finally { restore_error_handler(); }
    };
    // Confirm real absence from an observable parent, rather than treating an
    // unreadable coordination file as absent. This creates no file/directory.
    $absent=static function () use ($path,$native) {
        $child=$path;
        while (dirname($child)!==$child) {
            $parent=dirname($child);$entries=$native(static fn()=>scandir($parent,SCANDIR_SORT_NONE));
            if (is_array($entries)) { return !in_array(basename($child),$entries,true); }
            $child=$parent;
        }
        return false;
    };
    for (;;) {
        $handle=$native(static fn()=>fopen($path,'rb'));
        if (!is_resource($handle)) {
            $open_cause=$cause;
            return $absent()?null:new WP_Error('ultracache_cleanup_publication_open','Cache publication ownership could not be observed. '.$open_cause.' '.$cause);
        }
        $opened=$native(static fn()=>fstat($handle));
        $root=$native(static fn()=>realpath($cache_dir));$target=$native(static fn()=>realpath($path));
        if (!is_string($root)||!is_string($target)||!str_starts_with(str_replace('\\','/',$target),rtrim(str_replace('\\','/',$root),'/').'/')) {
            fclose($handle);return new WP_Error('ultracache_cleanup_publication_path','The publication mutex is outside its configured cache namespace. '.$cause);
        }
        if (!is_array($opened)||0100000!==($opened['mode']&0170000)||!$native(static fn()=>flock($handle,LOCK_EX))) {
            fclose($handle);return new WP_Error('ultracache_cleanup_publication_lock','Cache publication ownership could not be acquired. '.$cause);
        }
        clearstatcache(true,$path);$named=$native(static fn()=>stat($path));
        if (is_array($named)&&$named['dev']===$opened['dev']&&$named['ino']===$opened['ino']) { return $handle; }
        flock($handle,LOCK_UN);fclose($handle);
        if ($absent()) { return null; }
        // A real owner replaced the entry while this descriptor was queued.
        // Reopen that named mutex; owning an orphan inode would not coordinate.
    }
}

function ultracache_lifecycle_release_publication($handle)
{
    if (is_resource($handle)) { flock($handle,LOCK_UN);fclose($handle); }
}

function ultracache_lifecycle_cleanup_filesystem(callable $operation, $target, $stage, array &$failures, array &$events)
{
    $native = array(); $previous = null; $exception = null; $result = false;
    $previous = set_error_handler(static function ($severity, $message, $file, $line) use (&$native, &$previous) {
        if ($severity & (E_WARNING | E_USER_WARNING)) { $native[] = (string) $message; }
        if (is_callable($previous)) {
            try { return $previous($severity, $message, $file, $line); }
            catch (\Throwable $error) { $native[] = 'The diagnostic error handler failed: ' . $error->getMessage(); }
        }
        return false;
    });
    try { $result = $operation(); }
    catch (\Throwable $error) { $exception = $error; }
    finally { restore_error_handler(); }

    $completed = !$exception && !is_wp_error($result) && false !== $result;
    if ($exception) { $native[] = $exception->getMessage(); }
    if (is_wp_error($result)) { $native = array_merge($native, $result->get_error_messages()); }
    if (!$completed && !$native) { $native[] = 'The filesystem could not remove the requested path.'; }

    // Keep every native occurrence. The shared collector counts identical events;
    // a summary in the response is not a substitute for the individual History rows.
    foreach ($native as $message) {
        $event_target = $target;
        if (preg_match('/^(?:unlink|rmdir)\((.+)\):/s', $message, $match)) { $event_target = $match[1]; }
        $code = $completed ? 'ultracache_filesystem_cleanup_warning' : 'ultracache_filesystem_cleanup_failed';
        $event_message = $completed ? 'Cleanup completed with a native warning: ' . $message : $message;
        ultracache_lifecycle_cleanup_attempt(static fn() => new WP_Error($code, $event_message), $event_target, $stage, $events);
    }
    if (!$completed) {
        $message = implode('; ', array_unique($native));
        ultracache_lifecycle_cleanup_attempt(static fn() => new WP_Error('ultracache_filesystem_cleanup_failed', $message), $target, $stage, $failures);
    }
    return $completed;
}

function ultracache_lifecycle_report_filesystem_events(array $events, $keep_history, $source)
{
    foreach ($events as $event) {
        $warning = $event['codes'] === 'ultracache_filesystem_cleanup_warning';
        ultracache_lifecycle_report_cleanup_failures(array($event), $keep_history, $source,
            $warning ? 'filesystem_cleanup_warning' : 'filesystem_cleanup_failed',
            $warning ? 'filesystem cleanup warning' : 'filesystem cleanup incomplete');
    }
}
