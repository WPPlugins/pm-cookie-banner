<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) { exit; }

final class PrivacyPolicy {
    const OPTION = 'pmcb_policy_review_v1';

    private static function text($source, $domain = 'pm-cookie-banner') {
        $language = I18n::normalize(Plugin::instance()->settings()['language']);
        static $copy = null;
        if ($copy === null) {
            $polish = require __DIR__ . '/privacy-copy.php';
            $copy = array('pl' => $polish);
            foreach (require __DIR__ . '/privacy-locales.php' as $code => $values) {
                $copy[$code] = array_combine(array_keys($polish), $values);
            }
        }
        return $copy[$language][$source] ?? $source;
    }

    private static function escaped($source, $domain = 'pm-cookie-banner') {
        return esc_html(self::text($source));
    }

    public static function copy_text() {
        $html = str_replace(array('</h2>', '</h3>', '</p>', '<br>'), array("\n\n", "\n\n", "\n\n", "\n"), self::suggested_text());
        return trim(html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8'));
    }

    public static function boot() {
        add_action('admin_init', array(__CLASS__, 'suggest'));
        add_action('admin_notices', array(__CLASS__, 'notice'));
        add_action('admin_post_pmcb_review_policy', array(__CLASS__, 'save'));
    }

    public static function target() {
        $settings = Plugin::instance()->settings();
        $url = is_string($settings['privacy_url']) ? trim($settings['privacy_url']) : '';
        if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) { $url = home_url($url); }
        $url = esc_url_raw($url, array('https', 'http'));
        $host = wp_parse_url($url, PHP_URL_HOST);
        $local = $host && strtolower($host) === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $id = $local ? url_to_postid($url) : 0;
        $post = $id ? get_post($id) : null;
        return array('url' => $url, 'id' => $id, 'external' => (bool) ($host && !$local),
            'ready' => (bool) ($host && (!$local || ($post && $post->post_status === 'publish' && $post->post_password === '' && trim($post->post_content) !== ''))),
            'content' => $post ? hash('sha256', $post->post_content) : '',
            'modified' => $post ? $post->post_modified_gmt : '',
            'core_id' => (int) get_option('wp_page_for_privacy_policy', 0));
    }

    public static function snapshot() {
        $settings = Plugin::instance()->settings();
        $snapshot = array('format' => 1, 'target' => self::target(), 'services' => array());
        foreach (array('enabled', 'logging', 'consent_days', 'request_retention_days', 'remote_classification_enabled', 'policy_version', 'controller_name', 'privacy_contact') as $key) {
            $snapshot[$key] = $settings[$key];
        }
        $snapshot['microsoft_signals'] = Plugin::consent_mode($settings)['microsoft'];
        $snapshot['pro_installed'] = function_exists(__NAMESPACE__ . '\\Pro\\licensed');
        $services = Services::presentation(Services::enrich(apply_filters('pmcb_services', $settings['services']), false));
        foreach ($services as $service) {
            $row = array();
            foreach (array('id', 'name', 'category', 'provider', 'purpose', 'privacy_url', 'retention', 'sale_or_sharing', 'sensitive_data', 'domains', 'cookies', 'listed', 'visible_cookies', 'cookie_details') as $key) {
                if (isset($service[$key])) { $row[$key] = $service[$key]; }
            }
            $snapshot['services'][] = $row;
        }
        $inventory = get_option('pmcb_inventory', array());
        $snapshot['observed_cookie_names'] = is_array($inventory) && isset($inventory['cookies']) && is_array($inventory['cookies']) ? array_keys($inventory['cookies']) : array();
        return $snapshot;
    }

    private static function canonical($value) {
        if (!is_array($value)) { return $value; }
        if (array_keys($value) === range(0, count($value) - 1)) {
            $value = array_map(array(__CLASS__, 'canonical'), $value);
            usort($value, static function ($a, $b) { return strcmp(wp_json_encode($a), wp_json_encode($b)); });
        } else {
            ksort($value);
            foreach ($value as $key => $item) { $value[$key] = self::canonical($item); }
        }
        return $value;
    }

    public static function fingerprint() {
        return hash('sha256', wp_json_encode(self::canonical(self::snapshot())));
    }

    public static function pending() {
        $review = get_option(self::OPTION, array());
        return !is_array($review) || !isset($review['fingerprint']) || !is_string($review['fingerprint']) || !hash_equals(self::fingerprint(), $review['fingerprint']);
    }

