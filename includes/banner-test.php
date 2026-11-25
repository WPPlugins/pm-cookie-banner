<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) { exit; }

/** Isolated UI rehearsal. Never loads the site's integrations or consent endpoints. */
final class BannerTest {
    public static function boot() {
        add_action('admin_post_pmcb_test_banner', array(self::class, 'render'));
    }
    public static function copy($key) {
        $copy = array(
            'title'=>array('Test your banner','Przetestuj baner','Tester la bannière','Banner testen','Probar el banner','Testa bannern'),
            'intro'=>array('Use the banner to reject, accept, then withdraw consent in preferences. Only saved settings are shown. This isolated UI test does not change visitor choices, save consent logs or run tracking. Test real integrations separately on the public site.', 'Odrzuć zgodę, zaakceptuj ją, a następnie wycofaj w preferencjach. Widzisz zapisane ustawienia. Ten odizolowany test interfejsu nie zmienia wyborów odwiedzających, nie zapisuje zgód i nie uruchamia śledzenia. Rzeczywiste integracje sprawdź osobno na stronie publicznej.', 'Refusez, acceptez, puis retirez le consentement dans les préférences. Seuls les réglages enregistrés sont affichés. Ce test isolé ne modifie pas les choix des visiteurs, ne journalise aucun consentement et ne lance aucun suivi. Testez les intégrations séparément sur le site public.', 'Lehnen Sie ab, akzeptieren Sie und widerrufen Sie dann in den Einstellungen. Nur gespeicherte Einstellungen werden angezeigt. Dieser isolierte Oberflächentest ändert keine Besucherentscheidungen, protokolliert keine Einwilligungen und startet kein Tracking. Prüfen Sie Integrationen separat auf der öffentlichen Website.', 'Rechaza, acepta y después retira el consentimiento en las preferencias. Solo se muestran los ajustes guardados. Esta prueba aislada no cambia las decisiones de visitantes, no registra consentimientos ni ejecuta seguimiento. Prueba las integraciones por separado en el sitio público.', 'Avvisa, acceptera och återkalla sedan samtycke i inställningarna. Endast sparade inställningar visas. Detta isolerade gränssnittstest ändrar inte besökares val, sparar inga samtycken och startar ingen spårning. Testa riktiga integrationer separat på den publika sidan.'),
            'preferences'=>array('Open preferences','Otwórz preferencje','Ouvrir les préférences','Einstellungen öffnen','Abrir preferencias','Öppna inställningar'),
            'reset'=>array('Restart test','Zacznij test od nowa','Recommencer le test','Test neu starten','Reiniciar prueba','Starta om testet'),
            'back'=>array('Back to settings','Wróć do ustawień','Retour aux réglages','Zurück zu Einstellungen','Volver a ajustes','Tillbaka till inställningar'),
            'steps'=>array('Steps completed in this test','Kroki wykonane w tym teście','Étapes réalisées dans ce test','Abgeschlossene Testschritte','Pasos completados en esta prueba','Slutförda steg i detta test'),
            'reject_all'=>array('Reject','Odrzucenie','Refus','Ablehnen','Rechazar','Avvisa'),
            'accept_all'=>array('Accept','Akceptacja','Acceptation','Akzeptieren','Aceptar','Acceptera'),
            'withdraw'=>array('Withdraw','Wycofanie','Retrait','Widerrufen','Retirar','Återkalla'),
        );
        $index = array_search(I18n::current_language(), array('en','pl','fr','de','es','sv'), true);
        return $copy[$key][$index === false ? 0 : $index];
    }
    public static function button() {
        $url = wp_nonce_url(admin_url('admin-post.php?action=pmcb_test_banner'), 'pmcb_test_banner');
        echo '<p><a class="button button-secondary" href="'.esc_url($url).'">'.esc_html(self::copy('title')).'</a></p>';
    }
    public static function document($config, $assets) {
        $config['enabled'] = true;
        // Preview needs presentation only, not signed endpoint URLs or request tokens.
        unset($config['restUrl'], $config['privacyRestUrl']);
        $main = dirname(__DIR__).'/pm-cookie-banner.php';
        $html = '<!doctype html><html lang="'.esc_attr(I18n::current_language()).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html(self::copy('title')).'</title><style>body{margin:0;padding:24px;font:16px/1.5 system-ui;color:#17121d;background:#faf8fc}button{font:inherit;padding:10px 16px;border:1px solid #79459b;border-radius:8px;background:white;color:#502768;cursor:pointer}header{max-width:900px;margin:auto}ul{display:flex;gap:20px;flex-wrap:wrap;padding-left:20px}li[data-done]{color:#18613d;font-weight:700}button:focus-visible{outline:3px solid #d89113;outline-offset:2px}</style>';
        foreach (array_merge(array(plugins_url('assets/public.css', $main).'?ver='.VERSION), $assets['styles'] ?? array()) as $url) { $html .= '<link rel="stylesheet" href="'.esc_url($url).'">'; }
        // Add-on files bundled in this plugin may be passed as inline code, so browser blocklists cannot drop them.
        foreach ((array) ($assets['inline_styles'] ?? array()) as $css) { $html .= '<style>'.preg_replace('#</(?=style)#i', '<\\/', (string) $css).'</style>'; }
        $html .= '<body><header><h1>'.esc_html(self::copy('title')).'</h1><p>'.esc_html(self::copy('intro')).'</p><p><button type="button" id="pmcb-test-preferences">'.esc_html(self::copy('preferences')).'</button> <button type="button" id="pmcb-test-reset">'.esc_html(self::copy('reset')).'</button></p><h2>'.esc_html(self::copy('steps')).'</h2><ul aria-live="polite">';
        foreach (array('reject_all','accept_all','withdraw') as $action) { $html .= '<li data-test-action="'.esc_attr($action).'">'.esc_html(self::copy($action)).'</li>'; }
        $html .= '</ul></header><div id="pmcb-root"></div><script>window.pmcbPreviewConfig='.wp_json_encode($config, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';
        $html .= '<script src="'.esc_url(plugins_url('assets/public.js', $main).'?ver='.VERSION).'"></script>';
        foreach ((array) ($assets['scripts'] ?? array()) as $url) { $html .= '<script src="'.esc_url($url).'"></script>'; }
        foreach ((array) ($assets['inline_scripts'] ?? array()) as $js) { $html .= '<script>'.preg_replace('#</(?=script)#i', '<\\/', (string) $js).'</script>'; }
        $html .= '<script src="'.esc_url(plugins_url('assets/banner-test.js', $main).'?ver='.VERSION).'"></script>';
        return $html.'</body></html>';
    }
    public static function render() {
        if (!current_user_can('manage_options')) { wp_die('Permission denied.', '', array('response'=>403)); }
        check_admin_referer('pmcb_test_banner');
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $document = self::document(Plugin::instance()->public_config(), apply_filters('pmcb_preview_assets', array('styles'=>array(),'scripts'=>array())));
        echo '<!doctype html><html lang="'.esc_attr(I18n::current_language()).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc_html(self::copy('title')).'</title><style>body{margin:0;background:#faf8fc;font:16px system-ui}nav{padding:16px}a{color:#60347e}iframe{display:block;width:100%;height:calc(100dvh - 60px);border:0}</style><body><nav><a href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner')).'">'.esc_html(self::copy('back')).'</a></nav><iframe title="'.esc_attr(self::copy('title')).'" sandbox="allow-scripts" srcdoc="'.esc_attr($document).'"></iframe></body></html>';
        exit;
    }
}
