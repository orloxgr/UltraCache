<?php
/** Compose ready replacement groups against one immutable original document. */
if (!defined('ABSPATH')) { exit; }

class Ultra_Cache_HTML_Composer
{
    /** Independent groups remain publishable when another group fails. */
    public static function compose($original, array $groups)
    {
        $accepted = array(); $edits = array(); $errors = array(); $conflicts = array(); $pending = $groups;
        $labels = array('javascript' => 'JavaScript', 'styles' => 'CSS/fonts', 'images' => 'Images',
            'asset-cleanup' => 'Asset Cleanup', 'iframes' => 'Iframes');
        do {
            $progress = false;
            foreach ($pending as $key => $group) {
                if (array_diff($group['dependencies'] ?? array(), array_keys($accepted))) { continue; }
                $candidate = array(); $failure = '';
                foreach ($group['replacements'] ?? array() as $edit) {
                    $offset = $edit['offset'] ?? null; $length = $edit['length'] ?? null;
                    if (!is_int($offset) || !is_int($length) || $offset < 0 || $length < 0
                        || $offset > strlen($original) || $length > strlen($original) - $offset
                        || !is_string($edit['html'] ?? null)
                        || !is_string($edit['sha256'] ?? null)
                        || !hash_equals(hash('sha256', substr($original, $offset, $length)), $edit['sha256'])) {
                        $failure = 'The replacement does not identify bytes in this original HTML version.'; break;
                    }
                    foreach (array_merge($edits, $candidate) as $other) {
                        // Several helpers can be inserted at a shared boundary.
                        // Insertion inside a replaced range would be lost.
                        $overlap = $length && $other['length']
                            ? $offset < $other['offset'] + $other['length'] && $other['offset'] < $offset + $length
                            : ($length ? $other['offset'] > $offset && $other['offset'] < $offset + $length
                                : $offset > $other['offset'] && $offset < $other['offset'] + $other['length']);
                        if ($overlap) {
                            $conflicts[$key] = array('group' => (string) $key, 'offset' => $offset, 'length' => $length,
                                'other_group' => $other['group'], 'other_offset' => $other['offset'], 'other_length' => $other['length']);
                            $owner = $labels[$key] ?? (string) $key;
                            $other_owner = $labels[$other['group']] ?? $other['group'];
                            $failure = $key === $other['group']
                                ? 'The ' . $owner . ' optimizer produced overlapping changes to the same part of the page.'
                                : 'Page preparation could not combine ' . $owner . ' and ' . $other_owner
                                    . ': both changed the same part of the original HTML.';
                            break 2;
                        }
                    }
                    $edit['group'] = (string) $key;
                    $candidate[] = $edit;
                }
                if ('' === $failure) {
                    foreach ($group['assets'] ?? array() as $asset) {
                        if (!is_string($asset) || !ultracache_is_allowed_readable_path($asset, 'collector_asset') || !is_file($asset) || !is_readable($asset)) {
                            $failure = 'A replacement asset is not ready: ' . (is_scalar($asset) ? $asset : 'invalid asset reference'); break;
                        }
                    }
                }
                unset($pending[$key]); $progress = true;
                if ('' !== $failure) { $errors[$key] = $failure; continue; }
                $accepted[$key] = true;
                foreach ($candidate as $edit) { $edit['order'] = count($edits); $edits[] = $edit; }
            }
        } while ($progress && $pending);
        // Assemble forward so byte offsets always refer to the original and
        // boundary insertions have deterministic order, including at EOF.
        usort($edits, static function ($left, $right) {
            return ($left['offset'] <=> $right['offset']) ?: (($left['length'] <=> $right['length']) ?: ($left['order'] <=> $right['order']));
        });
        $html = ''; $cursor = 0;
        foreach ($edits as $edit) {
            $html .= substr($original, $cursor, $edit['offset'] - $cursor) . $edit['html'];
            $cursor = $edit['offset'] + $edit['length'];
        }
        $html .= substr($original, $cursor);
        return array('html' => $html, 'applied' => array_keys($accepted), 'pending' => array_keys($pending), 'errors' => $errors, 'conflicts' => $conflicts);
    }
}
