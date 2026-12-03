<?php
/** Byte-preserving comparison evidence for an explicitly requested Cookie Scan. */
if (!defined('ABSPATH')) { exit; }
require_once dirname(__DIR__) . '/core/html-tag-scanner-functions.php';

final class Ultra_Cache_Cookie_Scan_Comparison
{
    /** Keep scripts, styles, comments, nonces and inert content in the comparison. */
    private static function tokens($html)
    {
        $tokens = array(); $offset = 0;
        foreach (ultracache_scan_raw_html_tags($html) as $tag) {
            if ($tag['offset'] > $offset) {
                $tokens[] = array('text' => substr($html, $offset, $tag['offset'] - $offset), 'offset' => $offset);
            }
            $tokens[] = array('text' => $tag['raw'], 'offset' => $tag['offset']);
            $offset = $tag['end'];
        }
        if ($offset < strlen($html)) { $tokens[] = array('text' => substr($html, $offset), 'offset' => $offset); }
        return $tokens;
    }

    /** Unique unchanged tokens provide monotonic anchors without quadratic HTML LCS. */
    private static function anchors(array $left, array $right, $start, $left_end, $right_end)
    {
        $positions = array(); $counts = array();
        for ($i = $start; $i < $right_end; ++$i) {
            $key = hash('sha256', $right[$i]['text']);
            $positions[$key] = $i; $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $left_counts = array();
        for ($i = $start; $i < $left_end; ++$i) {
            $key = hash('sha256', $left[$i]['text']);
            $left_counts[$key] = ($left_counts[$key] ?? 0) + 1;
        }
        $pairs = array();
        for ($i = $start; $i < $left_end; ++$i) {
            $key = hash('sha256', $left[$i]['text']);
            if (1 !== $left_counts[$key] || 1 !== ($counts[$key] ?? 0)) { continue; }
            $j = $positions[$key];
            if ($left[$i]['text'] === $right[$j]['text']) { $pairs[] = array($i, $j); }
        }
        $tails = array(); $previous = array();
        foreach ($pairs as $index => $pair) {
            $low = 0; $high = count($tails);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($pairs[$tails[$middle]][1] < $pair[1]) { $low = $middle + 1; } else { $high = $middle; }
            }
            $previous[$index] = $low ? $tails[$low - 1] : -1;
            $tails[$low] = $index;
        }
        $result = array(); $index = $tails ? $tails[count($tails) - 1] : -1;
        while ($index >= 0) { $result[] = $pairs[$index]; $index = $previous[$index]; }
        return array_reverse($result);
    }

    private static function region($left, $right, $left_start, $left_end, $right_start, $right_end)
    {
        while ($left_start < $left_end && $right_start < $right_end && $left[$left_start] === $right[$right_start]) {
            ++$left_start; ++$right_start;
        }
        while ($left_end > $left_start && $right_end > $right_start && $left[$left_end - 1] === $right[$right_end - 1]) {
            --$left_end; --$right_end;
        }
        if ($left_start === $left_end && $right_start === $right_end) { return null; }
        return array('beforeOffset' => $left_start, 'beforeBytes' => $left_end - $left_start,
            'afterOffset' => $right_start, 'afterBytes' => $right_end - $right_start);
    }

