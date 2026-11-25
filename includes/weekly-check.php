<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

/**
 * Weekly background check (owner, 25.11.2026): once a week the representative-page baseline scan runs again in small
 * WP-Cron batches. When it finishes, cookie names and services are compared with the previous check; anything new is
 * shown on the WordPress Dashboard until an administrator marks it as reviewed. Descriptions that arrived from PMS
 * classification between two checks are counted at the next check. No email is sent.
 */
final class WeeklyCheck {
    const HOOK = 'pmcb_weekly_check';
    const STATE = 'pmcb_weekly_check_v1';
    const MAX_NAMES = 8;

    public static function boot() {
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_action('init', array(__CLASS__, 'schedule'));
        add_action('pmcb_baseline_complete', array(__CLASS__, 'complete'));
        add_action('admin_notices', array(__CLASS__, 'notice'));
        add_action('admin_post_pmcb_weekly_seen', array(__CLASS__, 'seen'));
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::HOOK)) wp_schedule_event(time() + DAY_IN_SECONDS + random_int(0, 6 * HOUR_IN_SECONDS), 'weekly', self::HOOK);
    }

    public static function deactivate() { wp_clear_scheduled_hook(self::HOOK); }

    private static function state() { $s = get_option(self::STATE, array()); return is_array($s) ? $s : array(); }

    /** Current cookie names (inventory) and services (settings), the basis of the comparison. */
    private static function snapshot() {
        $inventory = get_option('pmcb_inventory', array());
        $cookies = is_array($inventory) && is_array($inventory['cookies'] ?? null) ? array_map('strval', array_keys($inventory['cookies'])) : array();
        $services = array();
        foreach ((array) (Plugin::instance()->settings()['services'] ?? array()) as $service) {
            if (is_array($service) && is_string($service['id'] ?? null) && ($service['status'] ?? '') !== 'scan-unclassified') $services[$service['id']] = is_string($service['name'] ?? null) && $service['name'] !== '' ? $service['name'] : $service['id'];
        }
        sort($cookies);
        return array('cookies' => array_values(array_unique($cookies)), 'services' => $services);
    }

    /** Starts the baseline again unless a scan is already queued or running. */
    public static function run() {
        if (get_option(Scanner::INITIAL_STATE) && !get_option(Scanner::INITIAL_DONE)) return;
        if (class_exists(__NAMESPACE__ . '\\BrowserScan') && BrowserScan::hasActiveSession()) return;
        $state = self::state();
        if (empty($state['baseline'])) $state['baseline'] = self::snapshot();
        $state['running'] = time();
        update_option(self::STATE, $state, false);
        Scanner::restartBaseline();
    }

    /** Called when a baseline scan finishes (the first one after installation, or a weekly one). */
    public static function complete($report = array()) {
        $state = self::state();
        $now = self::snapshot();
        if (empty($state['baseline'])) {
            update_option(self::STATE, array('baseline' => $now, 'checked' => time()), false);
            return;
        }
        $newCookies = array_values(array_diff($now['cookies'], (array) ($state['baseline']['cookies'] ?? array())));
        $newServices = array_values(array_diff_key($now['services'], (array) ($state['baseline']['services'] ?? array())));
        $findings = is_array($state['findings'] ?? null) ? $state['findings'] : array('cookies' => array(), 'services' => array());
        $findings['cookies'] = array_values(array_unique(array_merge($findings['cookies'] ?? array(), $newCookies)));
        $findings['services'] = array_values(array_unique(array_merge($findings['services'] ?? array(), $newServices)));
        $state = array('baseline' => $now, 'checked' => time(), 'status' => is_array($report) ? (string) ($report['status'] ?? '') : '', 'findings' => $findings);
        update_option(self::STATE, $state, false);
    }

    private static function findings() {
        $f = self::state()['findings'] ?? array();
        return array('cookies' => array_values(array_filter((array) ($f['cookies'] ?? array()), 'is_string')), 'services' => array_values(array_filter((array) ($f['services'] ?? array()), 'is_string')));
    }

    private static function copy($key) {
        $copy = array(
            'title' => array('PMS Cookie Banner — weekly check', 'PMS Cookie Banner — cotygodniowe sprawdzenie', 'PMS Cookie Banner — contrôle hebdomadaire', 'PMS Cookie Banner — wöchentliche Prüfung', 'PMS Cookie Banner — revisión semanal', 'PMS Cookie Banner — veckokontroll'),
            'intro' => array('New cookies or services were found on your website since the last check:', 'Od ostatniego sprawdzenia na stronie pojawiły się nowe pliki cookie lub usługi:', 'De nouveaux cookies ou services ont été trouvés sur votre site depuis le dernier contrôle :', 'Seit der letzten Prüfung wurden neue Cookies oder Dienste auf Ihrer Website gefunden:', 'Desde la última revisión se han encontrado cookies o servicios nuevos en tu sitio:', 'Nya cookies eller tjänster har hittats på webbplatsen sedan förra kontrollen:'),
            'services' => array('Services', 'Usługi', 'Services', 'Dienste', 'Servicios', 'Tjänster'),
            'cookies' => array('Cookies', 'Pliki cookie', 'Cookies', 'Cookies', 'Cookies', 'Cookies'),
            'more' => array('and %d more', 'i %d więcej', 'et %d de plus', 'und %d weitere', 'y %d más', 'och %d till'),
            'todo' => array('Check the services list, run a full scan for scripts that start after consent, then review your privacy policy.', 'Sprawdź listę usług, uruchom pełny skan skryptów, które startują po zgodzie, a potem przejrzyj politykę prywatności.', 'Vérifiez la liste des services, lancez une analyse complète des scripts qui démarrent après le consentement, puis relisez votre politique de confidentialité.', 'Prüfen Sie die Dienstliste, starten Sie einen vollständigen Scan der Skripte, die nach der Einwilligung laden, und prüfen Sie dann Ihre Datenschutzerklärung.', 'Revisa la lista de servicios, ejecuta un análisis completo de los scripts que se inician tras el consentimiento y después revisa tu política de privacidad.', 'Kontrollera tjänstelistan, kör en fullständig skanning av skript som startar efter samtycke och granska sedan integritetspolicyn.'),
            'open' => array('Open services', 'Otwórz usługi', 'Ouvrir les services', 'Dienste öffnen', 'Abrir servicios', 'Öppna tjänster'),
            'policy' => array('Review policy', 'Przejrzyj politykę', 'Relire la politique', 'Richtlinie prüfen', 'Revisar la política', 'Granska policyn'),
            'seen' => array('Mark as reviewed', 'Oznacz jako przejrzane', 'Marquer comme vu', 'Als geprüft markieren', 'Marcar como revisado', 'Markera som granskat'),
        );
        $index = array('en' => 0, 'pl' => 1, 'fr' => 2, 'de' => 3, 'es' => 4, 'sv' => 5)[I18n::normalize(I18n::current_language())] ?? 0;
        return $copy[$key][$index] ?? $copy[$key][0];
    }

    private static function names(array $names) {
        $shown = array_slice($names, 0, self::MAX_NAMES);
        $text = implode(', ', $shown);
        if (count($names) > count($shown)) $text .= ' ' . sprintf(self::copy('more'), count($names) - count($shown));
        return $text;
    }

    /** Shown on the Dashboard only, until an administrator marks the findings as reviewed. */
    public static function notice() {
        if (!current_user_can('manage_options')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'dashboard') return;
        $f = self::findings();
        if (!$f['cookies'] && !$f['services']) return;
        echo '<div class="notice notice-warning pmcb-weekly-notice"><p><strong>' . esc_html(self::copy('title')) . '</strong></p><p>' . esc_html(self::copy('intro')) . '</p><ul style="list-style:disc;margin-left:20px">';
        if ($f['services']) echo '<li><strong>' . esc_html(self::copy('services')) . ':</strong> ' . esc_html(self::names($f['services'])) . '</li>';
        if ($f['cookies']) echo '<li><strong>' . esc_html(self::copy('cookies')) . ':</strong> ' . esc_html(self::names($f['cookies'])) . '</li>';
        echo '</ul><p>' . esc_html(self::copy('todo')) . '</p><p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=services')) . '">' . esc_html(self::copy('open')) . '</a> <a class="button" href="' . esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=privacy')) . '">' . esc_html(self::copy('policy')) . '</a> ';
        echo '<a class="button-link" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=pmcb_weekly_seen'), 'pmcb_weekly_seen')) . '">' . esc_html(self::copy('seen')) . '</a></p></div>';
    }

    public static function seen() {
        if (!current_user_can('manage_options')) wp_die('', '', array('response' => 403));
        check_admin_referer('pmcb_weekly_seen');
        $state = self::state(); unset($state['findings']); update_option(self::STATE, $state, false);
        wp_safe_redirect(admin_url('index.php')); exit;
    }
}
