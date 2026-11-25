<?php
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }
wp_clear_scheduled_hook('pmcb_classification_retry');
wp_clear_scheduled_hook('pmcb_fetch_posters');
delete_option('pmcb_poster_queue');
delete_option('pmcb_poster_failed');
wp_clear_scheduled_hook('pmcb_scan_site');
wp_clear_scheduled_hook('pmcb_initial_scan_batch');
wp_clear_scheduled_hook('pmcb_weekly_check');
wp_clear_scheduled_hook('pmcb_retention');
delete_option('pmcb_classification_retry_lock');
$pmcb_uninstall_settings = get_option('pmcb_settings', array());
if (!empty($pmcb_uninstall_settings['delete_on_uninstall'])) {
    global $wpdb;
    delete_option('pmcb_settings');
    delete_option('pmcb_pro_compact_mobile');
    delete_option('pmcb_weekly_check_v1');
    delete_option('pmcb_onboarding_v1');
    delete_option('pmcb_policy_review_v1');
    delete_option('pmcb_db_version');
    delete_option('pmcb_catalog_v1');
    delete_option('pmcb_cookie_descriptions_v1');
    delete_option('pmcb_cookie_descriptions_v2');
    delete_option('pmcb_site_compliance_v1');
    delete_option('pmcb_last_detection');
    delete_option('pmcb_scan_report');
    delete_option('pmcb_scan_lock');
    delete_option('pmcb_scan_initialized');
    delete_option('pmcb_initial_full_scan_v1');
    delete_option('pmcb_initial_scan_state_v1');
    delete_option('pmcb_initial_scan_complete_v1');
    delete_option('pmcb_manual_scan_v1');
    delete_option('pmcb_manual_scan_session');
    delete_option('pmcb_manual_scan_recommended');
    delete_option('pmcb_browser_scan_last');
    delete_option('pmcb_inventory');
    delete_option('pmcb_classification_pending_v1');
    delete_option('pmcb_remote_catalog_status');
    delete_option('pmcb_anonymous_classification_v1');
    delete_option('pmcb_scan_scope_version');
    wp_clear_scheduled_hook('pmcb_scan_site');
    wp_clear_scheduled_hook('pmcb_initial_scan_batch');
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}pmcb_decisions");
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}pmcb_privacy_requests");
}
