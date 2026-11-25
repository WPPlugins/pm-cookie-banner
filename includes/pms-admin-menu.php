<?php

if (!defined('ABSPATH')) exit;

if (!function_exists('pms_admin_menu_text')) {
    function pms_admin_menu_text(string $source): string {
        $copy = array(
            'Overview' => array('Overview','Przegląd','Vue d’ensemble','Übersicht','Resumen','Översikt'),
            'You are not allowed to access PMS administration.' => array('You are not allowed to access PMS administration.','Nie masz uprawnień do panelu PMS.','Vous n’avez pas accès à l’administration PMS.','Kein Zugriff auf PMS-Verwaltung.','No tienes acceso a la administración PMS.','Du saknar behörighet till PMS-administrationen.'),
            'Manage the PMS products installed on this WordPress site.' => array('Manage the PMS products installed on this WordPress site.','Zarządzaj produktami PMS zainstalowanymi na tej stronie WordPress.','Gérez les produits PMS installés sur ce site WordPress.','Verwalten Sie die auf dieser WordPress-Website installierten PMS-Produkte.','Gestiona los productos PMS instalados en este sitio WordPress.','Hantera PMS-produkter installerade på denna WordPress-webbplats.'),
            'Open' => array('Open','Otwórz','Ouvrir','Öffnen','Abrir','Öppna'),
            'No PMS administration pages are available for this account.' => array('No PMS administration pages are available for this account.','To konto nie ma dostępu do stron administracyjnych PMS.','Aucune page d’administration PMS disponible pour ce compte.','Keine PMS-Verwaltungsseiten für dieses Konto verfügbar.','No hay páginas de administración PMS para esta cuenta.','Inga PMS-administrationssidor är tillgängliga för kontot.'),
            'Consent, privacy controls and managed integrations.' => array('Consent, privacy controls and managed integrations.','Zgody, ustawienia prywatności i zarządzane integracje.','Consentement, confidentialité et intégrations gérées.','Einwilligung, Datenschutz und verwaltete Integrationen.','Consentimiento, privacidad e integraciones gestionadas.','Samtycke, integritetskontroller och hanterade integrationer.'),
            'Activate and refresh licences for installed PMS products.' => array('Activate and refresh licences for installed PMS products.','Aktywuj i odświeżaj licencje zainstalowanych produktów PMS.','Activez et actualisez les licences des produits PMS installés.','Lizenzen installierter PMS-Produkte aktivieren und erneuern.','Activa y actualiza licencias de productos PMS instalados.','Aktivera och förnya licenser för installerade PMS-produkter.'),
        );
        $language = substr(strtolower(get_locale()), 0, 2);
        $settings = get_option('pmcb_settings', array());
        if (is_array($settings) && is_string($settings['language'] ?? null)) $language = $settings['language'];
        $index = array_search($language, array('en','pl','fr','de','es','sv'), true);
        return $copy[$source][$index === false ? 0 : $index] ?? $source;
    }
}

