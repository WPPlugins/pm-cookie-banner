<?php
namespace PMCookieBanner;
if(!defined('ABSPATH'))exit;

final class RemoteCatalog {
    const BATCH=50;
    public static function enabled(){
        $settings=get_option(OPTION,array());
        return is_array($settings)&&($settings['remote_classification_enabled']??self::defaultEnabled())===true;
    }
    /** On by default in the store Lite and Pro; the WordPress.org Lite asks the administrator first (directory guideline 7). */
    public static function defaultEnabled(){return (bool)apply_filters('pmcb_default_remote_classification',DISTRIBUTION_CHANNEL!=='wordpressorg');}
    /**
     * Cookie names and script paths leave the site without personal identifiers: a name segment made of digits or with
     * six or more digits becomes 0 (user or account numbers), a long token with digits becomes x (session hashes, IDs).
     * Prefix patterns such as wp-settings-* still match. Script addresses keep only the origin and cleaned path.
     */
    public static function safeName($name,$shortNumbers=true){
        $parts=preg_split('/([_.-])/',(string)$name,-1,PREG_SPLIT_DELIM_CAPTURE);
        foreach($parts as $i=>$part){
            if($i%2===1||$part==='')continue;
            $digits=preg_match_all('/[0-9]/',$part);
            if($digits>0&&strlen($part)>=16)$parts[$i]='x';
            elseif(($shortNumbers&&ctype_digit($part))||$digits>=6)$parts[$i]='0';
        }
        return implode('',$parts);
    }
    public static function safeScript($url){
        $p=is_string($url)&&strlen($url)<=2048?wp_parse_url($url):false;
        if(!$p||!in_array($p['scheme']??'',array('http','https'),true)||empty($p['host'])||isset($p['user'])||isset($p['pass']))return '';
        $segments=array();foreach(explode('/',(string)($p['path']??'/')) as $segment){$segment=rawurldecode($segment);$segments[]=strpos($segment,'@')!==false||ctype_digit($segment)?'0':self::safeName($segment,false);}
        return strtolower($p['scheme'].'://'.$p['host']).(isset($p['port'])?':'.(int)$p['port']:'').(implode('/',$segments)?:'/');
    }
    public static function settingsChanged($before,$after){
        if(empty($after['remote_classification_enabled'])){wp_clear_scheduled_hook(self::RETRY_HOOK);delete_option(self::RETRY_LOCK);return;}
        if(empty($before['remote_classification_enabled'])){

            Scanner::restartBaseline();
            $queue=get_option(self::PENDING,array());
            if(!empty($queue['cookies'])){self::schedule($queue);update_option(self::PENDING,$queue,false);}
        }
    }
    const PENDING='pmcb_classification_pending_v1';
    const RETRY_HOOK='pmcb_classification_retry';
    const RETRY_LOCK='pmcb_classification_retry_lock';
    const TURNED_ON='pmcb_classification_turned_on';
    const PROMPT_DISMISSED='pmcb_classification_prompt_dismissed';
    /** Store Lite and Pro: switches descriptions on once for installations that saved them off before 1.0.106. */
    public static function migrateDefault(){
        if(get_option('pmcb_classification_default_v2'))return;
        update_option('pmcb_classification_default_v2',true,false);
        if(!self::defaultEnabled())return;
        $previous=get_option(OPTION);
        if(!is_array($previous)||!array_key_exists('remote_classification_enabled',$previous)||$previous['remote_classification_enabled']===true)return;
        $s=$previous;$s['remote_classification_enabled']=true;$s['revision']=(int)($s['revision']??0)+1;
        if(update_option(OPTION,$s)){update_option(self::TURNED_ON,time(),false);self::settingsChanged($previous,$s);}
    }
    private static function choiceForm($language,$buttons){
        $html='<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="pmcb-actions"><input type="hidden" name="action" value="pmcb_classification_choice">'.wp_nonce_field('pmcb_classification_choice','_wpnonce',true,false);
        foreach($buttons as $value=>$label)$html.='<button class="button'.($value==='on'||$value==='keep'?' button-primary':'').'" name="choice" value="'.esc_attr($value).'">'.esc_html(I18n::admin($label,$language)).'</button> ';
        return $html.'</form>';
    }
    public static function enableForm($language){return self::choiceForm($language,array('on'=>'classification_turn_on'));}
    /** Plugin-page notice: confirms the one-time switch-on, or (WordPress.org Lite) asks before the first connection. */
    public static function notice(){
        if(!current_user_can('manage_options'))return;
        $language=Plugin::instance()->settings()['language'];
        if(self::enabled()&&get_option(self::TURNED_ON)){
            echo '<div class="pmcb-alert pmcb-alert--success"><p>'.esc_html(I18n::admin('classification_now_on',$language)).'</p>'.self::choiceForm($language,array('keep'=>'classification_keep','off'=>'classification_turn_off')).'</div>';
        } elseif(!self::enabled()&&!self::defaultEnabled()&&!get_option(self::PROMPT_DISMISSED)) {
            echo '<div class="pmcb-alert"><p>'.esc_html(I18n::admin('classification_ask',$language)).'</p>'.self::choiceForm($language,array('on'=>'classification_turn_on','later'=>'classification_not_now')).'</div>';
        }
    }
    public static function choice(){
        $language=Plugin::instance()->settings()['language'];
        if(!current_user_can('manage_options'))wp_die(esc_html(I18n::admin('error_permission',$language)),'',array('response'=>403));
        check_admin_referer('pmcb_classification_choice');
        $choice=sanitize_key(wp_unslash($_POST['choice']??''));
        delete_option(self::TURNED_ON);
        if($choice==='later')update_option(self::PROMPT_DISMISSED,time(),false);
        if($choice==='on'||$choice==='off'){
            $previous=get_option(OPTION);$s=Plugin::instance()->settings();$s['remote_classification_enabled']=$choice==='on';$s['revision']=(int)$s['revision']+1;
            if(!update_option(OPTION,$s)&&$previous!==$s)wp_die(esc_html(I18n::admin('save_unconfirmed',$language)),'',array('response'=>409));
            self::settingsChanged(is_array($previous)?$previous:array(),$s);
        }
        $back=wp_get_referer();
        wp_safe_redirect($back&&strpos($back,'page=pm-cookie-banner')!==false?$back:admin_url('admin.php?page=pm-cookie-banner&tab=settings'));exit;
    }
    public static function boot(){
        add_action('admin_post_pmcb_classification_choice',array(__CLASS__,'choice'));
        add_action(self::RETRY_HOOK,array(__CLASS__,'retryPending'));
        add_action('wp_ajax_pmcb_classification_status',array(__CLASS__,'ajaxStatus'));
        $queue=get_option(self::PENDING,array());
        if(!self::enabled())wp_clear_scheduled_hook(self::RETRY_HOOK);
        elseif(!empty($queue['cookies'])&&!wp_next_scheduled(self::RETRY_HOOK))self::schedule($queue);
    }
    public static function deactivate(){wp_clear_scheduled_hook(self::RETRY_HOOK);delete_option(self::RETRY_LOCK);}
    public static function scripts($found){return array_values(array_unique(array_keys($found['scripts']??array())));}
    public static function classify($found){
        if(!self::enabled()){
            self::status('disabled');
            wp_clear_scheduled_hook(self::RETRY_HOOK);
            return $found;
        }
        $cookies=array_values(array_unique(array_keys($found['cookies']??array())));$scripts=self::scripts($found);
        if(!$cookies&&!$scripts)return $found;
        // Only cleaned names and addresses are sent; answers about a cleaned name apply to every local name behind it.
        $origin=array();foreach($cookies as $cookie)$origin[self::safeName($cookie)][]=$cookie;
        $safeCookies=array_keys($origin);$safeCookies=array_map('strval',$safeCookies);
        $safeScripts=array_values(array_unique(array_filter(array_map(array(__CLASS__,'safeScript'),$scripts))));
        $client=class_exists('PMLicenseManager\\Plugin')?\PMLicenseManager\Plugin::client('pm-cookie-banner-pro'):null;
        $licensed=$client&&method_exists($client,'classify')&&(!method_exists($client,'allows')||$client->allows('classification.use'));
        // Each request carries at most BATCH cookie names and BATCH addresses, as disclosed.
        $services=array();$catalogVersion=0;$batches=max(1,(int)ceil(count($safeCookies)/self::BATCH),(int)ceil(count($safeScripts)/self::BATCH));
        for($batch=0;$batch<$batches;$batch++){
            $part=array('cookies'=>array_slice($safeCookies,$batch*self::BATCH,self::BATCH),'scripts'=>array_slice($safeScripts,$batch*self::BATCH,self::BATCH));
            $result=$licensed?$client->classify($part):AnonymousClassifier::classify($part);
            if(is_wp_error($result)){self::queue($cookies,$scripts,'retry');self::status('pending',0,0,count($cookies));return $found;}
            $valid=self::validate($result,$part['cookies']);
            if($valid===false){self::queue($cookies,$scripts,'invalid_response');self::status('invalid',0,0,count($cookies));return $found;}
            foreach($valid as $service)$services[]=self::restore($service,$origin);$catalogVersion=max($catalogVersion,(int)$result['catalog_version']);
        }
        foreach($services as $service)$found['services'][$service['id']]=$service;

        $classified=array();$matchedServices=0;
        foreach($found['services'] as $service){
            $serviceMatched=false;
            foreach($cookies as $cookie)foreach($service['cookies']??array() as $pattern){
                if($cookie===$pattern||(substr($pattern,-1)==='*'&&strpos($cookie,substr($pattern,0,-1))===0)){$classified[]=$cookie;$serviceMatched=true;break;}
            }
            if($serviceMatched)$matchedServices++;
        }
        $unmatched=array_values(array_diff($cookies,array_unique($classified)));
        self::queue($unmatched,$scripts,$unmatched?'researching':'complete');
        self::status($unmatched?'researching':'complete',$catalogVersion,$matchedServices,count($unmatched),$licensed?'licensed':'free',count($services));return $found;
    }
    private static function restore($service,$origin){
        $names=array();$details=array();
        foreach($service['cookies'] as $safe)foreach($origin[$safe]??array($safe) as $name){$names[]=$name;$details[$name]=$service['cookie_details'][$safe]??array('purpose'=>'','retention'=>'');}
        $service['cookies']=array_values(array_unique($names));$service['cookie_details']=$details;return $service;
    }
    private static function status($status,$version=0,$matches=0,$pending=0,$channel='',$added=0){update_option('pmcb_remote_catalog_status',array('status'=>$status,'time'=>current_time('mysql'),'catalog_version'=>$version,'matches'=>$matches,'added_matches'=>$added,'pending'=>$pending,'channel'=>$channel),false);}
    private static function queue($cookies,$scripts,$state){
        $cookies=array_values(array_unique(array_filter($cookies,'is_string')));
        if(!$cookies){delete_option(self::PENDING);wp_clear_scheduled_hook(self::RETRY_HOOK);return;}
        $previous=get_option(self::PENDING,array());
        $queue=array('state'=>$state,'cookies'=>$cookies,'scripts'=>array_values(array_unique($scripts)),'updated'=>time(),'attempts'=>(int)($previous['attempts']??0));
        self::schedule($queue);update_option(self::PENDING,$queue,false);
    }
    private static function schedule(&$queue){
        $attempt=max(0,(int)($queue['attempts']??0));
        $delays=($queue['state']??'')==='retry'?array(30,120,600,1800,21600):array(300,1800,21600);
        $delay=$delays[min($attempt,count($delays)-1)];$queue['next_retry']=time()+$delay;
        wp_clear_scheduled_hook(self::RETRY_HOOK);wp_schedule_single_event($queue['next_retry'],self::RETRY_HOOK);
    }
    public static function retryPending(){
        if(!self::enabled()){wp_clear_scheduled_hook(self::RETRY_HOOK);return;}
        $queue=get_option(self::PENDING,array());if(empty($queue['cookies'])||!is_array($queue['cookies']))return;
        $lock=(int)get_option(self::RETRY_LOCK,0);if($lock&&$lock>time()-120)return;
        if(!add_option(self::RETRY_LOCK,time(),'',false)){if(!wp_next_scheduled(self::RETRY_HOOK))wp_schedule_single_event(time()+30,self::RETRY_HOOK);return;}
        try{
            $queue['attempts']=(int)($queue['attempts']??0)+1;$queue['state']='processing';$queue['updated']=time();update_option(self::PENDING,$queue,false);
            self::status('processing',0,0,count($queue['cookies']));
            $found=array('services'=>array(),'cookies'=>array_fill_keys(array_values(array_filter($queue['cookies'],'is_string')),'queued'),'scripts'=>array_fill_keys(array_values(array_filter($queue['scripts']??array(),'is_string')),'queued'));
            Scanner::merge($found);
        }finally{delete_option(self::RETRY_LOCK);}
    }
    public static function ajaxStatus(){
        check_ajax_referer('pmcb_classification_status','nonce');
        if(!current_user_can('manage_options'))wp_send_json_error(array('message'=>I18n::admin('error_permission',I18n::current_language())),403);
        if(!self::enabled())wp_send_json_success(array('status'=>'disabled','pending'=>0,'retry_in'=>0,'message'=>I18n::admin('classification_disabled',Plugin::instance()->settings()['language'])));
        $queue=get_option(self::PENDING,array());$remote=get_option('pmcb_remote_catalog_status',array());$pending=count((array)($queue['cookies']??array()));$status=$pending?($remote['status']??$queue['state']??'pending'):'complete';
        $messages=array('processing'=>'classification_now','pending'=>'classification_retry_details','researching'=>'classification_researching','complete'=>'classification_local_updated','invalid'=>'classification_unverified');
        wp_send_json_success(array('status'=>$status,'pending'=>$pending,'retry_in'=>$pending?max(0,(int)($queue['next_retry']??0)-time()):0,'message'=>I18n::admin($messages[$status]??$messages['pending'],I18n::current_language())));
    }
    private static function validate($result,$observed){
        if(($result['schema']??null)!==1||!is_int($result['catalog_version']??null)||!is_array($result['services']??null)||count($result['services'])>100)return false;
        $out=array();foreach($result['services'] as $service){
            if(!is_array($service)||!preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/D',$service['id']??'')||!in_array($service['category']??'',array('necessary','preferences','analytics','marketing'),true))return false;
            foreach(array('name','provider','purpose','sale_or_sharing') as $key)if(!is_string($service[$key]??null)||strlen($service[$key])>1000)return false;
            $clean=array('id'=>$service['id'],'name'=>sanitize_text_field($service['name']),'provider'=>sanitize_text_field($service['provider']),'purpose'=>sanitize_textarea_field($service['purpose']),'category'=>$service['category'],'sale_or_sharing'=>in_array($service['sale_or_sharing'],array('yes','no','unknown'),true)?$service['sale_or_sharing']:'unknown','privacy_url'=>esc_url_raw($service['privacy_url']??'',array('https','http')),'domains'=>array(),'script_rules'=>array(),'handles'=>array(),'cookies'=>array(),'cookie_details'=>array(),'status'=>'server-classified','catalog_version'=>(int)$result['catalog_version']);
            foreach($service['domains']??array() as $domain)if(is_string($domain)&&filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))$clean['domains'][]=strtolower($domain);
            foreach($service['script_rules']??array() as $rule)if(is_array($rule)&&is_string($rule['domain']??null)&&filter_var($rule['domain'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)&&is_string($rule['path_contains']??null)&&strlen($rule['path_contains'])<=256)$clean['script_rules'][]=array('domain'=>strtolower($rule['domain']),'path_contains'=>$rule['path_contains']);
            foreach($service['handles']??array() as $handle)if(is_string($handle)&&preg_match('/^[a-z0-9_-]{1,100}$/D',$handle))$clean['handles'][]=$handle;
            foreach($service['cookies']??array() as $name){if(!is_string($name)||!in_array($name,$observed,true)||!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D',$name))return false;$clean['cookies'][]=$name;$detail=$service['cookie_details'][$name]??array();$clean['cookie_details'][$name]=array('purpose'=>sanitize_textarea_field($detail['purpose']??''),'retention'=>sanitize_text_field($detail['retention']??''));}
            $out[]=$clean;
        }return $out;
    }
    public static function script_matches($url,$service){
        $p=wp_parse_url($url);if(!$p||empty($p['host']))return false;$host=strtolower($p['host']);$path=$p['path']??'/';
        foreach($service['script_rules']??array() as $rule){$domain=strtolower($rule['domain']??'');if($domain&&($host===$domain||substr($host,-strlen('.'.$domain))==='.'. $domain)&&(!$rule['path_contains']||strpos($path,$rule['path_contains'])!==false))return true;}
        foreach($service['domains']??array() as $domain)if($host===$domain||substr($host,-strlen('.'.$domain))==='.'. $domain)return true;
        return false;
    }
}
