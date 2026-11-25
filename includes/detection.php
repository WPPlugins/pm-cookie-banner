<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Detection {
    const SEEN='pmcb_embeds_seen';

    // Built-in video embeds. They join the visitor configuration only after the
    // site output has shown them, so unused providers are never disclosed.
    public static function catalog() {
        $language=I18n::current_language();
        $retention=I18n::admin('embed_retention',$language);
        $generic=static function($id,$name,$provider,$category,$privacy,$domains,$markers,$sample,$extra=array())use($language,$retention){
            return array_merge(array('id'=>$id,'name'=>$name,'provider'=>$provider,'purpose'=>sprintf(I18n::admin('embed_generic_purpose',$language),$name),'category'=>$category,'sale_or_sharing'=>'unknown','privacy_url'=>$privacy,'retention'=>$retention,'domains'=>$domains,'cookies'=>array(),'markers'=>$markers,'sample'=>$sample,'status'=>'configured','origin'=>'builtin'),$extra);
        };
        return array(
            array('id'=>'youtube','name'=>'YouTube','provider'=>'Google Ireland Limited','purpose'=>I18n::admin('embed_youtube_purpose',$language),'category'=>'marketing','sale_or_sharing'=>'unknown','privacy_url'=>'https://policies.google.com/privacy','retention'=>$retention,'domains'=>array('youtube.com','youtube-nocookie.com','youtu.be','ytimg.com'),'cookies'=>array('YSC','VISITOR_INFO1_LIVE','VISITOR_PRIVACY_METADATA'),'storage'=>array(array('type'=>'local','key'=>'yt-*'),array('type'=>'session','key'=>'yt-*')),'markers'=>array('youtube.com/embed','youtube-nocookie.com/embed','youtube.com/iframe_api','youtube_url'),'sample'=>'https://www.youtube.com/embed/x','status'=>'configured','origin'=>'builtin'),
            array('id'=>'vimeo','name'=>'Vimeo','provider'=>'Vimeo.com, Inc.','purpose'=>I18n::admin('embed_vimeo_purpose',$language),'category'=>'analytics','sale_or_sharing'=>'unknown','privacy_url'=>'https://vimeo.com/privacy','retention'=>$retention,'domains'=>array('player.vimeo.com','vimeo.com','vimeocdn.com'),'cookies'=>array('vuid'),'markers'=>array('player.vimeo.com','vimeo_url'),'sample'=>'https://player.vimeo.com/video/1','status'=>'configured','origin'=>'builtin'),
            // Path rules keep reCAPTCHA and other www.google.com services untouched.
            $generic('google-maps','Google Maps','Google Ireland Limited','marketing','https://policies.google.com/privacy',array('maps.googleapis.com','maps.google.com'),array('google.com/maps/embed','maps.google.com/maps','maps.googleapis.com/maps/api'),'https://www.google.com/maps/embed?pb=x',array('script_rules'=>array(array('domain'=>'google.com','path_contains'=>'/maps')))),
            $generic('spotify','Spotify','Spotify AB','marketing','https://www.spotify.com/legal/privacy-policy/',array('open.spotify.com','embed.spotify.com'),array('open.spotify.com/embed'),'https://open.spotify.com/embed/track/x'),
            $generic('soundcloud','SoundCloud','SoundCloud Global Limited & Co. KG','marketing','https://soundcloud.com/pages/privacy',array('w.soundcloud.com'),array('w.soundcloud.com/player'),'https://w.soundcloud.com/player/'),
            $generic('calendly','Calendly','Calendly LLC','preferences','https://calendly.com/legal/privacy-notice',array('calendly.com'),array('assets.calendly.com','calendly-inline-widget'),'https://assets.calendly.com/assets/external/widget.js'),
            $generic('instagram','Instagram','Meta Platforms Ireland Limited','marketing','https://privacycenter.instagram.com/policy',array('instagram.com'),array('instagram.com/embed.js','instagram-media'),'https://www.instagram.com/embed.js'),
            $generic('x-embed','X (Twitter)','X Corp.','marketing','https://x.com/en/privacy',array('platform.twitter.com','platform.x.com','syndication.twitter.com'),array('platform.twitter.com/widgets.js','twitter-tweet'),'https://platform.twitter.com/widgets.js'),
            $generic('tiktok-embed','TikTok','TikTok Technology Limited','marketing','https://www.tiktok.com/legal/privacy-policy-eea',array('www.tiktok.com'),array('tiktok.com/embed','tiktok-embed'),'https://www.tiktok.com/embed.js'),
        );
    }
    public static function seen() {
        $seen=get_option(self::SEEN,array());
        return is_array($seen)?$seen:array();
    }
    private static function remember($ids) {
        $seen=self::seen();$new=array_diff($ids,array_keys($seen));
        if(!$new)return;
        foreach($new as $id)$seen[$id]=time();
        update_option(self::SEEN,$seen,false);
    }
    public static function start() {
        if(is_admin()||is_feed()||is_robots()||is_trackback()||!Plugin::instance()->settings()['enabled'])return;
        if (function_exists('wp_start_template_enhancement_output_buffer')) {
            add_filter('wp_template_enhancement_output_buffer', array(__CLASS__, 'transform'), 10);
        }
    }
    public static function transform($html) {
        if(stripos($html,'<html')===false)return $html;
        $services=array();
        foreach(array_merge(apply_filters('pmcb_services',Plugin::instance()->settings()['services']),Plugin::default_services(),self::catalog()) as $service)if(!isset($services[$service['id']]))$services[$service['id']]=$service;
        $markers=array();
        foreach(self::catalog() as $embed)foreach($embed['markers'] as $marker)if(stripos($html,$marker)!==false){$markers[]=$embed['id'];break;}
        $match=static function($url)use($services){foreach($services as $service)if(RemoteCatalog::script_matches(strpos($url,'//')===0?'https:'.$url:$url,$service))return $service;return null;};
        $parser=new \WP_HTML_Tag_Processor($html);$found=array();
        while($parser->next_tag()) {
            $tag=$parser->get_tag();
            if($tag==='IFRAME') {
                $src=(string)$parser->get_attribute('src');
                if($src===''||$parser->get_attribute('data-pmcb-src')!==null)continue;
                $matched=$match($src);
                if(!$matched||$matched['category']==='necessary'||Plugin::loads_before_consent($matched))continue;
                $parser->set_attribute('data-pmcb-src',$src);$parser->remove_attribute('src');
                $parser->set_attribute('data-pmcb-category',$matched['category']);
                $parser->set_attribute('data-pmcb-service',$matched['id']);
                $poster=Posters::url($src);if($poster)$parser->set_attribute('data-pmcb-poster',$poster);
                $found[$matched['id']]=($found[$matched['id']]??0)+1;
                continue;
            }
            // Elementor video widgets build their player in JavaScript; the stored first frame goes on the widget.
            if($tag==='DIV'&&!$parser->is_tag_closer()&&$parser->has_class('elementor-widget-video')&&$parser->get_attribute('data-pmcb-poster')===null){
                $settings=json_decode(html_entity_decode((string)$parser->get_attribute('data-settings'),ENT_QUOTES),true);
                $video=is_array($settings)?(string)($settings['youtube_url']??$settings['vimeo_url']??''):'';
                if($video!==''){$poster=Posters::url($video);if($poster)$parser->set_attribute('data-pmcb-poster',$poster);}
                continue;
            }
            if($tag!=='SCRIPT'||$parser->is_tag_closer())continue;
            if($parser->get_attribute('data-pmcb-category')!==null)continue;
            $type=strtolower((string)$parser->get_attribute('type'));
            if(!in_array($type,array('','text/javascript','application/javascript','module'),true))continue;
            $src=(string)$parser->get_attribute('src');$id='';
            if($src){$matched=$match($src);$id=$matched['id']??'';}
            elseif(method_exists($parser,'get_modifiable_text')){
                $text=$parser->get_modifiable_text();
                if(preg_match_all('~https?://[^\s\x22\x27<>]+~i',$text,$urls))foreach($urls[0] as $url)foreach($services as $service)if(RemoteCatalog::script_matches($url,$service)){$id=$service['id'];break 2;}
            }
            if(!$id)continue;
            $matched=$services[$id]??null;
            if(!$matched||$matched['category']==='necessary'||Plugin::loads_before_consent($matched))continue;
            $parser->set_attribute('type','text/plain');
            $parser->set_attribute('data-pmcb-category',$matched['category']);
            $parser->set_attribute('data-pmcb-service',$id);
            if($type==='module')$parser->set_attribute('data-pmcb-type','module');
            if($src){$parser->set_attribute('data-pmcb-src',$src);$parser->remove_attribute('src');}
            $found[$id]=($found[$id]??0)+1;
        }
        $builtin=array_column(self::catalog(),'id');
        self::remember(array_values(array_intersect(array_unique(array_merge($markers,array_keys($found))),$builtin)));
        if(current_user_can('manage_options')&&$found)update_option('pmcb_last_detection',array('time'=>current_time('mysql'),'services'=>$found),false);
        return $parser->get_updated_html();
    }
}
