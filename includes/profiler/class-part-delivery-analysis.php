<?php
/** Evidence projection for the explicit part scanner; never a request-time policy. */
defined('ABSPATH') || exit;

final class Ultra_Cache_Part_Delivery_Analysis
{
    public static function fastest(array $cycles, $context)
    {
        $scores = array(); $content = null; $environment = null; $url = null; $public_context = null;
        foreach ($cycles as $mode => $cycle) {
            if (($cycle['context'] ?? '') !== $context || count($cycle['visits'] ?? array()) !== 2) { continue; }
            foreach ($cycle['visits'] as $visit) {
                if (empty($visit['cacheHit']) || empty($visit['complete']) || empty($visit['visible']) || !empty($visit['error'])
                    || !empty($visit['errorCount']) || !empty($visit['fragmentErrors']) || !is_numeric($visit['readyMs'] ?? null)
                    || ($mode === 'ajax' && empty($visit['partInserted']))) { continue 2; }
            }
            $scores[$mode] = array_sum(array_column($cycle['visits'], 'readyMs')) / 2;
        }
        if (count($scores) < 2) { return null; }
        foreach (array_keys($scores) as $mode) {
            $cycle = $cycles[$mode];
            $url = $url ?? $cycle['url'];
            if ($url !== $cycle['url']) { return null; }
            foreach ($cycle['visits'] as $visit) {
                $content = $content ?? ($visit['contentHash'] ?? '');
                $environment = $environment ?? ($visit['environment'] ?? '');
                $public_context = $public_context ?? ($visit['publicContext'] ?? '');
                if (!$content || !$environment || $content !== ($visit['contentHash'] ?? '')
                    || $environment !== ($visit['environment'] ?? '') || !$public_context
                    || $public_context !== ($visit['publicContext'] ?? '')) { return null; }
            }
        }
        asort($scores, SORT_NUMERIC);
        return array_key_first($scores);
    }

    public static function proposal(array $part, array $cases, array $delivered, array $settings, array $capabilities)
    {
        if (!$cases) { return null; }
        $id = $part['id'];
        $current = $settings['fragmentDeliveryModes'][$id] ?? $settings['fragmentDeliveryDefault'] ?? $part['defaultMode'];
        $scope = $settings['fragmentScopes'][$id] ?? $part['scope'];
        $anonymous = array_values(array_filter($cases, static fn($row) => ($row['context'] ?? '') === 'anonymous'));
        $stable = $anonymous && !array_filter($anonymous, static fn($row) => ($row['status'] ?? '') !== 'same-html');
        $metrics = array_merge(...array_map(static fn($row) => $row['metrics'] ?? array(), $cases));
        $complete = array_values(array_filter($metrics, static fn($row) => !empty($row['complete']) && is_numeric($row['renderMs'] ?? null)));
        $reuse = (bool) array_filter($delivered, static fn($row) => strtoupper($row['fragment'] ?? '') === 'HIT'
            || strtoupper($row['nativeBatchReuse'] ?? '') === 'HIT' || strtoupper($row['varnish'] ?? '') === 'HIT');
        $ttl = $settings['fragmentLifetimes'][$id] ?? Ultra_Cache_WP::get_fragment_default_lifetime($settings);
        $choices = array(); $availability = array();
        foreach (array('native', 'ajax', 'esi') as $mode) {
            $supported = in_array($mode, $part['modes'], true);
            $available = $supported && ($mode !== 'esi' || !empty($capabilities[$scope === 'private' ? 'privateEsi' : 'publicEsi']));
            $availability[$mode] = array('available' => $available, 'reason' => !$supported ? 'This part does not support this delivery mode.'
                : (!$available ? 'A verified Varnish capability for this part and scope is required.' : 'Supported by the current installation.'));
            if (!$available) { continue; }
            if ($mode === 'native') {
                $reason = $scope === 'public' && $stable
                    ? 'The public output matched across the tested visitors and repeats. Native can keep it in the page HTML and avoid a separate fragment request.'
                    : 'The part renders inside the page. Its output follows the parent page cache rules.';
                $review = 'Use Native when the part can follow the page lifetime and invalidation. Matching samples do not establish its freshness requirements.';
            } elseif ($mode === 'ajax') {
                $reason = 'Ajax lets the main HTML arrive without waiting for this part. It works with or without Varnish and preserves the current cache scope.';
                $review = 'Compare this when the part may appear later. Check layout shifts and its application behavior; moving a request does not remove its rendering cost.';
            } else {
                $reason = $reuse ? 'Fragment reuse was observed. ESI can deliver the part in the initial response without a browser Ajax request.'
                    : 'The verified Varnish can include this part in the initial response. Fragment reuse has not been observed for this part.';
                $review = 'Compare this when the part should arrive with the initial page but needs independent delivery. A cache miss may delay response completion.';
            }
            $choices[] = array('delivery' => $mode, 'reason' => $reason, 'review' => $review);
        }
        $preferred = $current; $reason = 'Keep the current delivery until the alternatives have been compared on this page.';
        if ($scope === 'public' && $stable && $ttl > 0 && !empty($availability['native']['available'])) {
            $preferred = 'native'; $reason = 'The tested public output is stable. Native is the first option to review for removing separate fragment requests.';
        } elseif ($scope === 'private' && !empty($availability['ajax']['available']) && $current !== 'ajax') {
            $preferred = 'ajax'; $reason = 'Compare Ajax if this personal part may appear after the main page. Its output remains private.';
        } elseif (!empty($availability['esi']['available']) && $reuse && $current === 'ajax') {
            $preferred = 'esi'; $reason = 'Compare ESI if this reusable part should arrive with the initial page instead of a later browser request.';
        }
        if (empty($availability[$current]['available'])) {
            $preferred = !empty($availability['native']['available']) ? 'native' : (!empty($availability['ajax']['available']) ? 'ajax' : $current);
            $reason = 'The selected delivery is unavailable for this part. Review an available mode; the scanner has not changed the setting.';
        }
        return array('current' => $current, 'scope' => $scope, 'recommendation' => $preferred,
            'status' => $preferred === $current ? 'keep-current' : 'candidate', 'reason' => $reason,
            'basis' => 'observed-source-and-delivery', 'speedCompared' => false, 'stableAnonymousHtml' => (bool) $stable,
            'renderMeanMs' => $complete ? round(array_sum(array_column($complete, 'renderMs')) / count($complete), 3) : null,
            'reuseObserved' => $reuse, 'choices' => $choices, 'availability' => $availability,
            'declaredCookieNames' => $part['cookieNames'] ?? array(), 'declaredCookiePrefixes' => $part['cookiePrefixes'] ?? array(),
            'fullRequestContext' => !empty($part['requiresFullRequestContext']),
            'testedUrls' => array_values(array_unique(array_column($cases, 'url'))));
    }