    /**
     * Ranges refer to the original bodies. Changed span sizes are upper bounds,
     * not a minimum edit distance or a semantic similarity/safety score.
     * No original body bytes or cookie values are included in this summary.
     */
    public static function compare($before, $after)
    {
        if (!is_string($before) || !is_string($after)) { throw new InvalidArgumentException('HTML samples must be strings.'); }
        $before_length = strlen($before); $after_length = strlen($after);
        $result = array('identical' => $before === $after, 'beforeBytes' => $before_length, 'afterBytes' => $after_length,
            'beforeHash' => hash('sha256', $before), 'afterHash' => hash('sha256', $after),
            'comparison' => 'raw-byte-spans', 'changedSpanBytesBefore' => 0, 'changedSpanBytesAfter' => 0,
            'changedSpanPercent' => 0.0, 'regions' => array(), 'exclusions' => array());
        if ($result['identical']) { return $result; }
        $left = self::tokens($before); $right = self::tokens($after);
        $start = 0; $left_end = count($left); $right_end = count($right);
        while ($start < $left_end && $start < $right_end && $left[$start]['text'] === $right[$start]['text']) { ++$start; }
        while ($left_end > $start && $right_end > $start && $left[$left_end - 1]['text'] === $right[$right_end - 1]['text']) {
            --$left_end; --$right_end;
        }
        $anchors = self::anchors($left, $right, $start, $left_end, $right_end);
        $anchors[] = array($left_end, $right_end);
        $left_cursor = $start; $right_cursor = $start;
        foreach ($anchors as $pair) {
            $left_offset = $left[$left_cursor]['offset'] ?? $before_length;
            $right_offset = $right[$right_cursor]['offset'] ?? $after_length;
            $left_stop = $left[$pair[0]]['offset'] ?? $before_length;
            $right_stop = $right[$pair[1]]['offset'] ?? $after_length;
            $region = self::region($before, $after, $left_offset, $left_stop, $right_offset, $right_stop);
            if (null !== $region) {
                $result['regions'][] = $region;
                $result['changedSpanBytesBefore'] += $region['beforeBytes'];
                $result['changedSpanBytesAfter'] += $region['afterBytes'];
            }
            $left_cursor = $pair[0] + 1; $right_cursor = $pair[1] + 1;
        }
        $result['changedSpanPercent'] = round(100 * max($result['changedSpanBytesBefore'], $result['changedSpanBytesAfter'])
            / max(1, $before_length, $after_length), 6);
        return $result;
    }

    /** Same-state repeats are evidence; they never authorize a policy mutation. */
    public static function assess(array $baseline, array $candidate)
    {
        foreach (array_merge($baseline, $candidate) as $body) {
            if (!is_string($body)) { throw new InvalidArgumentException('HTML samples must be strings.'); }
        }
        $result = array('status' => 'insufficient-samples', 'recommendation' => null, 'baselineStable' => null,
            'candidateStable' => null, 'baselineRepeats' => array(), 'candidateRepeats' => array(), 'comparison' => null);
        if ($baseline && $candidate) { $result['comparison'] = self::compare($baseline[0], $candidate[0]); }
        if (count($baseline) < 2 || count($candidate) < 2) { return $result; }
        foreach (array('baseline' => $baseline, 'candidate' => $candidate) as $name => $bodies) {
            $result[$name . 'Stable'] = true;
            foreach (array_slice($bodies, 1) as $body) {
                $comparison = self::compare($bodies[0], $body);
                $result[$name . 'Repeats'][] = $comparison;
                $result[$name . 'Stable'] = $result[$name . 'Stable'] && $comparison['identical'];
            }
        }
        $result['status'] = !$result['baselineStable'] || !$result['candidateStable'] ? 'variable-renders'
            : ($result['comparison']['identical'] ? 'same-html' : 'different-html');
        return $result;
    }

    /** Source evidence supports review; recognition never supplies a cache decision. */
    public static function propose(array $comparisons, $reviewed = null)
    {
        $result = array('recommendation' => null,
            'reason' => 'No isolated alternate source state was established. Review the retained differences and correlated groups.');
        if (!$comparisons) { return $result; }
        $public = false; $same = true; $different = false;
        foreach ($comparisons as $comparison) {
            if (!in_array($comparison['attribution'] ?? '', array('single-observed-cookie', 'correlated-cookie-group'), true)) {
                $result['reason'] = 'Cookie values or request conditions changed together. These samples cannot attribute the HTML effect to this cookie alone.';
                return $result;
            }
            $status = $comparison['assessment']['status'] ?? '';
            if (!in_array($status, array('same-html', 'different-html'), true)) {
                $result['reason'] = 'Same-state repeats were incomplete or changed between renders. The cookie effect remains inconclusive; inspect the original spans.';
                return $result;
            }
            $is_public = 'anonymous' === ($comparison['context'] ?? '');
            $public = $public || $is_public;
            $same = $same && 'same-html' === $status; $different = $different || 'different-html' === $status;
        }
        if ($same && $public) {
            return array('recommendation' => 'shared',
                'reason' => 'Source HTML stayed identical across repeated anonymous requests with the observed cookie states. Use Shared to reuse the same page HTML for those states; plugins keep their normal browser and cookie requests.');
        }
        if ($different) {
            $result['reason'] = 'Source HTML changed between the observed states. Review Show HTML and related dynamic parts before changing the cache choice. A changed number or cookie identifier alone does not establish personal content or require Vary.';
        } elseif (!$public) {
            $result['reason'] = 'The repeated HTML matched only in authenticated contexts. No anonymous comparison supports a Shared proposal.';
        }
        return $result;
    }
}
