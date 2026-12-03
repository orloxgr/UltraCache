<?php
/** Definition-only plugin owner. Callers prepare Core and UltraCache procedural dependencies first. */
defined('ABSPATH') || exit;

require_once ultracache_plugin_dir('includes/fonts/functions.php');
require_once ultracache_plugin_dir('includes/settings/class-settings-trait.php');
require_once ultracache_plugin_dir('includes/settings/class-settings-persistence-trait.php');
require_once ultracache_plugin_dir('includes/admin/class-admin-trait.php');
require_once ultracache_plugin_dir('includes/integrations/class-varnish-trait.php');
require_once ultracache_plugin_dir('includes/integrations/elementor/class-elementor-cache-coherency-trait.php');
require_once ultracache_plugin_dir('includes/integrations/real-cookie-banner/class-real-cookie-banner-compatibility-trait.php');
require_once ultracache_plugin_dir('includes/integrations/complianz/class-complianz-compatibility-trait.php');
require_once ultracache_plugin_dir('includes/integrations/class-script-dependency-contracts-trait.php');
require_once ultracache_plugin_dir('includes/integrations/varnish/esi/class-varnish-esi-endpoint-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/esi/class-litespeed-esi-endpoint-trait.php');
require_once ultracache_plugin_dir('includes/integrations/varnish/esi/class-varnish-esi-lifecycle-trait.php');
require_once ultracache_plugin_dir('includes/diagnostics/class-diagnostics-trait.php');
require_once ultracache_plugin_dir('includes/bootstrap/class-bootstrap-trait.php');
require_once ultracache_plugin_dir('includes/cache/class-dropin-reconciliation-trait.php');
require_once ultracache_plugin_dir('includes/runtime/class-runtime-config-trait.php');
require_once ultracache_plugin_dir('includes/integrations/wpml/class-wpml-topology-trait.php');
require_once ultracache_plugin_dir('includes/integrations/multilingual/class-multilingual-topology-trait.php');
require_once ultracache_plugin_dir('includes/integrations/multilingual/class-multilingual-cache-invalidation-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-metrics-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-transport-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-control-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-queue-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-refill-trait.php');
require_once ultracache_plugin_dir('includes/integrations/litespeed/class-litespeed-diagnostics-trait.php');
require_once ultracache_plugin_dir('includes/runtime/class-runtime-cache-services-trait.php');
require_once ultracache_plugin_dir('includes/setup/class-setup-planning-trait.php');
require_once ultracache_plugin_dir('includes/setup/class-setup-apache-static-capability-trait.php');
require_once ultracache_plugin_dir('includes/setup/class-setup-wizard-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-warm-plan-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-warm-rate-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-warm-coordination-access-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-warm-decision-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-warm-status-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-cron-warm-orchestrator-trait.php');
require_once ultracache_plugin_dir('includes/warmup/class-targeted-warm-pipeline-trait.php');
require_once ultracache_plugin_dir('includes/maintenance/class-scheduled-maintenance-trait.php');
require_once ultracache_plugin_dir('includes/maintenance/class-update-cache-invalidation-trait.php');
require_once ultracache_plugin_dir('includes/storage/class-cache-asset-registry-trait.php');
require_once ultracache_plugin_dir('includes/server/class-server-rules-trait.php');
require_once ultracache_plugin_dir('includes/server/class-wp-config-manager-trait.php');
require_once ultracache_plugin_dir('includes/lifecycle/class-plugin-data-cleanup-trait.php');

