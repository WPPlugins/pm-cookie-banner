<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Scanner {
    const REPORT='pmcb_scan_report';
    const INITIAL_HOOK='pmcb_initial_scan_batch';
    const INITIAL_STATE='pmcb_initial_scan_state_v1';
    const INITIAL_DONE='pmcb_initial_scan_complete_v1';
    const INITIAL_BATCH=3;
    const SCOPE_VERSION=2;
    const SCOPE_OPTION='pmcb_scan_scope_version';
    public static function boot(){
        add_action(self::INITIAL_HOOK,array(__CLASS__,'initialBatch'));
        add_action('init',array(__CLASS__,'maybeUpgradeScope'),99);
    }
    public static function maybeUpgradeScope(){
        if((int)get_option(self::SCOPE_OPTION,0)>=self::SCOPE_VERSION)return;
        wp_clear_scheduled_hook(self::INITIAL_HOOK);
        delete_option(self::INITIAL_STATE);delete_option(self::INITIAL_DONE);
        update_option(self::SCOPE_OPTION,self::SCOPE_VERSION,false);
        self::schedule();
    }
    public static function deactivate(){wp_clear_scheduled_hook('pmcb_scan_site');wp_clear_scheduled_hook(self::INITIAL_HOOK);}

    public static function restartBaseline(){
        wp_clear_scheduled_hook(self::INITIAL_HOOK);
        delete_option(self::INITIAL_STATE);delete_option(self::INITIAL_DONE);
        self::schedule();
    }
    public static function schedule(){
        wp_clear_scheduled_hook('pmcb_scan_site');
        if(get_option(self::INITIAL_DONE))return;
        if(!get_option(self::INITIAL_STATE))update_option(self::INITIAL_STATE,self::newInitialState(),false);
        if(!wp_next_scheduled(self::INITIAL_HOOK))wp_schedule_single_event(time()+random_int(60,300),self::INITIAL_HOOK);
        update_option(self::REPORT,array('status'=>'initial-scheduled','message'=>'A one-time representative-page baseline scan is queued in small WP-Cron batches. It covers the home page, regular pages, the shop and supported landing pages, but skips posts, individual products, archives and technical templates.'),false);
    }
    public static function urls(){
        return self::browserUrls(500);
    }
    private static function same_origin($url){
        $base=wp_parse_url(home_url('/'));$parsed=wp_parse_url($url);
        return is_array($parsed)&&empty($parsed['user'])&&empty($parsed['pass'])&&in_array($parsed['scheme']??'',array('http','https'),true)&&
            strtolower($parsed['host']??'')===strtolower($base['host']??'')&&($parsed['scheme']??'')===($base['scheme']??'')&&($parsed['port']??null)===($base['port']??null);
    }
    private static function excludedIds(){
        $ids=array((int)get_option('page_on_front'),(int)get_option('page_for_posts'));
        if(function_exists('wc_get_page_id'))foreach(array('cart','checkout','myaccount') as $page){$id=wc_get_page_id($page);if($id>0)$ids[]=$id;}
        return array_values(array_unique(array_filter($ids)));
    }

    public static function scanPostTypes(){
        $types=array('page');

        if(post_type_exists('e-landing-page'))$types[]='e-landing-page';
        $types=apply_filters('pmcb_scan_post_types',$types);
        $blocked=array('post','product','attachment','elementor_library','wp_block','wp_template','wp_template_part','wp_global_styles','wp_navigation');
        $valid=array();
        foreach(array_unique(array_map('sanitize_key',(array)$types)) as $type){
            if(in_array($type,$blocked,true)||!post_type_exists($type))continue;
            $object=get_post_type_object($type);
            if($object&&!empty($object->public))$valid[]=$type;
        }
        return $valid?:array('page');
    }
    private static function newInitialState(){
        $seeds=array(home_url('/'));
        if(function_exists('wc_get_page_id')){$shop=(int)wc_get_page_id('shop');if($shop>0){$url=get_permalink($shop);if($url&&self::same_origin($url))$seeds[]=$url;}}
        return array('scope_version'=>self::SCOPE_VERSION,'status'=>'queued','started'=>current_time('mysql'),'seed_urls'=>array_values(array_unique($seeds)),'seed_index'=>0,'cursor'=>0,'scanned'=>0,'failed'=>0,'recent_pages'=>array(),'services'=>array(),'cookies'=>array(),'scripts'=>array(),'observation_limit_reached'=>false);
    }
    private static function scanUrl($url){
        $empty=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
        if(!self::same_origin($url))return array('page'=>array('url'=>$url,'status'=>'error','message'=>'Skipped: URL is not same-origin.'),'found'=>$empty);
        $response=wp_remote_get($url,array('timeout'=>5,'redirection'=>0,'limit_response_size'=>1024*1024,'cookies'=>array(),'headers'=>array('Cache-Control'=>'no-cache','X-PMCB-Scan'=>'1'),'user-agent'=>'PMCookieBanner-SiteScan/1.0'));
        if(is_wp_error($response))return array('page'=>array('url'=>$url,'status'=>'error','message'=>'Could not fetch the page (connection error).'),'found'=>$empty);
        $code=wp_remote_retrieve_response_code($response);
        if($code>=300&&$code<400)return array('page'=>array('url'=>$url,'status'=>'skipped','message'=>'Skipped: redirect (HTTP '.$code.').'),'found'=>$empty);
        if($code!==200)return array('page'=>array('url'=>$url,'status'=>'error','message'=>'HTTP '.$code.' — redirects are not followed.'),'found'=>$empty);
        $type=(string)wp_remote_retrieve_header($response,'content-type');
        if(stripos($type,'text/html')===false)return array('page'=>array('url'=>$url,'status'=>'error','message'=>'The response is not HTML.'),'found'=>$empty);
        return array('page'=>array('url'=>$url,'status'=>'scanned'),'found'=>self::inspect(wp_remote_retrieve_body($response),wp_remote_retrieve_header($response,'set-cookie')));
    }
    private static function addInitialFacts($state,$found){
        $state['services']=array_replace((array)$state['services'],(array)$found['services']);
        foreach(array('cookies','scripts') as $key){
            $combined=array_replace((array)$state[$key],(array)$found[$key]);
            if(count($combined)>BrowserScan::LIMIT)$state['observation_limit_reached']=true;
            $state[$key]=array_slice($combined,0,BrowserScan::LIMIT,true);
        }
        return $state;
    }
    private static function nextPostIds($cursor,$limit){
        global $wpdb;$types=self::scanPostTypes();
        if(!$types||$limit<1)return array();
        $placeholders=implode(',',array_fill(0,count($types),'%s'));
        $args=array_merge($types,array((int)$cursor,(int)$limit));
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_password='' AND post_type IN ($placeholders) AND ID > %d ORDER BY ID ASC LIMIT %d",$args)));
    }
    public static function browserUrls($limit=500){
        $limit=max(1,min(1000,(int)$limit));$state=self::newInitialState();$urls=(array)$state['seed_urls'];$excluded=self::excludedIds();$cursor=0;
        while(count($urls)<$limit){
            $ids=self::nextPostIds($cursor,min(100,$limit-count($urls)));if(!$ids)break;$cursor=max($ids);
            foreach($ids as $id){if(in_array($id,$excluded,true))continue;$url=get_permalink($id);if($url&&self::same_origin($url)&&!in_array($url,$urls,true))$urls[]=$url;if(count($urls)>=$limit)break;}
            if(count($ids)<min(100,$limit-count($urls)))break;
        }
        return array_slice(array_values(array_unique($urls)),0,$limit);
    }
    public static function initialBatch(){
        if(get_option(self::INITIAL_DONE)){wp_clear_scheduled_hook(self::INITIAL_HOOK);return;}
        if(BrowserScan::hasActiveSession()){if(!wp_next_scheduled(self::INITIAL_HOOK))wp_schedule_single_event(time()+60,self::INITIAL_HOOK);return;}
        $lock=get_option('pmcb_scan_lock');if($lock&&$lock<time()-180)delete_option('pmcb_scan_lock');
        if(!add_option('pmcb_scan_lock',time(),'',false)){if(!wp_next_scheduled(self::INITIAL_HOOK))wp_schedule_single_event(time()+60,self::INITIAL_HOOK);return;}
        try{
            $state=get_option(self::INITIAL_STATE,array());if(!$state||(int)($state['scope_version']??0)!==self::SCOPE_VERSION)$state=self::newInitialState();$state['status']='running';
            $urls=array();$seedCount=count($state['seed_urls']);
            while(count($urls)<self::INITIAL_BATCH&&(int)$state['seed_index']<$seedCount){$urls[]=$state['seed_urls'][$state['seed_index']++];}
            $slots=self::INITIAL_BATCH-count($urls);$postsExhausted=false;
            if((int)$state['seed_index']>=$seedCount&&$slots>0){
                $postIds=self::nextPostIds((int)$state['cursor'],$slots);
                if($postIds)$state['cursor']=max($postIds);
                $postsExhausted=count($postIds)<$slots;
                $excluded=self::excludedIds();
                foreach($postIds as $id)if(!in_array($id,$excluded,true)){$url=get_permalink($id);if($url&&self::same_origin($url)&&!in_array($url,$urls,true))$urls[]=$url;}
            }
            foreach($urls as $url){
                $result=self::scanUrl($url);$state=self::addInitialFacts($state,$result['found']);
                if($result['page']['status']==='scanned')$state['scanned']++;else $state['failed']++;
                $state['recent_pages'][]=$result['page'];$state['recent_pages']=array_slice($state['recent_pages'],-50);
            }
            $done=(int)$state['seed_index']>=$seedCount&&$postsExhausted;
            if(!$done){
                $state['status']='queued';update_option(self::INITIAL_STATE,$state,false);
                update_option(self::REPORT,array('status'=>'initial-running','message'=>'The representative-page baseline scan is running in WP-Cron batches. Posts, individual products, archives and technical templates are skipped.','scanned_pages'=>(int)$state['scanned'],'failed_pages'=>(int)$state['failed'],'pages'=>$state['recent_pages'],'cookies'=>$state['cookies'],'scripts'=>$state['scripts'],'services'=>array_keys($state['services'])),false);
                if(!wp_next_scheduled(self::INITIAL_HOOK))wp_schedule_single_event(time()+60,self::INITIAL_HOOK);
                return;
            }
            $found=array('services'=>$state['services'],'cookies'=>$state['cookies'],'scripts'=>$state['scripts']);
            $merged=self::merge($found);$failed=is_wp_error($merged);
            $report=array('status'=>$failed?'failed':((int)$state['failed']?'partial':'complete'),'message'=>$failed?$merged->get_error_message():'Representative-page baseline scan complete. Run the interactive scan for integrations loaded only after JavaScript, clicks or consent.','automatic'=>true,'started'=>$state['started'],'finished'=>current_time('mysql'),'scanned_pages'=>(int)$state['scanned'],'failed_pages'=>(int)$state['failed'],'pages'=>$state['recent_pages'],'cookies'=>$state['cookies'],'scripts'=>$state['scripts'],'services'=>array_keys($state['services']),'observation_limit_reached'=>(bool)$state['observation_limit_reached']);
            if(!$failed)$report=array_merge($report,$merged);
            update_option(self::REPORT,$report,false);update_option(self::INITIAL_DONE,array('time'=>time(),'status'=>$report['status'],'scanned_pages'=>$report['scanned_pages']),false);do_action('pmcb_baseline_complete',$report);delete_option(self::INITIAL_STATE);wp_clear_scheduled_hook(self::INITIAL_HOOK);
        }finally{delete_option('pmcb_scan_lock');}
    }

    public static function inspect($html,$headers=array()){
        $catalog=apply_filters('pmcb_services',Plugin::instance()->settings()['services']);
        $found=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
        $parser=new \WP_HTML_Tag_Processor($html);$own=BrowserScan::ownHost();
        while($parser->next_tag(array('tag_name'=>'SCRIPT'))){
            $src=(string)($parser->get_attribute('src')?:$parser->get_attribute('data-pmcb-src'));
            $inline=method_exists($parser,'get_modifiable_text')?$parser->get_modifiable_text():'';
            $id=(string)$parser->get_attribute('data-pmcb-service');
            $host=strtolower((string)wp_parse_url(strpos($src,'//')===0?'https:'.$src:$src,PHP_URL_HOST));
            foreach($catalog as $service){
                $match=$id===$service['id']||($src&&RemoteCatalog::script_matches(strpos($src,'//')===0?'https:'.$src:$src,$service));
                if(!$src&&preg_match_all('~https?://[^\s\x22\x27<>]+~i',$inline,$urls))foreach($urls[0] as $url)if(RemoteCatalog::script_matches($url,$service)){$match=true;break;}
                if($match){
                    $found['services'][$service['id']]=$service;
                }
            }
            if($src){$p=wp_parse_url(strpos($src,'//')===0?'https:'.$src:$src);if($p&&in_array($p['scheme']??'',array('http','https'),true)&&!empty($p['host'])&&!BrowserScan::isOwnHost($p['host'],$own)){$clean=strtolower($p['scheme'].'://'.$p['host']).(isset($p['port'])?':'.(int)$p['port']:'').($p['path']??'/');$found['scripts'][$clean]='html-script';}}
            if(!$src&&preg_match_all('~https?://[^\s\x22\x27<>]+~i',$inline,$urls))foreach($urls[0] as $url){$p=wp_parse_url($url);if($p&&in_array($p['scheme']??'',array('http','https'),true)&&!empty($p['host'])&&!BrowserScan::isOwnHost($p['host'],$own)){$clean=strtolower($p['scheme'].'://'.$p['host']).(isset($p['port'])?':'.(int)$p['port']:'').($p['path']??'/');$found['scripts'][$clean]='inline-url';}}

            if(preg_match_all('/\bdocument\s*\.\s*cookie\s*=\s*[\x22\x27]([A-Za-z0-9_.-]{1,128})\s*=/',$inline,$matches)){
                foreach($matches[1] as $name)$found['cookies'][$name]='script-declaration';
            }
        }
        foreach((array)$headers as $header)if(is_string($header)&&preg_match('/^\s*([A-Za-z0-9_.-]{1,128})=/',$header,$m))$found['cookies'][$m[1]]='http-set-cookie';
        return $found;
    }
    public static function run($merge=true){
        $lock=get_option('pmcb_scan_lock');
        if($lock&&$lock<time()-180)delete_option('pmcb_scan_lock');
        if(!add_option('pmcb_scan_lock',time(),'',false))return new \WP_Error('busy',I18n::error('A scan is already running. Please wait.'));
        try{
            $report=array('status'=>'running','started'=>current_time('mysql'),'pages'=>array(),'services'=>array(),'cookies'=>array(),'added_services'=>0,'added_cookies'=>0);
            update_option(self::REPORT,$report,false);
            $found=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
            $deadline=microtime(true)+20;
            foreach(self::urls() as $url){
                if(microtime(true)>$deadline){$report['pages'][]=array('url'=>$url,'status'=>'error','message'=>'Skipped: scan time limit reached.');continue;}
                $result=self::scanUrl($url);$items=$result['found'];
                $found['services']=array_replace($found['services'],$items['services']);$found['cookies']=array_replace($found['cookies'],$items['cookies']);$found['scripts']=array_replace($found['scripts'],$items['scripts']);
                $report['pages'][]=$result['page'];
            }
            $success=count(array_filter($report['pages'],function($p){return $p['status']==='scanned';}));
            $report['status']=$success===count($report['pages'])?'complete':($success?'partial':'failed');
            $report['services']=array_keys($found['services']);$report['cookies']=$found['cookies'];$report['scripts']=$found['scripts'];
            if($success&&$merge){
                $merged=self::merge($found);
                if(is_wp_error($merged)){$report['status']='failed';$report['message']=$merged->get_error_message();}
                else $report=array_merge($report,$merged);
            }
            $report['finished']=current_time('mysql');update_option(self::REPORT,$report,false);
            return $report;
        }finally{delete_option('pmcb_scan_lock');}
    }

    public static function attachConfiguredServices($found){
        $found+=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
        $catalog=apply_filters('pmcb_services',Plugin::instance()->settings()['services']);
        foreach($catalog as $service){
            $id=$service['id']??'';
            if(!is_string($id)||$id===''||isset($found['services'][$id]))continue;
            $matched=false;
            foreach(array_keys($found['cookies']) as $cookie){
                foreach($service['cookies']??array() as $pattern){
                    if(!is_string($pattern)||$pattern==='')continue;
                    if($cookie===$pattern||(substr($pattern,-1)==='*'&&strpos($cookie,substr($pattern,0,-1))===0)){$matched=true;break 2;}
                }
            }
            if(!$matched)foreach(array_keys($found['scripts']) as $url)if(RemoteCatalog::script_matches($url,$service)){$matched=true;break;}
            if($matched)$found['services'][$id]=$service;
        }
        return $found;
    }
    public static function merge($found){
        $found+=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
        $found=self::attachConfiguredServices($found);
        $found=RemoteCatalog::classify($found);
        global $wpdb;
        for($attempt=0;$attempt<3;$attempt++){
            wp_cache_delete(OPTION,'options');wp_cache_delete('alloptions','options');
            $previous=get_option(OPTION);$s=Plugin::instance()->settings();$before=$s['services'];$added=0;$cookies=0;
            $effective=apply_filters('pmcb_services',$s['services']);
            $ids=array_column($effective,'id');
            foreach($found['services'] as $id=>$service){
                $index=array_search($id,array_column($s['services'],'id'),true);
                if($index===false){$service['status']=$service['status']??'scan-detected';$s['services'][]=$service;$ids[]=$id;$added++;continue;}
                foreach($service['cookies']??array() as $name)if(!in_array($name,$s['services'][$index]['cookies']??array(),true)){$s['services'][$index]['cookies'][]=$name;$cookies++;}
                $s['services'][$index]['cookie_details']=array_replace($s['services'][$index]['cookie_details']??array(),$service['cookie_details']??array());
                foreach(array('name','provider','purpose','category','sale_or_sharing','privacy_url','domains','script_rules','handles','catalog_version') as $key)if(isset($service[$key]))$s['services'][$index][$key]=$service[$key];
                $s['services'][$index]['status']=$service['status']??$s['services'][$index]['status']??'configured';
            }

            $s['services']=array_values(array_filter($s['services'],function($service){return ($service['status']??'')!=='scan-unclassified';}));
            foreach($found['cookies'] as $name=>$evidence){
                $exists=false;
                foreach(array_merge($effective,$s['services']) as $service)foreach($service['cookies']??array() as $pattern){
                    if($pattern===$name||(substr($pattern,-1)==='*'&&strpos($name,substr($pattern,0,-1))===0))$exists=true;
                }
                if($exists)continue;

            }
            if($before===$s['services']){self::remember($found);return array('added_services'=>0,'added_cookies'=>0);}
            $s['revision']++;
            $updated=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",maybe_serialize($s),OPTION,maybe_serialize($previous)));
            if($updated===1){wp_cache_delete(OPTION,'options');wp_cache_delete('alloptions','options');self::remember($found);return array('added_services'=>$added,'added_cookies'=>$cookies);}
        }
        return new \WP_Error('conflict',I18n::error('Scan results were not added because settings were edited concurrently. Run the scan again.'));
    }
    public static function render(){
        $r=get_option(self::REPORT,array());$session=BrowserScan::activeSession();$interrupted=BrowserScan::interruptedSession();$last=get_option('pmcb_browser_scan_last',array());
        $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        echo '<section class="pmcb-card pmcb-scan-card"><h3>'.esc_html($t('scan_title')).'</h3>';
        echo '<p>'.esc_html($t('scan_when')).'</p>';
        echo '<ol class="pmcb-scan-steps"><li>'.esc_html($t('scan_step_1')).'</li><li>'.esc_html($t('scan_step_2')).'</li><li>'.esc_html($t('scan_step_3')).'</li></ol>';
        echo '<p class="pmcb-alert pmcb-alert--warning"><strong>'.esc_html($t('scan_keep_open')).'</strong> '.esc_html($t('scan_interrupt_warning')).'</p>';
        echo '<p class="description">'.esc_html($t('baseline_explanation')).'</p>';
        echo '<div class="pmcb-actions">';
        if($session){
            $index=(int)($session['current_index']??0);
            $resume=$session['queue'][$index]??home_url('/');
            $resume=add_query_arg(array('pmcb_scan'=>'1','pmcb_runtime_page'=>$index),$resume);
            echo '<a class="button button-primary" href="'.esc_url($resume).'" target="_blank" rel="noopener">'.esc_html($t('resume_full_scan')).'</a>';
        }else{
            $label=$interrupted?'restart_full_scan':'start_full_scan';
            echo '<button type="button" class="button button-primary" data-pmcb-scan-start data-nonce="'.esc_attr(wp_create_nonce('pmcb_browser_scan_start')).'">'.esc_html($t($label)).'</button>';
        }
        echo '</div><p data-pmcb-scan-status role="status">';
        if($session)echo esc_html(sprintf(esc_html(I18n::admin('scan_active',$language)),absint($session['completed_pages']??0),absint(count($session['queue']??array())),absint(count($session['cookies']??array())),absint(count($session['scripts']??array()))));
        elseif($interrupted)echo esc_html(sprintf(esc_html(I18n::admin('scan_interrupted',$language)),absint($interrupted['completed_pages']??0),absint(count($interrupted['queue']??array()))));
        else { $status=$r['status']??''; $statusKey=array('initial-scheduled'=>'baseline_scheduled','initial-running'=>'baseline_running','complete'=>'baseline_complete','partial'=>'scan_partial','failed'=>'baseline_failed')[$status]??'scan_none'; echo esc_html($t($statusKey)); }
        echo '</p>';
        if(!$session)self::renderScope($r,$language);
        if($last)echo '<p><strong>'.esc_html($t('scan_last')).'</strong> '.esc_html($last['time']).' &middot; '.esc_html(sprintf(esc_html(I18n::admin('scan_metrics',$language)),absint($last['pages']??0),absint($last['cookies']??0),absint($last['scripts']??0),absint($last['services']??0))).'</p>';
        $remote=get_option('pmcb_remote_catalog_status',array());if($remote){$status=$remote['status']??'';
            if($status==='complete')echo '<p class="pmcb-callout"><strong>'.esc_html($t('classification_complete')).'</strong> '.esc_html(sprintf(esc_html(I18n::admin('classification_complete_details',$language)),absint($remote['matches']),absint($remote['catalog_version']))).'</p>';
            elseif(in_array($status,array('pending','researching'),true))echo '<p class="pmcb-callout"><strong>'.esc_html($t('classification_pending')).'</strong> '.esc_html(sprintf(esc_html(I18n::admin('classification_pending_details',$language)),absint($remote['pending']??0))).'</p>';
            elseif($status==='disabled')echo '<p class="pmcb-callout">'.esc_html($t('classification_disabled')).'</p>';
            elseif($status==='processing')echo '<p class="pmcb-callout">'.esc_html($t('classification_now')).'</p>';
            elseif($status)echo '<p class="pmcb-callout"><strong>'.esc_html($t('classification_unverified')).'</strong></p>';
        }
        if(!empty($r['observation_limit_reached']))echo '<p class="pmcb-alert pmcb-alert--warning">'.esc_html($t('scan_limit')).'</p>';
        echo '<details class="pmcb-disclosure pmcb-scan-details"><summary>'.esc_html($t('last_scan_details')).'<span class="pmcb-disclosure-count">'.esc_html(sprintf(esc_html(I18n::admin('pages_count',$language)),absint($r['scanned_pages']??count($r['pages']??array())))).'</span></summary><div class="pmcb-disclosure-body">';
        foreach($r['pages']??array() as $p){
            $message=$p['message']??'';
            $map=array('Skipped: URL is not same-origin.'=>'scan_page_origin','Could not fetch the page (connection error).'=>'scan_page_connection','The response is not HTML.'=>'scan_page_not_html','Skipped: scan time limit reached.'=>'scan_page_timeout');
            if(isset($map[$message]))$message=esc_html(I18n::admin($map[$message],$language));
            elseif(preg_match('/^HTTP ([0-9]{3}) — redirects are not followed\.$/u',$message,$match))$message=sprintf(esc_html(I18n::admin('scan_page_http',$language)),(int)$match[1]);
            elseif(preg_match('/^Skipped: redirect \(HTTP ([0-9]{3})\)\.$/u',$message,$match))$message=sprintf(esc_html(I18n::admin('scan_page_redirect',$language)),(int)$match[1]);
            elseif($message==='')$message=esc_html(I18n::admin('scanned',$language));
            echo '<p><code>'.esc_html($p['url']).'</code> - '.esc_html($message).'</p>';
        }
        if(!empty($r['cookies'])){echo '<h4>'.esc_html($t('detected_cookie_names')).'</h4><ul>';foreach($r['cookies'] as $name=>$kind){$kindKey=array('script-declaration'=>'scan_kind_script','http-set-cookie'=>'scan_kind_header','browser-observed'=>'scan_kind_browser')[$kind]??null;$kind=$kindKey?esc_html(I18n::admin($kindKey,$language)):$kind;echo '<li><code>'.esc_html($name).'</code> - '.esc_html($kind).'</li>';}echo '</ul>';}
        echo '</div></details></section>';
    }

    // What the last scan did not cover: skipped pages, stored-observation limits
    // and third-party resources seen without a matching service.
    public static function renderScope($r,$language){
        $skipped=(array)($r['skipped_pages']??array());$limits=(array)($r['limits']??array());
        $unmanaged=(array)($r['unmanaged']??array());
        if(!$skipped&&!in_array(true,$limits,true)&&!$unmanaged&&($r['status']??'')!=='partial')return;
        echo '<div class="pmcb-alert pmcb-alert--warning" data-pmcb-scan-scope>';
        if(($r['status']??'')==='partial')echo '<p><strong>'.esc_html(I18n::admin('scan_partial',$language)).'</strong></p>';
        if(isset($r['scanned_pages'])&&isset($r['skipped_pages']))echo '<p>'.esc_html(sprintf(I18n::admin('scan_pages_summary',$language),absint($r['scanned_pages']),count($skipped))).'</p>';
        $notes=array();foreach(array('cookies'=>'scan_limit_cookies','scripts'=>'scan_limit_scripts','queue'=>'scan_limit_queue') as $key=>$copy)if(!empty($limits[$key]))$notes[]=I18n::admin($copy,$language);
        if($notes){echo '<ul>';foreach($notes as $note)echo '<li>'.esc_html($note).'</li>';echo '</ul>';}
        if($unmanaged)echo '<p>'.esc_html(sprintf(I18n::admin('unmanaged_resources',$language),implode(', ',array_slice(array_map('strval',$unmanaged),0,10)))).'</p>';
        if($skipped){
            echo '<details><summary>'.esc_html(I18n::admin('scan_skipped_pages',$language)).' ('.count($skipped).')</summary><ul>';
            foreach($skipped as $page){$reason=(string)($page['reason']??'');$keys=array('redirect_offsite'=>'skip_redirect_offsite','redirect_duplicate'=>'skip_redirect_duplicate','redirected'=>'skip_redirected','left_site'=>'skip_left_site','redirect_loop'=>'skip_redirect_loop','skipped_by_admin'=>'skip_skipped_by_admin');$copy=isset($keys[$reason])?I18n::admin($keys[$reason],$language):$reason;echo '<li><code>'.esc_html((string)($page['url']??'')).'</code> — '.esc_html(sprintf($copy,(string)($page['target']??''))).'</li>';}
            echo '</ul></details>';
        }
        $redirected=array_values(array_filter((array)($r['redirected_pages']??array()),'is_array'));
        if($redirected){
            echo '<details><summary>'.esc_html(I18n::admin('scan_redirected_pages',$language)).' ('.count($redirected).')</summary><ul>';
            foreach(array_slice($redirected,0,100) as $page)echo '<li><code>'.esc_html((string)($page['url']??'')).'</code> → <code>'.esc_html((string)($page['target']??'')).'</code></li>';
            echo '</ul></details>';
        }
        echo '</div>';
    }

    private static function remember($found){
        $old=get_option('pmcb_inventory',array());$ids=array_keys($found['services']);
        update_option('pmcb_inventory',array('services'=>array_values(array_unique(array_merge($old['services']??array(),$ids))),'cookies'=>array_replace($old['cookies']??array(),$found['cookies'])),false);
    }
}
