<?php
if (!defined('ABSPATH')) {
    exit;
}

trait Ultra_Cache_Rest_Routes_Trait
{
    private function get_route_definitions()
    {
        return array(
            '/cookie-policy-control' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Cookie_Policy_Control', 'request'),
                    'permission_callback' => array('Ultra_Cache_Cookie_Policy_Control', 'permission')),
            ),
            '/cookie-policies' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array('Ultra_Cache_Cookie_Policy_Editor', 'read'),
                    'permission_callback' => array($this, 'check_permission')),
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Cookie_Policy_Editor', 'save'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('deliveryChoices' => array('type' => 'object',
                        'validate_callback' => array($this, 'validate_cookie_delivery_decisions_param')),
                        'deliveryRevision' => array('type' => 'string', 'pattern' => '^[a-f0-9]{64}$'))),
            ),
            '/cookie-policies/clean-history' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Cookie_Policy_Editor', 'clean_history'),
                    'permission_callback' => array($this, 'check_permission')),
            ),
            '/fonts/delayed-style/(?P<identity>[a-f0-9]{64})\.css' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array('Ultra_Cache_Runtime_Font_CSS', 'delayed_stylesheet'), 'permission_callback' => '__return_true'),
            ),
            '/fonts/runtime-css' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Runtime_Font_CSS', 'request'), 'permission_callback' => array('Ultra_Cache_Runtime_Font_CSS', 'permission')),
                array('methods' => WP_REST_Server::READABLE, 'callback' => array('Ultra_Cache_Runtime_Font_CSS', 'stylesheet'), 'permission_callback' => array('Ultra_Cache_Runtime_Font_CSS', 'permission')),
            ),
            '/errors/frontend' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Frontend_Error_Reporter', 'request'), 'permission_callback' => array('Ultra_Cache_Frontend_Error_Reporter', 'permission')),
            ),
            '/errors' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array('Ultra_Cache_Error_History', 'request'), 'permission_callback' => array($this, 'check_permission'),
                    'args' => array('export' => array('type' => 'boolean', 'default' => false))),
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Error_History', 'request'), 'permission_callback' => array($this, 'check_permission')),
            ),
            '/critical-css' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => static function () { return Ultra_Cache_Critical_CSS::status(); }, 'permission_callback' => array($this, 'check_permission')),
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array('Ultra_Cache_Critical_CSS', 'request'), 'permission_callback' => array($this, 'check_permission')),
            ),
            '/crawl-scope-summary' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'crawl_scope_summary'), 'permission_callback' => array($this, 'check_permission')),
            ),
            '/processing-progress' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'processing_progress'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                        'export' => array('type' => 'boolean', 'default' => false),
                        'per_page' => array('type' => 'integer', 'minimum' => 1, 'default' => 20))),
            ),
            '/stats' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_stats'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/purge-all' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'purge_all'),
                    'permission_callback' => array($this, 'check_purge_all_permission'),
                ),
            ),
            '/diagnostics/storage/refresh' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'refresh_storage_diagnostics'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/lcp-observations' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'lcp_observations_query'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_lcp_observation_list_route_args(),
                ),
            ),
            '/lcp-observations/detail' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'lcp_observation_detail'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'pageHash' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                            'validate_callback' => static function ($value) {
                                return is_string($value) && 1 === preg_match('/^[a-fA-F0-9]{64}$/', $value);
                            },
                        ),
                    ),
                ),
            ),
            '/lcp-observations/manual-selector' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'lcp_observation_manual_selector'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'pageHash' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                            'validate_callback' => static function ($value) {
                                return is_string($value) && 1 === preg_match('/^[a-fA-F0-9]{64}$/', $value);
                            },
                        ),
                        'manualSelector' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'default'           => '',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/lcp-observations/action' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'lcp_observation_action'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'recordId' => array(
                            'type'              => 'integer',
                            'required'          => true,
                            'sanitize_callback' => 'absint',
                        ),
                        'action' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                            'enum'              => array('forget', 'relearn', 'refresh'),
                        ),
                    ),
                ),
            ),
            '/compression/capabilities' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'compression_capabilities'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/setup/wizard' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_setup_wizard_state'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'update_setup_wizard_state'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'action' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                            'enum'              => array('start', 'progress', 'fail', 'complete'),
                        ),
                        'preparationId' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'currentStep' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'completedSteps' => array(
                            'type'     => 'array',
                            'required' => false,
                        ),
                        'configurationSteps' => array(
                            'type' => 'object',
                            'required' => false,
                        ),
                        'configurationChoices' => array(
                            'type' => 'object',
                            'required' => false,
                        ),
                        'warmScope' => array(
                            'type' => 'string',
                            'enum' => array('homepage', 'homepage_menu', 'full_site'),
                        ),
                        'javascriptStatus' => array(
                            'type' => 'string',
                            'enum' => array('not_run', 'verified', 'warning', 'unavailable'),
                        ),
                        'javascriptNotice' => array(
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'lastError' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/setup/plan' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_setup_plan'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/setup/apache-static-capability' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'setup_apache_static_capability'),
                    'permission_callback' => array($this, 'check_file_mutation_permission'),
                ),
            ),
            '/varnish/queue-failures' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'varnish_queue_failures'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('beforeId' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                        'snapshotId' => array('type' => 'integer', 'minimum' => 0, 'default' => 0))),
            ),
            '/varnish/discover' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'varnish_discover'),
                    'permission_callback' => array($this, 'check_infrastructure_permission'),
                    'args'                => array(
                        'verifyCandidate' => array(
                            'type'     => 'boolean',
                            'required' => false,
                        ),
                        'persistVerified' => array(
                            'type'     => 'boolean',
                            'required' => false,
                        ),
                    ),
                ),
            ),
            '/varnish/test' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'varnish_test'),
                    'permission_callback' => array($this, 'check_infrastructure_permission'),
                ),
            ),
            '/varnish/test-behavior' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'varnish_test_behavior'),
                    'permission_callback' => array($this, 'check_infrastructure_permission'),
                    'args'                => array(
                        'diagnosticEnable' => array(
                            'type'     => 'boolean',
                            'required' => false,
                        ),
                    ),
                ),
            ),
            '/varnish/performance-snapshot' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'varnish_performance_snapshot'),
                    'permission_callback' => array($this, 'check_infrastructure_permission'),
                ),
            ),
            '/varnish/flush-all' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'varnish_flush_all'),
                    'permission_callback' => array($this, 'check_varnish_flush_permission'),
                    'args'                 => array(
                        'scope' => array(
                            'required' => false,
                            'default' => 'configured',
                            'sanitize_callback' => array($this, 'sanitize_varnish_flush_action_scope_param'),
                            'validate_callback' => array($this, 'validate_varnish_flush_action_scope_param'),
                        ),
                    ),
                ),
            ),
            '/opcache/flush' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'opcache_flush'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/external-caches/redetect' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'external_caches_redetect'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/litespeed/control' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'litespeed_control'),
                    'permission_callback' => array($this, 'check_litespeed_control_permission'),
                    'args'                => array(
                        'operation' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                            'enum'              => array('site', 'urls', 'stale-urls', 'tags', 'stale-tags'),
                        ),
                        'urls' => array(
                            'type'              => 'array',
                            'required'          => false,
                            'default'           => array(),
                            'items'             => array(
                                'type'              => 'string',
                                'sanitize_callback' => 'esc_url_raw',
                            ),
                            'maxItems'          => 20,
                        ),
                        'tags' => array(
                            'type'              => 'array',
                            'required'          => false,
                            'default'           => array(),
                            'items'             => array(
                                'type'              => 'string',
                                'sanitize_callback' => 'sanitize_text_field',
                            ),
                            'maxItems'          => 20,
                        ),
                        'requestId' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                            'validate_callback' => static function ($value) {
                                return is_string($value) && 1 === preg_match('/^[a-fA-F0-9-]{32,36}$/', $value);
                            },
                        ),
                        'expires' => array(
                            'type'              => 'integer',
                            'required'          => true,
                            'sanitize_callback' => 'absint',
                        ),
                        'signature' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                            'validate_callback' => static function ($value) {
                                return is_string($value) && 1 === preg_match('/^[a-fA-F0-9]{64}$/', $value);
                            },
                        ),
                    ),
                ),
            ),
            '/litespeed/flush' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'litespeed_flush'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/apcu/flush' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'apcu_flush'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/object-cache/backend-test' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'object_cache_backend_test'),
                    'permission_callback' => array($this, 'check_object_cache_infrastructure_permission'),
                ),
            ),
            '/object-cache/flush' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'object_cache_flush'),
                    'permission_callback' => array($this, 'check_object_cache_infrastructure_permission'),
                ),
            ),
            '/cache-conflicts/status' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'cache_conflict_preflight_status'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'pageCacheRequested' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'objectCacheRequested' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                    ),
                ),
            ),
            '/cache-conflicts/remove-dropins' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'remove_conflicting_cache_dropins'),
                    'permission_callback' => array($this, 'check_file_mutation_permission'),
                ),
            ),
            '/manual-warm/session' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'manual_warm_session'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'action' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                            'enum'              => array('begin', 'pause', 'cancel', 'end', 'status'),
                        ),
                        'token' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'jobType' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                    ),
                ),
            ),
            '/cron-warm/start' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'cron_warm_start'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/cron-warm/stop' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'cron_warm_stop'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/cron-warm/tick' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'cron_warm_tick'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'pagesPerMinute' => array(
                            'type'              => 'integer',
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/admin-theme' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'update_admin_theme'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'theme' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                            'enum'              => array('native', 'ultracache'),
                        ),
                    ),
                ),
            ),
            '/settings' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_settings'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
                array(
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => array($this, 'update_settings'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_settings_update_args(),
                ),
            ),
            '/delete-all-data' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'delete_all_plugin_data'),
                    'permission_callback' => array($this, 'check_file_mutation_permission'),
                    'args'                => array(
                        'confirmation' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'cleanupPolicy' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_uninstall_cleanup_policy_param'),
                            'validate_callback' => array($this, 'validate_uninstall_cleanup_policy_param'),
                        ),
                    ),
                ),
            ),
            '/crawl-urls' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_urls'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'warmMenuLocation' => array('type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_key'),
                        'warmMenuDepth' => array('type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field'),
                        'warmFullSiteSources' => array('type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field'),
                        'offset' => array(
                            'type'              => 'integer',
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                        'cursor' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'limit' => array(
                            'type'              => 'integer',
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                        'scope' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_crawl_scope_param'),
                            'validate_callback' => array($this, 'validate_crawl_scope_param'),
                        ),
                        'operation' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_manual_warm_operation_param'),
                            'validate_callback' => array($this, 'validate_manual_warm_operation_param'),
                        ),
                        'language' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/crawl-page' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'crawl_page'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'url' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => array($this, 'sanitize_url_param'),
                            'validate_callback' => array($this, 'validate_non_empty_url_param'),
                        ),
                        'buildCssBundle' => array(
                            'type'     => 'boolean',
                            'required' => false,
                        ),
                        'manualWarm' => array(
                            'type'     => 'boolean',
                            'required' => false,
                            'default'  => false,
                        ),
                        'manualToken' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'purgeTargetFirst' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'default'           => false,
                        ),
                    ),
                ),
            ),
            '/build-frontpage-css' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'build_frontpage_css'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/warm-frontpage-html' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'warm_frontpage_html'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'language' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'operation' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_manual_warm_operation_param'),
                            'validate_callback' => array($this, 'validate_manual_warm_operation_param'),
                        ),
                    ),
                ),
            ),
            '/warm-frontpage-html-css' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'warm_frontpage_html_css'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'language' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'operation' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_manual_warm_operation_param'),
                            'validate_callback' => array($this, 'validate_manual_warm_operation_param'),
                        ),
                    ),
                ),
            ),
            '/inspect-url' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'inspect_url'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'url' => array(
                            'type'              => 'string',
                            'required'          => true,
                            // Keep path input intact; the inspector owns URL normalization.
                            'validate_callback' => array($this, 'validate_non_empty_url_param'),
                        ),
                    ),
                ),
            ),
            '/query-string-allowlist/populate' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'populate_query_string_allowlist'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/font-patterns/scan-frontpage' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'scan_frontpage_font_patterns'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media-ids' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_media_ids'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'offset' => array(
                            'type'              => 'integer',
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                        'limit' => array(
                            'type'              => 'integer',
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                        'scope' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => array($this, 'sanitize_crawl_scope_param'),
                            'validate_callback' => array($this, 'validate_crawl_scope_param'),
                        ),
                    ),
                ),
            ),
            '/optimize-id' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'optimize_id'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'id' => array(
                            'type'              => 'integer',
                            'required'          => true,
                            'sanitize_callback' => 'absint',
                        ),
                        'manual_token' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'force_regenerate' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'default'           => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                    ),
                ),
            ),
            '/optimize-local-asset' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'optimize_local_asset'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'id' => array(
                            'type'              => 'integer',
                            'required'          => true,
                            'sanitize_callback' => 'absint',
                        ),
                        'manual_token' => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'force_regenerate' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'default'           => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                    ),
                ),
            ),
            '/optimize-media' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'optimize_media'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/background-worker' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_background_worker'),
                    'permission_callback' => array($this, 'check_media_background_worker_permission'),
                    'args'                => array(
                        'token' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'expires' => array(
                            'type'              => 'integer',
                            'required'          => true,
                            'sanitize_callback' => 'absint',
                        ),
                        'signature' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/media/conversion-test' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_conversion_test_latest'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_conversion_test_run'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/status' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_status'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/session' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_session'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'action' => array(
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'token' => array(
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'activeStep' => array(
                            'required'          => false,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/restart' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_restart'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/recover' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_recover'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'mode' => array(
                            'required'          => true,
                            'sanitize_callback' => static function ($value) {
                                $value = sanitize_key((string) $value);
                                return in_array($value, array('continue', 'restart_database'), true) ? $value : 'continue';
                            },
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/readiness' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_readiness_status'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_readiness_scan'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'reset' => array(
                            'required'          => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'limit' => array(
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/blockers' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_blockers'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'blockerCode' => array('required' => false, 'sanitize_callback' => 'sanitize_key'),
                        'limit' => array('required' => false, 'sanitize_callback' => 'absint'),
                        'offset' => array('required' => false, 'sanitize_callback' => 'absint'),
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_blocker_decisions'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/prepare' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_prepare'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'reset' => array(
                            'required'          => false,
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'sessionToken' => array(
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'collisionPolicy' => array(
                            'required'          => false,
                            'sanitize_callback' => static function ($value) {
                                $value = sanitize_key((string) $value);
                                return in_array($value, array('block', 'overwrite'), true) ? $value : 'block';
                            },
                        ),
                        'limit' => array(
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/do' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_do'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'sessionToken' => array(
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'limit' => array(
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/verify' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_verify'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'sessionToken' => array(
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'limit' => array(
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/rollback' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_rollback'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'sessionToken' => array(
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'limit' => array(
                            'required'          => false,
                            'sanitize_callback' => 'absint',
                        ),
                    ),
                ),
            ),
            '/media/library-replacement/delete/confirm' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_delete_confirm'),
                    'permission_callback' => array($this, 'check_file_mutation_permission'),
                ),
            ),
            '/media/library-replacement/delete' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_library_replacement_delete'),
                    'permission_callback' => array($this, 'check_file_mutation_permission'),
                ),
            ),
            '/media/library-replacement/preview' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_preview'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/replacements/preview' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_database_preview'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/theme-css/preview' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_theme_css_preview'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media/library-replacement/cleanup/preview' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_library_replacement_cleanup_preview'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/media-queue/status' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'media_queue_status'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_common_args(),
                ),
            ),
            '/media-queue/rebuild' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_queue_rebuild'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_rebuild_args(),
                ),
            ),
            '/media-queue/process' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_queue_process'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_process_args(),
                ),
            ),
            '/media-queue/homepage-discover' => array(
                array(
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => array($this, 'media_homepage_discover'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array(
                        'force_regenerate' => array('type' => 'boolean', 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean'),
                        'language' => array('type' => 'string', 'sanitize_callback' => 'sanitize_text_field'),
                        'manual_token' => array('type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'),
                    ),
                ),
            ),
            '/media-queue/homepage-process' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_homepage_process'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'source_keys' => array('type' => 'array', 'items' => array('type' => 'string'), 'required' => false),
                        'work_token' => array('type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field'),
                        'language' => array('type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field'),
                        'manual_token' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/media-queue/manual-session' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_manual_session_control'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array_merge(
                        $this->get_media_queue_common_args(),
                        array(
                            'session_action' => array(
                                'type'              => 'string',
                                'required'          => true,
                                'sanitize_callback' => 'sanitize_key',
                                'validate_callback' => function ($value) {
                                    return in_array((string) $value, array('start', 'renew', 'stop'), true);
                                },
                            ),
                            'token' => array(
                                'type'              => 'string',
                                'required'          => false,
                                'sanitize_callback' => 'sanitize_text_field',
                            ),
                            'resume_background' => array(
                                'type'              => 'boolean',
                                'required'          => false,
                                'default'           => true,
                                'sanitize_callback' => 'rest_sanitize_boolean',
                            ),
                        )
                    ),
                ),
            ),
            '/media-queue/background-work' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_background_work_control'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array_merge(
                        $this->get_media_queue_common_args(),
                        array(
                            'paused' => array(
                                'type'              => 'boolean',
                                'required'          => true,
                                'sanitize_callback' => 'rest_sanitize_boolean',
                            ),
                        )
                    ),
                ),
            ),
            '/media-queue/retry-failed' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_queue_retry_failed'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_common_args(),
                ),
            ),
            '/media-queue/requeue-completed-regeneration' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_queue_requeue_completed_for_regeneration'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_common_args(),
                ),
            ),
            '/media-queue/clear-completed' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'media_queue_clear_completed'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => $this->get_media_queue_common_args(),
                ),
            ),
            '/performance-profile/last' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_performance_profile_last'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/performance-profile/clear' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'clear_performance_profile_last'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/part-scan/work' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'part_scan_read'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('jobId' => array('type' => 'string', 'default' => ''), 'sampleId' => array('type' => 'string', 'default' => ''))),
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'part_scan_work'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('operation' => array('type' => 'string', 'enum' => array('start', 'step', 'cancel', 'measure-start', 'measure-prepare', 'measure-save', 'measure-cancel',
                            'optimize-start', 'optimize-prepare', 'optimize-save', 'optimize-cancel', 'optimize-apply', 'optimize-rollback', 'optimize-recover'), 'required' => true),
                        'jobId' => array('type' => 'string', 'default' => ''),
                        'component' => array('type' => 'string', 'default' => ''),
                        'url' => array('type' => 'string', 'default' => ''),
                        'measurementId' => array('type' => 'string', 'default' => ''),
                        'deliveryMode' => array('type' => 'string', 'enum' => array('native', 'ajax', 'esi')),
                        'optimizationProfile' => array('type' => 'string', 'enum' => array('baseline', 'css-minification', 'native-css', 'critical-async', 'main-thread-relief')),
                        'visits' => array('type' => 'array', 'maxItems' => 2, 'items' => array('type' => 'object', 'additionalProperties' => true)),
                        'targets' => array('type' => 'array', 'items' => array('type' => 'string'), 'default' => array()),
                        'mode' => array('type' => 'string', 'enum' => array('quick', 'extensive'), 'default' => 'quick'),
                        'includeSession' => array('type' => 'boolean', 'default' => false),
                        'additionalUrls' => array('type' => 'array', 'items' => array('type' => 'string'), 'maxItems' => 40, 'default' => array()))),
            ),
            '/cookie-scan/targets' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'cookie_scan_targets'),
                    'permission_callback' => array($this, 'check_permission')),
            ),
            '/cookie-scan/work' => array(
                array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'cookie_scan_work_read'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('jobId' => array('type' => 'string', 'required' => true),
                        'sampleId' => array('type' => 'string', 'default' => ''))),
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'cookie_scan_work_save'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args' => array('operation' => array('type' => 'string', 'enum' => array('start', 'grant', 'capture', 'observe', 'fail', 'analyse', 'finish', 'cancel'), 'required' => true),
                        'jobId' => array('type' => 'string', 'default' => ''), 'url' => array('type' => 'string', 'default' => ''),
                        'sampleKey' => array('type' => 'string', 'default' => ''),
                        'html' => array('type' => 'string', 'default' => ''),
                        'stage' => array('type' => 'string', 'enum' => array('source', 'browser-dom', 'delivered-html'), 'default' => 'browser-dom'),
                        'processingState' => array('type' => 'string', 'default' => ''),
                        'observationNote' => array('type' => 'string', 'default' => ''),
                        'deliveryEvidence' => array('type' => 'object', 'additionalProperties' => true),
                        'context' => array('type' => 'string', 'enum' => array('anonymous', 'logged-in'), 'default' => 'anonymous'),
                        'cookies' => array('type' => 'object', 'additionalProperties' => array('type' => 'string')))),
            ),
            '/cookie-scan/browser' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'cookie_scan_browser_capture'),
                    'permission_callback' => array($this, 'cookie_scan_browser_permission'),
                    'args' => array('jobId' => array('type' => 'string', 'required' => true),
                        'token' => array('type' => 'string', 'required' => true), 'url' => array('type' => 'string', 'required' => true),
                        'sampleKey' => array('type' => 'string', 'required' => true),
                        'context' => array('type' => 'string', 'enum' => array('anonymous', 'logged-in'), 'required' => true))),
            ),
            '/runtime-js-scan/targets' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'runtime_js_scan_targets'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/runtime-js-scan/work' => array(
                array('methods'=>WP_REST_Server::READABLE,'callback'=>array($this,'runtime_js_site_scan_work_read'),'permission_callback'=>array($this,'check_permission')),
                array('methods'=>WP_REST_Server::CREATABLE,'callback'=>array($this,'runtime_js_site_scan_work_save'),'permission_callback'=>array($this,'check_permission')),
            ),
            '/runtime-js-scan/strategy-state' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'runtime_js_scan_strategy_state'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'javascriptStrategy' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'commit' => array(
                            'type'              => 'boolean',
                            'required'          => false,
                            'default'           => false,
                        ),
                    ),
                ),
            ),
            '/runtime-js-scan/token' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'create_runtime_js_scan_token'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'scanId' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'url' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'esc_url_raw',
                        ),
                    ),
                ),
            ),
            '/runtime-js-scan/report' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'save_runtime_js_scan_report'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_runtime_js_scan_report'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'scanId' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                    ),
                ),
            ),
            '/runtime-js-scan/parse-console' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'parse_runtime_js_scan_console_errors'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'text' => array(
                            'type'     => 'string',
                            'required' => true,
                        ),
                        'url'  => array(
                            'type'              => 'string',
                            'required'          => false,
                            'sanitize_callback' => 'esc_url_raw',
                        ),
                    ),
                ),
            ),
            '/runtime-js-diagnostic-queue/start' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'runtime_js_diagnostic_queue_start'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/runtime-js-diagnostic-queue/run' => array(
                array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'runtime_js_diagnostic_queue_run'), 'permission_callback' => array($this, 'check_permission')),
            ),
            '/runtime-js-diagnostic-queue/status' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'runtime_js_diagnostic_queue_status'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/runtime-js-diagnostic-queue/pause' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'runtime_js_diagnostic_queue_pause'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/runtime-js-diagnostic-queue/resume' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'runtime_js_diagnostic_queue_resume'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/runtime-js-diagnostic-queue/cancel' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'runtime_js_diagnostic_queue_cancel'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/action-queue-history' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'clear_action_job_history'),
                    'permission_callback' => array($this, 'check_permission'),
                ),
            ),
            '/action-queue' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'enqueue_action_job'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'prepareOnly' => array('type' => 'boolean', 'required' => false),
                        'action' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'params' => array(
                            'type'     => 'object',
                            'required' => false,
                        ),
                    ),
                ),
            ),
            '/action-queue/(?P<id>[A-Za-z0-9_\-]+)' => array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array($this, 'get_action_job'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'id' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
            '/action-queue/(?P<id>[A-Za-z0-9_\-]+)/run' => array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'run_action_job_request'),
                    'permission_callback' => array($this, 'check_permission'),
                    'args'                => array(
                        'id' => array(
                            'type'              => 'string',
                            'required'          => true,
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                    ),
                ),
            ),
        );
    }

    private function add_query_string_candidate(&$items, &$sources, $key, $source)
    {
        $key = trim((string) $key);
        if ('' === $key) {
            return;
        }
        if (!isset($items[$key])) {
            $items[$key] = true;
            $sources[$key] = $source;
        }
    }

    private function add_taxonomy_query_string_candidates(&$items, &$sources, $taxonomy, $taxonomy_object, $source)
    {
        $taxonomy = sanitize_key((string) $taxonomy);
        if ('' === $taxonomy || !is_object($taxonomy_object)) {
            return;
        }

        $has_query_var = isset($taxonomy_object->query_var) && false !== $taxonomy_object->query_var;
        if (!$has_query_var) {
            return;
        }

        $this->add_query_string_candidate($items, $sources, $taxonomy, $source);

        if (isset($taxonomy_object->query_var) && is_string($taxonomy_object->query_var) && '' !== $taxonomy_object->query_var && $taxonomy_object->query_var !== $taxonomy) {
            $this->add_query_string_candidate($items, $sources, $taxonomy_object->query_var, $source . ' query var');
        }
    }

    private function get_query_string_allowlist_candidates()
    {
        $items = array();
        $sources = array();

        $taxonomies = get_taxonomies(array(), 'objects');
        if (is_array($taxonomies)) {
            foreach ($taxonomies as $taxonomy => $taxonomy_object) {
                if (!is_object($taxonomy_object)) {
                    continue;
                }

                $is_publicish = !empty($taxonomy_object->public) || !empty($taxonomy_object->publicly_queryable) || !empty($taxonomy_object->show_ui);
                if (!$is_publicish) {
                    continue;
                }

                $this->add_taxonomy_query_string_candidates($items, $sources, $taxonomy, $taxonomy_object, 'Registered taxonomy');
            }
        }

        if (function_exists('wc_get_attribute_taxonomies')) {
            $attributes = wc_get_attribute_taxonomies();
            if (is_array($attributes)) {
                foreach ($attributes as $attribute) {
                    $attribute_name = '';
                    if (is_object($attribute) && isset($attribute->attribute_name)) {
                        $attribute_name = (string) $attribute->attribute_name;
                    } elseif (is_array($attribute) && isset($attribute['attribute_name'])) {
                        $attribute_name = (string) $attribute['attribute_name'];
                    }

                    $attribute_name = sanitize_title($attribute_name);
                    if ('' === $attribute_name) {
                        continue;
                    }

                    $taxonomy = function_exists('wc_attribute_taxonomy_name') ? wc_attribute_taxonomy_name($attribute_name) : ('pa_' . $attribute_name);
                    if (!taxonomy_exists($taxonomy)) {
                        continue;
                    }

                    $this->add_query_string_candidate($items, $sources, $taxonomy, 'WooCommerce product attribute taxonomy');
                    $this->add_query_string_candidate($items, $sources, 'filter_' . $attribute_name, 'WooCommerce layered nav attribute filter');
                    $this->add_query_string_candidate($items, $sources, 'query_type_' . $attribute_name, 'WooCommerce layered nav attribute query type');
                }
            }
        }

        $items = array_keys($items);
        sort($items, SORT_NATURAL | SORT_FLAG_CASE);

        return array(
            'items'   => $items,
            'sources' => $sources,
        );
    }

    private function ultracache_font_scan_add_item(&$items, $value, $source = '')
    {
        $value = trim((string) $value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        $value = trim($value, " \t\r\n\0\x0B\"'");
        $value = preg_replace('/\s+/', ' ', $value);
        if ('' === $value) {
            return;
        }

        $lower = strtolower($value);
        $generic = array('serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', '-apple-system', 'blinkmacsystemfont', 'inherit', 'initial', 'unset', 'var');
        if (in_array($lower, $generic, true)) {
            return;
        }

        $items[$lower] = array(
            'value'  => $value,
            'source' => (string) $source,
        );
    }


    private function ultracache_font_scan_add_font_family_list(&$items, $value, $source = '')
    {
        $value = trim((string) $value);
        if ('' === $value) {
            return;
        }

        $value = preg_replace('/\b!important\b/i', '', $value);
        foreach (preg_split('/,/', $value) as $part) {
            $part = trim((string) $part);
            if ('' === $part || false !== strpos($part, 'var(')) {
                continue;
            }
            $this->ultracache_font_scan_add_item($items, $part, $source);
        }
    }

    private function ultracache_font_scan_is_likely_icon_text($text)
    {
        $text = strtolower((string) $text);
        if ('' === $text) {
            return false;
        }

        $patterns = array(
            ' icon', '-icon', '_icon', 'icons', 'fontawesome', 'font awesome', 'font-awesome',
            'fa-solid', 'fa-regular', 'fa-brands', 'dashicons', 'eicons', 'icomoon', 'flaticon',
            'themify', 'simple-line-icons', 'linearicons', 'material-icons', 'materialicons',
            'ionicons', 'feather', 'glyphicons', 'dripicons', 'et-line', 'socicon', 'typicons',
            'woocommerce star', 'star.ttf', '/webfonts/', '/icons/', 'iconfont', 'porto-icon',
            'xstore-icons', 'woodmart-font', 'revicons', 'sr7icons', 'tinvwl-webfont'
        );

        foreach ($patterns as $pattern) {
            if (false !== strpos($text, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function ultracache_font_scan_basename_from_url($url)
    {
        $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5);
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ('' === $path) {
            $path = $url;
        }
        $base = basename($path);
        $base = preg_replace('/\.(woff2?|ttf|otf|eot|svg)(?:\?.*)?$/i', '', (string) $base);
        return trim((string) $base);
    }

    private function ultracache_font_scan_parse_google_fonts_url($url, &$never_delay)
    {
        $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5);
        if (false === stripos($url, 'fonts.googleapis.com') && false === stripos($url, 'fonts.gstatic.com') && false === stripos($url, 'google-fonts')) {
            return;
        }

        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ('' === $query) {
            return;
        }

        $params = array();
        parse_str($query, $params);
        if (empty($params['family'])) {
            return;
        }

        foreach ((array) $params['family'] as $family) {
            $family = preg_replace('/:.+$/', '', (string) $family);
            $family = str_replace('+', ' ', $family);
            $this->ultracache_font_scan_add_item($never_delay, $family, 'google-fonts-url');
        }
    }

    private function ultracache_font_scan_resolve_local_stylesheet_path($url)
    {
        $url = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5);
        if ('' === trim($url)) {
            return '';
        }

        $absolute = WP_Http::make_absolute_url($url, home_url('/'));
        $url_host = strtolower((string) wp_parse_url($absolute, PHP_URL_HOST));
        if ('' === $url_host) {
            return '';
        }
        if (function_exists('ultracache_is_local_site_url')) {
            if (!ultracache_is_local_site_url($absolute)) {
                return '';
            }
        } else {
            $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
            if ('' === $home_host || $url_host !== $home_host) {
                return '';
            }
        }

        $candidate = function_exists('ultracache_local_path_from_public_url') ? ultracache_local_path_from_public_url($absolute, array('css')) : '';
        if ('' === $candidate || !is_readable($candidate) || !is_file($candidate)) {
            return '';
        }

        return $candidate;
    }

    private function ultracache_font_scan_collect_html_icon_class_tokens($html, &$delay_icons)
    {
        $html = (string) $html;
        if ('' === $html || !class_exists('WP_HTML_Tag_Processor')) {
            return;
        }

        try {
            $processor = new WP_HTML_Tag_Processor($html);
            while ($processor->next_tag()) {
                $class_value = $this->ultracache_html_processor_attribute($processor, 'class');
                if ('' === $class_value) {
                    continue;
                }

                foreach (preg_split('/\s+/', $class_value) as $class_token) {
                    $class_token = trim((string) $class_token);
                    if ('' === $class_token || preg_match('/[^A-Za-z0-9_-]/', $class_token)) {
                        continue;
                    }

                    $normalized = strtolower($class_token);
                    // Plural icon-family class names are strong signals for icon fonts
                    // while avoiding generic wrapper classes such as elementor-icon.
                    if (false === strpos($normalized, 'icons') && false === strpos($normalized, 'iconfont')) {
                        continue;
                    }

                    $this->ultracache_font_scan_add_item($delay_icons, $class_token, 'frontpage class');
                }
            }
        } catch (\Throwable $e) {
            // Keep the server-side CSS scan available if malformed HTML blocks
            // class-token discovery.
        }
    }

    private function ultracache_font_scan_collect_css_from_frontpage_html($html, $base_url, &$stylesheet_urls, &$never_delay)
    {
        $html = (string) $html;
        $css_blocks = array();
        $stylesheet_urls = array();

        if (class_exists('WP_HTML_Tag_Processor')) {
            try {
                $style_processor = new WP_HTML_Tag_Processor($html);
                while ($style_processor->next_tag('STYLE')) {
                    $type = strtolower($this->ultracache_html_processor_attribute($style_processor, 'type'));
                    if ('' !== $type && 'text/css' !== $type) {
                        continue;
                    }
                    $css = method_exists($style_processor, 'get_modifiable_text') ? trim((string) $style_processor->get_modifiable_text()) : '';
                    if ('' !== $css) {
                        $css_blocks[] = array('css' => $css, 'source' => 'inline-style');
                    }
                }

                $link_processor = new WP_HTML_Tag_Processor($html);
                while ($link_processor->next_tag('LINK')) {
                    $rel = strtolower($this->ultracache_html_processor_attribute($link_processor, 'rel'));
                    $as = strtolower($this->ultracache_html_processor_attribute($link_processor, 'as'));
                    $href = $this->ultracache_html_processor_attribute($link_processor, 'href');
                    if ('' === $href || (false === strpos($rel, 'stylesheet') && !('preload' === $rel && 'style' === $as))) {
                        continue;
                    }

                    $absolute = WP_Http::make_absolute_url($href, $base_url);
                    $stylesheet_urls[] = $absolute;
                    $this->ultracache_font_scan_parse_google_fonts_url($absolute, $never_delay);
                }
            } catch (\Throwable $e) {
                // Without a valid HTML API scan, return only stylesheet CSS gathered from later local sources.
            }
        }

        $stylesheet_urls = array_values(array_unique(array_filter(array_map('strval', $stylesheet_urls))));
        return $css_blocks;
    }

    private function ultracache_font_scan_analyze_css($css, $source, &$delay_icons, &$never_delay)
    {
        $css = (string) $css;
        $source = (string) $source;
        if ('' === $css) {
            return;
        }

        if (preg_match_all('/font-family\s*:\s*([^;}]+)/i', $css, $families)) {
            foreach ((array) $families[1] as $family_list) {
                $family_list_string = (string) $family_list;
                if ($this->ultracache_font_scan_is_likely_icon_text($family_list_string)) {
                    $this->ultracache_font_scan_add_font_family_list($delay_icons, $family_list_string, $source . ' font-family');
                } else {
                    $this->ultracache_font_scan_add_font_family_list($never_delay, $family_list_string, $source . ' font-family');
                }
            }
        }

        $font_face_scan = ultracache_css_scan_font_face_blocks($css);
        if (!empty($font_face_scan['malformed']) || empty($font_face_scan['blocks'])) {
            return;
        }

        foreach ((array) $font_face_scan['blocks'] as $block) {
            $block = (string) $block;
            $family = trim(trim(ultracache_font_css_extract_declaration($block, 'font-family')), " \t\r\n\0\x0B\"'");

            $src_basenames = array();
            if (preg_match_all('/url\(([^\)]+)\)/i', $block, $urls)) {
                foreach ((array) $urls[1] as $font_url) {
                    $font_url = trim(trim((string) $font_url), " \t\r\n\0\x0B\"'");
                    $basename = $this->ultracache_font_scan_basename_from_url($font_url);
                    if ('' !== $basename) {
                        $src_basenames[] = $basename;
                    }
                }
            }

            $combined = $source . "\n" . $block . "\n" . implode("\n", $src_basenames);
            $is_icon = $this->ultracache_font_scan_is_likely_icon_text($combined);
            if (!$is_icon && '' !== $family) {
                $family_pattern = preg_quote($family, '/');
                if (preg_match('/font-family\s*:\s*[^;]*' . $family_pattern . '[^;]*;[\s\S]{0,240}?content\s*:\s*[\'\"]\\\\[a-f0-9]{3,6}/i', $css)
                    || preg_match('/content\s*:\s*[\'\"]\\\\[a-f0-9]{3,6}[\s\S]{0,240}?font-family\s*:\s*[^;]*' . $family_pattern . '[^;]*;/i', $css)) {
                    $is_icon = true;
                }
            }

            if ($is_icon) {
                if ('' !== $family) {
                    $this->ultracache_font_scan_add_item($delay_icons, $family, $source . ' @font-face');
                }
                foreach ($src_basenames as $basename) {
                    $this->ultracache_font_scan_add_item($delay_icons, $basename, $source . ' font-file');
                }
            } elseif ('' !== $family) {
                $this->ultracache_font_scan_add_item($never_delay, $family, $source . ' @font-face');
            }
        }
    }

    private function ultracache_html_processor_attribute($processor, $attribute)
    {
        if (!$processor instanceof WP_HTML_Tag_Processor) {
            return '';
        }

        $value = $processor->get_attribute((string) $attribute);
        if (null === $value || false === $value) {
            return '';
        }
        if (true === $value) {
            return (string) $attribute;
        }

        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function scan_frontpage_font_patterns($request = null)
    {
        unset($request);

        $url = home_url('/');
        $request_timeout = function_exists('ultracache_get_php_max_execution_time_seconds')
            ? ultracache_get_php_max_execution_time_seconds()
            : max(0, (int) ini_get('max_execution_time'));
        $response = ultracache_safe_loopback_remote_request($url, array(
            'timeout'     => $request_timeout,
            'redirection' => 3,
            'headers'     => array(
                'Cache-Control' => 'no-cache',
                'Pragma'        => 'no-cache',
                'User-Agent'    => 'UltraCache-FontPatternScanner/' . (defined('ULTRACACHE_VERSION') ? ULTRACACHE_VERSION : '1.0') . '; ' . home_url('/'),
            ),
        ), 'frontpage-font-pattern-scan');

        if (is_wp_error($response)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: WordPress HTTP API error message. */
                    __('Front page font scan failed: %s', 'ultracache'),
                    $response->get_error_message()
                ),
                'delayIconFontsList' => array(),
                'delayIconFontsExcludeList' => array(),
            ), 500);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            return new WP_REST_Response(array('success' => false,
                'message' => sprintf(__('Front page font scan returned HTTP %d.', 'ultracache'), $status),
                'delayIconFontsList' => array(), 'delayIconFontsExcludeList' => array()), 500);
        }
        $html = (string) wp_remote_retrieve_body($response);
        if ('' === trim($html)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Front page font scan returned empty HTML.', 'ultracache'),
                'delayIconFontsList' => array(),
                'delayIconFontsExcludeList' => array(),
            ), 500);
        }

        $delay_icons = array();
        $never_delay = array();
        $stylesheet_urls = array();
        $this->ultracache_font_scan_collect_html_icon_class_tokens($html, $delay_icons);
        $css_blocks = $this->ultracache_font_scan_collect_css_from_frontpage_html($html, $url, $stylesheet_urls, $never_delay);
        foreach ($css_blocks as $entry) {
            $this->ultracache_font_scan_analyze_css((string) ($entry['css'] ?? ''), (string) ($entry['source'] ?? 'frontpage'), $delay_icons, $never_delay);
        }

        // Analyze linked sources one at a time; transport/request budgets must
        // not permanently discard later sources or accumulated findings.
        $stylesheets_scanned = 0;
        $unread_stylesheets = array();
        $css_blocks_scanned = count($css_blocks);
        unset($css_blocks);
        foreach ($stylesheet_urls as $stylesheet_url) {
            $local = function_exists('ultracache_is_local_site_url') && ultracache_is_local_site_url($stylesheet_url);
            $path = $this->ultracache_font_scan_resolve_local_stylesheet_path($stylesheet_url);
            $css = '' !== $path && function_exists('ultracache_guarded_asset_file_get_contents')
                ? ultracache_guarded_asset_file_get_contents($path, 'font-css', 'font_pattern_frontpage_scan', true)
                : false;
            if (!is_string($css)) {
                // A stylesheet may be served by a CDN or a dynamic local endpoint;
                // lack of a physical local file does not make its CSS unavailable.
                $args = array('timeout' => $request_timeout, 'redirection' => 3,
                    'headers' => array('User-Agent' => 'UltraCache-FontPatternScanner/' . ULTRACACHE_VERSION,
                        'Accept' => 'text/css,*/*;q=0.1'));
                $fetched = $local
                    ? ultracache_safe_loopback_remote_request($stylesheet_url, $args, 'frontpage-font-pattern-stylesheet')
                    : wp_safe_remote_get($stylesheet_url, $args);
                $status = is_wp_error($fetched) ? 0 : (int) wp_remote_retrieve_response_code($fetched);
                if (!is_wp_error($fetched) && $status >= 200 && $status < 300) {
                    $css = (string) wp_remote_retrieve_body($fetched);
                } else {
                    $detail = is_wp_error($fetched)
                        ? implode(', ', $fetched->get_error_codes()) . ': ' . implode('; ', $fetched->get_error_messages())
                        : 'HTTP ' . $status;
                    $reason = is_wp_error($fetched) ? 'request-failed' : 'http-error';
                    $unread_stylesheets[] = array('url' => $stylesheet_url, 'reason' => $reason, 'detail' => $detail);
                    if (class_exists('Ultra_Cache_Error_History')) {
                        Ultra_Cache_Error_History::record('font_scan', 'stylesheet_read_failed',
                            __('A stylesheet could not be read during font Populate.', 'ultracache') . ' ' . $detail,
                            array('url' => $stylesheet_url, 'stage' => 'font-patterns', 'detail' => $detail));
                    }
                    continue;
                }
            }
            // Soft404/login/error pages can return200 and even a CSS content type.
            // Recognize an actual HTML document; do not require a particular CSS
            // MIME type, since valid dynamic stylesheets may use text/plain.
            if (preg_match('~^\s*(?:\xEF\xBB\xBF)?\s*(?:<!--[\s\S]*?-->\s*)*(?:<!doctype\s+html\b|<html\b|<head\b|<body\b)~i', $css)) {
                $detail = __('The stylesheet URL returned an HTML document instead of CSS.', 'ultracache');
                $unread_stylesheets[] = array('url' => $stylesheet_url, 'reason' => 'html-response', 'detail' => $detail);
                if (class_exists('Ultra_Cache_Error_History')) {
                    Ultra_Cache_Error_History::record('font_scan', 'stylesheet_read_failed', $detail,
                        array('url' => $stylesheet_url, 'stage' => 'font-patterns', 'detail' => $detail));
                }
                continue;
            }
            ++$stylesheets_scanned;
            ++$css_blocks_scanned;
            $this->ultracache_font_scan_analyze_css($css, $stylesheet_url, $delay_icons, $never_delay);
        }
        unset($css);

        $delay_values = array_values(array_map(static function ($item) { return $item['value']; }, $delay_icons));
        $never_values = array_values(array_map(static function ($item) { return $item['value']; }, $never_delay));

        sort($delay_values, SORT_NATURAL | SORT_FLAG_CASE);
        sort($never_values, SORT_NATURAL | SORT_FLAG_CASE);
        $delay_values = array_values(array_unique($delay_values));
        $never_values = array_values(array_unique($never_values));

        return new WP_REST_Response(array(
            'success' => true,
            'url' => $url,
            'stylesheetsDiscovered' => count($stylesheet_urls),
            'stylesheetsScanned' => $stylesheets_scanned,
            'cssBlocksScanned' => $css_blocks_scanned,
            'complete' => empty($unread_stylesheets),
            'unreadStylesheets' => $unread_stylesheets,
            'delayIconFontsList' => $delay_values,
            'delayIconFontsExcludeList' => $never_values,
            'iconCount' => count($delay_values),
            'nonIconCount' => count($never_values),
            'message' => sprintf(
                /* translators: 1: number of detected icon font patterns, 2: number of detected non-icon font patterns. */
                __('Detected %1$d likely icon font pattern(s) and %2$d non-icon font pattern(s) on the front page.', 'ultracache'),
                count($delay_values),
                count($never_values)
            ) . (empty($unread_stylesheets) ? '' : ' ' . sprintf(
                /* translators: %d: unavailable local or external stylesheet count. */
                __('CSS bodies for %d stylesheet(s) could not be read. Available findings are retained. Read failures are listed in Error History.', 'ultracache'),
                count($unread_stylesheets)
            )),
        ), 200);
    }

    public function populate_query_string_allowlist($request = null)
    {
        unset($request);

        $candidates = $this->get_query_string_allowlist_candidates();
        $items = isset($candidates['items']) && is_array($candidates['items']) ? $candidates['items'] : array();
        $sources = isset($candidates['sources']) && is_array($candidates['sources']) ? $candidates['sources'] : array();

        return new WP_REST_Response(array(
            'items'               => $items,
            'sources'             => $sources,
            'count'               => count($items),
            'woocommerceDetected' => class_exists('WooCommerce') || function_exists('wc_get_attribute_taxonomies'),
            'message'             => count($items) ? sprintf(
                /* translators: %d: number of detected taxonomy or product attribute query-string keys. */
                __('Detected %d taxonomy/attribute query-string keys.', 'ultracache'),
                count($items)
            ) : __('No taxonomy/attribute query-string keys were detected.', 'ultracache'),
        ), 200);
    }

    public function check_permission($request = null)
    {
        unset($request);

        return current_user_can('manage_options');
    }

    public function check_file_mutation_permission($request = null)
    {
        unset($request);

        return current_user_can('manage_options') && current_user_can('activate_plugins');
    }

    private function current_user_can_manage_infrastructure()
    {
        return current_user_can('manage_options')
            && (current_user_can('activate_plugins') || current_user_can('manage_network_plugins'));
    }

    public function check_infrastructure_permission($request = null)
    {
        unset($request);

        return $this->current_user_can_manage_infrastructure();
    }

    public function check_varnish_flush_permission($request = null)
    {
        $scope = $request instanceof WP_REST_Request
            ? $this->sanitize_varnish_flush_action_scope_param($request->get_param('scope'))
            : 'configured';

        // Executing the saved cache policy is the same ordinary cache action
        // as Flush All. An explicit broader override retains its own permission.
        return $this->check_permission()
            && ('configured' === $scope || $this->check_infrastructure_permission());
    }

    private function resolve_requested_object_cache_backend($request = null)
    {
        $backend = $request instanceof WP_REST_Request
            ? sanitize_key((string) $request->get_param('backend'))
            : 'active';
        if (!in_array($backend, array('redis', 'apcu', 'sqlite', 'disk', 'active', 'selected'), true)) {
            $backend = 'active';
        }

        if ('selected' === $backend && class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'get_selected_backend')) {
            return sanitize_key((string) Ultra_Cache_Object_Cache_Manager::get_selected_backend());
        }
        if ('active' === $backend && class_exists('Ultra_Cache_Object_Cache_Manager') && method_exists('Ultra_Cache_Object_Cache_Manager', 'get_active_backend')) {
            return sanitize_key((string) Ultra_Cache_Object_Cache_Manager::get_active_backend());
        }
        if (in_array($backend, array('selected', 'active'), true)) {
            $settings = defined('ULTRACACHE_SETTINGS_KEY') ? get_option(ULTRACACHE_SETTINGS_KEY, array()) : array();
            $settings = is_array($settings) ? $settings : array();
            $selected = sanitize_key((string) ($settings['objectCacheBackend'] ?? 'redis'));
            return in_array($selected, array('redis', 'apcu', 'sqlite', 'disk'), true) ? $selected : 'redis';
        }

        return $backend;
    }

    public function check_object_cache_infrastructure_permission($request = null)
    {
        if (!current_user_can('manage_options')) {
            return false;
        }

        if ('redis' !== $this->resolve_requested_object_cache_backend($request)) {
            return true;
        }

        return $this->current_user_can_manage_infrastructure();
    }

    public function check_purge_all_permission($request = null)
    {
        unset($request);
        if (class_exists('Ultra_Cache_WP') && method_exists('Ultra_Cache_WP', 'current_user_can_purge_all_cache')) {
            return Ultra_Cache_WP::current_user_can_purge_all_cache();
        }

        return current_user_can('manage_options');
    }


    /**
     * Shared REST schema for server-side LCP observation filtering.
     *
     * @return array<string,array<string,mixed>>
     */
    private function get_lcp_observation_list_route_args()
    {
        return array(
            'search' => array(
                'type'              => 'string',
                'required'          => false,
                'default'           => '',
                'sanitize_callback' => 'sanitize_text_field',
            ),
            'cursor' => array(
                'type'              => 'string',
                'required'          => false,
                'default'           => '',
                'sanitize_callback' => 'sanitize_text_field',
            ),
            'includeSummary' => array(
                'type'              => 'boolean',
                'required'          => false,
                'default'           => true,
                'sanitize_callback' => 'rest_sanitize_boolean',
            ),
        );
    }

}
