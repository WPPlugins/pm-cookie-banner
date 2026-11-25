<?php
/**
 * Plugin Name: PMS Cookie Banner Lite
 * Description: Cookie choices, site scanning and managed script blocking. Consent records stay in WordPress; cookie classification is optional.
 * Version: 1.0.114
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: PMS
 * Author URI: https://pmscripts.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: pm-cookie-banner
 */

namespace PMCookieBanner;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/includes/i18n.php';

if (!function_exists('wp_start_template_enhancement_output_buffer')) {
    add_action('admin_notices', static function () {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html(I18n::error('PMS Cookie Banner requires WordPress 6.9 or later. Its consent engine has not started. Update WordPress before activating this release.')) . '</p></div>';
        }
    });
    return;
}

require_once __DIR__ . '/includes/pms-admin-theme.php';

const VERSION = '1.0.114';
const DISTRIBUTION_CHANNEL = 'wordpressorg';
const OPTION = 'pmcb_settings';
const DB_VERSION = '2';
require_once __DIR__ . '/includes/pms-admin-menu.php';
pms_admin_menu_register_product('pm-cookie-banner', 'PMS Cookie Banner', 'manage_options', 'Consent, privacy controls and managed integrations.');
pms_admin_menu_redirect_after_activation(__FILE__, 'pm-cookie-banner', 'manage_options');
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/runtime.php';
require_once __DIR__ . '/includes/request-input.php';
require_once __DIR__ . '/includes/services.php';
require_once __DIR__ . '/includes/remote-catalog.php';
require_once __DIR__ . '/includes/detection.php';
require_once __DIR__ . '/includes/posters.php';
require_once __DIR__ . '/includes/scanner.php';
require_once __DIR__ . '/includes/weekly-check.php';
require_once __DIR__ . '/includes/browser-scan.php';
require_once __DIR__ . '/includes/cookie-library.php';
require_once __DIR__ . '/includes/dashboard.php';
require_once __DIR__ . '/includes/onboarding.php';
require_once __DIR__ . '/includes/privacy-policy.php';

require_once __DIR__ . '/includes/banner-test.php';
require_once __DIR__ . '/includes/anonymous-classifier.php';
require_once __DIR__ . '/includes/public-api.php';
require_once __DIR__ . '/includes/integrations.php';

final class Plugin {
    private static $instance;
    private $page_hook = '';

