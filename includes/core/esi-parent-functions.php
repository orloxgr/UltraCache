<?php
/** Explicit integration limits and non-blocking diagnostics for owned ESI parent output. */
if (!defined('ABSPATH')) { exit; }

/** A nonpositive limit means unlimited; only explicitly configured positive values restrict output. */
function ultracache_esi_parent_limit_exceeded($fragments, $bytes, $next_bytes, $max_fragments, $max_bytes)
{
    return ($max_fragments > 0 && $fragments >= $max_fragments)
        || ($max_bytes > 0 && $bytes + $next_bytes > $max_bytes);
}

/** Keep exact aggregate impact; notification hooks cannot veto a completed limit decision. */
function ultracache_esi_note_parent_limit(array &$rejected, $provider, $fragment_id, $fragments, $bytes, $next_bytes)
{
    $rejected['fragmentCount'] = ($rejected['fragmentCount'] ?? 0) + 1;
    $rejected['directiveBytes'] = ($rejected['directiveBytes'] ?? 0) + $next_bytes;
    if ('' !== $fragment_id) { $rejected['fragmentIds'][$fragment_id] = true; }
    try {
        do_action($provider === 'litespeed' ? 'ultracache_litespeed_esi_parent_limit_reached' : 'ultracache_esi_parent_limit_reached',
            $fragment_id, $fragments, $bytes);
    } catch (Throwable $error) {
        $rejected['notificationErrors'][] = $error->getMessage();
    }
}

/** One retained summary per affected transformation, rather than one row for every omitted include. */
function ultracache_esi_report_parent_limits($provider, $stage, $max_fragments, $max_bytes, array $usage, array $rejected, $url)
{
    if (empty($rejected['fragmentCount'])) { return; }
    $detail = array('maxFragments' => $max_fragments, 'maxDirectiveBytes' => $max_bytes,
        'emittedFragments' => $usage[0], 'emittedDirectiveBytes' => $usage[1],
        'skippedFragments' => $rejected['fragmentCount'], 'skippedDirectiveBytes' => $rejected['directiveBytes'],
        'fragmentIds' => array_keys($rejected['fragmentIds'] ?? array()),
        'notificationErrors' => $rejected['notificationErrors'] ?? array());
    try {
        if (class_exists('Ultra_Cache_Error_History')) {
            Ultra_Cache_Error_History::record($provider . '_esi', 'esi_parent_limit_reached',
                'An explicitly configured ESI parent limit kept selected fragments in inline delivery.',
                array('stage' => $stage, 'source_kind' => $provider, 'source_identity' => 'esi-parent',
                    'url' => $url, 'detail' => wp_json_encode($detail, JSON_UNESCAPED_SLASHES)));
        }
    } catch (Throwable $error) { unset($error); }
}
