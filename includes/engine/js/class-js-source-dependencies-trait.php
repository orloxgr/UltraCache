<?php
/** Preserve rendered order and declared WordPress dependencies, without executing source models. */
if (!defined('ABSPATH')) exit;
trait Ultra_Cache_Engine_JS_Source_Dependencies_Trait
{
    private $last_source_analysis_notices = array();

    public function get_source_analysis_notices() { return $this->last_source_analysis_notices; }

    /** Preserve declared WordPress dependencies independently of source parsing. */
    private function ultracache_declared_source_edges(array $records)
    {
        $declared = array(); $dependencies = array(); $groups = array(); $edges = array();
        foreach ($records as $record) {
            $handle = (string) ($record['registered_handle'] ?? '');
            if ($handle === '') $handle = (string) $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-handle');
            if ($handle === '') continue;
            $declared[$handle] = true;
            $deps = (string) $this->extract_attribute_from_html_tag($record['open'], 'data-ultracache-deps');
            $dependencies[$handle] = array_unique(array_merge($dependencies[$handle] ?? array(),
                $deps !== '' ? explode(',', $deps) : $this->get_executable_wordpress_script_dependencies($handle)));
        }
        foreach ($records as $index => $record) {
            $group = (string) ($record['group'] ?? '');
            if (isset($declared[$group])) $groups[$group][] = $index;
        }
        foreach ($groups as $handle => $indexes) {
            for ($i = 1; $i < count($indexes); $i++) {
                $edges[] = array('provider' => $indexes[$i - 1], 'consumer' => $indexes[$i], 'reason' => 'wordpress-companion-order');
            }
            foreach ($dependencies[$handle] ?? array() as $dependency) {
                if ($dependency === $handle || empty($groups[$dependency])) continue;
                $providers = $groups[$dependency];
                $edges[] = array('provider' => end($providers), 'consumer' => $indexes[0], 'reason' => 'wordpress-declared-dependency');
            }
        }
        return $edges;
    }
    private function ultracache_apply_selected_defer_to_final_records($html, array $settings, &$authoredAsync)
    {
        $records=$this->collect_script_dependency_records_from_html($html);$changes=array();$authoredAsync=array();
        $policy=$this->ultracache_build_unified_js_execution_policy($settings);
        foreach($records as $index=>$record){
            $attrs=$this->extract_html_tag_attributes($record['open']);
            if(empty($record['registered_handle']) && array_key_exists('async',$attrs))$authoredAsync[$index]=true;
            if(empty($settings['defer_js']) || !empty($settings['delay_all_js']) || !empty($record['registered_handle']) || !empty($record['delayed'])
                || !$this->ultracache_script_record_is_executable_js($record) || $this->is_ultracache_frontend_js_helper_record($record)
                || $this->is_script_tag_optimizer_opted_out($record['tag']) || $this->script_record_matches_user_defer_exclusion($record,$settings))continue;
            if(!empty($record['has_src'])){
                if(!$this->is_defer_all_js_candidate('', $record['src'], $record['open'], $settings))continue;
                $route=$this->ultracache_build_registered_script_route($record['tag'],'',$record['src'],$settings);
                $replacement=$this->ultracache_apply_registered_script_route($route,$record['tag'],'',$record['src'],$settings);
            }else{
                $facts=$this->ultracache_build_registered_script_policy_facts($record['tag'],$record['handle'],'',$settings,$policy,(string)($record['code']??''));
                $route=$this->ultracache_evaluate_unified_js_execution_policy($policy,$facts);
                if(($route['rule_id']??'')==='explicit-integration' && ($route['lane']??'')==='native')continue;
                $replacement=$this->ultracache_build_script_record_for_lane($record,'defer',$settings,'selected-defer-final-html');
            }
            if($replacement!=='' && $replacement!==$record['tag'])$changes[$index]=$replacement;
        }
        return $this->ultracache_apply_script_record_replacements_by_offset($html,$records,$changes);
    }

