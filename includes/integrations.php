<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

/**
 * Server-side consent for tracking plugins that send events from WordPress itself
 * (PixelYourSite, Pixel Cat). Visitor choices live in localStorage, which PHP
 * cannot read, so while such a plugin is active the browser mirrors the four
 * category flags into the necessary cookie pmcb_state. It holds no identifier,
 * only a short hash of the consent version so stale choices are ignored.
 */
final class Integrations {
    const COOKIE = 'pmcb_state';
    const ORDER_META = '_pmcb_consent_state';

    // PixelYourSite pixel slug => consent category.
    const PYS_PIXELS = array('facebook'=>'marketing','google_ads'=>'marketing','tiktok'=>'marketing','pinterest'=>'marketing','bing'=>'marketing','reddit'=>'marketing','openai'=>'marketing','awin'=>'marketing','ga'=>'analytics','ga4'=>'analytics','gtm'=>'analytics');
    const PYS_FILTERS = array('pys_disable_facebook_by_gdpr'=>'marketing','pys_disable_google_ads_by_gdpr'=>'marketing','pys_disable_tiktok_by_gdpr'=>'marketing','pys_disable_pinterest_by_gdpr'=>'marketing','pys_disable_bing_by_gdpr'=>'marketing','pys_disable_reddit_by_gdpr'=>'marketing','pys_disable_openai_by_gdpr'=>'marketing','pys_disable_awin_by_gdpr'=>'marketing','pys_disable_analytics_by_gdpr'=>'analytics');
    // Pixel Cat pixel type => consent category; unknown types are treated as marketing.
    const PIXEL_CAT_TYPES = array('GA3'=>'analytics','GA4'=>'analytics');

    private static $state = false;

    private static $registered = false;

    // PixelYourSite reads consent during plugins_loaded, so filters must exist
    // before it. Both plugins load before this one alphabetically; the hook is a
    // fallback for setups that load them later.
    public static function boot() {
        if (self::active()) self::register();
        else add_action('plugins_loaded', array(__CLASS__, 'register'), 0);
    }

    public static function pixelyoursite() { return defined('PYS_VERSION') || defined('PYS_FREE_VERSION'); }
    public static function pixelcat() { return function_exists('fca_pc_maybe_add_pixel'); }
    public static function active() { return self::pixelyoursite() || self::pixelcat(); }
    // PixelYourSite only reads its AJAX filter mode from its saved option.
    public static function pixelyoursiteAjaxOff() {
        return self::pixelyoursite() && function_exists('PixelYourSite\\PYS') && !\PixelYourSite\PYS()->getOption('gdpr_ajax_enabled');
    }

    public static function names() { return array_values(array_filter(array(self::pixelyoursite() ? 'PixelYourSite' : '', self::pixelcat() ? 'Pixel Cat' : ''))); }

    public static function register() {
        if (self::$registered || !self::active()) return;
        self::$registered = true;
        if (self::pixelyoursite()) {
            add_filter('pys_disable_by_gdpr', '__return_false', 99);
            foreach (self::PYS_FILTERS as $filter => $category) add_filter($filter, static function () use ($category) { return !self::allowed($category); }, 99);
            add_filter('pys_check_consent_by_gdpr', array(__CLASS__, 'pysConsent'), 99, 2);
            add_filter('pys_disable_server_event_filter', array(__CLASS__, 'pysServerEvent'), 99, 4);
            // Filter values are fetched over AJAX so cached pages stay visitor-specific.
            add_filter('pys_gdpr_ajax_enabled', '__return_true', 99);
            // PixelYourSite's own Google Consent Mode signals follow the PMS choice
            // instead of its default "granted".
            foreach (array('pys_analytics_storage_mode' => 'analytics', 'pys_ad_storage_mode' => 'marketing', 'pys_ad_user_data_mode' => 'marketing', 'pys_ad_personalization_mode' => 'marketing') as $filter => $category) add_filter($filter, static function () use ($category) { return self::allowed($category); }, 99);
            foreach (array('pys_disable_all_cookie', 'pys_disable_externalID_by_gdpr') as $filter) add_filter($filter, static function () { return !self::allowed('marketing'); }, 99);
        }
        if (self::pixelcat()) add_filter('option_fca_pc', array(__CLASS__, 'pixelCatOptions'), 99);
        if (self::active() && function_exists('WC')) add_action('woocommerce_checkout_order_created', array(__CLASS__, 'rememberOrderConsent'));
    }

    public static function version_hash($value) { return substr(hash('sha256', (string) $value), 0, 16); }

    /** Parse "versionHash|preferences|analytics|marketing|saleOptOut"; null when absent or stale. */
    public static function parse($raw, $version) {
        if (!is_string($raw) || strlen($raw) > 40 || !preg_match('/^([a-f0-9]{16})\|([01])\|([01])\|([01])\|([01])$/D', $raw, $m)) return null;
        if (!hash_equals((string) $version, $m[1])) return null;
        return array('preferences' => $m[2] === '1', 'analytics' => $m[3] === '1', 'marketing' => $m[4] === '1', 'sale_opt_out' => $m[5] === '1');
    }

