(function(){
  'use strict';
  document.querySelector('[data-pmcb-policy-form]')?.addEventListener('submit',async event=>{
    event.preventDefault();
    const form=event.currentTarget,button=form.querySelector('button'),status=form.querySelector('[data-pmcb-policy-result]');
    if(!button||!status||button.disabled)return;
    button.disabled=true;status.textContent=form.dataset.saving;status.classList.remove('is-error');
    const body=new FormData(form);body.set('pmcb_ajax','1');
    try{
      const response=await fetch(form.getAttribute('action'),{method:'POST',credentials:'same-origin',body});
      let result;
      try{result=JSON.parse(await response.text());}catch(_){throw new Error(form.dataset.error);}
      if(!result||typeof result.success!=='boolean'||typeof result.data?.message!=='string')throw new Error(form.dataset.error);
      if(!response.ok||!result.success)throw new Error(result.data.message);
      status.textContent=result.data.message;
      const summary=document.querySelector('[data-pmcb-policy-summary]');if(summary)summary.textContent=result.data.message;
      document.querySelectorAll('.pmcb-policy-notice').forEach(notice=>notice.remove());
    }catch(error){status.textContent=error.message||form.dataset.error;status.classList.add('is-error');}
    finally{button.disabled=false;}
  });
  document.querySelector('[data-pmcb-copy-policy]')?.addEventListener('click',async event=>{
    const button=event.currentTarget;
    const text=document.querySelector('#pmcb-policy-copy');
    const feedback=document.querySelector('[data-pmcb-copy-status]');
    if(!text||!feedback)return;
    try{
      if(!navigator.clipboard?.writeText)throw new Error('clipboard-unavailable');
      await navigator.clipboard.writeText(text.value);
      feedback.textContent=button.dataset.copied;
    }catch(_){
      text.focus();text.select();feedback.textContent=button.dataset.copyFallback;
    }
  });
  document.querySelector('[data-pmcb-upsell-close]')?.addEventListener('click',event=>{
    const promo=event.currentTarget.closest('.pmcb-upsell');promo?.remove();
    document.querySelector('.pmcb-tabs a.is-active')?.focus();
  });
  const form=document.querySelector('[data-pmcb-form]');
  const frame=document.querySelector('[data-pmcb-preview-frame]');
  const data=window.pmcbAdminPreview;
  const tr=key=>data?.ui?.[key]||key;
  let dirty=false,timer;
  const section=form?.elements.section.value;
  const key='pmcb-admin-draft:'+location.host+':'+section;
  const status=form?.querySelector('[data-pmcb-dirty]');
  const read=()=>Object.fromEntries(Array.from(form.elements).filter(x=>x.name&&!['_wpnonce','_wp_http_referer','pmcb_ajax'].includes(x.name)).map(x=>[x.name,x.type==='checkbox'?x.checked:x.value]));
  function preview(){
    if(!frame||!data)return;
    const config=structuredClone(data.config);
    config.enabled=true;config.services=[];
    if(form){
      const values=read();
      if(section==='banner'){
        Object.keys(config.content).forEach(k=>{if(k in values)config.content[k]=values[k];});
        const target=data.catalogs?.[values.language];
        if(target){
          for(const key of Object.keys(config.content)){
            if(Object.values(data.catalogs).some(c=>c[key]===config.content[key]))config.content[key]=target[key];
          }
          config.language=values.language;config.translations=target;
        }
        config.showAttribution=data.brandingLocked===true || values.show_branding===true;
        config.attributionLogo=config.showAttribution?data.brandingLogo:'';
        if(!config.pro)config.preferenceLogo=config.attributionLogo;
        config.privacyUrl=values.privacy_url;
        config.launcher={style:values.launcher_style||'icon',hidden:values.launcher_hidden===true,layer:/^\d{1,6}$/.test(String(values.launcher_layer||''))?Math.max(1,Math.min(999999,Number(values.launcher_layer))):999997};
        config.overlay={enabled:values.overlay_enabled===true,strength:/^\d{1,2}$/.test(String(values.overlay_strength??''))?Math.min(80,Number(values.overlay_strength)):38};
      }
      if(config.pro && window.pmcbAppearanceAdmin)window.pmcbAppearanceAdmin.preview(config,values,section,data);
    }
    const json=JSON.stringify(config).replace(/</g,'\\u003c');
    const attr=value=>String(value).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
    const styles=[data.css,...(data.extensions?.styles||[])].map(url=>'<link rel="stylesheet" href="'+attr(url)+'">').join('');
    const scripts=[...(data.extensions?.scripts||[]),data.js].map(url=>'<script src="'+attr(url)+'"></script>').join('');
    frame.srcdoc='<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">'+styles+'</head><body style="margin:0;background:#edf1f5"><div style="padding:28px;color:#64748b;font:18px system-ui">'+tr('page_preview')+'</div><div id="pmcb-root"></div><script>window.pmcbPreviewConfig='+json+';</script>'+scripts+'</body></html>';
  }
  function changed(){
    dirty=true;status.textContent=tr('unsaved_changes');status.classList.add('is-dirty');
    try{sessionStorage.setItem(key,JSON.stringify(read()));}catch(_){}
    clearTimeout(timer);timer=setTimeout(preview,200);
  }
  if(form){
    try{
      const saved=JSON.parse(sessionStorage.getItem(key)||'null');
      if(saved&&section==='services'){
        const indexes=new Set(Object.keys(saved).map(k=>k.match(/^services\[(new_\d+)\]/)?.[1]).filter(Boolean));
        for(const index of indexes)document.querySelector('[data-service-list]').insertAdjacentHTML('beforeend',document.querySelector('#pmcb-service-template').innerHTML.replaceAll('__INDEX__',index));
      }
      if(saved){for(const [name,value] of Object.entries(saved)){const input=form.elements.namedItem(name);if(input){if(input.type==='checkbox')input.checked=value;else input.value=value;}}dirty=true;status.textContent=tr('draft_restored');}
    }catch(_){}
    form.addEventListener('input',changed);form.addEventListener('change',changed);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      const submit=form.querySelector('[type=submit],.button-primary');
      submit.disabled=true;status.textContent=tr('saving');
      const payload=new FormData(form);payload.set('pmcb_ajax','1');
      try{
        const response=await fetch(form.getAttribute('action'),{method:'POST',credentials:'same-origin',body:payload});
        let result;
        try{result=JSON.parse(await response.text());}
        catch(_){throw new Error(tr('save_invalid_response').replace('%d',response.status));}
        if(!result||typeof result.success!=='boolean'||!result.data||typeof result.data!=='object')throw new Error(tr('save_invalid_response').replace('%d',response.status));
        if(!response.ok||!result.success)throw new Error(result.data?.message||tr('save_unconfirmed'));
        if(!Number.isInteger(result.data.revision)||!result.data.config||typeof result.data.config!=='object')throw new Error(tr('save_invalid_response').replace('%d',response.status));
        form.elements.revision.value=result.data.revision;data.config=result.data.config;
        dirty=false;sessionStorage.removeItem(key);status.textContent=tr('saved_revision').replace('%d',result.data.revision);status.classList.remove('is-dirty');preview();
      }catch(error){status.textContent=error.message;status.classList.add('is-dirty');}
      finally{submit.disabled=false;}
    });
    window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
    document.querySelectorAll('.pmcb-tabs a').forEach(a=>a.addEventListener('click',()=>{dirty=false;}));
  }
  const mode=document.querySelector('[data-pmcb-preview-mode]');
  if(mode&&frame)mode.onclick=()=>{const mobile=frame.style.maxWidth!=='390px';frame.style.maxWidth=mobile?'390px':'100%';mode.textContent=tr(mobile?'desktop_view':'mobile_view');};
  const classificationNotice=document.querySelector('[data-pmcb-classification-notice]');
  if(classificationNotice&&data?.classificationNonce){
    const title=classificationNotice.querySelector('[data-pmcb-classification-title]');
    const message=classificationNotice.querySelector('[data-pmcb-classification-message]');
    let polls=0;
    const pollClassification=async()=>{
      try{
        const body=new URLSearchParams({action:'pmcb_classification_status',nonce:data.classificationNonce});
        const response=await fetch(window.ajaxurl,{method:'POST',credentials:'same-origin',body});
        const result=await response.json();if(!response.ok||!result.success)throw new Error('status');
        const state=result.data;
        if(state.status==='complete'){
          if(!dirty){location.reload();return;}
          title.textContent=tr('classification_complete');message.textContent=tr('classification_local_updated');return;
        }
        if(state.status==='disabled'){title.textContent=tr('classification_disabled');message.textContent=state.message;return;}
        title.textContent=tr(state.status==='processing'?'classification_now':'classification_auto_continue');
        message.textContent=tr('classification_count_short').replace('%d',state.pending);
      }catch(_){ }
      if(++polls<60)setTimeout(pollClassification,5000);
    };
    setTimeout(pollClassification,3000);
  }
  preview();
  const scanStart=document.querySelector('[data-pmcb-scan-start]');
  if(scanStart)scanStart.addEventListener('click',async()=>{
    const output=document.querySelector('[data-pmcb-scan-status]');
    if(dirty){output.textContent=tr('save_catalog_first');return;}
    const scanTab=window.open('about:blank','pmcb-runtime-scan');
    if(scanTab){scanTab.document.title=tr('scan_preparing');const p=scanTab.document.createElement('p');p.style.cssText='font:16px system-ui;padding:32px';p.textContent=tr('scan_preparing');scanTab.document.body.replaceChildren(p);}
    scanStart.disabled=true;output.textContent=tr('scan_preparing');
    try{
      const body=new URLSearchParams({action:'pmcb_browser_scan_start',nonce:scanStart.dataset.nonce});
      const response=await fetch(window.ajaxurl,{method:'POST',credentials:'same-origin',body});
      const result=await response.json();
      if(!response.ok||!result.success)throw new Error(result.data?.message||tr('scan_start_failed'));
      dirty=false;sessionStorage.removeItem(key);
      if(scanTab&&!scanTab.closed){scanTab.location.assign(result.data.scan_url);output.textContent=tr('scan_opened').replace('%d',result.data.pages);scanStart.textContent=tr('scan_other_tab');}
      else location.assign(result.data.scan_url);
    }catch(error){if(scanTab)scanTab.close();output.textContent=error.message;scanStart.disabled=false;}
  });
  document.querySelector('[data-add-service]')?.addEventListener('click',()=>{
    const template=document.querySelector('#pmcb-service-template');
    const list=document.querySelector('[data-service-list]');
    list.insertAdjacentHTML('beforeend',template.innerHTML.replaceAll('__INDEX__','new_'+Date.now()));
    list.lastElementChild.open=true;changed();
  });
})();