    private function ultracache_apply_final_source_dependency_routes($html, array $settings, $page = '')
    {
        $this->last_source_analysis_notices = array();
        $call = fn($method, ...$arguments) => $this->$method(...$arguments);
        $html = $this->ultracache_apply_selected_defer_to_final_records($html, $settings, $authoredAsync);
        $records = $call('collect_script_dependency_records_from_html', $html);
        $scheduled = array(); $ranks = array();
        foreach ($records as $index => $record) {
            if (!$call('ultracache_script_record_is_executable_js', $record)) {
                if (empty($settings['real_cookie_banner_compatibility']) || empty($record['registered_handle'])) { continue; }
                $contract = $this->ultracache_application_consent_contract_from_record($record);
                if ('rcb' !== ($contract['_cmp'] ?? '')
                    || !$this->is_javascript_mime_type((string) ($contract['consent-original-type-_'] ?? ''))) { continue; }
                // RCB may activate this registered consumer before Delay releases.
                // Its declared providers must already be available; the consumer
                // itself retains the exact inert consent template and ownership.
            }
            $scheduled[$index] = $record;
            $ranks['record-' . $index] = $call('ultracache_script_lane_rank', $call('ultracache_script_record_lane', $record));
        }
        // Coordinate actual execution lanes regardless of which control selected
        // them. An entirely native document has no rescheduling to reconcile.
        if (!array_filter($ranks)) return $html;
        $declared_edges = $this->ultracache_declared_source_edges($scheduled);
        $dependencies = array();
        foreach ($declared_edges as $edge) {
            $dependencies['record-' . $edge['consumer']][] = 'record-' . $edge['provider'];
        }
        $target = $call('ultracache_resolve_dependency_lane_ranks', $ranks, $dependencies);
        $replacements = array();
        foreach ($records as $index => $record) {
            $key = 'record-' . $index;
            if (!isset($target[$key], $ranks[$key]) || !empty($authoredAsync[$index]) || $target[$key] >= $ranks[$key]) { continue; }
            $lane = $target[$key] === 0 ? 'native' : 'defer';
            $replacement = $call('ultracache_build_script_record_for_lane', $record, $lane, $settings, 'source-dependency-order');
            if ($replacement !== '' && $replacement !== $record['tag']) {
                $replacements[$index] = $replacement;
            }
        }
        $ordered_defer_indexes = array();
        foreach ($declared_edges as $edge) {
            foreach (array($edge['provider'], $edge['consumer']) as $index) {
                if (($target['record-'.$index] ?? null) !== 1 || !empty($authoredAsync[$index]) || empty($records[$index]['has_src'])) continue;
                // An endpoint can belong to many real edges. Its selected
                // ordered-Defer route is the same for all of them; retain the
                // complete graph and apply that route once, in encounter order.
                $ordered_defer_indexes[$index] = true;
            }
        }
        foreach (array_keys($ordered_defer_indexes) as $index) {
            $record = $records[$index];
            if (isset($replacements[$index])) { $record['tag']=$replacements[$index]; $record['delayed']=false; }
            $replacement=$call('ultracache_build_script_record_for_lane', $record, 'defer', $settings, 'source-dependency-order');
            if ($replacement!=='' && $replacement!==$records[$index]['tag']) $replacements[$index]=$replacement;
        }
        $processors = array(); $families = array(); $needed = array();
        foreach ($declared_edges as $edge) {
            if (($target['record-'.$edge['provider']] ?? null) === 2 && ($target['record-'.$edge['consumer']] ?? null) === 2) {
                $needed[$edge['provider']] = true; $needed[$edge['consumer']] = true;
            }
        }
        foreach ($records as $index => $record) {
            if (empty($needed[$index]) || empty($record['delayed'])) { continue; }
            $processor = new WP_HTML_Tag_Processor($replacements[$index] ?? $record['tag']);
            if (!$processor->next_tag('SCRIPT')) { throw new RuntimeException('Delayed tag not found'); }
            $family = trim((string) $processor->get_attribute('data-ultracache-family'));
            if ($family === '') { $family = trim((string) $processor->get_attribute('data-ultracache-handle')); }
            if ($family === '') {
                // The original loader gives genuinely anonymous nodes separate
                // families too. Supply an explicit key so an actual edge can
                // address this node; never replace an existing family/handle.
                $family = '__uc_source_' . hash('sha256', $record['tag'].'|'.$record['offset']);
                $processor->set_attribute('data-ultracache-family', $family);
            }
            $processors[$index] = $processor; $families[$index] = $family;
        }
        foreach ($declared_edges as $edge) {
            $provider = $edge['provider']; $consumer = $edge['consumer'];
            if (!isset($families[$provider], $families[$consumer]) || $families[$provider] === $families[$consumer]) { continue; }
            $processor = $processors[$consumer];
            $existing = trim((string) $processor->get_attribute('data-ultracache-deps'));
            $deps = $existing === '' ? array() : explode(',', $existing);
            $deps[] = $families[$provider];
            $processor->set_attribute('data-ultracache-deps', implode(',', array_unique($deps)));
        }
        foreach ($processors as $index => $processor) {
            $replacement = $processor->get_updated_html();
            if ($replacement !== $records[$index]['tag']) { $replacements[$index] = $replacement; }
        }
        ultracache_debug_log('JavaScript declared dependencies', array('sources'=>count($scheduled),'edges'=>count($declared_edges)));
        return $call('ultracache_apply_script_record_replacements_by_offset', $html, $records, $replacements);
    }
}
