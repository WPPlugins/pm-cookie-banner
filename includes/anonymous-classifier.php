<?php
namespace PMCookieBanner;
if(!defined('ABSPATH'))exit;

final class AnonymousClassifier {
    const ENDPOINT='https://pmscripts.com/licenses';
    const OPTION='pmcb_anonymous_classification_v1';
    const PUBLIC_KEY='s/fi/3XZBUhd4ggSqfpIKoJum/7QVJ6LuWsBvC1QD+4=';
    private static function key(){return base64_decode(self::PUBLIC_KEY,true);}
    private static function secretKey(){return hash('sha256',wp_salt('auth').'pmcb-anonymous-classification-v1',true);}
    private static function seal($value){$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox($value,$nonce,self::secretKey()));}
    private static function unseal($value){$raw=is_string($value)?base64_decode($value,true):false;return is_string($raw)&&strlen($raw)>=40?sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),self::secretKey()):false;}
    private static function record(){ $value=get_option(self::OPTION,array());return is_array($value)?$value:array(); }
    private static function save($value){update_option(self::OPTION,$value,false);}
    private static function verify($envelope,$resource,$installation,$nonce,$requestHash=''){
        if(!function_exists('sodium_crypto_sign_verify_detached')||!is_array($envelope))return false;
        $manifest=base64_decode($envelope['manifest']??'',true);$signature=base64_decode($envelope['signature']??'',true);$content=base64_decode($envelope['content']??'',true);$key=self::key();
        if(!is_string($manifest)||strlen($manifest)>65536||!is_string($signature)||strlen($signature)!==64||!is_string($content)||strlen($content)>512*1024||!is_string($key)||strlen($key)!==32||!sodium_crypto_sign_verify_detached($signature,"PMLM-RESOURCE-V1\n".$manifest,$key))return false;
        $claims=json_decode($manifest,true);
        if(!is_array($claims)||($claims['schema']??null)!==1||($claims['product']??'')!=='pm-cookie-banner-free'||($claims['resource']??'')!==$resource||($claims['site']??null)!==''||($claims['installation']??'')!==$installation||($claims['nonce']??'')!==$nonce||!is_int($claims['expires_at']??null)||$claims['expires_at']<time()||$claims['expires_at']>time()+600||!hash_equals($claims['sha256']??'',hash('sha256',$content)))return false;
        if($requestHash!==''&&!hash_equals($claims['request_sha256']??'',$requestHash))return false;
        return $content;
    }
    private static function post($route,$body,$limit){
        $response=wp_remote_post(self::ENDPOINT.$route,array('timeout'=>15,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>$limit,'headers'=>array('Content-Type'=>'application/json','Accept'=>'application/json'),'user-agent'=>'PMS-Cookie-Banner-Free/'.VERSION,'body'=>wp_json_encode($body,JSON_UNESCAPED_SLASHES)));
        if(is_wp_error($response))return $response;
        $code=wp_remote_retrieve_response_code($response);if($code!==200)return new \WP_Error('pmcb_anonymous_http','PMS classification is temporarily unavailable.',array('status'=>$code));
        $decoded=json_decode(wp_remote_retrieve_body($response),true);return is_array($decoded)?$decoded:new \WP_Error('pmcb_anonymous_response','Invalid PMS classification response.');
    }
    private static function credentials(){
        if(!function_exists('sodium_crypto_secretbox'))return new \WP_Error('pmcb_anonymous_crypto','Secure classification storage is unavailable.');
        $record=self::record();$secret=self::unseal($record['credential']??'');
        if($secret&&preg_match('/^[a-f0-9]{32}$/D',$record['client_id']??'')&&preg_match('/^[a-zA-Z0-9-]{16,64}$/D',$record['installation']??''))return array($record,$secret);
        for($attempt=0;$attempt<2;$attempt++){
            $installation=wp_generate_uuid4();$nonce=bin2hex(random_bytes(24));
            $response=self::post('/v1/classification/register',array('product'=>'pm-cookie-banner-free','installation'=>$installation,'nonce'=>$nonce),16384);
            if(is_wp_error($response))continue;
            $bytes=self::verify($response,'classification_registration',$installation,$nonce);$registration=is_string($bytes)?json_decode($bytes,true):null;
            if(!is_array($registration)||($registration['schema']??null)!==1||!preg_match('/^[a-f0-9]{32}$/D',$registration['client_id']??'')||!preg_match('/^[a-f0-9]{64}$/D',$registration['secret']??''))continue;
            $record=array('installation'=>$installation,'client_id'=>$registration['client_id'],'credential'=>self::seal($registration['secret']),'registered_at'=>time());self::save($record);
            return array($record,$registration['secret']);
        }
        return new \WP_Error('pmcb_anonymous_registration','PMS classification registration is temporarily unavailable.');
    }
    public static function classify($facts){
        if(!RemoteCatalog::enabled())return new \WP_Error('pmcb_classification_disabled','PMS classification is disabled in the saved service settings.');
        $credentials=self::credentials();if(is_wp_error($credentials))return $credentials;list($record,$secret)=$credentials;
        $cookies=array_values(array_unique(array_filter($facts['cookies']??array(),function($name){return is_string($name)&&preg_match('/^[A-Za-z0-9_.-]{1,128}$/D',$name);})));$cookies=array_slice($cookies,0,50);
        $origins=array();foreach(array_slice($facts['scripts']??array(),0,50) as $url){$parts=is_string($url)?wp_parse_url($url):false;if(!$parts||!in_array($parts['scheme']??'',array('http','https'),true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))continue;$origin=strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port'])?':'.(int)$parts['port']:'').'/';$origins[]=$origin;}
        $facts=array('cookies'=>$cookies,'scripts'=>array_values(array_unique($origins)));$json=wp_json_encode($facts,JSON_UNESCAPED_SLASHES);$hash=hash('sha256',$json);$nonce=bin2hex(random_bytes(24));
        $body=array('product'=>'pm-cookie-banner-free','client_id'=>$record['client_id'],'installation'=>$record['installation'],'secret'=>$secret,'nonce'=>$nonce,'facts'=>$facts,'facts_sha256'=>$hash);
        $response=self::post('/v1/classification/classify',$body,512*1024);if(is_wp_error($response))return $response;
        $bytes=self::verify($response,'classification',$record['installation'],$nonce,$hash);if($bytes===false)return new \WP_Error('pmcb_anonymous_signature','Invalid PMS classification signature or request binding.');
        $result=json_decode($bytes,true);return is_array($result)?$result:new \WP_Error('pmcb_anonymous_response','Invalid PMS classification response.');
    }
}