class Ultra_Cache_WP
{
    use Ultra_Cache_WP_Bootstrap_Trait;
    use Ultra_Cache_WP_Dropin_Reconciliation_Trait;
    use Ultra_Cache_WP_Runtime_Config_Trait;
    use Ultra_Cache_WP_Multilingual_Topology_Trait;
    use Ultra_Cache_WP_Multilingual_Cache_Invalidation_Trait;
    use Ultra_Cache_WP_LiteSpeed_Metrics_Trait;
    use Ultra_Cache_WP_LiteSpeed_Transport_Trait;
    use Ultra_Cache_WP_LiteSpeed_Control_Trait;
    use Ultra_Cache_WP_LiteSpeed_Queue_Trait;
    use Ultra_Cache_WP_LiteSpeed_Refill_Trait;
    use Ultra_Cache_WP_LiteSpeed_Diagnostics_Trait;
    use Ultra_Cache_WP_Runtime_Cache_Services_Trait;
    use Ultra_Cache_WP_Setup_Planning_Trait;
    use Ultra_Cache_WP_Setup_Apache_Static_Capability_Trait;
    use Ultra_Cache_WP_Setup_Wizard_Trait;
    use Ultra_Cache_WP_Warm_Plan_Trait;
    use Ultra_Cache_WP_Warm_Rate_Trait;
    use Ultra_Cache_WP_Warm_Coordination_Access_Trait;
    use Ultra_Cache_WP_Warm_Decision_Trait;
    use Ultra_Cache_WP_Warm_Status_Trait;
    use Ultra_Cache_WP_Cron_Warm_Orchestrator_Trait;
    use Ultra_Cache_WP_Targeted_Warm_Pipeline_Trait;
    use Ultra_Cache_WP_Scheduled_Maintenance_Trait;
    use Ultra_Cache_WP_Update_Cache_Invalidation_Trait;
    use Ultra_Cache_WP_Cache_Asset_Registry_Trait;
    use Ultra_Cache_WP_Server_Rules_Trait;
    use Ultra_Cache_WP_Config_Manager_Trait;
    use Ultra_Cache_WP_Plugin_Data_Cleanup_Trait;
    use Ultra_Cache_WP_Settings_Trait;
    use Ultra_Cache_WP_Settings_Persistence_Trait;
    use Ultra_Cache_WP_Admin_Trait;
    use Ultra_Cache_WP_Varnish_Trait;
    use Ultra_Cache_WP_Elementor_Cache_Coherency_Trait;
    use Ultra_Cache_WP_Real_Cookie_Banner_Compatibility_Trait;
    use Ultra_Cache_WP_Complianz_Compatibility_Trait;
    use Ultra_Cache_WP_Script_Dependency_Contracts_Trait;
    use Ultra_Cache_WP_Varnish_ESI_Endpoint_Trait;
    use Ultra_Cache_WP_LiteSpeed_ESI_Endpoint_Trait;
    use Ultra_Cache_WP_Varnish_ESI_Lifecycle_Trait;
    use Ultra_Cache_WP_Diagnostics_Trait;

    /** @var Ultra_Cache_WP|null */
    private static $instance = null;

    /** @var array|null */
    private static $dashboard_settings_cache = null;

    /** @var array|null */
    private static $settings_cache = null;
    /** @var bool Temporarily suppress automatic cron warm starts while scheduled cleanup purges cache. */
    private static $suppress_after_purge_warm = false;

    /** @var bool Coalesced WooCommerce routing-contract synchronization is pending. */
    private static $woocommerce_endpoint_contract_sync_pending = false;

    /** @var bool A late WPML public-topology comparison is pending. */
    private static $wpml_topology_reconciliation_pending = false;

    /** @var bool WPML topology reconciliation is currently mutating cache state. */
    private static $wpml_topology_reconciliation_running = false;

    /** @var string Source that requested the late WPML topology comparison. */
    private static $wpml_topology_reconciliation_source = '';

    /** @var bool A late provider-neutral multilingual topology comparison is pending. */
    private static $multilingual_topology_reconciliation_pending = false;

    /** @var bool Provider-neutral multilingual topology reconciliation is mutating cache state. */
    private static $multilingual_topology_reconciliation_running = false;

    /** @var string Source that requested the late multilingual topology comparison. */
    private static $multilingual_topology_reconciliation_source = '';
}
