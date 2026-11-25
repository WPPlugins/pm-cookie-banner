<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

/**
 * First frame for blocked YouTube and Vimeo players. The website's server downloads the provider's preview image
 * once and serves it from its own uploads folder, so a visitor's browser contacts nobody before consent.
 * Pages only get a poster that is already stored; a missing one is fetched in the background for later views.
 */
final class Posters {
    const DIR='pmcb-posters';
    const QUEUE='pmcb_poster_queue';
    const FAILED='pmcb_poster_failed';
    const HOOK='pmcb_fetch_posters';
    const MAX_BYTES=2097152;

    public static function boot(){add_action(self::HOOK,array(__CLASS__,'fetchQueued'));}
    public static function deactivate(){wp_clear_scheduled_hook(self::HOOK);}

    /** @return array{0:string,1:string}|null [provider, id] */
    public static function parse($url){
        $url=html_entity_decode(trim((string)$url),ENT_QUOTES);
        if(strpos($url,'//')===0)$url='https:'.$url;
        $p=wp_parse_url($url);if(!$p||empty($p['host']))return null;
        $host=strtolower($p['host']);$path=(string)($p['path']??'');
        if(preg_match('~(^|\.)(youtube\.com|youtube-nocookie\.com)$~',$host)){
            if(preg_match('~^/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})~',$path,$m))return array('youtube',$m[1]);
            parse_str((string)($p['query']??''),$q);
            if(is_string($q['v']??null)&&preg_match('/^[A-Za-z0-9_-]{11}$/D',$q['v']))return array('youtube',$q['v']);
            return null;
        }
        if($host==='youtu.be'&&preg_match('~^/([A-Za-z0-9_-]{11})~',$path,$m))return array('youtube',$m[1]);
        if(preg_match('~(^|\.)vimeo\.com$~',$host)&&preg_match('~/(?:video/)?([0-9]{4,15})(?:[/?#]|$)~',$path.'/',$m))return array('vimeo',$m[1]);
        return null;
    }
    private static function paths($provider,$id){
        $up=wp_upload_dir(null,false);if(!empty($up['error']))return null;
        $name=$provider.'-'.$id.'.jpg';
        return array(trailingslashit($up['basedir']).self::DIR.'/'.$name,trailingslashit($up['baseurl']).self::DIR.'/'.$name);
    }
    /** URL of the stored first frame, or '' (then queued for the background fetch). */
    public static function url($videoUrl){
        $parsed=self::parse($videoUrl);if(!$parsed)return '';
        list($provider,$id)=$parsed;$paths=self::paths($provider,$id);if(!$paths)return '';
        if(is_file($paths[0])){
            // Same host as the site: a root-relative address works on http and https alike (proxies, CLI).
            $url=set_url_scheme($paths[1]);$host=wp_parse_url($url,PHP_URL_HOST);
            return $host&&strtolower($host)===strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST))?wp_make_link_relative($url):$url;
        }
        self::queue($provider.':'.$id);return '';
    }
    private static function queue($key){
        $failed=get_option(self::FAILED,array());if(is_array($failed)&&isset($failed[$key])&&$failed[$key]>time()-DAY_IN_SECONDS)return;
        $queue=get_option(self::QUEUE,array());if(!is_array($queue))$queue=array();
        if(in_array($key,$queue,true)||count($queue)>=50)return;
        $queue[]=$key;update_option(self::QUEUE,$queue,false);
        if(!wp_next_scheduled(self::HOOK))wp_schedule_single_event(time()+15,self::HOOK);
    }
    public static function fetchQueued(){
        $queue=get_option(self::QUEUE,array());delete_option(self::QUEUE);if(!is_array($queue))return;
        $failed=get_option(self::FAILED,array());if(!is_array($failed))$failed=array();
        foreach(array_slice($queue,0,20) as $key){
            if(!is_string($key)||!preg_match('/^(youtube:[A-Za-z0-9_-]{11}|vimeo:[0-9]{4,15})$/D',$key))continue;
            list($provider,$id)=explode(':',$key,2);
            if(self::fetch($provider,$id))unset($failed[$key]);else $failed[$key]=time();
        }
        foreach($failed as $k=>$t)if($t<time()-7*DAY_IN_SECONDS)unset($failed[$k]);
        update_option(self::FAILED,array_slice($failed,-200,null,true),false);
    }
    private static function download($url){
        $r=wp_safe_remote_get($url,array('timeout'=>8,'redirection'=>2,'limit_response_size'=>self::MAX_BYTES,'user-agent'=>'PMS-Cookie-Banner/'.VERSION.'; '.home_url('/')));
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200)return '';
        return (string)wp_remote_retrieve_body($r);
    }
    private static function image($bytes){
        if($bytes===''||strlen($bytes)>=self::MAX_BYTES)return false;
        $info=@getimagesizefromstring($bytes);
        // YouTube answers a missing maxres frame with a 120x90 grey placeholder.
        return is_array($info)&&in_array($info['mime']??'',array('image/jpeg','image/png','image/webp'),true)&&$info[0]>=320&&$info[1]>=180;
    }
    public static function fetch($provider,$id){
        $paths=self::paths($provider,$id);if(!$paths)return false;
        $bytes='';
        if($provider==='youtube'){
            foreach(array('maxresdefault','sddefault','hqdefault') as $size){$try=self::download('https://i.ytimg.com/vi/'.$id.'/'.$size.'.jpg');if(self::image($try)){$bytes=$try;break;}}
        }elseif($provider==='vimeo'){
            $json=json_decode(self::download('https://vimeo.com/api/oembed.json?width=1280&url='.rawurlencode('https://vimeo.com/'.$id)),true);
            $thumb=is_array($json)&&is_string($json['thumbnail_url']??null)?$json['thumbnail_url']:'';
            $host=strtolower((string)wp_parse_url($thumb,PHP_URL_HOST));
            if($thumb&&strpos($thumb,'https://')===0&&preg_match('~(^|\.)vimeocdn\.com$~',$host)){$try=self::download($thumb);if(self::image($try))$bytes=$try;}
        }
        if($bytes==='')return false;
        $dir=dirname($paths[0]);if(!wp_mkdir_p($dir))return false;
        if(!is_file($dir.'/index.php'))@file_put_contents($dir.'/index.php',"<?php\n// Silence is golden.\n");
        $tmp=$paths[0].'.'.wp_generate_password(8,false).'.tmp';
        if(@file_put_contents($tmp,$bytes)!==strlen($bytes)){@unlink($tmp);return false;}
        @chmod($tmp,0644);return @rename($tmp,$paths[0])?true:(@unlink($tmp)&&false);
    }
}
