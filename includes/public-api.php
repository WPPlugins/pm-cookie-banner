<?php
if (!defined('ABSPATH')) exit;

/**
 * Effective consent version stored with visitor choices.
 *
 * It combines the saved policy version with a hash of the banner text and the
 * disclosed services, so it differs from the "policy_version" setting. Compare a
 * visitor's stored choice with this value, or simply call
 * PMCookieBanner.hasConsent('analytics') in JavaScript, which already does it.
 */
if (!function_exists('pmcb_get_consent_version')) {
    function pmcb_get_consent_version() {
        return \PMCookieBanner\Plugin::consent_version();
    }
}
