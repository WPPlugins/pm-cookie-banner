<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) exit;

final class Services {

    public static function unique($services) {
        $out=array();$positions=array();
        foreach((array)$services as $service){
            if(!is_array($service))continue;$id=(string)($service['id']??'');
            if($id===''||!isset($positions[$id])){$positions[$id]=count($out);$out[]=$service;continue;}
            $index=$positions[$id];$current=$out[$index];$merged=array_replace($current,$service);
            $merged['cookies']=array_values(array_unique(array_merge((array)($current['cookies']??array()),(array)($service['cookies']??array()))));
            $merged['cookie_details']=array_replace((array)($current['cookie_details']??array()),(array)($service['cookie_details']??array()));
            $out[$index]=$merged;
        }
        return $out;
    }

    public static function listed($service) {
        if(($service['status']??'')==='scan-unclassified')return false;
        if(($service['origin']??'')==='manual')return true;
        if(($service['origin']??'')==='builtin')return !empty(Detection::seen()[$service['id']]);
        if(($service['origin']??'')==='integration')return true;
        $builtins=array_column(Plugin::default_services(),'id');
        if(!in_array($service['id'],$builtins,true))return true;
        $inventory=get_option('pmcb_inventory',array());
        $report=get_option(Scanner::REPORT,array());
        $ids=array_merge($inventory['services']??array(),$report['services']??array());
        return in_array($service['id'],$ids,true)||strpos($service['id'],'scan-cookie-')===0||strpos($service['id'],'pmcb-demo-')===0;
    }
    public static function visible_cookies($service) {
        $inventory=get_option('pmcb_inventory',array());$report=get_option(Scanner::REPORT,array());
        $names=array_keys(array_merge($inventory['cookies']??array(),$report['cookies']??array()));$out=array();
        $patterns=$service['cookies']??array();

        $keepExact=($service['origin']??'')==='manual'||strpos($service['id'],'pmcb-demo-')===0;
        if($keepExact)foreach($patterns as $pattern)if(substr($pattern,-1)!=='*')$out[]=$pattern;
        foreach($names as $name)foreach($patterns as $pattern){
            if($name===$pattern||(substr($pattern,-1)==='*'&&strpos($name,substr($pattern,0,-1))===0)){$out[]=$name;break;}
        }
        return array_values(array_unique($out));
    }
    public static function presentation($services) {
        $services=self::unique($services);
        foreach($services as &$service){$service['listed']=self::listed($service);$service['visible_cookies']=self::visible_cookies($service);

            $copy=$service;$copy['cookies']=$service['visible_cookies'];$copy=self::enrich(array($copy),false)[0];
            $service['cookie_details']=array_replace($service['cookie_details']??array(),$copy['cookie_details']??array());
        }unset($service);

        $owners=array();foreach($services as $index=>$service){$origin=$service['origin']??'';$score=$origin==='registered'?30:($origin==='manual'?20:(($service['status']??'')==='server-classified'?10:15));foreach($service['visible_cookies'] as $name)if(!isset($owners[$name])||$score>$owners[$name]['score'])$owners[$name]=array('index'=>$index,'score'=>$score);}
        foreach($services as $index=>&$service)$service['visible_cookies']=array_values(array_filter($service['visible_cookies'],function($name)use($owners,$index){return ($owners[$name]['index']??-1)===$index;}));unset($service);
        return $services;
    }
    public static function enrich($services, $seed = true) {

        $catalog=array();$periods=array();
        $placeholders=array('','Not configured','Requires confirmation in this website configuration.','The administrator needs to complete this cookie description.','The exact duration is not specified in the service configuration.','By default, 2 years; settings and browser restrictions may shorten this period. Verify the configuration.');
        foreach($services as &$s){
            $known=isset($catalog[$s['id']]);list($url,$cookies)=$known?$catalog[$s['id']]:array('',array());
            if(empty($s['privacy_url']))$s['privacy_url']=$url;
            if($seed&&empty($s['cookies']))$s['cookies']=array_keys($cookies);
            foreach($s['cookies']??array() as $name){
                $match=$name;foreach(array_keys($cookies) as $pattern)if(substr($pattern,-1)==='*'&&strpos($name,substr($pattern,0,-1))===0){$match=$pattern;break;}
                $d=$s['cookie_details'][$name]??array();
                if(in_array(trim($d['purpose']??''),$placeholders,true))$d['purpose']=$cookies[$match]??sprintf(I18n::admin('cookie_associated_purpose',I18n::current_language()),$s['name']??$s['id'],$s['purpose']??I18n::admin('purpose_unspecified',I18n::current_language()));
                if(in_array(trim($d['retention']??''),$placeholders,true))$d['retention']=!empty($s['retention'])?$s['retention']:($known&&isset($periods[$match])?$periods[$match]:I18n::admin('retention_unspecified',I18n::current_language()));
                $s['cookie_details'][$name]=$d;
            }
        }unset($s);return $services;
    }
    public static function render($services) {
        $language=Plugin::instance()->settings()['language'];
        $services=self::localize(self::presentation($services),$language);
        Scanner::render();
        $t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        echo '<section class="pmcb-card"><h3>'.esc_html($t('inventory_title')).'</h3><p>'.esc_html($t('inventory_intro')).'</p><div data-service-list>';
        $shown=0;
        // Rows edit the saved configuration: wildcard patterns stay patterns, observed names are only shown.
        // Integration, built-in and registered services are generated at runtime, so they are not form fields.
        foreach ($services as $i=>$service) if(!empty($service['listed'])){
            if(in_array($service['origin']??'',array('integration','builtin','registered'),true)){$service['cookies']=$service['visible_cookies']?:($service['cookies']??array());self::managed(self::enrich(array($service),false)[0]);}
            else self::row($i,self::enrich(array($service),false)[0],$service['visible_cookies']);
            $shown++;
        }
        if(!$shown)echo '<p>'.esc_html($t('no_services')).'</p>';
        echo '<p>'.esc_html($t('library_note')).'</p>';
        echo '</div><button type="button" class="button" data-add-service>+ '.esc_html($t('add_service')).'</button><template id="pmcb-service-template">';
        self::row('__INDEX__',array());
        echo '</template></section>';
    }
    private static function managed($s) {
        $language=Plugin::instance()->settings()['language'];$catalog=I18n::catalog($language);$cookies=$s['cookies']??array();
        echo '<details class="pmcb-service-editor"><summary><span class="pmcb-service-title">'.esc_html($s['name']??$s['id']).'</span><span class="pmcb-service-summary">'.esc_html(trim(($catalog[$s['category']??'']??'').($cookies?' · '.count($cookies).' '.I18n::adminCookieCount(count($cookies),$language):''))).'</span></summary><div class="pmcb-service-editor__body">';
        echo '<p class="description">'.esc_html(I18n::admin('service_managed',$language)).'</p><p>'.esc_html($s['purpose']??'').'</p>';
        if($cookies)echo '<p><strong>'.esc_html(I18n::admin('cookie_lines',$language)).'</strong><br>'.esc_html(implode(', ',$cookies)).'</p>';
        echo '</div></details>';
    }
    private static function row($i,$s,$observed=array()) {
        $language=Plugin::instance()->settings()['language'];
        $t=static function($key)use($language){return esc_html(esc_html(I18n::admin($key,$language)));};
        $cookieCount=count($s['cookies']??array());$catalog=I18n::catalog($language);$category=$catalog[$s['category']??'']??'';
        if(empty($s['retention'])&&$cookieCount){
            $periods=array_values(array_unique(array_filter(array_map(function($name)use($s){return trim((string)($s['cookie_details'][$name]['retention']??''));},$s['cookies']))));
            if(count($periods)===1)$s['retention']=$periods[0];
            elseif(count($periods)>1)$s['retention']=I18n::admin('retention_varies_cookie',$language);
        }
        echo '<details class="pmcb-service-editor"><summary><span class="pmcb-service-title">'.esc_html($s['name']??esc_html(I18n::admin('new_service',$language))).'</span>';
        if($category||$cookieCount)echo '<span class="pmcb-service-summary">'.esc_html(trim($category.($category&&$cookieCount?' · ':'').($cookieCount?$cookieCount.' '.I18n::adminCookieCount($cookieCount,$language):''))).'</span>';
        echo '</summary><div class="pmcb-service-editor__body"><p class="description">'.esc_html($t('advanced_service')).'</p><div class="pmcb-grid">';
        foreach(array('id'=>'service_id','name'=>'service_name','provider'=>'provider','purpose'=>'purpose','retention'=>'retention_criteria','privacy_url'=>'provider_policy') as $key=>$label) {
            echo '<label class="pmcb-field"><span>'.esc_html($t($label)).'</span>';
            if(in_array($key,array('purpose','retention'),true))echo '<textarea rows="3" name="services['.esc_attr($i).']['.esc_attr($key).']" '.($key==='purpose'?'required':'').'>'.esc_textarea($s[$key]??'').'</textarea>';
            else echo '<input name="services['.esc_attr($i).']['.esc_attr($key).']" value="'.esc_attr($s[$key]??'').'" '.(in_array($key,array('id','name'),true)?'required':'').'>';
            echo '</label>';
        }
        foreach(array('category'=>array('preferences','analytics','marketing','necessary'),'sale_or_sharing'=>array('unknown','yes','no')) as $key=>$options) {
            echo '<label class="pmcb-field"><span>'.esc_html($t($key==='category'?'category':'sale_sharing')).'</span><select name="services['.esc_attr($i).']['.esc_attr($key).']">';
            foreach($options as $value) echo '<option value="'.esc_attr($value).'" '.selected($s[$key]??'', $value,false).'>'.esc_html($key==='category'?($catalog[$value]??$value):esc_html(I18n::admin($value==='unknown'?'unknown_optout':$value,$language))).'</option>';
            echo '</select></label>';
        }
        echo '<label class="pmcb-field"><span>'.esc_html($t('domains')).'</span><input name="services['.esc_attr($i).'][domains]" value="'.esc_attr(implode(', ',$s['domains']??array())).'"></label>';
        $lines=array(); foreach($s['cookies']??array() as $name) { $d=$s['cookie_details'][$name]??array();$lines[]=implode(' | ',array($name,$d['purpose']??'',$d['retention']??'')); }
        echo '<label class="pmcb-field"><span>'.esc_html($t('cookie_lines')).'</span><textarea rows="5" name="services['.esc_attr($i).'][cookie_lines]">'.esc_textarea(implode("\n",$lines)).'</textarea>';
        $observed=array_values(array_diff($observed,$s['cookies']??array()));
        if($observed)echo '<span class="description">'.esc_html(sprintf(I18n::admin('observed_cookies',$language),implode(', ',$observed))).'</span>';
        echo '</label>';
        $storage=array();foreach($s['storage']??array() as $entry)if(is_array($entry))$storage[]=($entry['type']??'local').':'.($entry['key']??'');
        echo '<label class="pmcb-field"><span>'.esc_html($t('storage_lines')).'</span><textarea rows="3" name="services['.esc_attr($i).'][storage_lines]">'.esc_textarea(implode("\n",$storage)).'</textarea></label></div><p><label><input type="checkbox" name="services['.esc_attr($i).'][remove]" value="1"> '.esc_html($t('remove_service')).'</label></p></div></details>';
    }
    // Units for localized retention periods: Polish uses one/few/many forms, the other languages one/other.
    const UNITS=array(
        'pl'=>array('second'=>array('sekunda','sekundy','sekund'),'minute'=>array('minuta','minuty','minut'),'hour'=>array('godzina','godziny','godzin'),'day'=>array('dzień','dni','dni'),'week'=>array('tydzień','tygodnie','tygodni'),'month'=>array('miesiąc','miesiące','miesięcy'),'year'=>array('rok','lata','lat')),
        'fr'=>array('second'=>array('seconde','secondes'),'minute'=>array('minute','minutes'),'hour'=>array('heure','heures'),'day'=>array('jour','jours'),'week'=>array('semaine','semaines'),'month'=>array('mois','mois'),'year'=>array('an','ans')),
        'de'=>array('second'=>array('Sekunde','Sekunden'),'minute'=>array('Minute','Minuten'),'hour'=>array('Stunde','Stunden'),'day'=>array('Tag','Tage'),'week'=>array('Woche','Wochen'),'month'=>array('Monat','Monate'),'year'=>array('Jahr','Jahre')),
        'es'=>array('second'=>array('segundo','segundos'),'minute'=>array('minuto','minutos'),'hour'=>array('hora','horas'),'day'=>array('día','días'),'week'=>array('semana','semanas'),'month'=>array('mes','meses'),'year'=>array('año','años')),
        'sv'=>array('second'=>array('sekund','sekunder'),'minute'=>array('minut','minuter'),'hour'=>array('timme','timmar'),'day'=>array('dag','dagar'),'week'=>array('vecka','veckor'),'month'=>array('månad','månader'),'year'=>array('år','år')),
    );
    // PMS classification answers in English; scanner-classified services are shown in the banner language.
    // Saved or edited services keep the administrator's own text.
    public static function localize($services,$language) {
        $language=I18n::normalize($language);if($language==='en')return $services;
        $purposes=array('necessary'=>I18n::admin('classified_necessary',$language),'preferences'=>I18n::admin('classified_preferences',$language),'analytics'=>I18n::admin('classified_analytics',$language),'marketing'=>I18n::admin('classified_marketing',$language));
        foreach($services as &$s){
            if(!is_array($s)||($s['status']??'')!=='server-classified')continue;
            $purpose=sprintf($purposes[$s['category']??'']??$purposes['preferences'],$s['name']??$s['id']??'');$s['purpose']=$purpose;
            if(!empty($s['retention']))$s['retention']=self::retention($s['retention'],$language);
            foreach((array)($s['cookie_details']??array()) as $name=>$detail){
                if(!is_array($detail))continue;
                $s['cookie_details'][$name]=array_merge($detail,array('purpose'=>$purpose,'retention'=>self::retention($detail['retention']??'',$language)));
            }
        }unset($s);
        return $services;
    }
    public static function retention($text,$language) {
        $text=trim((string)$text);
        if(!preg_match('/\d/',$text)&&preg_match('/\bsession\b/i',$text))return I18n::admin('classified_retention_session',$language);
        if(preg_match('/(\d+)\s*(second|minute|hour|day|week|month|year)s?\b/i',$text,$m)){
            $n=(int)$m[1];$forms=self::UNITS[$language][strtolower($m[2])]??null;if(!$forms)return $text;
            $form=$n===1?0:($language==='pl'&&$n%10>=2&&$n%10<=4&&($n%100<12||$n%100>14)?1:count($forms)-1);
            $period=$n.' '.$forms[$form];
            return preg_match('/^\d+\s*[a-z]+\.?$/i',$text)?$period.'.':sprintf(I18n::admin('classified_retention_default',$language),$period);
        }
        return I18n::admin('classified_retention_varies',$language);
    }
    // "local:key", "session:prefix*" -> array('type'=>'local','key'=>'key').
    public static function storage_entry($line) {
        if(!is_string($line)||!preg_match('/^(local|session):([A-Za-z0-9_.:-]{1,128}\*?)$/D',trim($line),$m))return null;
        return array('type'=>$m[1],'key'=>$m[2]);
    }
    public static function sanitize($input) {
        $stored=get_option('pmcb_settings',array());$language=is_array($stored)?($stored['language']??'en'):'en';
        $error=static function($key)use($language){return new \WP_Error('services',esc_html(I18n::admin($key,$language)));};
        if(!is_array($input)) return $error('error_services_list');
        $out=array();$ids=array();
        foreach($input as $row) {
            if(!is_array($row)) return $error('error_service');
            if(!empty($row['remove'])) continue;
            foreach($row as $value) if(!is_scalar($value))return $error('error_service_fields');
            $s=array();foreach(array('id','name','provider','purpose','retention','category','sale_or_sharing') as $key)$s[$key]=sanitize_text_field($row[$key]??'');
            if(!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/',$s['id'])||isset($ids[$s['id']])||!$s['name']||!$s['purpose'])return $error('error_service_required');
            if(!in_array($s['category'],array('necessary','preferences','analytics','marketing'),true)||!in_array($s['sale_or_sharing'],array('yes','no','unknown'),true))return $error('error_service_category');
            $ids[$s['id']]=true;$s['privacy_url']=esc_url_raw($row['privacy_url']??'',array('https','http'));$s['domains']=array();
            foreach(explode(',',$row['domains']??'') as $domain){$domain=strtolower(trim($domain));if(!$domain)continue;if(!filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))return $error('error_service_domain');$s['domains'][]=$domain;}
            $s['cookies']=array();$s['cookie_details']=array();
            foreach(explode("\n",$row['cookie_lines']??'') as $line){if(!trim($line))continue;$parts=array_map('sanitize_text_field',explode('|',$line,3));$name=trim($parts[0]);if(!preg_match('/^[a-zA-Z0-9_.*-]+$/',$name))return $error('error_cookie_name');$s['cookies'][]=$name;$s['cookie_details'][$name]=array('purpose'=>trim($parts[1]??''),'retention'=>trim($parts[2]??''));}
            $s['storage']=array();
            foreach(explode("\n",$row['storage_lines']??'') as $line){$line=trim(sanitize_text_field($line));if($line==='')continue;$entry=self::storage_entry($line);if(!$entry)return $error('error_storage_key');$s['storage'][]=$entry;}
            if(!$s['storage'])unset($s['storage']);
            $s['status']='configured';$s['origin']='manual';$out[]=$s;
        }
        return self::enrich($out,false);
    }
}
