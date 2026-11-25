<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Runtime {
    public static function routes() {
        register_rest_route('pmcb/v1', '/context', array('methods'=>'GET','permission_callback'=>'__return_true','callback'=>array(__CLASS__,'context')));
    }

    private static function base64url($value) {
        return rtrim(strtr(base64_encode($value),'+/','-_'),'=');
    }

    private static function fingerprint() {
        $ip=is_string($_SERVER['REMOTE_ADDR']??null)?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):'';
        $ua=is_string($_SERVER['HTTP_USER_AGENT']??null)?substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])),0,512):'';
        return hash_hmac('sha256',$ip."\n".$ua,wp_salt('nonce'));
    }

    private static function securityToken() {
        $payload=self::base64url(wp_json_encode(array('expires'=>time()+2*HOUR_IN_SECONDS,'nonce'=>bin2hex(random_bytes(16)))));
        $signature=self::base64url(hash_hmac('sha256',"PMCB-RUNTIME-V1\n".$payload."\n".self::fingerprint(),wp_salt('auth'),true));
        return $payload.'.'.$signature;
    }

    private static function validSecurityToken($request) {
        $token=$request->get_header('x-pmcb-token');
        if(!is_string($token)||strlen($token)>512||substr_count($token,'.')!==1)return false;
        list($payload,$signature)=explode('.',$token,2);
        $raw=base64_decode(strtr($payload,'-_','+/').str_repeat('=',(4-strlen($payload)%4)%4),true);
        $sig=base64_decode(strtr($signature,'-_','+/').str_repeat('=',(4-strlen($signature)%4)%4),true);
        if(!is_string($raw)||!is_string($sig)||strlen($sig)!==32)return false;
        $data=json_decode($raw,true);
        if(!is_array($data)||!is_int($data['expires']??null)||$data['expires']<time()||$data['expires']>time()+2*HOUR_IN_SECONDS+60||!preg_match('/^[a-f0-9]{32}$/D',$data['nonce']??''))return false;
        $expected=hash_hmac('sha256',"PMCB-RUNTIME-V1\n".$payload."\n".self::fingerprint(),wp_salt('auth'),true);
        return hash_equals($expected,$sig);
    }

    public static function context($request = null) {
        // ?lang= comes from the page markup (Plugin::bootstrap_config) and only selects one of the built-in languages.
        $language = null;
        if ($request instanceof \WP_REST_Request && Plugin::follows_page_language()) {
            $requested = $request->get_param('lang');
            $language = is_string($requested) ? Plugin::supported_language(sanitize_key($requested)) : null;
        }
        $config = Plugin::instance()->public_config($language);
        $config['serverGpc'] = isset($_SERVER['HTTP_SEC_GPC']) && $_SERVER['HTTP_SEC_GPC'] === '1';
        $config['securityToken'] = self::securityToken();
        $response = new \WP_REST_Response($config);
        $response->header('Cache-Control', 'private, no-store, no-cache, max-age=0');
        $response->header('Vary', 'Sec-GPC, Cookie');
        return $response;
    }

    private static function error($message, $status=400) {
        return new \WP_Error('pmcb_invalid', $message, array('status'=>$status));
    }

    private static function body($request, $keys) {
        if(!self::validSecurityToken($request))return self::error('Security token missing or expired.',403);
        $origin=$request->get_header('origin');
        if ($origin && rtrim($origin,'/') !== rtrim(home_url(),'/')) return self::error('Origin not allowed.',403);
        if ($request->get_header('sec-fetch-site') === 'cross-site') return self::error('Cross-site request blocked.',403);
        if (strlen($request->get_body())>8192) return self::error('Payload too large.',413);
        $data=$request->get_json_params();
        if (!is_array($data) || array_diff(array_keys($data),$keys)) return self::error('Invalid or unknown fields.');
        return $data;
    }

    private static function id($value) {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{16,64}$/D',$value);
    }

    public static function decision($request) {
        $p=self::body($request,array('schemaVersion','policyVersion','decisionId','decidedAt','expiresAt','action','categories'));
        if (is_wp_error($p)) return $p;
        if (!self::id($p['decisionId']??null) || ($p['schemaVersion']??null)!==1 ||
            !in_array($p['action']??null,array('accept_all','reject_all','save_preferences','withdraw'),true)) return self::error('Invalid decision.');
        $config=Plugin::instance()->public_config();
        if (($p['policyVersion']??null)!==$config['policyVersion']) return self::error('Policy changed; refresh consent information.',409);
        foreach(array('decidedAt','expiresAt') as $field) if (!is_string($p[$field]??null) || strtotime($p[$field])===false) return self::error('Invalid dates.');
        if (strtotime($p['expiresAt'])<=strtotime($p['decidedAt'])) return self::error('Invalid expiry.');
        $cats=$p['categories']??null;
        if (!is_array($cats) || count($cats)!==4 || ($cats['necessary']??null)!==true) return self::error('Invalid categories.');
        foreach(array('preferences','analytics','marketing') as $key) if (!is_bool($cats[$key]??null)) return self::error('Invalid category type.');
        $count=(int)$cats['preferences']+(int)$cats['analytics']+(int)$cats['marketing'];
        if (($p['action']==='accept_all' && $count!==3) || (in_array($p['action'],array('withdraw','reject_all'),true) && $count!==0)) return self::error('Action and choices disagree.');
        if (!Plugin::instance()->settings()['logging']) return array('stored'=>false,'reason'=>'logging_disabled');
        return self::insert('decisions','decision_id',$p['decisionId'],array(
            'decided_at'=>gmdate('Y-m-d H:i:s'),'action'=>$p['action'],'categories'=>wp_json_encode($cats),
            'policy_version'=>$p['policyVersion'],'language'=>$config['language']
        ));
    }

    public static function privacy($request) {
        $p=self::body($request,array('requestId','type','source'));
        if (is_wp_error($p)) return $p;
        if (!self::id($p['requestId']??null) ||
            !in_array($p['type']??null,array('opt_out_sale_sharing','limit_sensitive','opt_in_sale_sharing'),true) ||
            !in_array($p['source']??null,array('user','gpc'),true)) return self::error('Invalid privacy request.');
        $result=self::insert('privacy_requests','request_id',$p['requestId'],array(
            'requested_at'=>gmdate('Y-m-d H:i:s'),'request_type'=>$p['type'],'source'=>$p['source'],
            'status'=>'received','policy_version'=>Plugin::instance()->public_config()['policyVersion']
        ));
        if (is_wp_error($result)) return $result;
        $result['status']='received';
        $result['accountStored']=false;
        do_action('pmcb_privacy_request_received', $p, $result);
        return $result;
    }

    private static function insert($suffix,$id_column,$id,$data) {
        global $wpdb;
        $columns=array('decisions'=>'decision_id','privacy_requests'=>'request_id');
        if(!isset($columns[$suffix])||$columns[$suffix]!==$id_column)return self::error('Invalid record type.',400);
        $table=$wpdb->prefix.'pmcb_'.$suffix;
        $existing=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE %i=%s',$table,$id_column,$id),ARRAY_A);
        if ($existing) {
            foreach($data as $key=>$value) {
                if (in_array($key,array('decided_at','requested_at','status'),true)) continue;
                if ($existing[$key]!==$value) return self::error('Identifier already used for a different record.',409);
            }
            return array('stored'=>true,'duplicate'=>true);
        }

        $clientBucket='pmcb_client_rate_'.substr(self::fingerprint(),0,32).'_'.gmdate('YmdHi');
        $clientCount=(int)get_transient($clientBucket);
        if($clientCount>=20)return self::error('Please retry later. Local privacy restrictions remain active.',429);
        set_transient($clientBucket,$clientCount+1,120);

        $bucket='pmcb_rate_'.gmdate('YmdHi');
        $count=(int)get_transient($bucket);
        if ($count>=300) return self::error('Please retry later. Local privacy restrictions remain active.',429);
        set_transient($bucket,$count+1,120);
        $data=array_merge(array($id_column=>$id),$data);
        if ($wpdb->insert($table,$data)===false) return self::error('Database did not confirm this request.',503);
        return array('stored'=>true,'duplicate'=>false);
    }

    public static function request_retention_days($settings) {
        $days = $settings['request_retention_days'] ?? 730;
        return is_scalar($days) ? max(730, min(3650, (int) $days)) : 730;
    }

    public static function decision_retention_days($settings) {
        return max(180, Plugin::consent_days($settings['consent_days'] ?? 365));
    }

    public static function retain($now=null) {
        global $wpdb;
        $now=$now??time();
        $days = self::request_retention_days(Plugin::instance()->settings());
        $cutoff=gmdate('Y-m-d H:i:s',min(strtotime('-24 months',$now),$now-$days*DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}pmcb_privacy_requests WHERE requested_at < %s LIMIT 500",$cutoff));
        // A choice stays valid for the configured period, so its record is kept at least that long.
        $cutoff=gmdate('Y-m-d H:i:s',$now-self::decision_retention_days(Plugin::instance()->settings())*DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}pmcb_decisions WHERE decided_at < %s LIMIT 500",$cutoff));
    }
}
add_action('pmcb_retention',array(__NAMESPACE__.'\\Runtime','retain'));
add_action('init',function(){if(!wp_next_scheduled('pmcb_retention'))wp_schedule_event(time()+DAY_IN_SECONDS,'daily','pmcb_retention');});
