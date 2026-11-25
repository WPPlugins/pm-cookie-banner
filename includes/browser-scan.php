<?php
namespace PMCookieBanner;
if(!defined('ABSPATH'))exit;

final class BrowserScan {
 const SESSION='pmcb_manual_scan_session';
 const RECOMMENDED='pmcb_manual_scan_recommended';
 const TTL=14400;
 // A slow page or a background tab (browsers throttle its timers) used to end the
 // scan after 45 s. The scan tab sends a heartbeat; silence this long interrupts it.
 const IDLE=600;
 // Observations kept locally per scan. Classification still sends at most 50
 // cookie names and 50 addresses per request (RemoteCatalog::BATCH).
 const LIMIT=200;
 // Arrivals of one queued page without its scan marker before it is skipped as a redirect loop.
 const BOUNCES=3;

 public static function boot(){
  add_filter('pmcb_managed_script_handles',array(__CLASS__,'handles'));
  add_action('wp_head',array(__CLASS__,'guard'),-9998);
  add_action('wp_enqueue_scripts',array(__CLASS__,'assets'),0);
  add_action('shutdown',array(__CLASS__,'captureResponseCookies'),0);
  add_action('wp_ajax_pmcb_browser_scan_start',array(__CLASS__,'start'));
  add_action('wp_ajax_pmcb_browser_scan_context',array(__CLASS__,'context'));
  add_action('wp_ajax_pmcb_browser_scan_report',array(__CLASS__,'report'));
  add_action('wp_ajax_pmcb_browser_scan_finish',array(__CLASS__,'finish'));
  add_action('wp_ajax_pmcb_browser_scan_interrupt',array(__CLASS__,'interrupt'));
  add_action('wp_ajax_pmcb_browser_scan_skip',array(__CLASS__,'skipCurrent'));
  add_action('activated_plugin',array(__CLASS__,'recommend'));
  add_action('deactivated_plugin',array(__CLASS__,'recommend'));
  add_action('switch_theme',array(__CLASS__,'recommend'));
  add_action('upgrader_process_complete',array(__CLASS__,'recommend'),10,0);
  add_action('admin_notices',array(__CLASS__,'reminderNotice'));
  if(!get_option('pmcb_manual_scan_v1')){
   wp_clear_scheduled_hook('pmcb_scan_site');
   update_option('pmcb_manual_scan_v1',true,false);
  }
 }

 public static function handles($handles){foreach(Plugin::instance()->settings()['services'] as $service)foreach($service['handles']??array() as $handle)$handles[$handle]=$service['id'];return $handles;}

