<?php
if (!defined('ABSPATH')) exit;

(static function ($file) {
    $owner = basename(dirname(dirname($file)));
    $routes = array(
        'pm-cookie-banner' => array('pm-cookie-banner'),
        'pm-cookie-banner-pro' => array('pm-cookie-banner'),
        'pm-license-manager' => array('pm-licenses'),
        'pms-performance-lite' => array('pms-performance-lite', 'pms-performance-lite-unused-media', 'pms-performance-guard'),
        'pms-performance-license-server' => array('pmspfls-licenses', 'pmspfls-software', 'pmspfls-quotes', 'pmspfls-releases'),
        'pms-checkout' => array('pms-checkout'),
        'pms-subscriptions' => array('pms-subscriptions-settings'),
        'pms-commerce-ledger' => array('pms-commerce-ledger'),
        'pms-commerce-ledger-pro' => array('pms-commerce-ledger-pro'),
        'pms-woocommerce-licenses' => array('pms-commerce', 'pms-currency', 'pms-agency-licenses', 'pms-account-security', 'pms-store-management', 'pms-licence-management'),
        'pms-site' => array('pms-site-tools'),
        'pms-gmail-mailer' => array('pms-gmail-mailer'),
        'pms-chat-ai' => array('pms-chat-ai'),
        'pms-chat-ai-pro' => array('pms-chat-ai'),
        'pms-partners' => array('pms-partners'),
    );
    $handle = 'pms-admin-theme-' . $owner;
    $isPmsScreen = static function () use ($owner, $routes) {
        $route = isset($GLOBALS['plugin_page']) && is_string($GLOBALS['plugin_page']) ? $GLOBALS['plugin_page'] : '';
        $pages = $routes[$owner] ?? array();
        $pages[] = 'pm-scripts';
        if (in_array($route, $pages, true)) return true;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return $screen && 'pms-subscriptions' === $owner && in_array($screen->post_type, array('pms_subscription', 'pms_withdrawal'), true);
    };
    add_action('admin_enqueue_scripts', static function () use ($file, $handle, $isPmsScreen) {
        if (!$isPmsScreen() || wp_style_is($handle, 'enqueued')) return;
        wp_enqueue_style($handle, plugins_url('assets/pms-admin-theme.css', dirname(dirname($file)) . '/index.php'), array(), '2026.12.02.1');
    }, 100);
    add_filter('admin_body_class', static function ($classes) use ($isPmsScreen) {
        if (!$isPmsScreen() || in_array('pms-ui', preg_split('/\s+/', trim($classes)), true)) return $classes;
        // Spaces on both sides: some plugins append their class without a leading space.
        return $classes . ' pms-ui ';
    });
})(__FILE__);