    public static function state() {
        if (self::$state === false) {
            $raw = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : null;
            self::$state = $raw === null ? null : self::parse($raw, Plugin::state_version());
        }
        return self::$state;
    }

    /** Category check with the same sale/sharing rule as the browser engine. */
    public static function decide($state, $category) {
        if ($category === 'necessary') return true;
        if (!is_array($state) || empty($state[$category])) return false;
        return !($category === 'marketing' && !empty($state['sale_opt_out']));
    }

    public static function allowed($category) { return self::decide(self::state(), $category); }

    public static function pysConsent($consented, $pixel = '') {
        return self::allowed(self::PYS_PIXELS[(string) $pixel] ?? 'marketing');
    }

    // Server events (Meta CAPI, TikTok, Pinterest, GA4 Measurement Protocol). Free
    // PixelYourSite passes only $disable and sends Meta events.
    public static function pysServerEvent($disable, $event = null, $tag = 'facebook', $orderRef = null) {
        if ($disable) return true;
        $category = self::PYS_PIXELS[(string) $tag] ?? 'marketing';
        if (self::state() !== null) return !self::allowed($category);
        // Order events can run without the buyer's browser (e.g. status changes):
        // use the choice recorded at checkout.
        if ($orderRef && function_exists('wc_get_order') && ($order = wc_get_order($orderRef))) {
            return !self::decide(self::parse((string) $order->get_meta(self::ORDER_META), Plugin::state_version()), $category);
        }
        return true;
    }

    public static function rememberOrderConsent($order) {
        $raw = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : '';
        if ($raw !== '' && self::parse($raw, Plugin::state_version()) !== null && is_object($order) && method_exists($order, 'update_meta_data')) {
            $order->update_meta_data(self::ORDER_META, $raw);
            $order->save();
        }
    }

    // Pixel Cat sends its server events through admin-ajax using the stored pixel
    // list; pixels without consent are removed for those requests only. Page
    // output stays cache-safe and is held in the browser by the resource guard.
    public static function pixelCatOptions($options) {
        if (!function_exists('wp_doing_ajax') || !wp_doing_ajax()) return $options;
        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        if (strpos($action, 'fca_pc_') !== 0 || !is_array($options) || empty($options['pixels']) || !is_array($options['pixels'])) return $options;
        return self::filterPixelCat($options, self::state());
    }

    public static function filterPixelCat($options, $state) {
        $options['pixels'] = array_values(array_filter($options['pixels'], static function ($raw) use ($state) {
            $pixel = is_string($raw) ? json_decode(stripslashes($raw), true) : null;
            $type = is_array($pixel) ? (string) ($pixel['type'] ?? '') : '';
            return self::decide($state, self::PIXEL_CAT_TYPES[$type] ?? 'marketing');
        }));
        return $options;
    }

    // Pixel Cat pixel type => tracker service id.
    const PIXEL_CAT_SERVICES = array('Facebook Pixel'=>'meta-pixel','Conversions API'=>'meta-pixel','GA3'=>'google-analytics','GA4'=>'google-analytics','Adwords'=>'google-ads','Pinterest'=>'pinterest-tag','Snapchat'=>'snap-pixel','TikTok'=>'tiktok-pixel','Reddit'=>'reddit-pixel');
    // PixelYourSite pixel slug => tracker service id.
    const PYS_SERVICES = array('facebook'=>'meta-pixel','ga'=>'google-analytics','gtm'=>'google-analytics','google_ads'=>'google-ads','tiktok'=>'tiktok-pixel','pinterest'=>'pinterest-tag','bing'=>'microsoft-uet','reddit'=>'reddit-pixel','openai'=>'openai-pixel');

    /** Tracker service ids the active plugins are configured to load; null when that cannot be read. */
    public static function configuredTrackers() {
        $ids = array(); $known = true;
        if (self::pixelyoursite()) {
            if (function_exists('PixelYourSite\\PYS') && method_exists(\PixelYourSite\PYS(), 'getRegisteredPixels')) {
                foreach ((array) \PixelYourSite\PYS()->getRegisteredPixels() as $slug => $pixel) {
                    if (is_object($pixel) && method_exists($pixel, 'configured') && $pixel->configured() && isset(self::PYS_SERVICES[$slug])) $ids[] = self::PYS_SERVICES[$slug];
                }
            } else $known = false;
        }
        if (self::pixelcat()) {
            $options = get_option('fca_pc', array());
            foreach ((array) ($options['pixels'] ?? array()) as $raw) {
                $pixel = is_string($raw) ? json_decode(stripslashes($raw), true) : null;
                if (is_array($pixel) && empty($pixel['paused'])) $ids[] = self::PIXEL_CAT_SERVICES[(string) ($pixel['type'] ?? '')] ?? 'meta-pixel';
            }
        }
        return $known ? array_values(array_unique($ids)) : null;
    }