 public static function guard(){
  if(is_admin()||!Plugin::instance()->settings()['enabled'])return;
  $rules=array();foreach(Plugin::runtime_services() as $service){
   if(!is_array($service)||empty($service['id'])||empty($service['category'])||(empty($service['cookies'])&&empty($service['domains'])&&empty($service['script_rules'])))continue;
   $rule=array('id'=>(string)$service['id'],'category'=>(string)$service['category'],'cookies'=>array_values((array)($service['cookies']??array())));
   if(Plugin::loads_before_consent($service)){$rules[]=$rule;continue;}
   if(!empty($service['domains']))$rule['domains']=array_values(array_filter((array)$service['domains'],'is_string'));
   if(!empty($service['script_rules']))$rule['script_rules']=array_values(array_map(static function($r){return array('domain'=>(string)($r['domain']??''),'path_contains'=>(string)($r['path_contains']??''));},array_filter((array)$service['script_rules'],'is_array')));
   $rules[]=$rule;
  }
  // Print only our dependency-free early guard. wp_print_scripts() would fire the
  // global print lifecycle before wp_enqueue_scripts, skipping later head localization.
  wp_print_inline_script_tag('window.pmcbCookieRules='.wp_json_encode($rules,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';',array('id'=>'pmcb-cookie-guard-js-before'));
  wp_print_script_tag(array('id'=>'pmcb-cookie-guard-js','src'=>add_query_arg('ver',VERSION,plugins_url('../assets/cookie-guard.js',__FILE__))));
 }

 public static function pending($services){$queue=get_option(RemoteCatalog::PENDING,array());return is_array($queue)?array_values((array)($queue['cookies']??array())):array();}

 public static function notice(){
  if(!current_user_can('manage_options'))return;
  if(!RemoteCatalog::enabled())return;
  $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
  $pending=self::pending(Plugin::instance()->settings()['services']);if(!$pending)return;
  $remote=get_option('pmcb_remote_catalog_status',array());$status=$remote['status']??'pending';
  if($status==='processing'){$title='classification_now';$message='classification_applied_soon';}
  elseif($status==='researching'){$title='classification_researching';$message='classification_background';}
  else{$title='classification_retry';$message='classification_retry_details';}
  echo '<div class="pmcb-alert pmcb-callout" role="status" data-pmcb-classification-notice><p><strong data-pmcb-classification-title>'.esc_html($t($title)).'</strong> <span data-pmcb-classification-message>'.esc_html($t($message)).' '.esc_html(sprintf(esc_html(I18n::admin('classification_private_count',$language)),count($pending))).'</span></p></div>';
 }

 public static function recommend(){
  if(defined('WP_INSTALLING')&&WP_INSTALLING)return;
  update_option(self::RECOMMENDED,array('time'=>time()),false);
 }

 public static function recommended(){return (bool)get_option(self::RECOMMENDED,false);}

 public static function reminderNotice(){
  if(!current_user_can('manage_options'))return;
  $screen=function_exists('get_current_screen')?get_current_screen():null;
  if(!$screen||strpos((string)$screen->id,'pm-cookie-banner')===false)return;
  $language=Plugin::instance()->settings()['language'];$t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
  $interrupted=self::interruptedSession();if($interrupted){echo '<div class="notice notice-warning"><p><strong>PMS Cookie Banner:</strong> '.esc_html($t('scan_interrupted_notice')).' <a href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=services')).'">'.esc_html($t('scan_again')).'</a>.</p></div>';return;}
  if(!self::recommended())return;
  echo '<div class="notice notice-info"><p><strong>PMS Cookie Banner:</strong> '.esc_html($t('scan_changed_notice')).' <a href="'.esc_url(admin_url('admin.php?page=pm-cookie-banner&tab=services')).'">'.esc_html($t('open_scanner')).'</a>.</p></div>';
 }

 private static function storedSession(){
  $session=get_option(self::SESSION,array());
  if(!is_array($session)||!in_array($session['status']??'',array('active','interrupted'),true))return array();
  if((int)($session['scope_version']??0)!==Scanner::SCOPE_VERSION){
   $session['status']='interrupted';$session['interrupted_at']=time();$session['interruption_reason']='scan_scope_updated';
   $session['scope_version']=Scanner::SCOPE_VERSION;update_option(self::SESSION,$session,false);
  }
  if((int)($session['expires']??0)<time()){
   delete_option(self::SESSION);
   return array();
  }
  return $session;
 }

 private static function rawSession(){
  $session=self::storedSession();if(!$session||($session['status']??'')!=='active')return array();
  if((int)($session['last_activity']??0)<time()-self::IDLE){$session=self::markInterrupted($session,'idle');update_option(self::SESSION,$session,false);return array();}
  return $session;
 }

 public static function activeSession(){
  $session=self::rawSession();
  if(!$session||!current_user_can('manage_options')||(int)($session['user_id']??0)!==get_current_user_id())return array();
  return $session;
 }

 // The scan tab is still open after an idle interruption (for example it slept in
 // the background): continue from the same page instead of failing.
 private static function resumeIdle(){
  $session=self::storedSession();
  if(!$session||($session['status']??'')!=='interrupted'||($session['interruption_reason']??'')!=='idle'||(int)($session['user_id']??0)!==get_current_user_id())return array();
  $index=(int)($session['current_index']??0);if($index>=count($session['queue']??array()))return array();
  $session['status']='active';$session['last_activity']=time();unset($session['interruption_reason']);
  if(isset($session['interruptions'][$index]))$session['interruptions'][$index]=max(0,(int)$session['interruptions'][$index]-1);
  update_option(self::SESSION,$session,false);
  return $session;
 }

 public static function hasActiveSession(){return (bool)self::rawSession();}
 public static function interruptedSession(){
  $session=self::storedSession();if(!$session||($session['status']??'')!=='interrupted'||!current_user_can('manage_options')||(int)($session['user_id']??0)!==get_current_user_id())return array();return $session;
 }

 public static function isActive(){return (bool)self::activeSession();}

 public static function assets(){
  if(is_admin()||!self::isActive())return;
  wp_enqueue_script('pmcb-browser-scan',plugins_url('../assets/browser-scan.js',__FILE__),array(),VERSION,false);
  wp_add_inline_script('pmcb-browser-scan','window.pmcbBrowserScanUrl='.wp_json_encode(admin_url('admin-ajax.php')).';window.pmcbBrowserScanContextNonce='.wp_json_encode(wp_create_nonce('pmcb_browser_scan_context')).';','before');
  $language=Plugin::instance()->settings()['language']??'en';
  $keys=array('runtime_counts','runtime_scanning','runtime_saving','runtime_classifying','runtime_finish_error','runtime_page_error','runtime_retry','runtime_try_again','runtime_keep_open','runtime_warning','runtime_no_scan','runtime_skip');
  $labels=array();foreach($keys as $key)$labels[$key]=esc_html(I18n::admin($key,$language));
  wp_add_inline_script('pmcb-browser-scan','window.pmcbBrowserScanI18n='.wp_json_encode($labels,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';','before');
 }

 private static function requireAdmin($nonceAction,$nonceField='nonce'){
  nocache_headers();
  if(!current_user_can('manage_options'))wp_send_json_error(array('message'=>I18n::error('Permission denied.')),403);
  check_ajax_referer($nonceAction,$nonceField);
 }

 public static function start(){
  self::requireAdmin('pmcb_browser_scan_start');
  $existing=self::storedSession();
  if($existing&&(int)($existing['user_id']??0)!==get_current_user_id())wp_send_json_error(array('message'=>I18n::error('Another administrator is already running a scan.')),409);
  if($existing&&($existing['status']??'')==='interrupted'&&(int)($existing['current_index']??0)<count($existing['queue']??array())){
   $existing['status']='active';$existing['last_activity']=time();$existing=self::prepareCurrent($existing);
   update_option(self::SESSION,$existing,false);
   wp_send_json_success(array('scan_url'=>self::scanUrl($existing,(int)$existing['current_index']),'expires'=>$existing['expires'],'pages'=>count($existing['queue']),'resumed'=>true));
  }
  $static=Scanner::run(false);
  if(is_wp_error($static))wp_send_json_error(array('message'=>$static->get_error_message()),409);
  $urls=Scanner::browserUrls(500);if(!$urls)wp_send_json_error(array('message'=>I18n::error('No public pages are available for the runtime scan.')),409);
  $session=array(
   'status'=>'active','user_id'=>get_current_user_id(),'started'=>time(),'expires'=>time()+self::TTL,'last_activity'=>time(),
   'scope_version'=>Scanner::SCOPE_VERSION,
   'pages'=>$static['pages']??array(),'services'=>array_values((array)($static['services']??array())),
   'cookies'=>array_slice((array)($static['cookies']??array()),0,self::LIMIT,true),
   'scripts'=>array_slice((array)($static['scripts']??array()),0,self::LIMIT,true),
   'queue'=>$urls,'current_index'=>0,'completed_pages'=>0,'queue_limit_reached'=>count($urls)>=500,
   'skipped'=>array(),'overflow'=>array('cookies'=>count((array)($static['cookies']??array()))>self::LIMIT,'scripts'=>count((array)($static['scripts']??array()))>self::LIMIT),
  );
  $session=self::prepareCurrent($session);
  update_option(self::SESSION,$session,false);
  $report=$static;$report['status']='collecting';$report['message']='Representative-page runtime scan is active. Keep its browser tab open until every queued page is complete.';
  update_option(Scanner::REPORT,$report,false);
  wp_send_json_success(array('scan_url'=>self::scanUrl($session,0),'expires'=>$session['expires'],'pages'=>count($urls)));
 }

 private static function scanUrl($session,$index){$url=$session['queue'][$index]??home_url('/');return add_query_arg(array('pmcb_scan'=>'1','pmcb_runtime_page'=>(int)$index),$url);}

 private static function postedIndex(){
  $raw=isset($_POST['page_index']) && is_string($_POST['page_index']) ? sanitize_text_field(wp_unslash($_POST['page_index'])) : null;
  if (!is_string($raw) || !preg_match('/^[0-9]{1,4}$/D', $raw)) return -1;
  return absint($raw);
 }

 public static function context(){
  nocache_headers();
  if(!current_user_can('manage_options'))wp_send_json_error(array('message'=>I18n::error('Permission denied.')),403);
  if(!check_ajax_referer('pmcb_browser_scan_context','nonce',false))wp_send_json_error(array('message'=>I18n::error('Permission denied.')),403);
  $session=self::activeSession()?:self::resumeIdle();
  if(!$session)wp_send_json_error(array('message'=>I18n::error('No full runtime scan is active.')),409);
  $index=(int)($session['current_index']??0);
  $postedIndex=self::postedIndex();
  if($postedIndex!==$index){
   // Progress comes from this administrator's session, never from the URL. A page that
   // arrives without its scan marker was redirected inside the site (the redirect dropped
   // the query): scan it as the current page instead of sending the browser back, which
   // looped when the redirect always applies. Repeated arrivals end in a skip.
   $session['bounces'][$index]=(int)($session['bounces'][$index]??0)+1;$landed=self::landedUrl();
   if($session['bounces'][$index]>self::BOUNCES){$session=self::prepareCurrent(self::skip($session,'redirect_loop',$landed));}
   elseif($postedIndex===-1){$session['landed'][$index]=$landed;$session['last_activity']=time();update_option(self::SESSION,$session,false);self::sendState($session);}
   $session['last_activity']=time();update_option(self::SESSION,$session,false);
   if((int)$session['current_index']>=count($session['queue']??array()))wp_send_json_success(array('done'=>true,'finish_nonce'=>wp_create_nonce('pmcb_browser_scan_finish'),'admin_url'=>admin_url('admin.php?page=pm-cookie-banner&tab=services')));
   wp_send_json_success(array('redirect_url'=>self::scanUrl($session,(int)$session['current_index'])));
  }
  // Called again by the open scan tab as a heartbeat.
  $session['last_activity']=time();update_option(self::SESSION,$session,false);
  self::sendState($session);
 }

 private static function sendState($session){
  wp_send_json_success(array(
   'nonce'=>wp_create_nonce('pmcb_browser_scan'),'finish_nonce'=>wp_create_nonce('pmcb_browser_scan_finish'),
   'interrupt_nonce'=>wp_create_nonce('pmcb_browser_scan_interrupt'),
   'admin_url'=>admin_url('admin.php?page=pm-cookie-banner&tab=services'),'expires'=>(int)$session['expires'],
   'cookies'=>count($session['cookies']??array()),'scripts'=>count($session['scripts']??array()),
   'page_index'=>(int)($session['current_index']??0),'pages_total'=>count($session['queue']??array()),'completed_pages'=>(int)($session['completed_pages']??0)
  ));
 }

 // Where the browser actually is, for the report only: same site, path without query.
 private static function landedUrl(){
  $raw=isset($_POST['page_url'])&&is_string($_POST['page_url'])?esc_url_raw(wp_unslash($_POST['page_url'])):'';
  $parts=$raw!==''?wp_parse_url($raw):false;
  if(!$parts||empty($parts['host'])||!self::isOwnHost($parts['host'],self::ownHost()))return '';
  return substr(($parts['scheme']??'https').'://'.$parts['host'].($parts['path']??'/'),0,500);
 }

 // The administrator can move past a page that keeps failing; the skip is recorded in the report.
 public static function skipCurrent(){
  self::requireAdmin('pmcb_browser_scan');
  $session=self::activeSession();if(!$session)wp_send_json_error(array('message'=>I18n::error('The runtime scan has expired or was interrupted.')),409);
  if(self::postedIndex()!==(int)($session['current_index']??0))wp_send_json_error(array('message'=>I18n::error('The runtime scan has expired or was interrupted.')),409);
  $session=self::prepareCurrent(self::skip($session,'skipped_by_admin',self::landedUrl()));$session['last_activity']=time();
  update_option(self::SESSION,$session,false);$done=(int)$session['current_index']>=count($session['queue']??array());
  wp_send_json_success(array('done'=>$done,'next_url'=>$done?'':self::scanUrl($session,(int)$session['current_index'])));
 }

 // The site's own files are not third-party services; counting them used to fill
 // the observation limit before any external provider was recorded.
 public static function ownHost(){return function_exists('home_url')?strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST)):'';}
 public static function isOwnHost($host,$own){$host=strtolower((string)$host);$bare=preg_replace('/^www\./','',$own);return $own!==''&&($host===$own||preg_replace('/^www\./','',$host)===$bare);}

 public static function decodeObservation($raw){
  if(!is_string($raw)||strlen($raw)>65536||substr(ltrim($raw),0,1)!=='{')return new \WP_Error('pmcb_observation','Invalid observation.');
  $decoded=json_decode($raw,false,8);
  if(json_last_error()!==JSON_ERROR_NONE||!is_object($decoded))return new \WP_Error('pmcb_observation','Invalid observation.');
  $data=get_object_vars($decoded);
  foreach(array('cookies','scripts') as $field){
   if(!array_key_exists($field,$data))continue;
   if(!is_array($data[$field])||array_values($data[$field])!==$data[$field])return new \WP_Error('pmcb_observation','Invalid observation.');
   foreach(array_slice($data[$field],0,self::LIMIT) as $value)if(!is_string($value))return new \WP_Error('pmcb_observation','Invalid observation.');
  }
  return self::normalize($data);
 }

 public static function normalize($data){
  $out=array('services'=>array(),'cookies'=>array(),'scripts'=>array());
  if(!is_array($data))return $out;
  foreach(array_slice(is_array($data['cookies']??null)?$data['cookies']:array(),0,self::LIMIT) as $name){
   if(is_string($name)&&preg_match('/^[A-Za-z0-9_.-]{1,128}$/D',$name)&&!preg_match('/^(wordpress_|wp-settings)/',$name))$out['cookies'][$name]='browser-observed';
  }
  $own=self::ownHost();
  foreach(array_slice(is_array($data['scripts']??null)?$data['scripts']:array(),0,self::LIMIT) as $src){
   if(!is_string($src)||strlen($src)>2048)continue;$p=wp_parse_url($src);
   if(!$p||!in_array($p['scheme']??'',array('http','https'),true)||empty($p['host'])||isset($p['user'])||isset($p['pass'])||self::isOwnHost($p['host'],$own))continue;
   $clean=esc_url_raw(strtolower($p['scheme'].'://'.$p['host']).(isset($p['port'])?':'.(int)$p['port']:'').($p['path']??'/'),array('http','https'));if($clean!=='')$out['scripts'][$clean]='browser-observed';
  }
  $overflow=$data['overflow']??array();if(is_object($overflow))$overflow=get_object_vars($overflow);
  foreach(array('cookies','scripts') as $field){
   $raw=is_array($data[$field]??null)?$data[$field]:array();
   if(count($raw)>self::LIMIT||(is_array($overflow)&&($overflow[$field]??false)===true))$out['overflow'][$field]=true;
  }
  return $out;
 }

 public static function combine($session,$found){
  foreach(array('cookies','scripts') as $field){
   $all=array_replace((array)($session[$field]??array()),(array)($found[$field]??array()));
   if(count($all)>self::LIMIT||!empty($found['overflow'][$field]))$session['overflow'][$field]=true;
   $session[$field]=array_slice($all,0,self::LIMIT,true);
  }
  $session['last_activity']=time();
  return $session;
 }

 private static function append($found){
  $session=self::activeSession();if(!$session)return false;
  update_option(self::SESSION,self::combine($session,$found),false);
  return true;
 }

 public static function report(){
  self::requireAdmin('pmcb_browser_scan');
  if(get_transient('pmcb_browser_scan_rate_'.get_current_user_id()))wp_send_json_error(array('message'=>I18n::error('Please wait before sending another observation.')),429);
  $raw=isset($_POST['report'])&&is_string($_POST['report'])?wp_unslash($_POST['report']):null;if(!is_string($raw)||strlen($raw)>65536)wp_send_json_error(null,413);
  $found=self::decodeObservation($raw);if(is_wp_error($found))wp_send_json_error(null,400);
  set_transient('pmcb_browser_scan_rate_'.get_current_user_id(),1,3);
  $session=self::activeSession()?:self::resumeIdle();if(!$session)wp_send_json_error(array('message'=>I18n::error('The runtime scan has expired or was interrupted.')),409);
  $session=self::combine($session,$found);$advance=isset($_POST['advance']) && is_string($_POST['advance']) && sanitize_text_field(wp_unslash($_POST['advance']))==='1';$postedIndex=self::postedIndex();
  if($advance&&$postedIndex===(int)($session['current_index']??0)){$session['completed_pages']=(int)($session['completed_pages']??0)+1;$session['current_index']=$postedIndex+1;$session=self::prepareCurrent($session);}
  update_option(self::SESSION,$session,false);$done=(int)$session['current_index']>=count($session['queue']??array());
  wp_send_json_success(array('cookies'=>count($session['cookies']??array()),'scripts'=>count($session['scripts']??array()),'completed_pages'=>(int)$session['completed_pages'],'pages_total'=>count($session['queue']??array()),'done'=>$done,'next_url'=>$done?'':self::scanUrl($session,(int)$session['current_index'])));
 }

 public static function interrupt(){
  self::requireAdmin('pmcb_browser_scan_interrupt');$session=self::activeSession();if(!$session)wp_send_json_success(array('interrupted'=>false));
  update_option(self::SESSION,self::markInterrupted($session),false);wp_send_json_success(array('interrupted'=>true));
 }

 // Remember where the browser stopped. Leaving the site twice on the same page
 // (for example a JavaScript redirect to another domain) skips that page on resume.
 public static function markInterrupted($session,$reason='left'){
  $index=(int)($session['current_index']??0);
  $session['status']='interrupted';$session['interrupted_at']=time();$session['interruption_reason']=$reason;
  $session['interruptions'][$index]=(int)($session['interruptions'][$index]??0)+1;
  return $session;
 }

 // Classify an HTTP redirect for the runtime queue: stay inside the scanned origin
 // or skip the page. Never follow it to another host.
 public static function redirectDecision($from,$location,$home,$queue){
  $base=wp_parse_url($home);$source=wp_parse_url($from);
  if(!is_string($location)||$location==='')return array('skip'=>'redirect_offsite','target'=>'');
  if(strpos($location,'//')===0)$location=($source['scheme']??'https').':'.$location;
  elseif(!preg_match('~^https?://~i',$location))$location=($source['scheme']??'https').'://'.($source['host']??'').(isset($source['port'])?':'.$source['port']:'').(substr($location,0,1)==='/'?$location:'/'.$location);
  $target=wp_parse_url($location);
  if(!$target||empty($target['host']))return array('skip'=>'redirect_offsite','target'=>'');
  $sameOrigin=strtolower($target['host'])===strtolower($base['host']??'')&&($target['scheme']??'')===($base['scheme']??'')&&(int)($target['port']??0)===(int)($base['port']??0);
  if(!$sameOrigin)return array('skip'=>'redirect_offsite','target'=>strtolower($target['host']));
  $clean=strtok($location,'#');
  foreach((array)$queue as $queued)if(rtrim(strtok((string)$queued,'?'),'/')===rtrim(strtok($clean,'?'),'/'))return array('skip'=>'redirect_duplicate','target'=>'');
  return array('replace'=>$clean);
 }

 // Loopback check with the administrator's own cookies, so the page is judged as
 // the scanning browser will see it. A failed check never skips a page.
 public static function probe($url){
  $cookies=array();foreach($_COOKIE as $name=>$value)if(is_string($name)&&is_string($value))$cookies[]=new \WP_Http_Cookie(array('name'=>$name,'value'=>$value));
  $response=wp_remote_get($url,array('timeout'=>5,'redirection'=>0,'limit_response_size'=>4096,'cookies'=>$cookies,'headers'=>array('X-PMCB-Scan'=>'1'),'user-agent'=>'PMCookieBanner-SiteScan/1.0'));
  if(is_wp_error($response))return array();
  $code=(int)wp_remote_retrieve_response_code($response);
  if($code<300||$code>=400)return array();
  return array('code'=>$code,'location'=>(string)wp_remote_retrieve_header($response,'location'));
 }

 private static function skip($session,$reason,$target=''){
  $index=(int)($session['current_index']??0);
  if(count((array)($session['skipped']??array()))<100)$session['skipped'][]=array('url'=>(string)($session['queue'][$index]??''),'reason'=>$reason,'target'=>$target);
  $session['current_index']=$index+1;$session['completed_pages']=(int)($session['completed_pages']??0)+1;
  return $session;
 }

 // Move past pages that redirect away before the browser is sent to them.
 public static function prepareCurrent($session,$probe=null){
  $probe=$probe?:array(__CLASS__,'probe');
  for($checks=0;$checks<10;$checks++){
   $index=(int)($session['current_index']??0);$url=$session['queue'][$index]??null;
   if(!is_string($url))break;
   if((int)($session['interruptions'][$index]??0)>=2){$session=self::skip($session,'left_site');continue;}
   $result=call_user_func($probe,$url);
   if(empty($result['location'])&&empty($result['code']))break;
   $decision=self::redirectDecision($url,$result['location']??'',home_url('/'),array_merge(array_slice((array)$session['queue'],0,$index),array_slice((array)$session['queue'],$index+1)));
   if(isset($decision['replace'])&&empty($session['replaced'][$index])){$session['queue'][$index]=$decision['replace'];$session['replaced'][$index]=true;continue;}
   $session=self::skip($session,$decision['skip']??'redirected',$decision['target']??'');
  }
  return $session;
 }

 // Third-party hosts observed during the scan that no service covers, so they
 // would load without waiting for consent.
 public static function unmanaged($urls,$services,$home){
  $site=strtolower((string)wp_parse_url($home,PHP_URL_HOST));$hosts=array();
  foreach((array)$urls as $url){
   $host=strtolower((string)wp_parse_url((string)$url,PHP_URL_HOST));
   if($host===''||$host===$site||isset($hosts[$host]))continue;
   $covered=false;foreach((array)$services as $service)if(is_array($service)&&RemoteCatalog::script_matches((string)$url,$service)){$covered=true;break;}
   if(!$covered)$hosts[$host]=true;
  }
  return array_slice(array_keys($hosts),0,20);
 }

 // Scope of the finished scan, reported instead of a plain "complete".
 public static function summary($session){
  $skipped=array_values((array)($session['skipped']??array()));
  $limits=array('cookies'=>!empty($session['overflow']['cookies']),'scripts'=>!empty($session['overflow']['scripts']),'queue'=>!empty($session['queue_limit_reached']));
  $processed=(int)($session['completed_pages']??0);
  $redirected=array();foreach((array)($session['landed']??array()) as $i=>$target)if(is_string($target)&&$target!==''&&isset($session['queue'][$i]))$redirected[]=array('url'=>(string)$session['queue'][$i],'target'=>$target);
  return array('status'=>($skipped||in_array(true,$limits,true))?'partial':'complete','scanned_pages'=>max(0,$processed-count($skipped)),'skipped_pages'=>$skipped,'redirected_pages'=>array_slice($redirected,0,100),'limits'=>$limits);
 }

 public static function captureResponseCookies(){
  if(!self::isActive())return;
  $names=array();
  foreach(headers_list() as $header){
   if(!is_string($header)||!preg_match('/^Set-Cookie:\s*([A-Za-z0-9_.-]{1,128})=/i',$header,$match))continue;
   $names[]=$match[1];
  }
  if($names)self::append(self::normalize(array('cookies'=>$names)));
 }

 private static function foundFromSession($session){
  $found=array('services'=>array(),'cookies'=>(array)($session['cookies']??array()),'scripts'=>(array)($session['scripts']??array()));
  $catalog=apply_filters('pmcb_services',Plugin::instance()->settings()['services']);
  foreach((array)($session['services']??array()) as $id)foreach($catalog as $service)if(($service['id']??'')===$id){$found['services'][$id]=$service;break;}
  return $found;
 }

 public static function finish(){
  self::requireAdmin('pmcb_browser_scan_finish');
 $session=self::activeSession();
  if(!$session)wp_send_json_error(array('message'=>I18n::error('The full runtime scan is no longer active.')),409);
  if((int)($session['completed_pages']??0)<count($session['queue']??array()))wp_send_json_error(array('message'=>I18n::error('Every queued page must be visited before the scan can be classified.')),409);
 $raw=!isset($_POST['report'])?'':(is_string($_POST['report'])?wp_unslash($_POST['report']):null);
 if ($raw === null) wp_send_json_error(array('message'=>I18n::error('Invalid final observation.')),400);
  if(is_string($raw)&&$raw!==''){
   if(strlen($raw)>65536)wp_send_json_error(array('message'=>I18n::error('The final observation is too large.')),413);
   $found=self::decodeObservation($raw);if(is_wp_error($found))wp_send_json_error(array('message'=>I18n::error('The final observation is invalid.')),400);
   $session=self::combine($session,$found);update_option(self::SESSION,$session,false);
  }
  $found=self::foundFromSession($session);
  $merged=Scanner::merge($found);
  if(is_wp_error($merged))wp_send_json_error(array('message'=>$merged->get_error_message()),409);
  $remote=get_option('pmcb_remote_catalog_status',array());
  $report=get_option(Scanner::REPORT,array());
  $report=array_merge(is_array($report)?$report:array(),$merged,array(
   'message'=>I18n::error('Full runtime scan complete. Observations were sent to PMS for signed classification. If a result is temporarily unavailable, automatic background checks continue without administrator action.'),
   'finished'=>current_time('mysql'),'cookies'=>$found['cookies'],'scripts'=>$found['scripts'],
   'services'=>array_keys($found['services']),'classification_status'=>$remote['status']??'not_requested'
  ),self::summary($session),array('unmanaged'=>self::unmanaged(array_keys((array)$found['scripts']),Plugin::runtime_services(),home_url('/'))));
  unset($report['observation_limit_reached']);
  update_option(Scanner::REPORT,$report,false);
  update_option('pmcb_browser_scan_last',array(
   'time'=>current_time('mysql'),'cookies'=>count($found['cookies']),'scripts'=>count($found['scripts']),
   'services'=>(int)($remote['matches']??count($found['services'])),'pages'=>(int)self::summary($session)['scanned_pages']
  ),false);
  delete_option(self::SESSION);delete_option(self::RECOMMENDED);
  wp_send_json_success(array('admin_url'=>admin_url('admin.php?page=pm-cookie-banner&tab=services'),'report'=>$report));
 }
}