if (!function_exists('pms_admin_menu_redirect_after_activation')) {
    function pms_admin_menu_redirect_after_activation(string $file, string $page, string $capability): void
    {
        add_action('activated_plugin', static function ($plugin, $networkWide) use ($file, $page, $capability): void {
            if ($networkWide || !is_admin() || is_network_admin() || wp_doing_ajax()
                || (defined('WP_CLI') && WP_CLI) || !current_user_can('activate_plugins')
                || !current_user_can($capability) || ($GLOBALS['pagenow'] ?? '') !== 'plugins.php'
                || (isset($_GET['action']) && is_string($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '') !== 'activate' || isset($_GET['from'])
                || $plugin !== plugin_basename($file)) {
                return;
            }
            add_filter('wp_redirect', static function ($location) use ($page) {
                $path = wp_parse_url($location, PHP_URL_PATH);
                $query = wp_parse_url($location, PHP_URL_QUERY);
                if (!is_string($path) || basename($path) !== 'plugins.php' || !is_string($query)) {
                    return $location;
                }
                parse_str($query, $args);
                return ($args['activate'] ?? '') === 'true'
                    ? admin_url('admin.php?page=' . rawurlencode($page))
                    : $location;
            }, 20);
        }, 10, 2);
    }
}

if (!function_exists('pms_admin_menu_register_product')) {
    if (!defined('PMS_ADMIN_MENU_SLUG')) define('PMS_ADMIN_MENU_SLUG', 'pm-scripts');
    if (!defined('PMS_ADMIN_MENU_CAPABILITY')) define('PMS_ADMIN_MENU_CAPABILITY', 'pms_manage_scripts');

    function pms_admin_menu_register_product(string $slug, string $label, string $capability, string $description = ''): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,63}$/D', $slug)) return;
        if (!isset($GLOBALS['pms_admin_menu_products']) || !is_array($GLOBALS['pms_admin_menu_products'])) {
            $GLOBALS['pms_admin_menu_products'] = array();
        }
        $GLOBALS['pms_admin_menu_products'][$slug] = array(
            'label' => $label,
            'capability' => $capability,
            'description' => $description,
        );
    }

    function pms_admin_menu_ensure_capability(): void
    {
        $roles = wp_roles();
        foreach (array_keys((array) $roles->roles) as $roleName) {
            $role = get_role($roleName);
            if (!$role) continue;
            if ($role->has_cap('manage_options') || $role->has_cap('manage_woocommerce') || $role->has_cap('pms_wa_view_dashboard')) {
                $role->add_cap(PMS_ADMIN_MENU_CAPABILITY);
            }
        }
    }

    function pms_admin_menu_register_parent(): void
    {
        add_menu_page(
            'PM Scripts',
            'PM Scripts',
            PMS_ADMIN_MENU_CAPABILITY,
            PMS_ADMIN_MENU_SLUG,
            'pms_admin_menu_render_overview',
            'dashicons-admin-plugins',
            56
        );
        add_submenu_page(
            PMS_ADMIN_MENU_SLUG,
            'PM Scripts',
            pms_admin_menu_text('Overview'),
            PMS_ADMIN_MENU_CAPABILITY,
            PMS_ADMIN_MENU_SLUG,
            'pms_admin_menu_render_overview'
        );
    }

    function pms_admin_menu_render_overview(): void
    {
        if (!current_user_can(PMS_ADMIN_MENU_CAPABILITY)) {
            wp_die(esc_html(pms_admin_menu_text('You are not allowed to access PMS administration.')), '', array('response' => 403));
        }
        $products = isset($GLOBALS['pms_admin_menu_products']) && is_array($GLOBALS['pms_admin_menu_products'])
            ? $GLOBALS['pms_admin_menu_products']
            : array();
        echo '<div class="wrap"><h1>PM Scripts</h1><p>' . esc_html(pms_admin_menu_text('Manage the PMS products installed on this WordPress site.')) . '</p>';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;max-width:1100px;margin-top:24px">';
        $visible = 0;
        foreach ($products as $slug => $product) {
            if (!current_user_can((string) $product['capability'])) continue;
            $visible++;
            echo '<section style="padding:22px;border:1px solid #dcdcde;border-top:3px solid #79459b;border-radius:12px;background:#fff">';
            echo '<h2 style="margin:0 0 8px">' . esc_html((string) $product['label']) . '</h2>';
            if ((string) $product['description'] !== '') echo '<p style="min-height:42px;color:#50575e">' . esc_html(pms_admin_menu_text((string) $product['description'])) . '</p>';
            echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=' . rawurlencode((string) $slug))) . '">' . esc_html(pms_admin_menu_text('Open')) . '</a></section>';
        }
        if ($visible === 0) echo '<p>' . esc_html(pms_admin_menu_text('No PMS administration pages are available for this account.')) . '</p>';
        echo '</div></div>';
    }

    add_action('admin_init', 'pms_admin_menu_ensure_capability', 99);
    add_action('admin_menu', 'pms_admin_menu_register_parent', 5);
}