    // Tracker SDKs these plugins are configured to inject, so the browser holds
    // them before the first scan. Unused providers are not disclosed.
    public static function services() {
        if (!self::active()) return array();
        $language = I18n::current_language();
        $retention = I18n::admin('embed_retention', $language);
        $make = static function ($id, $name, $provider, $category, $privacy, $domains, $cookies, $sample) use ($language, $retention) {
            return array('id' => $id, 'name' => $name, 'provider' => $provider, 'purpose' => sprintf(I18n::admin('tracker_purpose', $language), $name), 'category' => $category, 'sale_or_sharing' => $category === 'marketing' ? 'yes' : 'no', 'privacy_url' => $privacy, 'retention' => $retention, 'domains' => $domains, 'cookies' => $cookies, 'sample' => $sample, 'status' => 'configured', 'origin' => 'integration');
        };
        $tracking = array(
            $make('meta-pixel', 'Meta Pixel', 'Meta Platforms Ireland Limited', 'marketing', 'https://www.facebook.com/privacy/policy/', array('connect.facebook.net', 'facebook.com'), array('_fbp', '_fbc'), 'https://connect.facebook.net/en_US/fbevents.js'),
            $make('google-analytics', 'Google Analytics', 'Google Ireland Limited', 'analytics', 'https://policies.google.com/privacy', array('googletagmanager.com', 'google-analytics.com'), array('_ga', '_ga_*'), 'https://www.googletagmanager.com/gtag/js'),
            $make('tiktok-pixel', 'TikTok Pixel', 'TikTok Technology Limited', 'marketing', 'https://www.tiktok.com/legal/privacy-policy-eea', array('analytics.tiktok.com'), array('_ttp'), 'https://analytics.tiktok.com/i18n/pixel/events.js'),
            $make('pinterest-tag', 'Pinterest Tag', 'Pinterest Europe Limited', 'marketing', 'https://policy.pinterest.com/privacy-policy', array('s.pinimg.com', 'ct.pinterest.com'), array('_pin_unauth', '_epik'), 'https://s.pinimg.com/ct/core.js'),
            $make('snap-pixel', 'Snap Pixel', 'Snap B.V.', 'marketing', 'https://values.snap.com/privacy/privacy-policy', array('sc-static.net', 'tr.snapchat.com'), array('_scid'), 'https://sc-static.net/scevent.min.js'),
            $make('reddit-pixel', 'Reddit Pixel', 'Reddit, Inc.', 'marketing', 'https://www.reddit.com/policies/privacy-policy', array('redditstatic.com', 'alb.reddit.com'), array('_rdt_uuid'), 'https://www.redditstatic.com/ads/pixel.js'),
            $make('google-ads', 'Google Ads', 'Google Ireland Limited', 'marketing', 'https://policies.google.com/privacy', array('googleadservices.com', 'googleads.g.doubleclick.net'), array('_gcl_au'), 'https://www.googleadservices.com/pagead/conversion.js'),
            $make('microsoft-uet', 'Microsoft Advertising (UET)', 'Microsoft Ireland Operations Limited', 'marketing', 'https://privacy.microsoft.com/privacystatement', array('bat.bing.com'), array('_uetsid', '_uetvid'), 'https://bat.bing.com/bat.js'),
            $make('openai-pixel', 'OpenAI Ads Pixel', 'OpenAI, L.L.C.', 'marketing', 'https://openai.com/policies/privacy-policy/', array('bzrcdn.openai.com', 'bzr.openai.com'), array(), 'https://bzrcdn.openai.com/pixel.js'),
        );
        $configured = self::configuredTrackers();
        if ($configured !== null) $tracking = array_values(array_filter($tracking, static function ($service) use ($configured) { return in_array($service['id'], $configured, true); }));
        if (self::pixelyoursite()) $tracking[] = array('id' => 'pixelyoursite', 'name' => 'PixelYourSite', 'provider' => I18n::admin('this_website', $language), 'purpose' => I18n::admin('pys_cookie_purpose', $language), 'category' => 'marketing', 'sale_or_sharing' => 'no', 'privacy_url' => '', 'retention' => $retention, 'domains' => array(), 'cookies' => array('pys_*', 'last_pys*', 'pysTrafficSource', 'pbid'), 'sample' => '', 'status' => 'configured', 'origin' => 'integration');
        $tracking[] = array('id' => 'pms-consent-state', 'name' => 'PMS Cookie Banner', 'provider' => I18n::admin('this_website', $language), 'purpose' => I18n::admin('state_cookie_purpose', $language), 'category' => 'necessary', 'sale_or_sharing' => 'no', 'privacy_url' => '', 'retention' => I18n::admin('state_cookie_retention', $language), 'domains' => array(), 'cookies' => array(self::COOKIE), 'sample' => '', 'status' => 'configured', 'origin' => 'integration');
        return $tracking;
    }
}