    public static function instance() {
        if (!self::$instance) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        
        BannerTest::boot();
        Scanner::boot();
        WeeklyCheck::boot();
        RemoteCatalog::boot();
        Posters::boot();
        BrowserScan::boot();
        Integrations::boot();
        Dashboard::boot();
        Onboarding::boot();
        PrivacyPolicy::boot();
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__,array(Scanner::class,'deactivate'));
        register_deactivation_hook(__FILE__,array(WeeklyCheck::class,'deactivate'));
        register_deactivation_hook(__FILE__,array(RemoteCatalog::class,'deactivate'));
        register_deactivation_hook(__FILE__,array(Posters::class,'deactivate'));
        add_action('plugins_loaded', array($this, 'maybe_upgrade'));
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('admin_post_pmcb_save', array($this, 'save_settings'));
        add_action('admin_post_pmcb_export_logs', array($this, 'export_logs'));
        add_action('admin_post_pmcb_reconsent', array($this, 'reconsent'));
        add_action('rest_api_init', array($this, 'rest_routes'));
        add_action('wp_head', array($this, 'bootstrap_config'), -9999);
        add_action('wp_enqueue_scripts', array($this, 'public_assets'), 1);
        add_action('wp_footer', array($this, 'render_root'), 99);
        add_filter('script_loader_tag', array($this, 'filter_script_tag'), 10, 3);
        add_filter('wp_inline_script_attributes', array($this, 'filter_inline_script_attributes'), 10, 2);
        add_filter('all_plugins', static function ($plugins) {
            $file = plugin_basename(__FILE__);
            if (isset($plugins[$file])) {
                $plugins[$file]['Description'] = I18n::admin('plugin_description', I18n::current_language());
            }
            return $plugins;
        });
        add_shortcode('pm_cookie_preferences', array($this, 'preferences_shortcode'));
        add_filter('the_content', array($this, 'demo_managed_content'));
        add_action('template_redirect', array(Detection::class,'start'), -9999);
    }

    public static function defaults() {
        $language = I18n::normalize(get_locale());
        return array(
            'schema_version' => 1,
            'revision' => 1,
            'enabled' => true,
            'language' => $language,
            'follow_page_language' => false,
            'policy_version' => '2026-09-09.1',
            'consent_days' => 365,
            'request_retention_days' => 730,
            'show_branding' => false,
            'remote_classification_enabled' => RemoteCatalog::defaultEnabled(),
            'logging' => true,
            'privacy_url' => '/privacy-policy/',
            'controller_name' => '',
            'privacy_contact' => '',
            'content' => I18n::content($language),
            'category_content' => array(),
            'services' => array(),
            'launcher' => array('style' => 'icon', 'hidden' => false, 'layer' => 999997),
            'overlay' => array('enabled' => true, 'strength' => 38),
            'consent_mode' => array('mode' => 'basic', 'ads_data_redaction' => false, 'url_passthrough' => false, 'microsoft' => true),
            'appearance' => array(
                'layout' => 'bar', 'preset' => 'neutral', 'background' => '#ffffff',
                'text' => '#07070c', 'muted' => '#52606d', 'primary' => '#79459B',
                'primary_text' => '#ffffff', 'secondary' => '#efe6f9', 'secondary_text' => '#07070c',
                'border' => '#d7dee7', 'focus' => '#f59e0b', 'radius' => 16,
                'width' => 1180, 'padding' => 24, 'font_size' => 16, 'font' => 'system',
                'shadow' => 'medium', 'logo_url' => '', 'logo_alt' => '', 'logo_width' => 96,
                'reopen_position' => 'left', 'launcher_icon' => 'cookie', 'launcher_icon_url' => '',
                'launcher_size' => 48, 'launcher_offset_x' => 16, 'launcher_offset_y' => 16,
                'launcher_offset_x_mobile' => 16, 'launcher_offset_y_mobile' => 16,
            ),
        );
    }

    public static function default_services() {
        return array();
    }

    // Services that run in the visitor browser: saved and registered services plus
    // built-in embeds the site output has actually shown.
    public static function runtime_services($settings = null) {
        $settings = $settings ?? self::instance()->settings();
        $services = apply_filters('pmcb_services', $settings['services']);
        $ids = array_column($services, 'id');
        $seen = Detection::seen();
        foreach (Integrations::services() as $tracker) {
            if (in_array($tracker['id'], array_column($services, 'id'), true)) continue;
            $covered = false;
            if ($tracker['sample'] !== '') foreach ($services as $service) if (is_array($service) && RemoteCatalog::script_matches($tracker['sample'], $service)) { $covered = true; break; }
            if (!$covered) $services[] = $tracker;
        }
        foreach (Detection::catalog() as $embed) {
            if (empty($seen[$embed['id']]) || in_array($embed['id'], $ids, true)) continue;
            // A saved or classified service that already covers this provider wins.
            $covered = false;
            foreach ($services as $service) if (is_array($service) && RemoteCatalog::script_matches($embed['sample'], $service)) { $covered = true; break; }
            if (!$covered) $services[] = $embed;
        }
        return $services;
    }

    // Interface strings that never change what is disclosed (embed notices and the
    // Consent Mode check); adding them must not ask every visitor to choose again.
    public static function versioned_translations($translations) {
        return array_filter($translations, static function ($key) { return strpos($key, 'embed_') !== 0 && strpos($key, 'cm_') !== 0; }, ARRAY_FILTER_USE_KEY);
    }

    public static function consent_mode($settings = null) {
        $settings = $settings ?? self::instance()->settings();
        $c = is_array($settings['consent_mode'] ?? null) ? $settings['consent_mode'] : array();
        return array(
            'mode' => in_array($c['mode'] ?? '', array('basic', 'advanced', 'off'), true) ? $c['mode'] : 'basic',
            'ads_data_redaction' => !empty($c['ads_data_redaction']),
            'url_passthrough' => !empty($c['url_passthrough']),
            // Microsoft UET and Clarity only receive signals; on unless the owner switched it off.
            'microsoft' => !array_key_exists('microsoft', $c) || !empty($c['microsoft']),
        );
    }

    /** Ask-again periods offered in Settings (days): 6, 12 and 13 months. */
    const CONSENT_PERIODS = array(180 => 6, 365 => 12, 395 => 13);

    public static function consent_days($value) {
        return is_numeric($value) ? max(1, min(730, (int) $value)) : 365;
    }

    /** Next manual consent version: today's date with a counter, e.g. 2026-10-31.2. */
    public static function next_policy_version($current, $today = null) {
        $today = $today ?? gmdate('Y-m-d');
        if (is_string($current) && preg_match('/^(\d{4}-\d{2}-\d{2})\.(\d{1,4})$/D', $current, $m) && $m[1] === $today) return $today . '.' . ((int) $m[2] + 1);
        return $today . '.1';
    }

    const GOOGLE_TAG_SAMPLES = array('https://www.googletagmanager.com/gtag/js','https://www.googletagmanager.com/gtm.js','https://www.google-analytics.com/analytics.js','https://www.googleadservices.com/pagead/conversion.js','https://googleads.g.doubleclick.net/pagead/viewthroughconversion/');

    public static function google_tag($service) {
        if (!is_array($service)) return false;
        foreach (self::GOOGLE_TAG_SAMPLES as $url) if (RemoteCatalog::script_matches($url, $service)) return true;
        return false;
    }

    // Advanced Consent Mode: Google tags load before consent and receive denied
    // signals instead of being held. Other providers are never affected.
    public static function loads_before_consent($service) {
        return self::consent_mode()['mode'] === 'advanced' && self::google_tag($service);
    }

    public static function consent_version() {
        static $cache = null;
        if ($cache === null) $cache = self::instance()->public_config()['policyVersion'];
        return $cache;
    }

    public function settings() {
        $saved = get_option(OPTION, array());
        $settings = $this->merge(self::defaults(), is_array($saved) ? $saved : array());
        if (self::branding_locked()) $settings['show_branding'] = true;
        return $settings;
    }

    public static function branding_locked() {
        return DISTRIBUTION_CHANNEL === 'store' && !defined('PMCookieBanner\\Pro\\VERSION');
    }

    private static function public_translations($s, $language = null) {
        $language=$language===null?$s['language']:$language;
        $translations=I18n::catalog($language);
        foreach(array('necessary','preferences','analytics','marketing') as $category){
            $custom=$s['category_content'][$language][$category]??array();
            if(!empty($custom['label']))$translations[$category]=$custom['label'];
            if(!empty($custom['description']))$translations[$category.'_description']=$custom['description'];
        }
        return $translations;
    }

    // Short hash for the server-readable pmcb_state cookie. It deliberately leaves
    // out the service list: services registered at init are not known yet when
    // tracking plugins read consent during plugins_loaded. A changed service list
    // still invalidates the browser choice, which then removes the cookie.
    /** Stacking order of the floating preferences button; the consent banner itself always stays on top. */
    public static function launcher_layer($value) {
        return is_numeric($value) ? max(1, min(999999, (int) $value)) : 999997;
    }
    /** Page dimming behind the banner: on/off and strength in percent (0–80). */
    public static function overlay($value) {
        $value = is_array($value) ? $value : array();
        return array('enabled' => !array_key_exists('enabled', $value) || !empty($value['enabled']), 'strength' => is_numeric($value['strength'] ?? null) ? max(0, min(80, (int) $value['strength'])) : 38);
    }

    public static function state_version($s = null) {
        $s = $s ?? self::instance()->settings();
        return Integrations::version_hash($s['policy_version'].'|'.wp_json_encode(array(I18n::content($s['language'],$s['content']),self::versioned_translations(self::public_translations($s)))));
    }

    /**
     * Language of the visitor-facing texts (banner, preferences, noscript note, shortcode) on the page
     * being rendered. By default the language chosen in Banner and content. With "Follow the page
     * language" on, the language of the viewed page is used when the plugin has texts for it: PMS
     * Translations first, otherwise the WordPress locale of the request, which multilingual plugins set.
     * Developers can return any supported code from the pmcb_visitor_language filter. The result is
     * printed into the page for its URL (never read from a cookie), so page caches cannot mix languages.
     */
    public static function visitor_language($s = null) {
        $s = $s ?? self::instance()->settings();
        $configured = I18n::normalize($s['language']);
        $language = $configured;
        if (!empty($s['follow_page_language'])) {
            $page = '';
            if (class_exists('PMS\\Translations\\Pages') && is_callable(array('PMS\\Translations\\Pages', 'language'))) {
                try { $page = (string) \PMS\Translations\Pages::language(); } catch (\Throwable $e) { $page = ''; }
            }
            if ($page === '' && function_exists('determine_locale')) $page = (string) determine_locale();
            $language = self::supported_language($page) ?? $configured;
        }
        return self::supported_language(apply_filters('pmcb_visitor_language', $language, $s)) ?? $configured;
    }

    /** True when visitor texts may differ from the configured language (setting on or a pmcb_visitor_language filter). */
    public static function follows_page_language($s = null) {
        $s = $s ?? self::instance()->settings();
        return !empty($s['follow_page_language']) || (function_exists('has_filter') && has_filter('pmcb_visitor_language'));
    }

    /** A supported language code (en, pl, sv, de, fr, es or one added with pmcb_languages), or null. */
    public static function supported_language($code) {
        if (!is_string($code) || $code === '' || strlen($code) > 35) return null;
        $normalized = I18n::normalize($code);
        $base = explode('-', strtolower(str_replace('_', '-', $code)))[0];
        return isset(I18n::languages()[$normalized]) && ($normalized === $base || $normalized === strtolower(str_replace('_', '-', $code))) ? $normalized : null;
    }

    /** The privacy policy link in the visitor language: the PMS Translations translation of a local page, then the pmcb_visitor_privacy_url filter. */
    private static function visitor_privacy_url($s, $language) {
        $url = (string) $s['privacy_url'];
        if ($language !== I18n::normalize($s['language']) && $url !== '' && class_exists('PMS\\Translations\\Pages') && is_callable(array('PMS\\Translations\\Pages', 'translatedUrl')) && function_exists('url_to_postid')) {
            try {
                $id = url_to_postid(strpos($url, '/') === 0 && strpos($url, '//') !== 0 ? home_url($url) : $url);
                $translated = $id ? \PMS\Translations\Pages::translatedUrl((int) $id, $language) : null;
                if (is_string($translated) && $translated !== '') $url = $translated;
            } catch (\Throwable $e) {}
        }
        $filtered = apply_filters('pmcb_visitor_privacy_url', $url, $language, $s);
        return is_string($filtered) ? $filtered : $url;
    }

    /** Banner texts for the visitor language: custom texts for the configured language, built-in texts (or the pmcb_visitor_content filter) for the others. */
    private static function visitor_content($s, $language) {
        if ($language === I18n::normalize($s['language'])) return I18n::content($s['language'], $s['content']);
        $content = I18n::content($language);
        $filtered = apply_filters('pmcb_visitor_content', $content, $language, $s);
        if (is_array($filtered)) foreach ($content as $key => $value) if (isset($filtered[$key]) && is_string($filtered[$key]) && trim($filtered[$key]) !== '') $content[$key] = $filtered[$key];
        return $content;
    }

    public function public_config($language = null) {
        $s = $this->settings();
        $language = $language === null ? I18n::normalize($s['language']) : (self::supported_language($language) ?? I18n::normalize($s['language']));
        $services = Services::presentation(Services::enrich(self::runtime_services($s),false));
        $pro = (bool) apply_filters('pmcb_pro_active', false);
        $translations=self::public_translations($s);
        // The consent version always uses the configured language, so a visitor who switches the page language keeps the choice.
        $policyVersion = $s['policy_version'].'-'.substr(hash('sha256', wp_json_encode(array(I18n::content($s['language'],$s['content']),self::versioned_translations($translations),$services))),0,12);
        if ($language !== I18n::normalize($s['language'])) $translations = self::public_translations($s, $language);
        // Translating scanner-classified descriptions does not change what visitors agree to, so it is not part of the version.
        $services = Services::localize($services, $language);
        $config = array(
            'version'=>VERSION, 'enabled'=>(bool)$s['enabled'],
            'policyVersion'=>$policyVersion,
            'consentDays'=>self::consent_days($s['consent_days']), 'language'=>$language,
            'content'=>self::visitor_content($s, $language), 'translations'=>$translations,
            'privacyUrl'=>self::visitor_privacy_url($s, $language), 'showAttribution'=>!empty($s['show_branding']),
            'attributionLogo'=>!empty($s['show_branding'])?plugins_url('assets/PMS_Logo.png',__FILE__):'',
            'preferenceLogo'=>!empty($s['show_branding'])?plugins_url('assets/PMS_Logo.png',__FILE__):'',
            'preferenceLogoAlt'=>'PM Scripts',
            'services'=>$services, 'appearance'=>self::defaults()['appearance'],
            'serverConsent'=>Integrations::active(),
            'stateVersion'=>self::state_version($s),
            'consentMode'=>array('mode'=>self::consent_mode($s)['mode'],'adsDataRedaction'=>self::consent_mode($s)['ads_data_redaction'],'urlPassthrough'=>self::consent_mode($s)['url_passthrough'],'microsoft'=>self::consent_mode($s)['microsoft']),
            'launcher'=>array('style'=>in_array($s['launcher']['style']??'',array('icon','icon_text','text'),true)?$s['launcher']['style']:'icon','hidden'=>!empty($s['launcher']['hidden']),'layer'=>self::launcher_layer($s['launcher']['layer']??null)),
            'overlay'=>self::overlay($s['overlay']??null),
            'pro'=>$pro, 'restUrl'=>rest_url('pmcb/v1/decision'), 'privacyRestUrl'=>rest_url('pmcb/v1/privacy-request')
        );
        return apply_filters('pmcb_public_config', $config, $s);
    }

    private function merge($defaults, $saved) {
        foreach ($saved as $key => $value) {
            if (array_key_exists($key, $defaults)) {
                $defaults[$key] = is_array($value) && is_array($defaults[$key]) && !in_array($key,array('services','category_content'),true)
                    ? $this->merge($defaults[$key], $value) : $value;
            }
        }
        return $defaults;
    }

    public function activate() {
        global $wpdb;
        
        Onboarding::initialize((bool)get_option(OPTION));
        if (!get_option(OPTION)) { add_option(OPTION, self::defaults(), '', false); }
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}pmcb_decisions (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            decision_id varchar(64) NOT NULL,
            decided_at datetime NOT NULL,
            action varchar(32) NOT NULL,
            categories text NOT NULL,
            policy_version varchar(64) NOT NULL,
            language varchar(12) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY decision_id (decision_id),
            KEY decided_at (decided_at),
            KEY action (action)
        ) $charset;");
        dbDelta("CREATE TABLE {$wpdb->prefix}pmcb_privacy_requests (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            request_id varchar(64) NOT NULL,
            requested_at datetime NOT NULL,
            request_type varchar(32) NOT NULL,
            source varchar(24) NOT NULL,
            status varchar(32) NOT NULL,
            policy_version varchar(64) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY request_id (request_id),
            KEY requested_at (requested_at)
        ) $charset;");
        update_option('pmcb_db_version', DB_VERSION, false);
        Scanner::schedule();
    }

    public function maybe_upgrade() {
        if(!get_option('pmcb_scan_initialized')){Scanner::schedule();update_option('pmcb_scan_initialized',true,false);}
        if(!get_option('pmcb_initial_full_scan_v1')){Scanner::schedule();update_option('pmcb_initial_full_scan_v1',true,false);}
        if (get_option('pmcb_db_version') !== DB_VERSION) { $this->activate(); }
        if(!get_option('pmcb_catalog_v1')) {

            update_option('pmcb_catalog_v1',true,false);
        }
        if(!get_option('pmcb_cookie_descriptions_v2')){
            $s=$this->settings();$s['services']=Services::enrich($s['services']);$s['revision']++;
            update_option(OPTION,$s);update_option('pmcb_cookie_descriptions_v2',true,false);
        }
        if(!get_option('pmcb_site_compliance_v1')){
            $s=$this->settings();$changed=false;
            if(in_array((string)($s['privacy_url']??''),array('','/polityka-prywatnosci/','http://pmscripts.com/polityka-prywatnosci/'),true)){
                $s['privacy_url']='/privacy-policy/';$changed=true;
            }
            if(!empty($s['services'])&&is_array($s['services'])){
                foreach($s['services'] as &$service){
                    if(!is_array($service)||($service['id']??'')!=='woocommerce-attribution')continue;
                    foreach(array('domains','script_rules') as $key){
                        if(empty($service[$key])||!is_array($service[$key]))continue;
                        $clean=array_values(array_filter($service[$key],function($value)use($key){
                            $candidate=$key==='script_rules'&&is_array($value)?($value['domain']??''):$value;
                            if(!is_scalar($candidate))return false;
                            return !preg_match('/(^|\.)localhost(?::\d+)?$/i',trim((string)$candidate));
                        }));
                        if($clean!==$service[$key]){$service[$key]=$clean;$changed=true;}
                    }
                }
                unset($service);
            }
            if($changed){$s['revision']=(int)($s['revision']??0)+1;update_option(OPTION,$s);}
            update_option('pmcb_site_compliance_v1',true,false);
        }
        if(!get_option('pmcb_private_classification_queue_v1')){
            $s=$this->settings();$pending=array();$kept=array();
            foreach((array)$s['services'] as $service){
                if(($service['status']??'')!=='scan-unclassified'){$kept[]=$service;continue;}
                foreach((array)($service['cookies']??array()) as $name)if(is_string($name)&&preg_match('/^[A-Za-z0-9_.-]{1,128}$/D',$name))$pending[]=$name;
            }
            if(count($kept)!==count($s['services'])){$s['services']=$kept;$s['revision']=(int)($s['revision']??0)+1;update_option(OPTION,$s);}
            if($pending)update_option(RemoteCatalog::PENDING,array('state'=>'retry','cookies'=>array_values(array_unique($pending)),'scripts'=>array(),'updated'=>time()),false);
            update_option('pmcb_private_classification_queue_v1',true,false);
        }
        RemoteCatalog::migrateDefault();
    }

    public function admin_menu() {
        $this->page_hook = add_submenu_page(PMS_ADMIN_MENU_SLUG, 'PMS Cookie Banner', 'PMS Cookie Banner', 'manage_options', 'pm-cookie-banner', array($this, 'admin_page'));
    }

    public function admin_assets($hook) {
        if ($hook !== $this->page_hook) { return; }
        $language=$this->settings()['language'];$ui=array();
        foreach(array('website_logo','page_preview','unsaved_changes','draft_restored','saving','save_unconfirmed','save_invalid_response','saved_revision','desktop_view','mobile_view','choose_logo_modal','use_logo','contrast_warning','color_hex_invalid','classification_complete','classification_disabled','classification_local_updated','classification_now','classification_auto_continue','classification_count_short','save_catalog_first','scan_preparing','scan_start_failed','scan_opened','scan_other_tab') as $key)$ui[$key]=I18n::admin($key,$language);
        wp_enqueue_style('pmcb-admin', plugins_url('assets/admin.css', __FILE__), array(), VERSION);
        wp_enqueue_script('pmcb-admin', plugins_url('assets/admin.js', __FILE__), apply_filters('pmcb_admin_script_dependencies',array()), VERSION, true);
        wp_add_inline_script('pmcb-admin','window.pmcbAdminPreview='.wp_json_encode(array(
            'config'=>$this->public_config(),'css'=>plugins_url('assets/public.css',__FILE__).'?ver='.VERSION,
            'brandingLogo'=>plugins_url('assets/PMS_Logo.png',__FILE__),
            'brandingLocked'=>self::branding_locked(),
            'catalogs'=>array_combine(array_keys(I18n::languages()),array_map(array(I18n::class,'catalog'),array_keys(I18n::languages()))),
            'js'=>plugins_url('assets/public.js',__FILE__).'?ver='.VERSION,
            'extensions'=>apply_filters('pmcb_preview_assets',array('styles'=>array(),'scripts'=>array())),
            'classificationNonce'=>wp_create_nonce('pmcb_classification_status'),'ui'=>$ui
        ),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';','before');
    }

    public function admin_page() {
        if (!current_user_can('manage_options')) { return; }
        $s = $this->settings();
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : (Onboarding::pending()?'setup':'overview');
        $tabs = array();
        foreach(array('overview','setup','banner','services','appearance','logs','privacy','settings') as $id)$tabs[$id]=esc_html(I18n::admin($id,$s['language']));
        $pro = (bool) apply_filters('pmcb_pro_active', false);
        if(!$pro)$tabs['upgrade']=esc_html(I18n::admin('upgrade',$s['language']));
        if (!isset($tabs[$tab])) { $tab = 'overview'; }
        ?>
        <div class="wrap pmcb-admin">
          <h1 class="pmcb-admin__page-title screen-reader-text">PMS Cookie Banner</h1>
          <header class="pmcb-admin__hero"><div><span class="pmcb-admin__mark"><img src="<?php echo esc_url(plugins_url('assets/PMS_Logo.png',__FILE__)); ?>" alt="PMScripts"></span><div><h2>PMS Cookie Banner</h2><p><?php echo esc_html(esc_html(I18n::admin('tagline',$s['language']))); ?></p></div></div><span class="pmcb-chip <?php echo $s['enabled'] ? 'is-good' : ''; ?>"><?php echo esc_html(esc_html(I18n::admin($s['enabled']?'enabled':'disabled',$s['language']))); ?></span></header>
          <div class="pmcb-admin__notices">
            <?php if (isset($_GET['saved'])): ?><div class="pmcb-alert pmcb-alert--success"><p><?php echo esc_html(sprintf(esc_html(I18n::admin('saved',$s['language'])),$s['revision'])); ?></p></div><?php endif; ?>
            <?php if (isset($_GET['reconsent'])): ?><div class="pmcb-alert pmcb-alert--success"><p><?php echo esc_html(sprintf(I18n::admin('reconsent_done',$s['language']),(string)$s['policy_version'])); ?></p></div><?php endif; ?>
            <?php if (isset($_GET['conflict'])): ?><div class="pmcb-alert pmcb-alert--error"><p><?php echo esc_html(esc_html(I18n::admin('conflict',$s['language']))); ?></p></div><?php endif; ?>
            <?php Onboarding::notice($tab); RemoteCatalog::notice(); BrowserScan::notice(); do_action('pmcb_admin_notices'); ?>
          </div>
          <?php BannerTest::button(); if(!$pro)Onboarding::upsell(); ?>
          <div class="pmcb-admin__layout">
            <nav class="pmcb-tabs" aria-label="<?php echo esc_attr(esc_html(I18n::admin('admin_sections',$s['language']))); ?>">
              <?php foreach ($tabs as $id=>$label): ?><a class="<?php echo $id===$tab?'is-active':''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=pm-cookie-banner&tab='.$id)); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?>
            </nav>
            <main class="pmcb-panel">
              <?php $this->render_tab($tab, $s, $pro); ?>
            </main>
          </div>
        </div>
        <?php
    }

    private function field($name, $label, $value, $type='text', $help='') {
        echo '<label class="pmcb-field"><span>'.esc_html($label).'</span>';
        if ($type === 'textarea') echo '<textarea name="'.esc_attr($name).'" rows="4">'.esc_textarea($value).'</textarea>';
        else echo '<input type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        if ($help) echo '<small>'.esc_html($help).'</small>';
        echo '</label>';
    }

    private function form_start($s, $section) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="pmcb-form" data-pmcb-form>';
        wp_nonce_field('pmcb_save_'.$section);
        echo '<input type="hidden" name="action" value="pmcb_save"><input type="hidden" name="section" value="'.esc_attr($section).'"><input type="hidden" name="revision" value="'.esc_attr($s['revision']).'">';
    }

    private function form_end() { $language=$this->settings()['language']; echo '<input type="hidden" name="pmcb_complete_form" value="1"><div class="pmcb-savebar"><span data-pmcb-dirty>'.esc_html(esc_html(I18n::admin('no_changes',$language))).'</span><button class="button button-primary button-hero">'.esc_html(esc_html(I18n::admin('save_changes',$language))).'</button></div></form>'; }

    private function render_tab($tab, $s, $pro) {
        $t = static function($key) use ($s) { return esc_html(esc_html(I18n::admin($key,$s['language']))); };
        if($tab==='upgrade'){Onboarding::upgrade();return;}
        if($tab==='setup'){Onboarding::render();return;}
        if ($tab === 'overview') {
            global $wpdb;
            $count = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmcb_decisions");
            $controller_ready = trim((string)($s['controller_name']??'')) !== ''
                && is_email((string)($s['privacy_contact']??''))
                && trim((string)($s['privacy_url']??'')) !== '';
            echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('overview')).'</h2><p>'.esc_html($t('overview_intro')).'</p></div></div><div class="pmcb-metrics">';
            echo '<article><strong>'.count($s['services']).'</strong><span>'.esc_html($t('configured_services')).'</span></article><article><strong>'.absint($count).'</strong><span>'.esc_html($t('recorded_decisions')).'</span></article><article><strong>'.esc_html($t($pro?'active':'free')).'</strong><span>'.esc_html($t('product_mode')).'</span></article></div>';
            echo '<section class="pmcb-card"><h3>'.esc_html($t('readiness')).'</h3><ul class="pmcb-checklist"><li class="'.($s['enabled']?'is-done':'').'">'.esc_html($t('banner_preference_enabled')).'</li><li class="is-done">'.esc_html($t('optional_blocked')).'</li><li class="is-done">'.esc_html($t('gpc_available')).'</li><li class="'.($controller_ready?'is-done':'').'">'.esc_html($t('controller_configured')).'</li></ul><div class="pmcb-actions"><a class="button button-primary" href="'.esc_url(home_url('/?pmcb_reset=1')).'" target="_blank">'.esc_html($t('check_banner')).'</a><a class="button" href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=banner')).'">'.esc_html($t('edit_content')).'</a></div></section>';
            return;
        }
        if ($tab === 'banner') {
            echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('banner')).'</h2><p>'.esc_html($t('banner_saved_intro')).'</p></div></div>';
            $this->form_start($s,'banner');
            echo '<section class="pmcb-card"><label class="pmcb-toggle"><input type="checkbox" name="enabled" value="1" '.checked($s['enabled'],true,false).'><span></span> '.esc_html($t('enable_banner')).'</label><div class="pmcb-grid">';
            $this->field('title',esc_html(I18n::admin('title',$s['language'])),$s['content']['title']);
            echo '<label class="pmcb-field pmcb-language-field" for="pmcb-language"><span>'.esc_html($t('interface_banner_language')).'</span><select id="pmcb-language" name="language" aria-describedby="pmcb-language-help">';
            foreach(I18n::languages() as $code=>$label) echo '<option value="'.esc_attr($code).'" '.selected($s['language'],$code,false).'>'.esc_html(in_array($code,array('en','pl','fr','de','es','sv'),true)?I18n::admin('language_'.$code,$s['language']):$label).'</option>';
            echo '</select><small id="pmcb-language-help">'.esc_html($t('language_help')).'</small></label>';
            echo '<div class="pmcb-follow-language"><label class="pmcb-toggle"><input type="checkbox" name="follow_page_language" value="1" aria-describedby="pmcb-follow-language-help" '.checked(!empty($s['follow_page_language']),true,false).'><span></span> '.esc_html($t('follow_page_language')).'</label><small id="pmcb-follow-language-help">'.esc_html($t('follow_page_language_help')).'</small></div>';
            $this->field('message',esc_html(I18n::admin('description',$s['language'])),$s['content']['message'],'textarea'); $this->field('privacy_url',esc_html(I18n::admin('privacy_url',$s['language'])),$s['privacy_url'],'text');
            $this->field('reject',esc_html(I18n::admin('reject_label',$s['language'])),$s['content']['reject']); $this->field('customize',esc_html(I18n::admin('customize_label',$s['language'])),$s['content']['customize']); $this->field('accept',esc_html(I18n::admin('accept_label',$s['language'])),$s['content']['accept']); $this->field('save',esc_html(I18n::admin('save_label',$s['language'])),$s['content']['save']);
            echo '</div>';
            {
                echo '<label class="pmcb-toggle"><input type="checkbox" name="show_branding" value="1" '.checked(!empty($s['show_branding']),true,false).(self::branding_locked()?' disabled':'').'><span></span> '.esc_html(I18n::admin('show_branding_label',$s['language'])).'</label><p>'.esc_html(I18n::admin(self::branding_locked()?'branding_store_required':'branding_default_help',$s['language'])).'</p>';
            }
            echo '</section>';
            echo '<section class="pmcb-card"><h3>'.esc_html($t('launcher_section')).'</h3><p>'.esc_html($t('launcher_intro')).'</p><div class="pmcb-grid"><label class="pmcb-field"><span>'.esc_html($t('launcher_style')).'</span><select name="launcher_style">';
            foreach(array('icon'=>'launcher_icon_only','icon_text'=>'launcher_icon_text','text'=>'launcher_text_only') as $value=>$key) echo '<option value="'.esc_attr($value).'" '.selected($s['launcher']['style']??'icon',$value,false).'>'.esc_html($t($key)).'</option>';
            echo '</select></label><label class="pmcb-field"><span>'.esc_html($t('launcher_layer')).'</span><input type="number" name="launcher_layer" min="1" max="999999" step="1" value="'.esc_attr((string)self::launcher_layer($s['launcher']['layer']??null)).'"><small>'.esc_html($t('launcher_layer_help')).'</small></label></div><label class="pmcb-toggle"><input type="checkbox" name="launcher_hidden" value="1" '.checked(!empty($s['launcher']['hidden']),true,false).'><span></span> '.esc_html($t('launcher_hidden')).'</label><p>'.esc_html($t('launcher_hidden_help')).'</p></section>';
            $overlay=self::overlay($s['overlay']??null);
            echo '<section class="pmcb-card"><h3>'.esc_html($t('overlay_section')).'</h3><p>'.esc_html($t('overlay_intro')).'</p><label class="pmcb-toggle"><input type="checkbox" name="overlay_enabled" value="1" '.checked($overlay['enabled'],true,false).'><span></span> '.esc_html($t('overlay_enabled')).'</label><div class="pmcb-grid"><label class="pmcb-field"><span>'.esc_html($t('overlay_strength')).'</span><input type="number" name="overlay_strength" min="0" max="80" step="1" value="'.esc_attr((string)$overlay['strength']).'"><small>'.esc_html($t('overlay_strength_help')).'</small></label></div></section>';
            $this->render_preview($s,$pro); $this->form_end(); return;
        }
        if ($tab === 'services') {
            echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('services')).'</h2><p>'.esc_html($t('services_intro')).'</p></div></div>';
            $this->form_start($s,'services');
            echo '<section class="pmcb-card"><h3>'.esc_html($t('category_names')).'</h3><p>'.esc_html($t('category_intro')).'</p><div class="pmcb-grid">';
            $catalog=I18n::catalog($s['language']);
            foreach(array('necessary','preferences','analytics','marketing') as $category){
                $custom=$s['category_content'][$s['language']][$category]??array();
                echo '<div class="pmcb-category-editor"><h4>'.esc_html($catalog[$category]).'</h4>';
                echo '<label class="pmcb-field"><span>'.esc_html($t('public_category_name')).'</span><input name="category_content['.esc_attr($category).'][label]" value="'.esc_attr($custom['label']??$catalog[$category]).'" required></label>';
                echo '<label class="pmcb-field"><span>'.esc_html($t('public_description')).'</span><textarea rows="3" name="category_content['.esc_attr($category).'][description]" required>'.esc_textarea($custom['description']??$catalog[$category.'_description']).'</textarea></label></div>';
            }
            echo '</div><p class="description">'.esc_html(sprintf(esc_html(I18n::admin('category_note',$s['language'])),I18n::admin('language_'.$s['language'],$s['language']))).'</p></section>';
            Services::render(self::runtime_services($s)); $this->form_end(); return;
            echo '<div class="pmcb-page-title"><div><h2>Categories and services</h2><p>Services run only when their category and user privacy choices allow them.</p></div></div><div class="pmcb-category-grid">';
            foreach (array('necessary'=>'Necessary','preferences'=>'Preferences','analytics'=>'Analytics','marketing'=>'Marketing') as $id=>$name) echo '<article class="pmcb-card"><span class="pmcb-dot"></span><h3>'.esc_html(I18n::catalog($s['language'])[$id]).'</h3><p>'.esc_html($id==='necessary'?I18n::catalog($s['language'])['always_active']:I18n::admin('category_disabled_default',$s['language'])).'</p></article>';
            echo '</div><section class="pmcb-card"><table class="widefat striped"><thead><tr><th>Service</th><th>Category</th><th>Provider</th><th>Sale/sharing</th><th>Status</th></tr></thead><tbody>';
            foreach($s['services'] as $service) echo '<tr><td><strong>'.esc_html($service['name']).'</strong><br><code>'.esc_html($service['id']).'</code></td><td>'.esc_html($service['category']).'</td><td>'.esc_html($service['provider']).'</td><td>'.esc_html($service['sale_or_sharing']).'</td><td><span class="pmcb-chip is-good">Managed</span></td></tr>';
            echo '</tbody></table><p class="description">V1 manages explicitly registered handles, inert scripts and managed iframes. Unrecognized code must be registered through the API.</p></section>'; return;
        }
        if ($tab === 'appearance') { $this->render_appearance($s,$pro); return; }
        if ($tab === 'logs') { $this->render_logs(); return; }
        if ($tab === 'privacy') {
            echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('privacy')).'</h2><p>'.esc_html($t('privacy_intro')).'</p></div></div>';
            $this->form_start($s,'privacy'); echo '<section class="pmcb-card"><div class="pmcb-grid">';
            $this->field('controller_name',esc_html(I18n::admin('data_controller',$s['language'])),$s['controller_name']); $this->field('privacy_contact',esc_html(I18n::admin('privacy_contact',$s['language'])),$s['privacy_contact'],'email'); $this->field('request_retention_days',esc_html(I18n::admin('request_retention',$s['language'])),$s['request_retention_days'],'number',esc_html(I18n::admin('request_retention_help',$s['language']))); $this->field('policy_version',esc_html(I18n::admin('policy_version',$s['language'])),$s['policy_version']);
            echo '</div><div class="pmcb-callout"><strong>Global Privacy Control</strong><p>'.esc_html($t('gpc_explanation')).'</p></div></section>'; $this->form_end(); PrivacyPolicy::render(); return;
        }
        echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('settings')).'</h2><p>'.esc_html($t('settings_intro')).'</p></div></div>';
        $this->form_start($s,'settings'); echo '<section class="pmcb-card"><div class="pmcb-grid pmcb-settings-grid">'; $days=self::consent_days($s['consent_days']);
        echo '<label class="pmcb-field"><span>'.esc_html($t('consent_duration')).'</span><select name="consent_days">';
        if(!isset(self::CONSENT_PERIODS[$days]))echo '<option value="'.esc_attr((string)$days).'" selected>'.esc_html(sprintf(I18n::admin('consent_days_custom',$s['language']),$days)).'</option>';
        foreach(self::CONSENT_PERIODS as $value=>$months)echo '<option value="'.esc_attr((string)$value).'" '.selected($days,$value,false).'>'.esc_html(sprintf(I18n::admin($months===12?'consent_months_recommended':'consent_months',$s['language']),$months)).'</option>';
        echo '</select></label>'; echo '<label class="pmcb-toggle"><input type="checkbox" name="logging" value="1" '.checked($s['logging'],true,false).'><span></span> '.esc_html($t('log_decisions')).'</label></div><p class="description">'.esc_html($t('consent_duration_help')).'</p><p>'.esc_html($t('public_api_label')).': <code>window.PMCookieBanner</code>. '.esc_html($t('shortcode_label')).': <code>[pm_cookie_preferences]</code>.</p></section>';
        echo '<section class="pmcb-card"><h3>'.esc_html(I18n::admin('optional_classification',Plugin::instance()->settings()['language'])).'</h3><p>'.esc_html(I18n::admin(RemoteCatalog::defaultEnabled()?'classification_defaults':'classification_defaults_optin',Plugin::instance()->settings()['language'])).'</p><p>'.esc_html(I18n::admin('classification_disclosure',Plugin::instance()->settings()['language'])).'</p><p><a href="https://pmscripts.com/privacy-policy/" target="_blank" rel="noopener noreferrer">'.esc_html(I18n::admin('service_privacy',Plugin::instance()->settings()['language'])).'</a> · <a href="https://pmscripts.com/terms-and-payments/" target="_blank" rel="noopener noreferrer">'.esc_html(I18n::admin('service_terms',Plugin::instance()->settings()['language'])).'</a>.</p><label class="pmcb-toggle"><input type="checkbox" name="remote_classification_enabled" value="1" '.checked(!empty($s['remote_classification_enabled']),true,false).'><span></span> '.esc_html(I18n::admin('classification_enable',Plugin::instance()->settings()['language'])).'</label></section>';
        $cm=self::consent_mode($s);
        echo '<section class="pmcb-card" data-pmcb-consent-mode><h3>'.esc_html($t('cm_title')).'</h3><p>'.esc_html($t('cm_intro')).'</p><div class="pmcb-grid"><label class="pmcb-field"><span>'.esc_html($t('cm_mode')).'</span><select name="consent_mode">';
        foreach(array('basic'=>'cm_basic','advanced'=>'cm_advanced','off'=>'cm_off') as $value=>$key) echo '<option value="'.esc_attr($value).'" '.selected($cm['mode'],$value,false).'>'.esc_html($t($key)).'</option>';
        echo '</select></label></div><p class="description">'.esc_html($t('cm_modes_help')).'</p>';
        echo '<label class="pmcb-toggle"><input type="checkbox" name="ads_data_redaction" value="1" '.checked($cm['ads_data_redaction'],true,false).'><span></span> '.esc_html($t('cm_redaction')).'</label>';
        echo '<label class="pmcb-toggle"><input type="checkbox" name="url_passthrough" value="1" '.checked($cm['url_passthrough'],true,false).'><span></span> '.esc_html($t('cm_passthrough')).'</label><p class="description">'.esc_html($t('cm_options_help')).'</p>';
        echo '<h4>'.esc_html($t('cm_ms_title')).'</h4><label class="pmcb-toggle"><input type="checkbox" name="microsoft_signals" value="1" '.checked($cm['microsoft'],true,false).'><span></span> '.esc_html($t('cm_ms_enable')).'</label><p class="description">'.esc_html($t('cm_ms_help')).'</p>';
        echo '<h4>'.esc_html($t('cm_steps_title')).'</h4><ol>';foreach(array('cm_step1','cm_step2','cm_step3','cm_step4') as $key)echo '<li>'.esc_html($t($key)).'</li>';echo '</ol>';
        echo '<p><a class="button" href="'.esc_url(add_query_arg('pmcb_cm_check','1',home_url('/'))).'" target="_blank" rel="noopener">'.esc_html($t('cm_check')).'</a></p><p class="description">'.esc_html($t('cm_check_help')).'</p></section>';
        echo '<section class="pmcb-card" data-pmcb-measurement><h3>'.esc_html($t('ms_admin_title')).'</h3><p>'.esc_html($t('ms_admin_intro')).'</p><p><a class="button" href="'.esc_url(add_query_arg('pmcb_measure_check','1',home_url('/'))).'" target="_blank" rel="noopener">'.esc_html($t('ms_check')).'</a></p><p class="description">'.esc_html($t('ms_check_help')).'</p></section>';
        if(Integrations::active())echo '<section class="pmcb-card" data-pmcb-integrations><h3>'.esc_html($t('integrations_title')).'</h3><p>'.esc_html(sprintf(I18n::admin('integrations_active',$s['language']),implode(', ',Integrations::names()))).'</p><p class="description">'.esc_html($t('integrations_note')).'</p>'.(Integrations::pixelyoursiteAjaxOff()?'<p class="pmcb-alert pmcb-alert--warning">'.esc_html($t('integrations_pys_ajax')).'</p>':'').'</section>';
        $this->form_end();
        $this->render_reconsent($s);
    }

    /** Separate form (outside the settings form): a new consent version asks every visitor again. */
    private function render_reconsent($s) {
        $language=$s['language'];
        echo '<section class="pmcb-card" data-pmcb-reconsent><h3>'.esc_html(I18n::admin('reconsent_title',$language)).'</h3><p>'.esc_html(I18n::admin('reconsent_intro',$language)).'</p><p class="description">'.esc_html(sprintf(I18n::admin('reconsent_current',$language),(string)$s['policy_version'])).'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="pmcb-actions" onsubmit="return window.confirm('.esc_attr(wp_json_encode(I18n::admin('reconsent_confirm',$language))).');">';
        wp_nonce_field('pmcb_reconsent');
        echo '<input type="hidden" name="action" value="pmcb_reconsent"><input type="hidden" name="revision" value="'.esc_attr((string)$s['revision']).'"><button class="button">'.esc_html(I18n::admin('reconsent_button',$language)).'</button></form></section>';
    }

    public function reconsent() {
        $language=$this->settings()['language'];
        if (!current_user_can('manage_options')) wp_die(esc_html(I18n::admin('error_permission',$language)),'',array('response'=>403));
        check_admin_referer('pmcb_reconsent');
        $previous=get_option(OPTION);
        $s=$this->settings();
        if (!isset($_POST['revision']) || !is_string($_POST['revision']) || absint($_POST['revision'])!==(int)$s['revision']) { wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab=settings&conflict=1')); exit; }
        $s['policy_version']=self::next_policy_version($s['policy_version']);
        $s['revision']=(int)$s['revision']+1;
        if (!is_array($previous) || !update_option(OPTION,$s)) wp_die(esc_html(I18n::admin('save_unconfirmed',$language)),'',array('response'=>409));
        RemoteCatalog::settingsChanged($previous,$s);
        wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab=settings&reconsent=1')); exit;
    }

    private function render_preview($s,$pro) {
        $language=$s['language'];
        echo '<section class="pmcb-card"><div class="pmcb-preview-head"><div><h3>'.esc_html(esc_html(I18n::admin('banner_preview',$language))).'</h3><p>'.esc_html(esc_html(I18n::admin('preview_intro',$language))).'</p></div><button type="button" class="button" data-pmcb-preview-mode>'.esc_html(esc_html(I18n::admin('mobile_view',$language))).'</button></div><iframe title="'.esc_attr(esc_html(I18n::admin('banner_preview',$language))).'" data-pmcb-preview-frame sandbox="allow-scripts" style="width:100%;height:620px;border:1px solid #d9e0e8;border-radius:12px;display:block"></iframe></section>';
    }

    private function render_appearance($s,$pro) {
        $t=static function($key)use($s){return esc_html(esc_html(I18n::admin($key,$s['language'])));};
        echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('appearance')).'</h2><p>'.esc_html($t($pro?'appearance_pro_intro':'appearance_free_intro')).'</p></div><span class="pmcb-chip '.($pro?'is-pro':'').'">'.esc_html($t($pro?'pro_active':'free_mode')).'</span></div>';
        if (!$pro) { echo '<section class="pmcb-card"><h3>'.esc_html($t('neutral_free_layout')).'</h3><p>'.esc_html($t('free_layout_intro')).'</p></section>'; $this->render_preview($s,false); return; }
        $this->form_start($s,'appearance');
        do_action('pmcb_render_appearance_editor',$s);
        $this->render_preview($s,true); $this->form_end();
    }

    private function render_logs() {
        global $wpdb;
        $language=$this->settings()['language'];
        $t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmcb_decisions");
        $pages=max(1,(int)ceil($total/100));$page=min($pages,max(1,absint($_GET['log_page']??1)));
        $rows=$wpdb->get_results($wpdb->prepare("SELECT decision_id,decided_at,action,categories,policy_version,language FROM {$wpdb->prefix}pmcb_decisions ORDER BY decided_at DESC,id DESC LIMIT 100 OFFSET %d",($page-1)*100),ARRAY_A);
        echo '<div class="pmcb-page-title"><div><h2>'.esc_html($t('logs')).'</h2><p>'.esc_html($t('log_intro')).'</p></div><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=pmcb_export_logs'),'pmcb_export_logs')).'">'.esc_html($t('export_csv')).'</a></div><section class="pmcb-card"><p>'.esc_html(sprintf(esc_html(I18n::admin('total_entries',$language)),absint($total),absint($page),absint($pages))).'</p>';
        $months=array('01'=>'january','02'=>'february','03'=>'march','04'=>'april','05'=>'may','06'=>'june','07'=>'july','08'=>'august','09'=>'september','10'=>'october','11'=>'november','12'=>'december');
        $groups=array();foreach($rows as $row)$groups[substr($row['decided_at'],0,7)][substr($row['decided_at'],0,10)][]=$row;
        if(!$rows)echo '<p>'.esc_html($t('no_decisions')).'</p>';
        foreach($groups as $month=>$days){
            $count=array_sum(array_map('count',$days));
            echo '<details class="pmcb-disclosure pmcb-log-month"><summary>'.esc_html(esc_html(I18n::admin($months[substr($month,5,2)]??'january',$language)).' '.substr($month,0,4)).'<span class="pmcb-disclosure-count">'.esc_html(I18n::adminEntries(absint($count),$language,true)).'</span></summary><div class="pmcb-disclosure-body">';
            foreach($days as $day=>$entries){
                echo '<details class="pmcb-disclosure pmcb-log-day"><summary>'.esc_html(substr($day,8,2).'.'.substr($day,5,2).'.'.substr($day,0,4)).'<span class="pmcb-disclosure-count">'.esc_html(I18n::adminEntries(count($entries),$language)).'</span></summary><div class="pmcb-log-table"><table class="widefat striped"><thead><tr><th>'.esc_html($t('utc_time')).'</th><th>'.esc_html($t('action')).'</th><th>'.esc_html($t('categories')).'</th><th>'.esc_html($t('version')).'</th><th>ID</th></tr></thead><tbody>';
                foreach($entries as $r)echo '<tr><td>'.esc_html(substr($r['decided_at'],11)).'</td><td>'.esc_html($r['action']).'</td><td><code>'.esc_html($r['categories']).'</code></td><td>'.esc_html($r['policy_version']).'</td><td><code>'.esc_html(substr($r['decision_id'],0,12)).'…</code></td></tr>';
                echo '</tbody></table></div></details>';
            }
            echo '</div></details>';
        }
        if($pages>1){echo '<nav class="pmcb-actions" aria-label="'.esc_attr(esc_html(I18n::admin('logs',$language))).'">';foreach(array($page-1=>'newer_entries',$page+1=>'older_entries') as $target=>$key)if($target>=1&&$target<=$pages)echo '<a class="button" href="'.esc_url(add_query_arg(array('page'=>'pm-cookie-banner','tab'=>'logs','log_page'=>$target),admin_url('admin.php'))).'">'.esc_html($t($key)).'</a>';echo '</nav>';}
        echo '</section>';
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) { wp_die(esc_html(I18n::admin('error_permission',$this->settings()['language'])),'',array('response'=>403)); }
        $language=$this->settings()['language'];
        $section=isset($_POST['section'])&&is_string($_POST['section'])?sanitize_key(wp_unslash($_POST['section'])):'';
        check_admin_referer('pmcb_save_'.$section);
        foreach (array('revision','enabled','show_branding','language','privacy_url','title','message','reject','customize','accept','save','controller_name','privacy_contact','request_retention_days','policy_version','consent_days','logging','remote_classification_enabled','pmcb_complete_form','launcher_style','launcher_hidden','overlay_enabled','overlay_strength','consent_mode','ads_data_redaction','url_passthrough','follow_page_language','microsoft_signals') as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field]) && !is_int($_POST[$field])) {
                wp_die(esc_html(I18n::admin('invalid_settings_value',Plugin::instance()->settings()['language'])), '', array('response'=>400));
            }
        }
        $ajax=isset($_POST['pmcb_ajax']);
        if(!in_array($section,array('banner','privacy','settings','appearance','services'),true))wp_die(esc_html(I18n::admin('error_section',$language)),'',array('response'=>400));
        $s=$this->settings(); $revision=isset($_POST['revision'])?absint($_POST['revision']):0;
        if ($revision !== (int)$s['revision']) {
            if($ajax)wp_send_json_error(array('message'=>esc_html(I18n::admin('conflict',$language))),409);
            wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab='.$section.'&conflict=1')); exit;
        }
        $previous=get_option(OPTION);
        if ($section==='services') {
            if(sanitize_text_field(wp_unslash($_POST['pmcb_complete_form']??''))!=='1'){
                if($ajax)wp_send_json_error(array('message'=>esc_html(I18n::admin('error_form_limit',$language))),400);
                wp_die(esc_html(I18n::admin('error_form_incomplete',$language)),'',array('response'=>400));
            }
            $services=Services::sanitize(wp_unslash($_POST['services']??array()));
            if(is_wp_error($services)){if($ajax)wp_send_json_error(array('message'=>$services->get_error_message()),400);wp_die(esc_html($services->get_error_message()));}

            $hidden=array();foreach($s['services'] as $old)if(!Services::listed($old))$hidden[$old['id']]=$old;
            foreach($services as $service){
                $old=null;foreach($s['services'] as $candidate)if(($candidate['id']??'')===$service['id']){$old=$candidate;break;}

                foreach(array('script_rules','handles','catalog_version') as $key)if(is_array($old)&&isset($old[$key]))$service[$key]=$old[$key];
                $hidden[$service['id']]=$service;
            }
            $s['services']=array_values($hidden);
            $categoryInput=wp_unslash($_POST['category_content']??array());
            foreach(array('necessary','preferences','analytics','marketing') as $category){
                $row=is_array($categoryInput[$category]??null)?$categoryInput[$category]:array();
                $s['category_content'][$s['language']][$category]=array(
                    'label'=>sanitize_text_field($row['label']??''),
                    'description'=>sanitize_textarea_field($row['description']??''),
                );
            }
        } elseif ($section==='banner') {
            $s['enabled']=isset($_POST['enabled']);
            $s['show_branding']=self::branding_locked() || (isset($_POST['show_branding']) && $_POST['show_branding']==='1');
            $oldLanguage=$s['language'];
            $s['language']=I18n::normalize(sanitize_text_field(wp_unslash($_POST['language']??'en')));
            $s['follow_page_language']=isset($_POST['follow_page_language'])&&$_POST['follow_page_language']==='1';
            $s['privacy_url']=esc_url_raw(wp_unslash($_POST['privacy_url']??''));
            foreach(array('title','message','reject','customize','accept','save') as $k) $s['content'][$k]=sanitize_textarea_field(wp_unslash($_POST[$k]??''));
            $launcherStyle=sanitize_key(wp_unslash($_POST['launcher_style']??'icon'));
            $launcherLayer=sanitize_text_field(wp_unslash($_POST['launcher_layer']??''));
            $s['launcher']=array('style'=>in_array($launcherStyle,array('icon','icon_text','text'),true)?$launcherStyle:'icon','hidden'=>isset($_POST['launcher_hidden'])&&$_POST['launcher_hidden']==='1','layer'=>preg_match('/^\d{1,6}$/D',$launcherLayer)?self::launcher_layer($launcherLayer):self::launcher_layer($s['launcher']['layer']??null));
            $overlayStrength=sanitize_text_field(wp_unslash($_POST['overlay_strength']??''));
            $s['overlay']=self::overlay(array('enabled'=>isset($_POST['overlay_enabled'])&&$_POST['overlay_enabled']==='1','strength'=>preg_match('/^\d{1,2}$/D',$overlayStrength)?$overlayStrength:(self::overlay($s['overlay']??null)['strength'])));
            $oldCatalog=I18n::catalog($oldLanguage);
            $newCatalog=I18n::catalog($s['language']);
            foreach($s['content'] as $k=>$value) if(isset($oldCatalog[$k]) && $value===$oldCatalog[$k]) $s['content'][$k]=$newCatalog[$k];
        } elseif ($section==='privacy') {
            $s['controller_name']=sanitize_text_field(wp_unslash($_POST['controller_name']??'')); $s['privacy_contact']=sanitize_email(wp_unslash($_POST['privacy_contact']??''));
            $s['request_retention_days']=max(730,min(3650,absint($_POST['request_retention_days']??730))); $s['policy_version']=sanitize_text_field(wp_unslash($_POST['policy_version']??''));
        } elseif ($section==='settings') {
            $s['consent_days']=self::consent_days(absint($_POST['consent_days']??365)); $s['logging']=isset($_POST['logging']);
            $s['remote_classification_enabled']=isset($_POST['remote_classification_enabled'])&&$_POST['remote_classification_enabled']==='1';
            $mode=sanitize_key(wp_unslash($_POST['consent_mode']??'basic'));
            $s['consent_mode']=array('mode'=>in_array($mode,array('basic','advanced','off'),true)?$mode:'basic','ads_data_redaction'=>isset($_POST['ads_data_redaction'])&&$_POST['ads_data_redaction']==='1','url_passthrough'=>isset($_POST['url_passthrough'])&&$_POST['url_passthrough']==='1','microsoft'=>isset($_POST['microsoft_signals'])&&$_POST['microsoft_signals']==='1');
        } elseif ($section==='appearance' && apply_filters('pmcb_pro_active',false)) {
            $appearanceInput=RequestInput::appearance($_POST);
            $s['appearance']=is_wp_error($appearanceInput)?$appearanceInput:apply_filters('pmcb_sanitize_appearance',$s['appearance'],$appearanceInput);
            if(is_wp_error($s['appearance'])) {
                if($ajax)wp_send_json_error(array('message'=>$s['appearance']->get_error_message()),400);
                wp_die(esc_html($s['appearance']->get_error_message()),'',array('response'=>400));
            }
        } elseif ($section==='appearance') {
            if($ajax)wp_send_json_error(array('message'=>esc_html(I18n::admin('error_pro_inactive',$language))),403);
            wp_die(esc_html(I18n::admin('error_pro_inactive',$language)),'',array('response'=>403));
        }
        $s['revision']=(int)$s['revision']+1;
        global $wpdb;
        $updated=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",maybe_serialize($s),OPTION,maybe_serialize($previous)));
        if($updated!==1){
            if($ajax)wp_send_json_error(array('message'=>esc_html(I18n::admin('error_save_conflict',$language))),409);
            wp_die(esc_html(I18n::admin('save_unconfirmed',$language)),'',array('response'=>409));
        }
        wp_cache_delete(OPTION,'options');
        wp_cache_delete('alloptions','options');
        RemoteCatalog::settingsChanged($previous,$s);
        if($ajax)wp_send_json_success(array('revision'=>$s['revision'],'config'=>$this->public_config()));
        wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab='.$section.'&saved=1')); exit;
    }

    public function public_assets() {
        if (is_admin() || !$this->settings()['enabled']) return;
        wp_enqueue_style('pmcb-public',plugins_url('assets/public.css',__FILE__),array(),VERSION);
        wp_enqueue_script('pmcb-public',plugins_url('assets/public.js',__FILE__),apply_filters('pmcb_public_script_dependencies',array()),VERSION,true);
    }

    public static function bootstrap_script($cm,$config) {
        // The banner configuration comes first so nothing below can stop it. The
        // Google part runs in its own scope without the literal
        // "window.dataLayer=window.dataLayer||[]": tag plugins such as PixelYourSite
        // rename that statement in inline scripts, which broke the rest of it.
        // Printed first in <head> so the denied default precedes any Google tag; the
        // index lets the Consent Mode check verify that order on the live page.
        $google=$cm['mode']==='off'?'':'(function(w){try{var d=w.dataLayer=w.dataLayer||[];if(typeof w.gtag!=="function")w.gtag=function(){d.push(arguments)};w.pmcbConsentDefaultIndex=d.length;w.gtag("consent","default",{analytics_storage:"denied",ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500});'.($cm['ads_data_redaction']?'w.gtag("set","ads_data_redaction",true);':'').($cm['url_passthrough']?'w.gtag("set","url_passthrough",true);':'').'w.pmcbGoogleConsentDefault=true;}catch(e){}})(window);';
        // Microsoft UET Consent Mode: ad_storage stays denied until the visitor's choice
        // is known (public.js sends the update, also for a stored choice on return visits).
        $microsoft=empty($cm['microsoft'])?'':'(function(w){try{w.uetq=w.uetq||[];w.uetq.push("consent","default",{ad_storage:"denied"});w.pmcbUetDefault=true;}catch(e){}})(window);';
        // Measurement check only (?pmcb_measure_check=1 from the admin): remember script errors from the start
        // of the page so the report can show a tracker that failed (for example "Cookies is not defined").
        $measure='(function(w){try{if(/[?&]pmcb_measure_check=1(?:&|$)/.test(w.location.search)){var e=w.pmcbMeasureErrors=[];w.addEventListener("error",function(x){if(e.length<20)e.push({m:String(x.message||"").slice(0,200),f:String(x.filename||"").slice(0,200)});},true);}}catch(_){}})(window);';
        return 'window.pmcbConfig='.$config.';'.$measure.$google.$microsoft;
    }

    public function bootstrap_config() {
        if (is_admin() || !$this->settings()['enabled']) return;

        $s=$this->settings(); $language=self::visitor_language($s); $url=rest_url('pmcb/v1/context');
        // Only a page in another language gets ?lang=, so single-language sites keep the same markup and cache keys.
        if ($language!==I18n::normalize($s['language'])) $url=add_query_arg('lang',$language,$url);
        $config=wp_json_encode(array('configUrl'=>$url,'configError'=>I18n::catalog($language)['config_error']), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        wp_print_inline_script_tag(self::bootstrap_script(self::consent_mode(),$config),array('id'=>'pmcb-bootstrap'));
    }

    public function render_root() { if (!is_admin() && $this->settings()['enabled']) echo '<div id="pmcb-root"></div><noscript><div class="pmcb-noscript">'.esc_html(I18n::admin('noscript_message',self::visitor_language())).'</div></noscript>'; }

    /** Service that holds a managed script handle until consent, or '' when the handle loads right away. */
    private function held_service($handle) {
        $managed=apply_filters('pmcb_managed_script_handles',array());
        if (!isset($managed[$handle])) return '';
        $service = is_array($managed[$handle]) ? ($managed[$handle]['service'] ?? '') : $managed[$handle];
        foreach (self::runtime_services() as $candidate) if (is_array($candidate) && ($candidate['id'] ?? '') === $service && self::loads_before_consent($candidate)) return '';
        return (string) $service;
    }

    public function filter_script_tag($tag,$handle,$src) {
        $service = $this->held_service($handle);
        if ($service === '') return $tag;

        $processor = new \WP_HTML_Tag_Processor($tag);
        while ($processor->next_tag('SCRIPT')) {
            if ($processor->get_attribute('data-pmcb-service') !== null) continue;
            $type = $processor->get_attribute('type');
            if ($type) $processor->set_attribute('data-pmcb-type', $type);
            $url = $processor->get_attribute('src');
            if ($url) { $processor->set_attribute('data-pmcb-src', $url); $processor->remove_attribute('src'); }
            $processor->set_attribute('type', 'text/plain');
            $processor->set_attribute('data-pmcb-service', sanitize_key($service));
            $processor->set_attribute('data-pmcb-category', 'unknown');
        }
        return $processor->get_updated_html();
    }

    /**
     * Data and inline code that WordPress prints next to a held script (localized "-extra" data, "-before"
     * and "-after" code) wait with it. Otherwise other plugins can find, for example, the order-attribution
     * settings object without its functions before consent and fail.
     */
    public function filter_inline_script_attributes($attributes, $javascript = '') {
        if (!is_array($attributes) || !preg_match('/^(.+)-js-(?:extra|before|after)$/', (string) ($attributes['id'] ?? ''), $m)) return $attributes;
        if (isset($attributes['data-pmcb-service'])) return $attributes;
        $service = $this->held_service($m[1]);
        if ($service === '') return $attributes;
        if (!empty($attributes['type'])) $attributes['data-pmcb-type'] = $attributes['type'];
        $attributes['type'] = 'text/plain';
        $attributes['data-pmcb-service'] = sanitize_key($service);
        $attributes['data-pmcb-category'] = 'unknown';
        return $attributes;
    }

    public function preferences_shortcode($atts=array()) {
        $catalog=I18n::catalog(self::visitor_language());
        return '<span class="pmcb-preferences-shortcode"><button type="button" class="pmcb-open-preferences" data-pmcb-open-preferences>'.esc_html($catalog['open_settings']??'Privacy settings').'</button></span>';
    }

    public function demo_managed_content($content) { return $content; }

    public function rest_routes() {
        Runtime::routes();
        register_rest_route('pmcb/v1','/decision',array('methods'=>'POST','callback'=>array($this,'log_decision'),'permission_callback'=>'__return_true'));
        register_rest_route('pmcb/v1','/privacy-request',array('methods'=>'POST','callback'=>array($this,'log_privacy_request'),'permission_callback'=>'__return_true'));
        register_rest_route('pmcb/v1','/health',array('methods'=>'GET','callback'=>function(){return array('ok'=>true,'version'=>VERSION);},'permission_callback'=>'__return_true'));
    }

    public function log_decision($request) {
        return Runtime::decision($request);
    }

    public function log_privacy_request($request) {
        return Runtime::privacy($request);
    }

    public function export_logs() {
        if (!current_user_can('manage_options')) wp_die(esc_html(I18n::admin('error_permission',$this->settings()['language'])),403); check_admin_referer('pmcb_export_logs'); global $wpdb;
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=pmcb-decisions.csv');
        $out=fopen('php://output','w'); fputcsv($out,array('decision_id','decided_at','action','categories','policy_version','language'));
        foreach($wpdb->get_results("SELECT decision_id,decided_at,action,categories,policy_version,language FROM {$wpdb->prefix}pmcb_decisions ORDER BY id DESC",ARRAY_A) as $row) { foreach($row as &$value) if (preg_match('/^[=+\-@]/',(string)$value)) $value="'".$value; fputcsv($out,$row); }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the CSV response stream.
        fclose($out); exit;
    }
}

Plugin::instance();

function get_verified_settings() { return Plugin::instance()->settings(); }
function consent_version() { return Plugin::consent_version(); }
function register_service($service) {
    if(is_array($service)&&!empty($service['id']))$service['origin']='registered';
    add_filter('pmcb_services', function ($services) use ($service) {
        if (is_array($service) && !empty($service['id'])) $services[] = $service;
        return Services::unique($services);
    });
}
