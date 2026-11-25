(async function () {
  'use strict';
  if (window.PMCookieBanner) return;
  const preview = !!window.pmcbPreviewConfig;
  const boot = window.pmcbConfig || (preview ? {} : null);
  if (!boot) return;
  // Themes and plugins may run before the configuration arrives. pmcbWhenReady(),
  // window.pmcbQueue and the pmcb:ready event all wait for the API below.
  let markReady,markFailed;
  const ready=new Promise((resolve,reject)=>{markReady=resolve;markFailed=reject;});
  ready.catch(()=>{});
  if(!preview&&typeof window.pmcbWhenReady!=='function')window.pmcbWhenReady=callback=>typeof callback==='function'?ready.then(callback):ready;
  const fail=reason=>{markFailed(new Error(reason));if(!preview)window.dispatchEvent(new CustomEvent('pmcb:unavailable',{detail:{reason}}));};
  let cfg;
  try {
    if(preview) cfg=window.pmcbPreviewConfig;
    else {
    const response = await fetch(boot.configUrl, {cache:'no-store',credentials:'same-origin'});
    if (!response.ok) throw new Error('Configuration unavailable');
    cfg = await response.json();
    }
  } catch (_) {
    const node=document.createElement('p');
    node.className='pmcb-noscript';
    node.textContent=boot.configError||window.pmcbPreviewConfig?.translations?.config_error||'';
    document.body.append(node);
    fail('configuration_unavailable');
    return;
  }
  if (!cfg.enabled) {fail('disabled');return;}
  const t = key => cfg.translations?.[key] || key;

  const CONSENT_KEY = 'pmcb_consent_v1';
  const PRIVACY_KEY = 'pmcb_privacy_v1';
  const executed = new Set();
  const running = new Map();
  const handled = new WeakSet();
  let loading = Promise.resolve();
  let halted = false;
  let googleDefault = window.pmcbGoogleConsentDefault === true;
  let lastMicrosoft = null;
  let storageWritable = true;
  const listeners = new Set();
  const privacyListeners = new Set();
  let memoryConsent = null;
  let memoryPrivacy = null;
  let modal = null;
  let lastFocus = null;
  let inertSiblings=[];
  // A provider that never answers must not hold the remaining managed resources.
  const SCRIPT_TIMEOUT=10000;
  const diagnostics={errors:[],blocked:[]};
  const reportedServices=new Set();

  const clone = value => value ? JSON.parse(JSON.stringify(value)) : null;
  const uid = () => {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    return Array.from(bytes, x => x.toString(16).padStart(2, '0')).join('');
  };
  const safeStorage = {
    get(key) { if(preview)return null;try { return localStorage.getItem(key); } catch (_) { return null; } },
    set(key, value) { if(preview)return true;try { localStorage.setItem(key, value); return true; } catch (_) { return false; } }
  };
  const parse = raw => { try { return raw ? JSON.parse(raw) : null; } catch (_) { return null; } };

  function validConsent(value) {
    if (!value || value.schemaVersion !== 1 || value.policyVersion !== cfg.policyVersion) return false;
    if (!value.categories || value.categories.necessary !== true) return false;
    if (['preferences', 'analytics', 'marketing'].some(k => typeof value.categories[k] !== 'boolean')) return false;
    if (Object.keys(value.categories).length !== 4 || !/^[a-zA-Z0-9_-]{16,64}$/.test(value.decisionId || '')) return false;
    if (!['accept_all','reject_all','save_preferences','withdraw'].includes(value.action)) return false;
    const decided=Date.parse(value.decidedAt), expires=Date.parse(value.expiresAt);
    if (!Number.isFinite(decided) || decided>Date.now()+60000 || expires<=decided) return false;
    return Number.isFinite(expires) && consentExpiry(value) > Date.now();
  }
  // The current maximum consent age also applies to choices saved under a longer one.
  function consentExpiry(value) {
    const expires=Date.parse(value.expiresAt), days=Number(cfg.consentDays);
    return days>0 ? Math.min(expires, Date.parse(value.decidedAt)+days*86400000) : expires;
  }
  function getConsent() {
    const stored = parse(safeStorage.get(CONSENT_KEY));
    return clone(memoryConsent !== null ? (validConsent(memoryConsent)?memoryConsent:null) : (validConsent(stored)?stored:null));
  }
  function getPrivacy() {
    const stored = parse(safeStorage.get(PRIVACY_KEY));
    const base = memoryPrivacy || (stored && stored.schemaVersion === 1 ? stored : null);
    return clone(base || { schemaVersion: 1, saleSharingOptOut: false, limitSensitive: false, source: 'none', gpcDetected: false });
  }
  function gpcDetected() { return cfg.serverGpc === true || navigator.globalPrivacyControl === true; }
  function effectivePrivacy() {
    const p = getPrivacy();
    p.gpcDetected = gpcDetected();
    p.saleSharingOptOut = p.saleSharingOptOut === true || p.gpcDetected;
    return p;
  }
  function hasConsent(category) {
    if (category === 'necessary') return true;
    const c = getConsent();
    return !!(c && c.categories[category] === true);
  }
  function serviceById(id) { return cfg.services.find(s => s.id === id); }
  // Video players the visitor starts. With GPC or an opt-out, a player whose
  // sale/sharing status is not "no" loads only after a click on that video: the
  // visitor requests it (intentional interaction), in the provider's privacy mode.
  // The request lasts for this page view only and is never stored.
  const playerServices=new Set(['youtube','vimeo']);
  const requested=new Set();
  // Why a service is not running: '' (runs), unknown, consent, reload, gpc,
  // opt_out or sensitive.
  function blockReason(id) {
    const service = serviceById(id);
    if (!service || service.listed === false) return 'unknown';
    if (!hasConsent(service.category)) return 'consent';
    if (halted) return 'reload';
    const privacy = effectivePrivacy();
    if ((privacy.saleSharingOptOut || privacy.under16) && service.sale_or_sharing !== 'no' && !requested.has(id)) return privacy.gpcDetected ? 'gpc' : 'opt_out';
    if (privacy.limitSensitive && service.sensitive_data === true) return 'sensitive';
    return '';
  }
  function canRunService(id) { return blockReason(id) === ''; }
  function serviceState(id) {
    const service = serviceById(id), reason = blockReason(id);
    return {id, name: service?.name || id, category: service?.category || '', allowed: reason === '', reason, playOnClick: (reason === 'gpc' || reason === 'opt_out') && playerServices.has(id)};
  }
  function playerUrl(src, id) {
    let url;try{url=new URL(src,location.href);}catch(_){return src;}
    if(id==='youtube'&&/(^|\.)youtube\.com$/.test(url.hostname)&&url.pathname.startsWith('/embed/'))url.hostname='www.youtube-nocookie.com';
    if(id==='vimeo')url.searchParams.set('dnt','1');
    url.searchParams.set('autoplay','1');
    return url.href;
  }
  // A player released because the visitor gave consent during this page view starts by itself, muted
  // (browsers only allow muted autoplay). Players the visitor clicks keep their sound.
  let consentGivenNow=false;
  function videoProvider(src) {
    try{const host=new URL(src,location.href).hostname;return /(^|\.)(youtube\.com|youtube-nocookie\.com)$/.test(host)?'youtube':/(^|\.)vimeo\.com$/.test(host)?'vimeo':'';}catch(_){return '';}
  }
  function mutedPlayerUrl(src, id) {
    let url;try{url=new URL(src,location.href);}catch(_){return src;}
    url.searchParams.set('autoplay','1');
    if(id==='youtube'){url.searchParams.set('mute','1');url.searchParams.set('playsinline','1');}
    if(id==='vimeo')url.searchParams.set('muted','1');
    return url.href;
  }
  // Elementor builds its player from the widget settings once the provider script is allowed.
  function primeElementorAutoplay() {
    document.querySelectorAll('.elementor-widget-video').forEach(widget=>{
      if(!widget.querySelector('.pmcb-embed-placeholder'))return;
      let settings={};try{settings=JSON.parse(widget.getAttribute('data-settings')||'{}');}catch(_){}
      const provider=elementorProviders[settings.video_type]||(Object.keys(elementorProviders).find(id=>settings[id+'_url']));
      if(!provider||!canRunService(provider))return;
      settings.autoplay='yes';settings.mute='yes';settings.play_on_mobile='yes';
      widget.setAttribute('data-settings',JSON.stringify(settings));
      const cached=window.jQuery?.(widget).data?.('settings');
      if(cached&&typeof cached==='object'){cached.autoplay='yes';cached.mute='yes';cached.play_on_mobile='yes';}
    });
  }
  function requestPlayer(id) {
    if(!playerServices.has(id))return;
    requested.add(id);
    activateManaged();renderPlaceholders();
  }

  function report(url, body) {
    if(preview)return Promise.resolve({stored:true,preview:true});
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: {'Content-Type':'application/json','X-PMCB-Token':cfg.securityToken||''}, body: JSON.stringify(body) })
      .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(value => {if(value.stored===false && value.reason!=='logging_disabled')throw new Error('Not stored');return value;});
  }

  function serviceAllowedForElement(el) {
    const id = el.dataset.pmcbService;
    return id ? canRunService(id) : (!halted && !effectivePrivacy().saleSharingOptOut && !effectivePrivacy().limitSensitive && hasConsent(el.dataset.pmcbCategory));
  }
  async function activateElement(el) {
    if (!el.matches('script[type="text/plain"][data-pmcb-category],iframe[data-pmcb-src][data-pmcb-category]')) return;
    const key = el.dataset.pmcbResource || (el.dataset.pmcbSrc ? (el.dataset.pmcbType||'classic')+':'+new URL(el.dataset.pmcbSrc,location.href).href : 'inline:'+(el.dataset.pmcbService||el.dataset.pmcbCategory)+':'+el.textContent);
    if (handled.has(el) || executed.has(key) || !serviceAllowedForElement(el)) return;
    handled.add(el);
    executed.add(key);
    running.set(key,{source:el,category:el.dataset.pmcbCategory,service:el.dataset.pmcbService});
    if (el.tagName === 'IFRAME') {
      el.dataset.pmcbExecuted = key;
      el.src = requested.has(el.dataset.pmcbService) ? playerUrl(el.dataset.pmcbSrc, el.dataset.pmcbService) : (consentGivenNow && videoProvider(el.dataset.pmcbSrc) ? mutedPlayerUrl(el.dataset.pmcbSrc, videoProvider(el.dataset.pmcbSrc)) : el.dataset.pmcbSrc);
      const placeholder = el.closest('.pmcb-managed-embed');
      if (placeholder) placeholder.classList.add('is-loaded');
      releasePlaceholder(el);
      return;
    }
    const script = document.createElement('script');
    Array.from(el.attributes).forEach(attr => {
      if (['nonce','integrity','crossorigin','referrerpolicy','id'].includes(attr.name)) script.setAttribute(attr.name, attr.value);
    });
    if (el.nonce) script.nonce=el.nonce;
    if (el.dataset.pmcbType==='module') script.type='module';
    // Order comes from awaiting each script below. async=false would put the
    // scripts in the browser's strict in-order list, where one provider that never
    // answers holds every later script regardless of our timeout.
    script.async=true;
    script.dataset.pmcbExecuted = key;
    if (el.dataset.pmcbSrc) script.src = el.dataset.pmcbSrc;
    else script.textContent = el.textContent;
    let done=Promise.resolve();
    if (script.src || script.type==='module') done=new Promise(resolve=>{
      const timer=setTimeout(()=>{serviceError(el,'timeout');resolve();},SCRIPT_TIMEOUT);
      script.onload=()=>{clearTimeout(timer);resolve();};
      script.onerror=()=>{clearTimeout(timer);serviceError(el,'error');resolve();};
    });
    el.replaceWith(script);
    await done;
  }
  function serviceError(el,reason) {
    let origin='';try{origin=new URL(el.dataset.pmcbSrc||'',location.href).origin;}catch(_){}
    const detail={service:el.dataset.pmcbService||'',name:serviceById(el.dataset.pmcbService)?.name||'',category:el.dataset.pmcbCategory||'',origin,reason};
    if(diagnostics.errors.length<50)diagnostics.errors.push(detail);
    window.dispatchEvent(new CustomEvent('pmcb:service-error',{detail:clone(detail)}));
    if(window.console)console.warn('PMS Cookie Banner: '+(detail.service||detail.category)+' '+(reason==='timeout'?'did not load within '+SCRIPT_TIMEOUT/1000+' s':'failed to load')+(origin?' ('+origin+')':'')+'. Other services continue.');
    const id=detail.service||detail.origin;if(!reportedServices.has(id)){reportedServices.add(id);announce(t('service_error').replace('%1$s',detail.name||detail.service||detail.origin||t(detail.category)).replace('%2$s',t(reason==='timeout'?'service_error_timeout':'service_error_load')));}
  }
  function activateManaged() {
    if(preview)return;
    loading=loading.then(async()=>{for(const el of document.querySelectorAll('script[type="text/plain"][data-pmcb-category],iframe[data-pmcb-src][data-pmcb-category]'))await activateElement(el);});
  }
  function enforceRevocation() {
    if(preview)return;
    let reload=false;
    for(const [key,entry] of running){
      if(serviceAllowedForElement(entry.source)) continue;
      if(entry.source.tagName==='IFRAME'){entry.source.removeAttribute('src');entry.source.removeAttribute('data-pmcb-executed');entry.source.closest('.pmcb-managed-embed')?.classList.remove('is-loaded');running.delete(key);executed.delete(key);handled.delete(entry.source);}
      else reload=true;
    }
    cfg.services.forEach(s=>{if(!canRunService(s.id))removeCategoryCookies(s.category);});
    if(reload){
      halted=true;
      announce(t('restriction_saved'));
      if(storageWritable) setTimeout(()=>location.reload(),100);
      else announce(t('storage_error'));
    }
  }
  function removeServiceStorage(service) {
    (Array.isArray(service.storage)?service.storage:[]).forEach(entry=>{
      const key=String(entry?.key||'');if(!/^[A-Za-z0-9_.:-]{1,128}\*?$/.test(key))return;
      let area;try{area=entry.type==='session'?window.sessionStorage:window.localStorage;}catch(_){return;}
      try{
        if(!key.endsWith('*')){area.removeItem(key);return;}
        const prefix=key.slice(0,-1),names=[];
        for(let i=0;i<area.length;i++){const name=area.key(i);if(name&&name.startsWith(prefix)&&name!==CONSENT_KEY&&name!==PRIVACY_KEY)names.push(name);}
        names.forEach(name=>area.removeItem(name));
      }catch(_){}
    });
  }
  function removeCategoryCookies(category) {
    if(preview)return;
    cfg.services.filter(s => s.category === category).forEach(removeServiceStorage);
    cfg.services.filter(s => s.category === category).forEach(s => (s.cookies || []).flatMap(pattern=>{
      if(!pattern.includes('*'))return [pattern];
      if(!/^[a-zA-Z0-9_.*-]+$/.test(pattern))return [];
      const re=new RegExp('^'+pattern.split('*').map(p=>p.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('.*')+'$');
      return document.cookie.split(';').map(c=>c.split('=')[0].trim()).filter(n=>re.test(n));
    }).forEach(name => {
      if(!/^[a-zA-Z0-9_-]+$/.test(name))return;
      const paths=['/',...location.pathname.split('/').slice(1).map((_,i)=>'/'+location.pathname.split('/').slice(1,i+2).join('/'))];
      const hosts=location.hostname.split('.');
      const domains=['',location.hostname];
      for(let i=1;i<hosts.length-1;i++)domains.push(hosts.slice(i).join('.'));
      for(const path of paths)for(const domain of domains)document.cookie=name+'=; Max-Age=0; path='+path+'; SameSite=Lax'+(domain?'; domain='+domain:'');
    }));
  }
  // Server-side events of PixelYourSite / Pixel Cat cannot read localStorage; the
  // necessary pmcb_state cookie carries the category flags only (no identifier).
  function syncStateCookie() {
    if(preview||!cfg.serverConsent)return;
    const c=getConsent(),secure=location.protocol==='https:'?'; Secure':'';
    if(!c){document.cookie='pmcb_state=; Max-Age=0; path=/; SameSite=Lax'+secure;return;}
    const p=effectivePrivacy(),flag=v=>v?'1':'0';
    const age=Math.max(0,Math.floor((consentExpiry(c)-Date.now())/1000));
    document.cookie='pmcb_state='+[cfg.stateVersion,flag(c.categories.preferences),flag(c.categories.analytics),flag(c.categories.marketing),flag(p.saleSharingOptOut)].join('|')+'; Max-Age='+age+'; path=/; SameSite=Lax'+secure;
  }
  function emitConsent(value) {
    listeners.forEach(fn => fn(clone(value)));
    window.dispatchEvent(new CustomEvent('pmcb:consent-changed', {detail:{action:value.action,policyVersion:value.policyVersion,categories:clone(value.categories)}}));
  }
  function googleSignals(categories) {
    const p = effectivePrivacy();
    const marketing = categories.marketing && !p.saleSharingOptOut;
    return {
      analytics_storage: categories.analytics ? 'granted':'denied',
      ad_storage: marketing?'granted':'denied',
      ad_user_data: marketing?'granted':'denied',
      ad_personalization: marketing?'granted':'denied',
      functionality_storage: categories.preferences?'granted':'denied',
      personalization_storage: categories.preferences?'granted':'denied',
      security_storage: 'granted'
    };
  }
  function updateGoogle(categories) {
    if(preview)return;
    if(cfg.consentMode?.mode==='off'){updateWpConsent(categories);return;}
    // A broken gtag from another plugin must not stop the banner or consent saving.
    try{
      window.dataLayer = window.dataLayer || [];
      window.gtag = window.gtag || function(){ window.dataLayer.push(arguments); };
      if(!googleDefault){window.gtag('consent', 'default', {analytics_storage:'denied',ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',functionality_storage:'denied',personalization_storage:'denied',security_storage:'granted',wait_for_update:500});googleDefault=true;}
      window.gtag('consent', 'update', googleSignals(categories));
    }catch(e){if(window.console)console.warn('PMS Cookie Banner: Google consent signal failed: '+e.message);}
    updateWpConsent(categories);
  }
  // Microsoft UET Consent Mode (ad_storage) and Clarity Consent API v2. Marketing
  // drives advertising storage, Analytics drives Clarity analytics storage.
  function microsoftSignals(categories) {
    const ad = categories.marketing && !effectivePrivacy().saleSharingOptOut ? 'granted' : 'denied';
    return {ad_storage: ad, analytics_storage: categories.analytics ? 'granted' : 'denied'};
  }
  function updateMicrosoft(categories) {
    if(preview||cfg.consentMode?.microsoft!==true)return;
    const signals=microsoftSignals(categories);
    try{
      window.uetq=window.uetq||[];
      window.uetq.push('consent','update',{ad_storage:signals.ad_storage});
    }catch(e){if(window.console)console.warn('PMS Cookie Banner: Microsoft UET consent signal failed: '+e.message);}
    try{
      if(typeof window.clarity!=='function')window.clarity=function(){(window.clarity.q=window.clarity.q||[]).push(arguments);};
      window.clarity('consentv2',{ad_Storage:signals.ad_storage,analytics_Storage:signals.analytics_storage});
    }catch(e){if(window.console)console.warn('PMS Cookie Banner: Clarity consent signal failed: '+e.message);}
    lastMicrosoft=signals;
  }
  function updateSignals(categories) { updateGoogle(categories); updateMicrosoft(categories); }
  function updateWpConsent(categories) {
    if(typeof window.wp_set_consent==='function'){
      const map={preferences:'preferences',statistics:'analytics',marketing:'marketing'};
      Object.entries(map).forEach(([target,source])=>window.wp_set_consent(target,(source==='marketing'?categories[source]&&!effectivePrivacy().saleSharingOptOut:categories[source])?'allow':'deny'));
    }
  }
  function saveDecision(action, categories) {
    const now = new Date();
    const expires = new Date(now.getTime() + cfg.consentDays * 86400000);
    const value = {schemaVersion:1,policyVersion:cfg.policyVersion,decisionId:uid(),decidedAt:now.toISOString(),expiresAt:expires.toISOString(),action,categories:Object.assign({necessary:true},categories)};
    memoryConsent = value;
    storageWritable=safeStorage.set(CONSENT_KEY, JSON.stringify(value));
    // A sale/sharing opt-out recorded only because the browser once sent Global Privacy Control ends when the
    // browser no longer sends it and the visitor now turns marketing on. An opt-out the visitor chose stays.
    if(value.categories.marketing===true&&!gpcDetected()){
      const p=getPrivacy();
      if(p.saleSharingOptOut===true&&p.source==='gpc'){
        p.saleSharingOptOut=false;p.source='user';p.requestId=uid();p.decidedAt=now.toISOString();
        memoryPrivacy=p;storageWritable=safeStorage.set(PRIVACY_KEY,JSON.stringify(p))&&storageWritable;
        privacyListeners.forEach(fn=>fn(clone(effectivePrivacy())));
        report(cfg.privacyRestUrl,{requestId:p.requestId,type:'opt_in_sale_sharing',source:'user'}).catch(()=>{});
      }
    }
    ['preferences','analytics','marketing'].forEach(k => { if (!value.categories[k]) removeCategoryCookies(k); });
    updateSignals(value.categories);
    syncStateCookie();
    enforceRevocation();
    consentGivenNow=true;primeElementorAutoplay();
    activateManaged();
    report(cfg.restUrl, value).catch(() => announce(t('log_error')));
    emitConsent(value);
    closeModal();
    render();
    return clone(value);
  }
  function savePrivacy(type, enabled, source) {
    const current = getPrivacy();
    current.schemaVersion = 1;
    current.requestId = uid();
    current.decidedAt = new Date().toISOString();
    current.source = source || 'user';
    if (type === 'opt_out_sale_sharing') {
      if(!enabled && (gpcDetected() || !window.confirm(t('opt_in_confirm'))))return;
      current.saleSharingOptOut = enabled;
    }
    if (type === 'limit_sensitive') current.limitSensitive = enabled;
    if (gpcDetected()) current.saleSharingOptOut = true;
    memoryPrivacy = current; storageWritable=safeStorage.set(PRIVACY_KEY, JSON.stringify(current));
    privacyListeners.forEach(fn => fn(clone(effectivePrivacy())));
    syncStateCookie();
    const payload={requestId:current.requestId,type:enabled?type:'opt_in_sale_sharing',source:current.source};
    report(cfg.privacyRestUrl, payload).then(()=>announce(t('request_received'))).catch(() => {
      announce(t('request_local'));
      const retry=document.createElement('button');retry.className='pmcb-retry';retry.textContent=t('retry');
      retry.onclick=()=>report(cfg.privacyRestUrl,payload).then(()=>{retry.remove();announce(t('saved'));}).catch(()=>announce(t('not_saved')));
      document.getElementById('pmcb-root').append(retry);
    });
    enforceRevocation();
    const c=getConsent(); if(c) { updateSignals(c.categories); activateManaged(); }
    render();
  }

  function esc(value) { const d=document.createElement('div'); d.textContent=value == null ? '' : String(value); return d.innerHTML.replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
  function styles() {
    return cfg.pro && window.pmcbAppearance ? window.pmcbAppearance.styles(cfg) : '';
  }
  function stylePreferenceLaunchers() {
    const appearance=document.createElement('span');
    appearance.style.cssText=styles();
    document.querySelectorAll('.pmcb-open-preferences').forEach(button=>{
      for(const property of Array.from(button.style)){
        if(property.startsWith('--pmcb-'))button.style.removeProperty(property);
      }
      for(const property of Array.from(appearance.style)){
        if(property.startsWith('--pmcb-'))button.style.setProperty(property,appearance.style.getPropertyValue(property));
      }
    });
  }
  function bannerHtml() {
    const c=cfg.content;
    const extension=cfg.pro && window.pmcbAppearance ? window.pmcbAppearance.banner(cfg,esc) : {className:'pmcb-layout-bar',logo:''};
    const attribution=cfg.showAttribution?'<span class="pmcb-brand-text">'+(cfg.attributionLogo?'<img src="'+esc(cfg.attributionLogo)+'" alt="" width="62" height="16" decoding="async">':'')+'<span>'+esc(t('powered_by'))+'</span></span>':'';
    const overlay=cfg.overlay||{enabled:true,strength:38};
    const dim=overlay.enabled===false||!(Number(overlay.strength)>0)?'':'<div class="pmcb-dim" aria-hidden="true" style="--pmcb-dim:rgba(7,7,12,'+(Math.min(80,Number(overlay.strength))/100)+')"></div>';
    return `${dim}<section class="pmcb-banner ${esc(extension.className)}" style="${esc(styles())}" role="region" lang="${esc(cfg.language)}" aria-label="${esc(t('cookie_settings'))}"><div class="pmcb-copy">${extension.logo}<strong>${esc(c.title)}</strong><p>${esc(c.message)} <a href="${esc(cfg.privacyUrl)}">${esc(t('privacy_policy'))}</a></p></div><div class="pmcb-action-area"><div class="pmcb-actions"><button data-action="customize">${esc(c.customize)}</button><button class="pmcb-primary" data-action="reject">${esc(c.reject)}</button><button class="pmcb-primary" data-action="accept">${esc(c.accept)}</button></div>${attribution}</div></section>`;
  }
  function stateLabel(id) {
    const state=serviceState(id);
    const key=state.allowed?'state_active':state.playOnClick?'state_play_click':'state_'+state.reason;
    return ' <span class="pmcb-service-state pmcb-service-state--'+(state.allowed?'on':state.playOnClick?'click':'off')+'" data-pmcb-state="'+esc(state.reason||'active')+'">'+esc(t(key))+'</span>';
  }
  function categoryRow(id,name,description,checked) {
    const required=id==='necessary';
    const services=cfg.services.filter(s=>s.category===id&&s.listed!==false).map(s=>'<li><strong>'+esc(s.name)+'</strong> — '+esc(s.provider||t('unconfigured'))+(required?'':stateLabel(s.id))+'<p>'+esc(s.purpose||t('purpose_missing'))+'</p><ul>'+(s.visible_cookies??s.cookies??[]).map(n=>'<li><code>'+esc(n)+'</code><p>'+esc(s.cookie_details?.[n]?.purpose||t('cookie_missing'))+'</p><p>'+esc(t('retention'))+''+esc(s.cookie_details?.[n]?.retention||s.retention||t('unconfigured'))+'</p></li>').join('')+'</ul>'+(s.privacy_url&&/^https?:\/\//i.test(s.privacy_url)?'<a href="'+esc(s.privacy_url)+'" target="_blank" rel="noopener noreferrer">'+esc(t('provider_info'))+'</a>':'')+'</li>').join('');
    return `<div class="pmcb-category"><div><strong>${esc(name)}</strong><p>${esc(description)}</p>${services?'<details><summary>'+esc(t('services'))+'</summary><ul>'+services+'</ul></details>':''}</div><label class="pmcb-switch">${required?'<span>'+esc(t('always_active'))+'</span>':`<span class="pmcb-sr">${esc(name)}</span><input type="checkbox" data-category="${id}" ${checked?'checked':''}><i></i>`}</label></div>`;
  }
  function modalHtml() {
    const current=getConsent(); const cats=current?current.categories:{necessary:true,preferences:false,analytics:false,marketing:false}; const p=effectivePrivacy();
    return `<div class="pmcb-backdrop"><section class="pmcb-modal" style="${esc(styles())}" role="dialog" lang="${esc(cfg.language)}" aria-modal="true" aria-labelledby="pmcb-modal-title"><button class="pmcb-close" aria-label="${esc(t('close'))}">×</button><header><span class="pmcb-kicker">${esc(t('center'))}</span><h2 id="pmcb-modal-title">${esc(cfg.content.preferences_title)}</h2><p>${esc(cfg.content.preferences_intro)}</p>${p.gpcDetected?'<div class="pmcb-gpc">'+esc(t('gpc'))+'</div>':''}</header><div class="pmcb-categories">${categoryRow('necessary',t('necessary'),t('necessary_description'),true)}${categoryRow('preferences',t('preferences'),t('preferences_description'),cats.preferences)}${categoryRow('analytics',t('analytics'),t('analytics_description'),cats.analytics)}${categoryRow('marketing',t('marketing'),t('marketing_description'),cats.marketing)}</div><div class="pmcb-privacy-choice"><div><strong>${esc(t('do_not_sell'))}</strong><p>${esc(t('separate_right'))}</p></div><label class="pmcb-switch"><span class="pmcb-sr">${esc(t('opt_out'))}</span><input type="checkbox" data-privacy="sale" ${p.saleSharingOptOut?'checked':''} ${p.gpcDetected?'disabled':''}><i></i></label></div><footer><button data-modal-action="save">${esc(cfg.content.save)}</button><button class="pmcb-primary" data-modal-action="reject">${esc(cfg.content.reject)}</button><button class="pmcb-primary" data-modal-action="accept">${esc(cfg.content.accept)}</button></footer></section></div>`;
  }
  function announce(text) { let el=document.getElementById('pmcb-status'); if(!el){el=document.createElement('div');el.id='pmcb-status';el.className='pmcb-sr';el.setAttribute('aria-live','polite');document.body.appendChild(el);} el.textContent=text; }
  function focusable() { return modal ? Array.from(modal.querySelectorAll('button,input:not([disabled]),a[href]')) : []; }
  function keydown(event) {
    if (!modal) return;
    if (event.key==='Escape') closeModal();
    if (event.key==='Tab') { const list=focusable(); if(!list.length)return; const first=list[0],last=list[list.length-1]; if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();} else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();} }
  }
  function openPreferences() {
    if(modal)return; lastFocus=document.activeElement; document.body.insertAdjacentHTML('beforeend',modalHtml()); modal=document.querySelector('.pmcb-backdrop');
    if(cfg.preferenceLogo){
      const brand=document.createElement('span');brand.className='pmcb-brand pmcb-brand--modal';
      const logo=document.createElement('img');logo.src=cfg.preferenceLogo;logo.alt=cfg.preferenceLogoAlt||'';brand.append(logo);
      modal.querySelector('header').prepend(brand);
    }
    inertSiblings=Array.from(document.body.children).filter(n=>n!==modal&&!n.inert);
    inertSiblings.forEach(n=>n.inert=true);document.body.classList.add('pmcb-dialog-open');
    modal.querySelector('.pmcb-close').addEventListener('click',closeModal);
    modal.addEventListener('click',e=>{if(e.target===modal)closeModal();});
    modal.querySelector('[data-modal-action="reject"]').addEventListener('click',()=>saveDecision('reject_all',{preferences:false,analytics:false,marketing:false}));
    const withdrawal=document.createElement('button');withdrawal.type='button';withdrawal.textContent=cfg.content.withdraw;
    withdrawal.onclick=()=>saveDecision('withdraw',{preferences:false,analytics:false,marketing:false});
    modal.querySelector('footer').prepend(withdrawal);
    const notice=document.createElement('p');notice.className='pmcb-reload-notice';notice.append(document.createTextNode(t('reload_notice')+' '));
    const policy=document.createElement('a');policy.textContent=t('privacy_policy');policy.href=cfg.privacyUrl;notice.append(policy);modal.querySelector('footer').before(notice);
    modal.querySelector('[data-modal-action="accept"]').addEventListener('click',()=>saveDecision('accept_all',{preferences:true,analytics:true,marketing:true}));
    modal.querySelector('[data-modal-action="save"]').addEventListener('click',()=>{const v={};modal.querySelectorAll('[data-category]').forEach(x=>v[x.dataset.category]=x.checked);saveDecision('save_preferences',v);});
    const privacy=modal.querySelector('[data-privacy="sale"]'); if(privacy)privacy.addEventListener('change',()=>savePrivacy('opt_out_sale_sharing',privacy.checked,'user'));
    document.addEventListener('keydown',keydown); setTimeout(()=>modal?.querySelector('.pmcb-close').focus(),0);
  }
  function closeModal(){if(!modal)return;modal.remove();modal=null;inertSiblings.forEach(n=>n.inert=false);inertSiblings=[];document.body.classList.remove('pmcb-dialog-open');document.removeEventListener('keydown',keydown);if(lastFocus&&document.contains(lastFocus))lastFocus.focus();}
  // Cookie icon from Lucide (https://lucide.dev), ISC License, Copyright (c) Lucide Contributors.
  const COOKIE_ICON='<svg class="pmcb-reopen-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5"/><path d="M8.5 8.5v.01"/><path d="M16 15.5v.01"/><path d="M12 12v.01"/><path d="M11 17v.01"/><path d="M7 14v.01"/></svg>';
  function launcherHtml() {
    const style=['icon','icon_text','text'].includes(cfg.launcher?.style)?cfg.launcher.style:'icon';
    const extension=cfg.pro && window.pmcbAppearance?.launcher ? window.pmcbAppearance.launcher(cfg,esc) : {className:'',icon:''};
    const icon=style==='text'?'':(extension.icon||COOKIE_ICON);
    const label=style==='icon'?'':'<span class="pmcb-reopen-label">'+esc(t('privacy'))+'</span>';
    const name=style==='icon'?' aria-label="'+esc(t('open_settings'))+'"':'';
    return '<button type="button" class="pmcb-reopen pmcb-reopen--'+style.replace('_','-')+(extension.className?' '+esc(extension.className):'')+'" style="'+esc(styles()+'--pmcb-reopen-z:'+(Number.isInteger(cfg.launcher?.layer)?cfg.launcher.layer:999997)+';')+'" data-pmcb-open-preferences'+name+' title="'+esc(t('open_settings'))+'">'+icon+label+'</button>';
  }
  // Read-only Consent Mode report: order of the PMS default against Google tag
  // commands, competing consent owners, Google tags on the page and the consent
  // state Google actually received (gcs). Nothing here changes consent.
  const googleHost=/(^|\.)(googletagmanager\.com|google-analytics\.com|googleadservices\.com|doubleclick\.net)$/;
  function consentModeReport() {
    const dl=Array.isArray(window.dataLayer)?window.dataLayer:[];
    const marker=Number.isInteger(window.pmcbConsentDefaultIndex)?window.pmcbConsentDefaultIndex:-1;
    const command=entry=>entry&&typeof entry==='object'&&typeof entry.length==='number'&&typeof entry[0]==='string'?Array.from(entry):null;
    const earlier=[],otherDefaults=[];let lastUpdate=null;
    dl.forEach((entry,index)=>{
      const args=command(entry);
      if(args&&args[0]==='consent'&&args[1]==='default'&&index!==marker)otherDefaults.push(index);
      if(args&&args[0]==='consent'&&args[1]==='update')lastUpdate=args[2]||null;
      if(marker>=0&&index<marker&&((args&&['js','config','event'].includes(args[0]))||(entry&&entry.event==='gtm.js')))earlier.push(args?args[0]:'gtm.js');
    });
    const cmps=[['Cookiebot','Cookiebot'],['OneTrust','OneTrust'],['CookieYes','cookieyes'],['Complianz','complianz'],['Borlabs','BorlabsCookie'],['Iubenda','_iub'],['Usercentrics','UC_UI']].filter(([,global])=>window[global]!==undefined).map(([name])=>name);
    const tags=[];
    document.querySelectorAll('script[src],script[data-pmcb-src]').forEach(el=>{
      let url;try{url=new URL(el.getAttribute('src')||el.dataset.pmcbSrc,location.href);}catch(_){return;}
      if(!googleHost.test(url.hostname))return;
      const id=url.searchParams.get('id')||'';
      tags.push({type:url.pathname.includes('gtm.js')?'GTM':url.pathname.includes('gtag')?'gtag':url.hostname,id:id.replace(/[^A-Z0-9-]/gi,'').slice(0,20),held:el.type==='text/plain'});
    });
    const gcs={};let requests=0;
    (performance.getEntriesByType?performance.getEntriesByType('resource'):[]).forEach(entry=>{
      let url;try{url=new URL(entry.name);}catch(_){return;}
      if(!googleHost.test(url.hostname)&&!/(^|\.)google\.com$/.test(url.hostname))return;
      if(!/collect|pagead|conversion|gtm\.js|gtag/.test(url.pathname))return;
      requests++;const value=url.searchParams.get('gcs');if(value&&/^G[0-9]{3}$/.test(value))gcs[value]=(gcs[value]||0)+1;
    });
    const msTags=[];
    document.querySelectorAll('script[src],script[data-pmcb-src]').forEach(el=>{
      let url;try{url=new URL(el.getAttribute('src')||el.dataset.pmcbSrc,location.href);}catch(_){return;}
      const type=/(^|\.)bat\.bing\.com$/.test(url.hostname)?'UET':/(^|\.)clarity\.ms$/.test(url.hostname)?'Clarity':'';
      if(type)msTags.push({type,held:el.type==='text/plain'});
    });
    const microsoft={enabled:cfg.consentMode?.microsoft===true,uetDefault:window.pmcbUetDefault===true,tags:msTags,lastUpdate:lastMicrosoft?clone(lastMicrosoft):null};
    return {mode:cfg.consentMode?.mode||'basic',defaultSet:marker>=0,defaultIndex:marker,tagsBeforeDefault:earlier,otherDefaults:otherDefaults.length,otherCmp:cmps,tags,requests,gcs,lastUpdate,microsoft};
  }
  function showConsentModeCheck() {
    const r=consentModeReport();
    const host=document.createElement('div');host.className='pmcb-cm-check-host';
    host.style.cssText='all:initial;position:fixed;z-index:2147483646;left:16px;top:16px;width:min(460px,calc(100vw - 32px))';
    const root=host.attachShadow({mode:'open'});
    const panel=document.createElement('aside');panel.setAttribute('role','status');panel.lang=cfg.language||'';
    const style=document.createElement('style');style.textContent='aside{box-sizing:border-box;max-height:calc(100vh - 32px);overflow:auto;padding:20px;border:2px solid #79459b;border-radius:14px;background:#fff;color:#07070c;box-shadow:0 16px 48px rgba(7,7,12,.22);font:14px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}h2{margin:0 0 10px;font-size:17px}ul{margin:0;padding:0;list-style:none;display:grid;gap:8px}li{padding-left:26px;position:relative}li:before{position:absolute;left:0;font-weight:700}li.ok:before{content:"✓";color:#15803d}li.bad:before{content:"✗";color:#b91c1c}li.unknown:before{content:"?";color:#a16207}p{margin:12px 0 0;color:#52606d;font-size:12px}button{margin-top:12px;min-height:40px;padding:8px 14px;border:1px solid #d7dee7;border-radius:10px;background:#fff;font:inherit;font-weight:650;cursor:pointer}';
    const title=document.createElement('h2');title.textContent=t('cm_title');
    const list=document.createElement('ul');
    const add=(state,text)=>{const li=document.createElement('li');li.className=state;li.textContent=text;list.append(li);};
    add('ok',t('cm_mode').replace('%s',t('cm_mode_'+r.mode)));
    if(r.mode!=='off'){
      if(!r.defaultSet)add('bad',t('cm_default_missing'));
      else if(r.tagsBeforeDefault.length)add('bad',t('cm_default_late'));
      else add('ok',t('cm_default_ok'));
    }
    if(r.otherDefaults)add('bad',t('cm_other_default'));
    if(r.otherCmp.length)add('bad',t('cm_other_cmp').replace('%s',r.otherCmp.join(', ')));
    add(r.tags.length?'ok':'unknown',r.tags.length?t('cm_tags').replace('%s',r.tags.map(x=>x.type+(x.id?' '+x.id:'')+' — '+t(x.held?'cm_held':'cm_loaded')).join('; ')):t('cm_tags_none'));
    const states=Object.entries(r.gcs).map(([k,v])=>k+' ×'+v).join(', ')||'—';
    add(r.requests?'ok':'unknown',r.requests?t('cm_network').replace('%1$d',String(r.requests)).replace('%2$s',states):t('cm_network_none'));
    if(!r.microsoft.enabled)add('unknown',t('cm_ms_off'));
    else add(r.microsoft.uetDefault?'ok':'bad',t(r.microsoft.uetDefault?'cm_ms_ok':'cm_ms_missing'));
    if(r.microsoft.tags.length)add('ok',t('cm_ms_tags').replace('%s',r.microsoft.tags.map(x=>x.type+' — '+t(x.held?'cm_held':'cm_loaded')).join('; ')));
    if(r.lastUpdate)add('ok',t('cm_signals').replace('%s',Object.entries(r.lastUpdate).filter(([k])=>k!=='security_storage').map(([k,v])=>k+'='+v).join(', ')));
    const note=document.createElement('p');note.textContent=t('cm_note');
    const close=document.createElement('button');close.type='button';close.textContent=t('cm_close');close.onclick=()=>host.remove();
    panel.append(title,list,note,close);root.append(style,panel);document.body.append(host);
  }
  // Measurement check (?pmcb_measure_check=1, opened from the admin; read-only). "Consent given" alone does not
  // prove measurement: the report tells apart no consent, a server-side block (PixelYourSite's own filter
  // request), a tracker that failed to start, a duplicated tag, and counts the page views this page sent.
  function measurePageViews() {
    // gcs G1xy: y=1 means analytics_storage granted; Advanced Consent Mode sends cookieless pings with y=0.
    let all=0,pageViews=0,withStorage=0;
    (performance.getEntriesByType?performance.getEntriesByType('resource'):[]).forEach(entry=>{
      let url;try{url=new URL(entry.name);}catch(_){return;}
      if(!/\/collect$/.test(url.pathname)||!(googleHost.test(url.hostname)||/(^|\.)analytics\.google\.com$/.test(url.hostname)))return;
      all++;if(url.searchParams.get('en')!=='page_view')return;
      pageViews++;const gcs=url.searchParams.get('gcs')||'';if(!/^G1[01-]0$/.test(gcs))withStorage++;
    });
    return {all,pageViews,withStorage};
  }
  async function measurementReport() {
    const consent=getConsent(),analytics=consent?.categories?.analytics===true,marketing=consent?.categories?.marketing===true;
    const pys=window.pysOptions&&typeof window.pysOptions==='object'?window.pysOptions:null;
    const gaIds=(Array.isArray(pys?.ga?.trackingIds)?pys.ga.trackingIds:[]).filter(x=>typeof x==='string'&&x);
    let server=null;
    if(pys&&typeof pys.ajaxUrl==='string'){
      try{const url=new URL(pys.ajaxUrl,location.href);if(url.origin===location.origin){url.searchParams.set('action','pys_get_gdpr_filters_values');const res=await fetch(url,{credentials:'same-origin',cache:'no-store'});const json=await res.json();if(json&&json.success&&json.data)server={analytics:json.data.analytics_disabled_by_api!==true&&json.data.all_disabled_by_api!==true,marketing:json.data.facebook_disabled_by_api!==true&&json.data.all_disabled_by_api!==true};}}catch(_){}
    }
    const configs={};
    ['dataLayer','dataLayerPYS'].forEach(name=>{const list=window[name];if(Array.isArray(list))list.forEach(entry=>{if(entry&&typeof entry==='object'&&typeof entry.length==='number'&&entry[0]==='config'&&typeof entry[1]==='string')configs[entry[1]]=(configs[entry[1]]||0)+1;});});
    const tags={};
    document.querySelectorAll('script[src]').forEach(el=>{let url;try{url=new URL(el.src);}catch(_){return;}if(googleHost.test(url.hostname)&&/\/(gtag\/js|gtm\.js)$/.test(url.pathname)){const id=(url.searchParams.get('id')||'').replace(/[^A-Z0-9-]/gi,'').slice(0,20)||url.pathname;tags[id]=(tags[id]||0)+1;}});
    const errors=(Array.isArray(window.pmcbMeasureErrors)?window.pmcbMeasureErrors:[]).filter(e=>/pixelyoursite|googletagmanager|google-analytics|gtag|pixel/i.test(e.f)||/\b(Cookies|pys|gtag|dataLayer|fbq)\b/.test(e.m)).map(e=>e.m);
    const hits=measurePageViews();
    const duplicates=[...Object.entries(tags).filter(([,n])=>n>1).map(([id,n])=>id+' ×'+n),...Object.entries(configs).filter(([,n])=>n>1).map(([id,n])=>'config '+id+' ×'+n)];
    if(hits.pageViews>1)duplicates.push('page_view ×'+hits.pageViews);
    const notStarted=errors.length>0||(gaIds.length>0&&!gaIds.some(id=>configs[id]));
    let verdict='ok';
    if(!analytics&&hits.withStorage>0)verdict='sent_without_consent';
    else if(!consent)verdict='no_decision';
    else if(!analytics)verdict='no_consent';
    else if(server&&!server.analytics)verdict='server_block';
    else if(notStarted)verdict='init_failed';
    else if(duplicates.length)verdict='duplicate';
    else if(hits.pageViews!==1)verdict='no_hit';
    return {verdict,decided:!!consent,analytics,marketing,stateCookie:/(?:^|;\s*)pmcb_state=/.test(document.cookie),pys:!!pys,server,tags,errors,pageViews:hits.pageViews,withStorage:hits.withStorage,duplicates};
  }
  async function showMeasurementCheck() {
    const host=document.createElement('div');host.className='pmcb-measure-check-host';
    host.style.cssText='all:initial;position:fixed;z-index:2147483646;left:16px;top:16px;width:min(480px,calc(100vw - 32px))';
    const root=host.attachShadow({mode:'open'});
    const panel=document.createElement('aside');panel.setAttribute('role','status');panel.lang=cfg.language||'';
    const style=document.createElement('style');style.textContent='aside{box-sizing:border-box;max-height:calc(100vh - 32px);overflow:auto;padding:20px;border:2px solid #79459b;border-radius:14px;background:#fff;color:#07070c;box-shadow:0 16px 48px rgba(7,7,12,.22);font:14px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}h2{margin:0 0 10px;font-size:17px}p{margin:0 0 10px}ul{margin:0 0 12px;padding:0;list-style:none}li{margin:6px 0;padding-left:22px;position:relative}li:before{position:absolute;left:0;font-weight:700}li.ok:before{content:"✓";color:#15803d}li.bad:before{content:"!";color:#b91c1c}li.unknown:before{content:"?";color:#5b677a}.verdict{font-weight:600}button{font:inherit;padding:6px 14px;border-radius:8px;border:1px solid #79459b;background:#79459b;color:#fff;cursor:pointer}';
    const title=document.createElement('h2');title.textContent=t('ms_title');
    const status=document.createElement('p');status.textContent=t('ms_checking');
    panel.append(title,status);root.append(style,panel);document.body.append(host);
    const until=Date.now()+12000;
    while(Date.now()<until&&!(getConsent()?.categories?.analytics===true&&measurePageViews().pageViews>0))await new Promise(r=>setTimeout(r,500));
    await new Promise(r=>setTimeout(r,1500));
    const r=await measurementReport();
    status.className='verdict';status.textContent=t('ms_v_'+r.verdict);
    const list=document.createElement('ul');
    const add=(state,text)=>{const li=document.createElement('li');li.className=state;li.textContent=text;list.append(li);};
    add(r.analytics?'ok':'unknown',t('ms_consent').replace('%1$s',t(r.analytics?'ms_on':'ms_off')).replace('%2$s',t(r.marketing?'ms_on':'ms_off')));
    if(r.pys){
      add(r.stateCookie?'ok':(r.decided?'bad':'unknown'),t('ms_state_cookie').replace('%s',t(r.stateCookie?'ms_present':'ms_missing')));
      if(r.server)add(r.server.analytics===r.analytics?'ok':'bad',t('ms_server').replace('%1$s',t(r.server.analytics?'ms_allowed':'ms_blocked')).replace('%2$s',t(r.server.marketing?'ms_allowed':'ms_blocked')));
      else add('unknown',t('ms_server_unknown'));
    }
    const tagList=Object.entries(r.tags).map(([id,n])=>id+(n>1?' ×'+n:''));
    add(tagList.length?'ok':'unknown',t('ms_tags').replace('%s',tagList.join(', ')||t('ms_none')));
    if(r.errors.length)add('bad',t('ms_errors').replace('%s',r.errors.slice(0,3).join(' | ')));
    add((r.analytics?r.pageViews===1:r.withStorage===0)?'ok':'bad',t('ms_hits').replace('%d',String(r.pageViews)));
    if(r.duplicates.length)add('bad',t('ms_duplicates').replace('%s',r.duplicates.join(', ')));
    const note=document.createElement('p');note.textContent=t('ms_note');
    const close=document.createElement('button');close.type='button';close.textContent=t('cm_close');close.onclick=()=>host.remove();
    panel.append(list,note,close);
  }
  // Blocked players get an in-place notice; Elementor video widgets build their
  // player in JavaScript, so their wrapper receives the same notice.
  const elementorProviders={youtube:'youtube',vimeo:'vimeo'};
  const scriptEmbeds={'.calendly-inline-widget':'calendly','blockquote.instagram-media':'instagram','blockquote.twitter-tweet':'x-embed','blockquote.tiktok-embed':'tiktok-embed'};
  // The first frame is stored on this website (never loaded from the provider before consent).
  function posterUrl(value) {
    if(!value)return '';
    try{const url=new URL(value,location.href);return url.origin===location.origin&&/\/pmcb-posters\/(youtube|vimeo)-[A-Za-z0-9_-]+\.jpg$/.test(url.pathname)?url.href:'';}catch(_){return '';}
  }
  function placeholderBox(service, poster) {
    const box=document.createElement('div');box.className='pmcb-embed-placeholder';
    const frame=posterUrl(poster);if(frame){box.classList.add('pmcb-embed-placeholder--poster');box.style.setProperty('--pmcb-poster','url('+JSON.stringify(frame)+')');}box.dataset.pmcbPlaceholder=service.id;box.dataset.pmcbReason=blockReason(service.id);box.setAttribute('lang',cfg.language||'');
    const text=document.createElement('p');
    const categoryName=t(service.category);
    const state=serviceState(service.id);
    const privacyBlocked=state.reason!=='consent';
    text.textContent=(state.playOnClick?t(state.reason==='gpc'?'embed_play_gpc':'embed_play_opt_out'):privacyBlocked?t('embed_unavailable'):t('embed_blocked')).replace('%1$s',service.name||service.id).replace('%2$s',categoryName);
    box.append(text);
    const actions=document.createElement('div');actions.className='pmcb-embed-actions';
    if(state.playOnClick){
      const play=document.createElement('button');play.type='button';play.className='pmcb-primary';play.textContent=t('embed_play');
      play.addEventListener('click',()=>requestPlayer(service.id));
      actions.append(play);
    }else if(!privacyBlocked){
      const load=document.createElement('button');load.type='button';load.className='pmcb-primary';load.textContent=t('embed_load');
      // The click on one video is also the visitor's request to play it.
      load.addEventListener('click',()=>{if(playerServices.has(service.id))requested.add(service.id);const c=getConsent()?.categories||{};const next={preferences:!!c.preferences,analytics:!!c.analytics,marketing:!!c.marketing};next[service.category]=true;saveDecision('save_preferences',next);});
      actions.append(load);
    }
    const settings=document.createElement('button');settings.type='button';settings.textContent=t('open_settings');settings.addEventListener('click',openPreferences);
    actions.append(settings);box.append(actions);
    return box;
  }
  function releasePlaceholder(el) {
    const box=el.previousElementSibling;
    if(box?.matches?.('.pmcb-embed-placeholder'))box.remove();
    if(el.dataset.pmcbHidden){el.style.display=el.dataset.pmcbHidden==='-'?'':el.dataset.pmcbHidden;delete el.dataset.pmcbHidden;}
  }
  function renderPlaceholders() {
    if(preview)return;
    document.querySelectorAll('iframe[data-pmcb-src][data-pmcb-service]').forEach(el=>{
      const service=serviceById(el.dataset.pmcbService);
      if(!service||el.getAttribute('src')||canRunService(service.id)){releasePlaceholder(el);return;}
      const current=el.previousElementSibling?.matches?.('.pmcb-embed-placeholder')?el.previousElementSibling:null;
      if(current&&current.dataset.pmcbReason===blockReason(service.id))return;
      current?.remove();
      const box=placeholderBox(service,el.dataset.pmcbPoster);
      const width=el.getAttribute('width'),height=el.getAttribute('height');
      if(width&&/^\d+$/.test(width))box.style.maxWidth=width+'px';
      if(width&&height&&/^\d+$/.test(width)&&/^\d+$/.test(height))box.style.aspectRatio=width+' / '+height;
      if(!el.dataset.pmcbHidden)el.dataset.pmcbHidden=el.style.display||'-';el.style.display='none';
      el.before(box);
    });
    // Script-built embeds keep their own markup; the notice goes right above it.
    Object.entries(scriptEmbeds).forEach(([selector,id])=>document.querySelectorAll(selector).forEach(el=>{
      const service=serviceById(id);const existing=el.previousElementSibling?.matches?.('.pmcb-embed-placeholder[data-pmcb-placeholder="'+id+'"]')?el.previousElementSibling:null;
      if(!service||canRunService(service.id)){existing?.remove();return;}
      if(existing&&existing.dataset.pmcbReason!==blockReason(service.id))existing.remove();else if(existing)return;
      el.before(placeholderBox(service));
    }));
    document.querySelectorAll('.elementor-widget-video').forEach(widget=>{
      let settings={};try{settings=JSON.parse(widget.getAttribute('data-settings')||'{}');}catch(_){}
      const provider=elementorProviders[settings.video_type]||(Object.keys(elementorProviders).find(id=>settings[id+'_url']));
      const service=provider&&serviceById(provider);
      const wrapper=widget.querySelector('.elementor-wrapper')||widget.querySelector('.elementor-widget-container')||widget;
      const existing=wrapper.querySelector(':scope > .pmcb-embed-placeholder');
      if(!service||canRunService(service.id)){existing?.remove();return;}
      if(existing&&existing.dataset.pmcbReason!==blockReason(service.id))existing.remove();else if(existing)return;
      wrapper.prepend(placeholderBox(service,widget.dataset.pmcbPoster));
    });
  }
  function render() {
    const root=document.getElementById('pmcb-root'); if(!root)return;
    renderPlaceholders();
    const c=getConsent(),launcherElsewhere=Array.from(document.querySelectorAll('[data-pmcb-open-preferences],[data-pmcb-open-privacy]')).some(x=>!root.contains(x));
    root.innerHTML=c?(cfg.launcher?.hidden&&launcherElsewhere?'':launcherHtml()):bannerHtml();
    stylePreferenceLaunchers();
    root.querySelectorAll('[data-pmcb-open-preferences],[data-action="customize"]').forEach(x=>x.addEventListener('click',openPreferences));
    const reject=root.querySelector('[data-action="reject"]'); if(reject)reject.addEventListener('click',()=>saveDecision('reject_all',{preferences:false,analytics:false,marketing:false}));
    const accept=root.querySelector('[data-action="accept"]'); if(accept)accept.addEventListener('click',()=>saveDecision('accept_all',{preferences:true,analytics:true,marketing:true}));
    document.querySelectorAll('[data-pmcb-open-preferences]').forEach(x=>{if(!x.dataset.pmcbBound){x.dataset.pmcbBound='1';x.addEventListener('click',openPreferences);}});
  }

  window.PMCookieBanner = Object.freeze({
    getConsent,
    hasConsent,
    openPreferences,
    onChange(callback){if(typeof callback!=='function')return()=>{};listeners.add(callback);return()=>listeners.delete(callback);},
    registerService(service){
      if(!service || typeof service.id!=='string' || !/^[a-z0-9_-]+$/.test(service.id) || !['necessary','preferences','analytics','marketing'].includes(service.category))throw new TypeError('Invalid service definition');
      if(serviceById(service.id))throw new Error('Service already registered');
      if(service.storage!==undefined&&(!Array.isArray(service.storage)||service.storage.some(e=>!e||!['local','session'].includes(e.type)||!/^[A-Za-z0-9_.:-]{1,128}\*?$/.test(String(e.key||'')))))throw new TypeError('Invalid storage declaration');
      if(service.domains!==undefined&&(!Array.isArray(service.domains)||service.domains.some(d=>typeof d!=='string'||!/^[a-z0-9.-]+$/i.test(d))))throw new TypeError('Invalid domains');
      const entry=clone({...service,sale_or_sharing:service.sale_or_sharing||'unknown'});
      cfg.services.push(entry);
      if(Array.isArray(window.pmcbCookieRules)&&(entry.domains||entry.cookies))window.pmcbCookieRules.push({id:entry.id,category:entry.category,cookies:entry.cookies||[],domains:entry.domains||[]});
      if(!canRunService(entry.id))removeServiceStorage(entry);
      activateManaged();renderPlaceholders();
    },
    get policyVersion(){return cfg.policyVersion;},
    diagnostics(){
      const log=Array.isArray(window.pmcbResourceLog)?window.pmcbResourceLog:[];
      const blocked=diagnostics.blocked.slice();
      log.filter(entry=>entry.blocked).forEach(entry=>{if(!blocked.some(b=>b.origin===entry.origin&&b.type===entry.type))blocked.push({type:entry.type,origin:entry.origin,service:entry.service,category:(serviceById(entry.service)||{}).category||''});});
      return clone({policyVersion:cfg.policyVersion,consentMode:consentModeReport(),blocked,errors:diagnostics.errors,unmanaged:log.filter(entry=>!entry.managed),pending:Array.from(document.querySelectorAll('script[type="text/plain"][data-pmcb-src],iframe[data-pmcb-src]:not([src])')).map(el=>({type:el.tagName.toLowerCase(),service:el.dataset.pmcbService||'',category:el.dataset.pmcbCategory||''}))});
    },
    getPrivacyState:()=>clone(effectivePrivacy()),
    canRunService,
    getServiceState:id=>serviceState(String(id||'')),
    whenReady:()=>ready.then(()=>window.PMCookieBanner),
    openPrivacyChoices:openPreferences,
    onPrivacyChange(callback){if(typeof callback!=='function')return()=>{};privacyListeners.add(callback);return()=>privacyListeners.delete(callback);}
  });

  if(preview)window.addEventListener('pmcb:preview-reset',()=>{memoryConsent=null;memoryPrivacy=null;closeModal();render();});

  if (gpcDetected()) {
    const p=getPrivacy();
    if(!p.saleSharingOptOut)savePrivacy('opt_out_sale_sharing',true,'gpc');
  }
  if(!preview){
    const api=window.PMCookieBanner,run=fn=>{if(typeof fn!=='function')return;try{fn(api);}catch(e){if(window.console)console.warn('PMS Cookie Banner: integration callback failed: '+e.message);}};
    const queued=Array.isArray(window.pmcbQueue)?window.pmcbQueue.slice():[];
    window.pmcbQueue={push:(...fns)=>{fns.forEach(run);return 0;}};
    markReady(api);
    queued.forEach(run);
    window.dispatchEvent(new CustomEvent('pmcb:ready',{detail:{consent:getConsent(),privacy:effectivePrivacy(),policyVersion:cfg.policyVersion}}));
  }else markReady(window.PMCookieBanner);
  document.addEventListener('pmcb-resource-blocked',e=>{const d=e.detail||{};if(diagnostics.blocked.length<100&&!diagnostics.blocked.some(x=>x.origin===d.origin&&x.type===d.type))diagnostics.blocked.push(clone(d));});
  function start(){
    updateSignals(getConsent()?.categories||{});
    syncStateCookie();
    render();activateManaged();
    const managed='script[type="text/plain"],iframe[data-pmcb-src]';
    new MutationObserver(records=>{if(records.some(r=>(r.type==='attributes'&&r.target.matches?.(managed))||Array.from(r.addedNodes).some(n=>n.nodeType===1 && (n.matches?.(managed+',.elementor-widget-video,'+Object.keys(scriptEmbeds).join(','))||n.querySelector?.(managed+',.elementor-widget-video,'+Object.keys(scriptEmbeds).join(',')))))){activateManaged();renderPlaceholders();}}).observe(document.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['data-pmcb-src']});
    document.addEventListener('click',e=>{if(e.target.closest('[data-pmcb-open-preferences],[data-pmcb-open-privacy]')){e.preventDefault();openPreferences();}});
    if(!preview&&new URLSearchParams(location.search).get('pmcb_cm_check')==='1')setTimeout(showConsentModeCheck,2500);
    if(!preview&&new URLSearchParams(location.search).get('pmcb_measure_check')==='1')setTimeout(showMeasurementCheck,1500);
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start,{once:true});else start();
  window.addEventListener('storage',e=>{if(preview)return;if(e.key===CONSENT_KEY||e.key===PRIVACY_KEY){
    memoryConsent=null;memoryPrivacy=null;updateSignals(getConsent()?.categories||{});syncStateCookie();enforceRevocation();render();activateManaged();
  }});
})();