    public static function suggested_text() {
        $s = Plugin::instance()->settings();
        $paragraphs = array(
            self::text('PMS Cookie Banner uses localStorage to remember browser privacy choices, not a plugin consent cookie. Existing pmcb_consent_v1 entries contain a random decision identifier, timestamps, policy version and category choices.', 'pm-cookie-banner'),
            Integrations::active() ? self::text('PixelYourSite or Pixel Cat is active, so the necessary first-party cookie pmcb_state mirrors the category choices and the policy version for the server. It contains no identifier, lets those plugins respect the choice for server-side events and expires with the consent.', 'pm-cookie-banner') : '',
            /* translators: %d: number of days a browser consent choice remains valid. */
            sprintf(self::text('A consent choice is valid for %d days; an expired or outdated choice is ignored. The saved browser entry is not automatically erased when that period ends. pmcb_privacy_v1 stores separate sale/sharing, sensitive-information and Global Privacy Control choices without an automatic expiry, until replaced or browser storage is cleared.', 'pm-cookie-banner'), (int) $s['consent_days']),
            !empty($s['logging'])
                /* translators: %d: days after which decision records may be deleted (at least the consent period). */
                ? sprintf(self::text('Decision logging is enabled. The local WordPress database stores the random decision identifier, action, category choices, time, policy version and language. Decision records are eligible for scheduled deletion after %d days.', 'pm-cookie-banner'), Runtime::decision_retention_days($s))
                : self::text('Decision logging is disabled. No new decision records are stored, but previously stored records remain subject to scheduled retention.', 'pm-cookie-banner'),
            /* translators: %d: configured retention in days, with a 24-calendar-month minimum. */
            sprintf(self::text('Privacy requests are recorded independently of decision logging, with a random request identifier, type, source, time, status and policy version. They are eligible for scheduled deletion after %d days, never earlier than 24 calendar months. Cleanup uses daily WordPress scheduled batches and may run later if scheduling is delayed.', 'pm-cookie-banner'), Runtime::request_retention_days($s)),
            self::text('The plugin does not attach an IP address, user agent, email or account identity to those database records. For abuse protection, it derives a keyed hash from the request IP and user agent; local rate-limit entries expire after 120 seconds. Its request security token is valid for two hours. Hosting access logs and other installed tools have their own processing and retention.', 'pm-cookie-banner'),
            !empty($s['enabled'])
                ? self::text('Visitors can reopen the privacy preferences to change or withdraw optional consent and review their separate privacy restrictions. Global Privacy Control can restrict sale/sharing independently of cookie categories. Google Consent Mode signals do not by themselves guarantee that installed tags send no data before consent.', 'pm-cookie-banner')
                : self::text('The plugin privacy preferences are unavailable while the public interface is disabled. Installed tags and other integrations must be assessed separately; Google Consent Mode signals alone do not guarantee that they send no data before consent.', 'pm-cookie-banner'),
        );
        if (!empty($s['enabled']) && Plugin::consent_mode($s)['microsoft']) { $paragraphs[] = self::text('Microsoft Advertising (UET) and Microsoft Clarity receive the visitor\'s choice as consent signals: advertising storage follows Marketing and analytics storage follows Analytics. The signals alone do not guarantee that installed tags send no data before consent.', 'pm-cookie-banner'); }
        if (empty($s['enabled'])) { $paragraphs[] = self::text('The public consent interface is currently disabled. Previously saved choices and records are not erased by disabling it.', 'pm-cookie-banner'); }
        if (!empty($s['remote_classification_enabled'])) {
            $paragraphs[] = self::text('Automatic cookie descriptions (PMS classification) are on. Scans send cookie names and script addresses to PMScripts.com, operated by Pikus Media AB, with a pseudonymous installation ID and, in Pro, the website address and licence credential. Numbers and codes that could identify a user or session are removed from names and addresses before sending. Cookie values, page content, URL queries and visitor consent records are never sent. The request shows the server IP and technical headers. Unfamiliar names and origins may be processed by OpenAI. This connection is separate from visitor consent. PMScripts privacy policy: https://pmscripts.com/privacy-policy/. OpenAI privacy policy: https://openai.com/policies/privacy-policy/.', 'pm-cookie-banner');
        } else {
            $paragraphs[] = self::text('PMS remote classification is disabled. Local consent choices and records are not sent to that service.', 'pm-cookie-banner');
        }
        $html = '<h2>' . esc_html(self::text('Cookie and privacy choices', 'pm-cookie-banner')) . '</h2>';
        foreach ($paragraphs as $paragraph) { $html .= '<p>' . esc_html($paragraph) . '</p>'; }
        if (!empty($s['controller_name'])) { $html .= '<p>' . esc_html(self::text('Controller:', 'pm-cookie-banner')) . ' ' . esc_html($s['controller_name']) . '</p>'; }
        if (!empty($s['privacy_contact'])) { $html .= '<p>' . esc_html(self::text('Privacy contact:', 'pm-cookie-banner')) . ' ' . esc_html($s['privacy_contact']) . '</p>'; }
        $html .= '<h3>' . esc_html(self::text('Configured service inventory', 'pm-cookie-banner')) . '</h3>';
        foreach (Services::localize(Services::presentation(Services::enrich(apply_filters('pmcb_services', $s['services']), false)), $s['language']) as $service) {
            if (empty($service['listed'])) { continue; }
            $html .= '<p><strong>' . esc_html($service['name'] ?? $service['id'] ?? '') . '</strong>';
            foreach (array('provider', 'category', 'purpose', 'retention') as $key) {
                if (isset($service[$key]) && is_scalar($service[$key]) && (string) $service[$key] !== '') {
                    $value = $service[$key];
                    if ($key === 'category') { $catalog = I18n::catalog(Plugin::instance()->settings()['language']); $value = $catalog[$value] ?? $value; }
                    $html .= '<br>' . esc_html(ucfirst(self::text($key))) . ': ' . esc_html($value);
                }
            }
            $cookies = array_filter($service['visible_cookies'] ?? array(), 'is_string');
            if ($cookies) { $html .= '<br>' . esc_html(self::text('Cookie names:', 'pm-cookie-banner')) . ' ' . esc_html(implode(', ', $cookies)); }
            foreach ($cookies as $name) {
                $detail = $service['cookie_details'][$name] ?? array();
                foreach (array('purpose', 'retention') as $key) {
                    if (isset($detail[$key]) && is_scalar($detail[$key])) { $html .= '<br>' . esc_html($name . ' — ' . ucfirst(self::text($key)) . ': ' . $detail[$key]); }
                }
            }
            if (!empty($service['privacy_url']) && is_string($service['privacy_url'])) { $html .= '<br>' . esc_html(self::text('Provider privacy policy:', 'pm-cookie-banner')) . ' ' . esc_html($service['privacy_url']); }
            $html .= '</p>';
        }
        $html .= '<p>' . esc_html(self::text('This inventory reflects configured and detected services, not a guarantee of complete detection. Other services, cookies, scripts and server-side integrations must also be assessed.', 'pm-cookie-banner')) . '</p>';
        return $html;
    }

