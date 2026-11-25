<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Onboarding {
    const OPTION = 'pmcb_onboarding_v1';
    public static function boot() {
        add_action('admin_post_pmcb_onboarding',array(__CLASS__,'save'));
    }
    public static function upsell() {
        $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        echo '<aside class="pmcb-upsell" aria-label="PMS Pro"><div><strong>'.esc_html($t('upsell_title')).'</strong><p>'.esc_html($t('upsell_intro')).'</p></div><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=upgrade')).'">'.esc_html($t('explore_pro')).'</a><button type="button" class="pmcb-upsell-close" data-pmcb-upsell-close aria-label="'.esc_attr(esc_html(I18n::admin('dismiss_promo',$language))).'">×</button></aside>';
    }
    public static function upgrade() {
        $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        echo '<section class="pmcb-card pmcb-upgrade"><div class="pmcb-upgrade-section"><h2>'.esc_html($t('upgrade')).'</h2><p>'.esc_html($t('upgrade_intro')).'</p><ul><li>'.esc_html($t('upgrade_layouts')).'</li><li>'.esc_html($t('upgrade_branding')).'</li><li>'.esc_html($t('upgrade_preserve')).'</li></ul><a class="button button-primary" href="https://pmscripts.com/" target="_blank" rel="noopener">'.esc_html($t('explore_plans')).'</a></div><div class="pmcb-upgrade-section"><h3 class="pmcb-upgrade-purchased">'.esc_html($t('already_purchased')).'</h3><ol><li>'.esc_html($t('install_1')).'</li><li>'.esc_html($t('install_2')).'</li><li>'.esc_html($t('install_3')).'</li><li>'.esc_html($t('install_4')).'</li></ol>';
        if(class_exists('PMLicenseManager\\Plugin'))echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=pm-licenses')).'">'.esc_html($t('open_licenses')).'</a>';
        echo '</div></section>';
    }
    public static function initial($existing,$pro) {
        return array('mode'=>$pro?'premium':'free','step'=>0,'paused'=>(bool)$existing,
            'complete'=>(bool)$existing,'free_used'=>$existing&&!$pro,'premium_seen'=>(bool)$pro,'revision'=>1);
    }
    public static function reconcile($state,$pro) {
        if($pro&&!$state['premium_seen']) {
            $state['mode']=$state['free_used']?'upgrade':'premium';
            $state['step']=0;$state['paused']=false;$state['complete']=false;
            $state['premium_seen']=true;$state['revision']++;
        }
        return $state;
    }
    public static function initialize($existing) {
        if(get_option(self::OPTION,false)===false) add_option(self::OPTION,self::initial($existing,(bool)apply_filters('pmcb_pro_active',false)),'',false);
    }
    public static function state() {

        self::initialize(true);
        $old=get_option(self::OPTION);$new=self::reconcile($old,(bool)apply_filters('pmcb_pro_active',false));
        if($old!==$new)update_option(self::OPTION,$new,false);
        return $new;
    }
    // Without an active Pro entitlement the guide continues on the Free path; the stored Pro path returns with the licence.
    public static function mode($state,$pro) {return $pro?$state['mode']:'free';}
    public static function pending() {$s=self::state();return !$s['paused']&&!$s['complete'];}
    public static function steps($mode) {
        $language=Plugin::instance()->settings()['language'];
        $keys=$mode==='upgrade'?array('step_whats_new','step_appearance_branding','step_review_changes'):($mode==='premium'?array('step_welcome_premium','step_language_privacy','step_scan_review','step_premium_appearance','step_preview_finish'):array('step_welcome_free','step_language_privacy','step_scan_review','step_preview_finish'));
        return array_map(static function($key)use($language){return esc_html(I18n::admin($key,$language));},$keys);
    }
    private static function link($tab,$key) {
        $language=Plugin::instance()->settings()['language'];
        echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab='.$tab)).'">'.esc_html(esc_html(I18n::admin($key,$language))).'</a>';
    }
    public static function notice($tab) {
        if($tab==='setup'||!self::pending())return;
        $language=Plugin::instance()->settings()['language'];
        echo '<div class="pmcb-alert pmcb-alert--info"><p>'.esc_html(esc_html(I18n::admin('setup_ready',$language))).' <a href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=setup')).'">'.esc_html(esc_html(I18n::admin('resume_setup',$language))).'</a>.</p></div>';
    }
    public static function render() {
        $s=self::state();$pro=(bool)apply_filters('pmcb_pro_active',false);$mode=self::mode($s,$pro);$steps=self::steps($mode);$step=min((int)$s['step'],count($steps)-1);
        $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        $titles=array('free'=>'setup_free','premium'=>'setup_premium','upgrade'=>'setup_upgrade');
        echo '<section class="pmcb-card pmcb-setup"><h2>'.esc_html($t($titles[$mode])).'</h2><p>'.esc_html($t('setup_progress_saved')).'</p>';
        if($s['mode']!=='free'&&!$pro)echo '<p>'.esc_html($t('license_required')).' <a href="'.esc_url(admin_url('admin.php?page=pm-licenses')).'">'.esc_html($t('open_licenses')).'</a></p>';
        if(isset($_GET['pmcb_setup_error']) && is_string($_GET['pmcb_setup_error']) && sanitize_key(wp_unslash($_GET['pmcb_setup_error']))==='policy_url')echo '<div class="pmcb-alert pmcb-alert--error"><p>'.esc_html($t('policy_url_error')).'</p></div>';
        if($s['complete']||$s['paused']) {
            echo '<p>'.esc_html($t($s['complete']?'setup_complete':'setup_paused')).'</p>';
            self::form($s,array('resume'=>esc_html($t($s['complete']?'review_guide':'resume_setup'))));echo '</section>';return;
        }
        echo '<ol class="pmcb-setup-steps" aria-label="'.esc_attr(esc_html(I18n::admin('setup_progress',$language))).'">';
        foreach($steps as $i=>$label)echo '<li'.($i===$step?' aria-current="step"':'').'>'.esc_html($label).'</li>';
        echo '</ol><h3>'.esc_html($steps[$step]).'</h3>';
        if($step===0) {
            echo '<p>'.esc_html($t($mode==='upgrade'?'intro_upgrade':($pro?'intro_premium':'intro_free'))).'</p>';
            if(!$pro){echo '<p>'.esc_html($t('already_purchased_tip')).'</p>';self::link('upgrade','premium_instructions');}
        } elseif($mode!=='upgrade'&&$step===1) {
            echo '<p>'.esc_html($t('language_step_intro')).'</p>';
        } elseif($mode!=='upgrade'&&$step===2) {
            echo '<p>'.esc_html($t('scan_step_intro')).'</p>';
            if(!RemoteCatalog::enabled()){
                echo '<p>'.esc_html(I18n::admin('classification_off_help',Plugin::instance()->settings()['language'])).'</p>';
                echo RemoteCatalog::enableForm(Plugin::instance()->settings()['language']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in enableForm().
            }
            Scanner::render();self::link('services','review_services');
        } elseif(($mode==='upgrade'&&$step===1)||($mode==='premium'&&$step===3)) {
            echo '<p>'.esc_html($t('design_step_intro')).'</p><p>'.esc_html($t('design_step_save')).'</p><div class="pmcb-actions">';
            self::link('appearance','configure_appearance');self::link('banner','configure_branding');echo '</div>';
        } else {
            echo '<p>'.esc_html($t('final_step_intro')).'</p><div class="pmcb-actions">';
            echo '<a class="button" href="'.esc_url(home_url('/')).'" target="_blank" rel="noopener">'.esc_html($t('open_website')).'</a>';
            self::link('banner','review_banner');echo '</div>';
        }
        $actions=array();if($step>0)$actions['back']=esc_html($t('back'));
        if($step===count($steps)-1)$actions['finish']=esc_html($t('save'));
        elseif($step===0)$actions['next']=esc_html($t('start_installation'));
        else $actions['next']=esc_html($t('continue'));
        $actions['pause']=esc_html($t('do_later'));
        self::form($s,$actions,$mode!=='upgrade'&&$step===1);echo '</section>';
    }
    private static function form($state,$actions,$fields=false) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="pmcb-setup-form">';
        wp_nonce_field('pmcb_onboarding');
        echo '<input type="hidden" name="action" value="pmcb_onboarding"><input type="hidden" name="revision" value="'.esc_attr($state['revision']).'">';
        if($fields) {
            $settings=Plugin::instance()->settings();
            $language=$settings['language'];
            echo '<input type="hidden" name="settings_revision" value="'.esc_attr($settings['revision']).'"><div class="pmcb-grid"><label class="pmcb-field"><span>'.esc_html(esc_html(I18n::admin('interface_banner_language',$language))).'</span><select name="language">';
            foreach(I18n::languages() as $code=>$label)echo '<option value="'.esc_attr($code).'" '.selected($settings['language'],$code,false).'>'.esc_html(in_array($code,array('en','pl','fr','de','es','sv'),true)?I18n::admin('language_'.$code,$settings['language']):$label).'</option>';
            echo '</select></label><label class="pmcb-field"><span>'.esc_html(esc_html(I18n::admin('privacy_url',$language))).'</span><input type="text" name="privacy_url" value="'.esc_attr($settings['privacy_url']).'" placeholder="/privacy-policy/ or https://example.com/privacy"><small>'.esc_html(esc_html(I18n::admin('use_path',$language))).'</small></label></div>';
        }
        echo '<div class="pmcb-actions">';foreach($actions as $action=>$label)echo '<button class="button '.(in_array($action,array('next','finish','resume'),true)?'button-primary':'').'" name="setup_action" value="'.esc_attr($action).'" formnovalidate>'.esc_html($label).'</button>';
        echo '</div></form>';
    }
    public static function save() {
        if(!current_user_can('manage_options'))wp_die(esc_html(I18n::admin('error_permission',I18n::current_language())),'',array('response'=>403));
        check_admin_referer('pmcb_onboarding');$s=self::state();$language=Plugin::instance()->settings()['language'];
        foreach (array('revision','setup_action','settings_revision','language','privacy_url') as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field]) && !is_int($_POST[$field])) {
                wp_die(esc_html(I18n::admin('invalid_setup_value',Plugin::instance()->settings()['language'])), '', array('response'=>400));
            }
        }
        if((int)sanitize_text_field(wp_unslash($_POST['revision']??'0'))!==(int)$s['revision'])wp_die(esc_html(I18n::admin('error_setup_changed',$language)),'',array('response'=>409));
        $a=sanitize_key(wp_unslash($_POST['setup_action']??''));$mode=self::mode($s,(bool)apply_filters('pmcb_pro_active',false));$steps=self::steps($mode);
        if(!in_array($a,array('next','back','finish','pause','resume'),true))wp_die(esc_html(I18n::admin('error_unknown_action',$language)),'',array('response'=>400));
        if(($s['paused']||$s['complete'])&&$a!=='resume')wp_die(esc_html(I18n::admin('error_resume_first',$language)),'',array('response'=>409));
        if($a==='finish'&&min((int)$s['step'],count($steps)-1)!==count($steps)-1)wp_die(esc_html(I18n::admin('error_review_steps',$language)),'',array('response'=>400));
        if($a==='next'&&$mode!=='upgrade'&&(int)$s['step']===1) {
            $settings=Plugin::instance()->settings();
            if((int)sanitize_text_field(wp_unslash($_POST['settings_revision']??'0'))!==(int)$settings['revision'])wp_die(esc_html(I18n::admin('error_settings_changed',$language)),'',array('response'=>409));
            $language=sanitize_key(wp_unslash($_POST['language']??''));
            $raw_url=trim((string)wp_unslash($_POST['privacy_url']??''));
            if(strpos($raw_url,'/')===0&&strpos($raw_url,'//')!==0)$raw_url=home_url($raw_url);
            $url=esc_url_raw($raw_url,array('http','https'));
            if(!isset(I18n::languages()[$language])||!$url||!wp_parse_url($url,PHP_URL_HOST)){
                wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab=setup&pmcb_setup_error=policy_url'));exit;
            }
            $settings['content']=I18n::content($language,$settings['content']);
            $settings['language']=$language;$settings['privacy_url']=$url;$settings['revision']++;
            update_option(OPTION,$settings);
        }
        if($mode==='free'&&((int)$s['step']>0||in_array($a,array('pause','finish'),true)))$s['free_used']=true;
        if($a==='pause')$s['paused']=true;
        elseif($a==='resume'){if($s['complete'])$s['step']=0;$s['paused']=false;$s['complete']=false;}
        elseif($a==='back')$s['step']=max(0,min((int)$s['step'],count($steps)-1)-1);
        elseif($a==='finish')$s['complete']=true;
        else $s['step']=min(count($steps)-1,$s['step']+1);
        $s['revision']++;update_option(self::OPTION,$s,false);
        wp_safe_redirect(admin_url('admin.php?page=pm-cookie-banner&tab=setup'));exit;
    }
}
