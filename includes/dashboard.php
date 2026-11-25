<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Dashboard {
    public static function boot() {
        add_action('wp_dashboard_setup',array(__CLASS__,'register'));
        add_action('admin_enqueue_scripts',array(__CLASS__,'assets'));
    }
    public static function register() {
        if (current_user_can('manage_options')) wp_add_dashboard_widget('pmcb_consent_stats',esc_html(I18n::admin('stats_title',Plugin::instance()->settings()['language']??'en')),array(__CLASS__,'render'));
    }
    public static function assets($hook) {
        if ($hook==='index.php' && current_user_can('manage_options')) wp_enqueue_style('pmcb-dashboard',plugins_url('../assets/dashboard.css',__FILE__),array(),VERSION);
    }
    public static function period($value) {
        return is_scalar($value) && in_array((string)$value,array('7','30','90'),true)?(int)$value:30;
    }
    public static function summarize($groups) {
        $stats=array('total'=>0,'accepted'=>0,'rejected'=>0,'partial'=>0,'withdrawn'=>0,'unclassified'=>0,'categories'=>array('preferences'=>0,'analytics'=>0,'marketing'=>0));
        foreach ($groups as $group) {
            $count=max(0,(int)($group['quantity']??0)); $stats['total']+=$count;
            $cats=json_decode($group['categories']??'',true); $action=$group['action']??'';
            $valid=is_array($cats) && count($cats)===4 && ($cats['necessary']??null)===true && in_array($action,array('accept_all','reject_all','save_preferences','withdraw'),true);
            foreach (array_keys($stats['categories']) as $key) if (!is_bool($cats[$key]??null)) $valid=false;
            if (!$valid) { $stats['unclassified']+=$count; continue; }
            $enabled=(int)$cats['preferences']+(int)$cats['analytics']+(int)$cats['marketing'];
            if (($action==='accept_all' && $enabled!==3) || (in_array($action,array('reject_all','withdraw'),true) && $enabled!==0)) { $stats['unclassified']+=$count; continue; }
            foreach ($stats['categories'] as $key=>$unused) if ($cats[$key]) $stats['categories'][$key]+=$count;
            if ($action==='withdraw') $stats['withdrawn']+=$count;
            elseif ($enabled===3) $stats['accepted']+=$count;
            elseif ($enabled===0) $stats['rejected']+=$count;
            else $stats['partial']+=$count;
        }
        return $stats;
    }
    public static function read($days,$now=null) {
        global $wpdb;
        $days=self::period($days); $now=$now??time();
        $local=(new \DateTimeImmutable('@'.$now))->setTimezone(wp_timezone());
        $from=$local->setTime(0,0)->modify('-'.($days-1).' days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $cacheKey='pmcb_stats_'.md5($days.'|'.$from);
        $cached=get_transient($cacheKey);
        if (is_array($cached) && ($cached['from']??'')===$from) return $cached;
        $groups=$wpdb->get_results($wpdb->prepare("SELECT action,categories,COUNT(*) AS quantity FROM {$wpdb->prefix}pmcb_decisions WHERE decided_at >= %s AND decided_at <= %s GROUP BY action,categories",$from,gmdate('Y-m-d H:i:s',$now)),ARRAY_A);
        if ($wpdb->last_error || !is_array($groups)) return null;
        $data=array('from'=>$from,'as_of'=>$now,'stats'=>self::summarize($groups));
        set_transient($cacheKey,$data,60); return $data;
    }
    public static function percent($count,$total) {
        return $total>0?min(100,max(0,round($count/$total*100,1))):0;
    }
    public static function render() {
        if (!current_user_can('manage_options')) return;
        $language=Plugin::instance()->settings()['language']??'en';
        $t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        // Read-only display filter; capability is checked above, no state is changed.
        $days=self::period(isset($_GET['pmcb_stats_days']) && is_scalar($_GET['pmcb_stats_days']) ? absint(wp_unslash($_GET['pmcb_stats_days'])) : 30);
        $data=self::read($days); $logging=Plugin::instance()->settings()['logging'];
        echo '<div class="pmcb-stats"><div class="pmcb-stats__toolbar"><span>'.esc_html($t('stats_recent_days')).'</span><nav aria-label="'.esc_attr(esc_html(I18n::admin('stats_period',$language))).'">';
        foreach (array(7,30,90) as $period) echo '<a href="'.esc_url(add_query_arg('pmcb_stats_days',$period,admin_url('index.php'))).'"'.($days===$period?' aria-current="true"':'').'>'.absint($period).'</a>';
        echo '</nav></div>';
        if (!$logging) echo '<p class="pmcb-stats__notice">'.esc_html($t('stats_disabled')).'</p>';
        if (!$data) { echo '<p role="status">'.esc_html($t('stats_unavailable')).'</p></div>'; return; }
        $s=$data['stats'];
        if (!$s['total']) {
            echo '<div class="pmcb-stats__empty"><span class="dashicons dashicons-shield-alt" aria-hidden="true"></span><h3>'.esc_html($t('stats_empty_title')).'</h3><p>'.esc_html($t('stats_empty_body')).'</p></div>';
        } else {
            $rate=self::percent($s['accepted'],$s['total']);
            echo '<div class="pmcb-stats__hero"><div><strong>'.esc_html(number_format_i18n($rate,1)).'<span>%</span></strong><span>'.esc_html($t('stats_full')).'</span></div><div><strong>'.esc_html(number_format_i18n($s['total'])).'</strong><span>'.esc_html($t('stats_recorded')).'</span></div></div>';
            echo '<dl class="pmcb-stats__decisions">';
            foreach (array('accepted'=>'stats_accepted','partial'=>'stats_partial','rejected'=>'stats_rejected','withdrawn'=>'stats_withdrawn') as $key=>$label) echo '<div><dt><span class="pmcb-stats__dot pmcb-stats__dot--'.esc_attr($key).'" aria-hidden="true"></span>'.esc_html($t($label)).'</dt><dd>'.esc_html(number_format_i18n($s[$key])).'<span>'.esc_html(number_format_i18n(self::percent($s[$key],$s['total']),1)).'%</span></dd></div>';
            echo '</dl><div class="pmcb-stats__categories"><h3>'.esc_html($t('stats_categories')).'</h3>';
            foreach (array('preferences'=>'preferences','analytics'=>'analytics','marketing'=>'marketing') as $key=>$label) {
                $rate=self::percent($s['categories'][$key],$s['total']);
                echo '<div class="pmcb-stats__category"><div><label for="pmcb-stat-'.esc_attr($key).'">'.esc_html($t($label)).'</label><span>'.esc_html(number_format_i18n($s['categories'][$key])).' · '.esc_html(number_format_i18n($rate,1)).'%</span></div><meter id="pmcb-stat-'.esc_attr($key).'" min="0" max="100" value="'.esc_attr($rate).'">'.esc_html($rate).'%</meter></div>';
            }
            echo '</div>';
            if ($s['unclassified']) echo '<p class="pmcb-stats__notice">'.esc_html(sprintf(esc_html(I18n::admin('stats_unclassified',$language)),number_format_i18n($s['unclassified']))).'</p>';
        }
        echo '<footer class="pmcb-stats__footer"><p>'.esc_html($t('stats_explanation')).'</p><p>'.esc_html(sprintf(esc_html(I18n::admin('stats_time',$language)),wp_date('d.m.Y H:i',$data['as_of']))).'</p><a href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=logs')).'">'.esc_html($t('stats_open_log')).' <span aria-hidden="true">→</span></a></footer></div>';
    }
}