    /** Two visits per cycle are observations, not a universal performance guarantee. */
    public static function compare(array $baseline, array $candidate)
    {
        $result = array('status' => 'not-comparable', 'winner' => null,
            'reason' => 'Keep the page, other settings, content, browser and viewport the same when comparing delivery.');
        if (($baseline['mode'] ?? '') === ($candidate['mode'] ?? '') || ($baseline['context'] ?? '') !== ($candidate['context'] ?? '')
            || ($baseline['url'] ?? '') !== ($candidate['url'] ?? '')) { return $result; }
        $before = $baseline['visits'] ?? array(); $after = $candidate['visits'] ?? array();
        if (count($before) !== 2 || count($after) !== 2) { return $result; }
        $visits = array_merge($before, $after);
        foreach ($visits as $visit) {
            if (empty($visit['cacheHit'])) {
                $result['reason'] = 'Both visits in each mode must confirm a cache HIT before comparing cached delivery.';
                return $result;
            }
            if (!empty($visit['error']) || empty($visit['visible']) || empty($visit['complete']) || !empty($visit['errorCount']) || !empty($visit['fragmentErrors'])) {
                $result['reason'] = 'One or more visits were incomplete, backgrounded, or reported errors. Review the evidence and repeat the measurement.';
                return $result;
            }
        }
        foreach (array('environment', 'contentHash', 'publicContext') as $key) {
            if (count(array_unique(array_column($visits, $key))) !== 1 || empty($visits[0][$key])) { return $result; }
        }
        // Do not choose a speed winner when delayed Ajax output was never seen.
        foreach (array($baseline, $candidate) as $cycle) {
            if ($cycle['mode'] === 'ajax' && array_filter($cycle['visits'], static fn($row) => empty($row['partInserted']))) {
                $result['reason'] = 'The selected Ajax part was not observed inserted on both visits. It may be delayed, outside the viewport, or absent from this page.';
                return $result;
            }
        }
        $deltas = array(); $improved = array(); $regressed = array();
        foreach (array('ttfbMs', 'fcpMs', 'lcpMs', 'cls', 'partReadyMs') as $metric) {
            $a = array_column($before, $metric); $b = array_column($after, $metric);
            if (count($a) !== 2 || count($b) !== 2 || in_array(null, $a, true) || in_array(null, $b, true)) { continue; }
            $deltas[$metric] = array('before' => round(array_sum($a) / 2, 3), 'after' => round(array_sum($b) / 2, 3),
                'difference' => round((array_sum($b) - array_sum($a)) / 2, 3));
            if (max($b) < min($a)) { $improved[] = $metric; }
            if (min($b) > max($a)) { $regressed[] = $metric; }
        }
        $result['metrics'] = $deltas;
        $visual = isset($deltas['lcpMs']) ? 'lcpMs' : (isset($deltas['fcpMs']) ? 'fcpMs' : null);
        if (!$visual) {
            $result['status'] = 'timings-only';
            $result['reason'] = 'Response timings were measured, but paint timings were unavailable. No overall speed winner was selected.';
        } elseif ($regressed) {
            $result['status'] = 'no-improvement'; $result['winner'] = $baseline['mode'];
            $result['reason'] = 'The candidate has a non-overlapping regression in a measured timing or layout-shift metric. Keep the baseline or review the tradeoff.';
        } elseif (isset($deltas['cls']) && in_array($visual, $improved, true) && $deltas['cls']['difference'] <= 0) {
            $result['status'] = 'candidate-faster'; $result['winner'] = $candidate['mode'];
            $result['reason'] = 'The candidate painted sooner in both measured visits, with no measured regression or increase in layout shift. Review application behavior before keeping it.';
        } else {
            $result['status'] = 'inconclusive';
            $result['reason'] = 'The two-visit ranges overlap or show no clear paint improvement. There is no demonstrated speed advantage.';
        }
        return $result;
    }
}