    public static function suggest() {
        if (!function_exists('wp_add_privacy_policy_content')) { return; }
        $help = self::text('Suggested plugin-specific text, not a complete privacy policy or legal certification. Check and adapt it before publishing. Add the applicable purposes, legal bases, recipients, international transfers, visitor rights and your other site processing. Verify service purposes and retention against their providers. Add a working preferences link using [pm_cookie_preferences]. Recheck this section after configuration changes. Pro licence checks and independently distributed PMS update channels process site/operator credentials separately; disclose relevant operator processing where applicable.', 'pm-cookie-banner');
        wp_add_privacy_policy_content('PMS Cookie Banner', '<p class="privacy-policy-tutorial">' . esc_html($help) . '</p>' . self::suggested_text());
    }

    public static function notice() {
        if (!current_user_can('manage_options') || !self::pending()) { return; }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || strpos((string) $screen->id, 'pm-cookie-banner') === false) { return; }
        echo '<div class="notice notice-warning pmcb-policy-notice"><p>' . esc_html(self::text('PMS Cookie Banner: review your privacy policy against the current configuration. The plugin does not edit or certify your policy.', 'pm-cookie-banner')) . ' <a href="' . esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=privacy')) . '">' . esc_html(self::text('Review policy', 'pm-cookie-banner')) . '</a>.</p></div>';
    }

    public static function render() {
        $target = self::target();
        echo '<section class="pmcb-card pmcb-policy-review" aria-labelledby="pmcb-policy-title"><h3 id="pmcb-policy-title">' . esc_html(self::text('Privacy policy review')) . '</h3><p data-pmcb-policy-summary>' . esc_html(self::pending() ? self::text('Review required: no administrator confirmation matches the current settings, services and policy page.') : self::text('Reviewed by an administrator for the current configuration. This is not a legal compliance certificate.')) . '</p>';
        echo '<p>' . esc_html(self::text('Copy the text below, check and adapt it, then paste it into your existing privacy policy using your own editor, including Elementor. The text reflects saved settings only; save configuration changes first. The plugin never edits your page or replaces your policy.')) . '</p>';
        echo '<p class="description">' . esc_html(self::text('Suggested plugin-specific text, not a complete privacy policy or legal certification. Check and adapt it before publishing. Add the applicable purposes, legal bases, recipients, international transfers, visitor rights and your other site processing. Verify service purposes and retention against their providers. Add a working preferences link using [pm_cookie_preferences]. Recheck this section after configuration changes. Pro licence checks and independently distributed PMS update channels process site/operator credentials separately; disclose relevant operator processing where applicable.')) . '</p>';
        echo '<label class="pmcb-field pmcb-policy-copy"><span>' . esc_html(self::text('Text to copy into your privacy policy')) . '</span><textarea id="pmcb-policy-copy" readonly rows="14" spellcheck="false">' . esc_textarea(self::copy_text()) . '</textarea></label><div class="pmcb-actions">';
        echo '<button type="button" class="button" data-pmcb-copy-policy data-copied="' . esc_attr(self::text('Text copied. Check and adapt it before publishing.')) . '" data-copy-fallback="' . esc_attr(self::text('Select the text and copy it manually with Ctrl+C or Command+C.')) . '">' . esc_html(self::text('Copy policy text')) . '</button>';
        if ($target['url']) { echo '<a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url($target['url']) . '">' . esc_html(self::text('Open privacy policy page')) . '</a>'; }
        echo '</div><p data-pmcb-copy-status role="status" aria-live="polite"></p>';
        if (!$target['ready']) { echo '<p>' . esc_html(self::text('Set the banner privacy URL to a published privacy page before confirming a review.', 'pm-cookie-banner')) . '</p>'; }
        if ($target['core_id'] !== $target['id']) { echo '<p>' . esc_html(self::text('The banner URL differs from the WordPress-selected privacy page. Review both settings and ensure visitors reach the intended policy.', 'pm-cookie-banner')) . '</p>'; }
        if ($target['external']) { echo '<p>' . esc_html(self::text('The linked policy is external. Its publication and later content changes cannot be checked by this plugin; review it manually.', 'pm-cookie-banner')) . '</p>'; }
        echo '<form method="post" data-pmcb-policy-form data-saving="' . esc_attr(I18n::admin('saving', I18n::current_language())) . '" data-error="' . esc_attr(self::text('The review could not be saved.')) . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pmcb_review_policy');
        echo '<input type="hidden" name="action" value="pmcb_review_policy"><input type="hidden" name="review_hash" value="' . esc_attr(self::fingerprint()) . '"><label class="pmcb-policy-confirm"><input type="checkbox" name="confirmed" value="1" required><span>' . esc_html(self::text('I checked and updated the linked policy to match this configuration and my other site processing.', 'pm-cookie-banner')) . '</span></label><div class="pmcb-actions"><button class="button button-primary"' . disabled(!$target['ready'], true, false) . '>' . esc_html(self::text('Confirm administrator review', 'pm-cookie-banner')) . '</button></div><p class="pmcb-policy-result" data-pmcb-policy-result role="status" aria-live="polite"></p></form></section>';
    }

    private static function save_error($source, $status, $ajax) {
        if ($ajax) { wp_send_json_error(array('message' => self::text($source)), $status); }
        wp_die(esc_html(self::text($source)), '', array('response' => absint($status)));
    }

    public static function save() {
        $ajax = isset($_POST['pmcb_ajax']) && is_string($_POST['pmcb_ajax']) && $_POST['pmcb_ajax'] === '1';
        if (!current_user_can('manage_options')) { self::save_error('Permission denied.', 403, $ajax); }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'pmcb_review_policy')) { self::save_error('Confirm the review using a valid form.', 403, $ajax); }
        $hash = isset($_POST['review_hash']) && is_string($_POST['review_hash']) ? sanitize_text_field(wp_unslash($_POST['review_hash'])) : '';
        $confirmed = isset($_POST['confirmed']) && is_string($_POST['confirmed']) ? sanitize_text_field(wp_unslash($_POST['confirmed'])) : '';
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $hash) || $confirmed !== '1') { self::save_error('Confirm the review using a valid form.', 400, $ajax); }
        if (!hash_equals(self::fingerprint(), $hash) || !self::target()['ready']) { self::save_error('The configuration or policy changed. Reload and review it again.', 409, $ajax); }
        $saved = update_option(self::OPTION, array('fingerprint' => $hash, 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'reviewed_by' => get_current_user_id()), false);
        if (!$saved && self::pending()) { self::save_error('The review could not be saved.', 500, $ajax); }
        if ($ajax) { wp_send_json_success(array('message' => self::text('Reviewed by an administrator for the current configuration. This is not a legal compliance certificate.'))); }
        wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab=privacy'));
        exit;
    }
}
