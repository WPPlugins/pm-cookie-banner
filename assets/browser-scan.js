(()=>{
 'use strict';if(!window.pmcbBrowserScanUrl)return;
 const labels=window.pmcbBrowserScanI18n||{};
 const tr=key=>labels[key]||key;
 const fmt=(key,...values)=>tr(key).replace(/%(\d+)\$d/g,(_,index)=>String(values[Number(index)-1]??''));
 const cookies=new Set(),resources=new Set(),overflow={cookies:false,scripts:false};
 // Same limit as BrowserScan::LIMIT. The site's own files are not services and are skipped.
 const LIMIT=200,own=location.hostname.replace(/^www\./,'');
 const addCookie=name=>{if(cookies.has(name))return;if(cookies.size<LIMIT)cookies.add(name);else overflow.cookies=true;};
 const addResource=url=>{if(!url||resources.has(url))return;try{if(new URL(url).hostname.replace(/^www\./,'')===own)return;}catch{return;}if(resources.size<LIMIT)resources.add(url);else overflow.scripts=true;};
 let state=null,continuing=false,finishing=false,completed=false,advanceTimer=null,advanceAt=0,heartbeat=null,overlayRoot=null;
 const cleanUrl=value=>{try{const url=new URL(value,location.href);return url.origin+url.pathname;}catch{return '';}};
 const sample=()=>{
  document.cookie.split(';').forEach(part=>{const name=part.trim().split('=')[0];if(/^[A-Za-z0-9_.-]{1,128}$/.test(name)&&!/^(wordpress_|wp-settings)/.test(name))addCookie(name);});
  document.querySelectorAll('script[src],script[data-pmcb-src],iframe[src],iframe[data-pmcb-src]').forEach(node=>{addResource(cleanUrl(node.getAttribute('src')||node.getAttribute('data-pmcb-src')));});
  performance.getEntriesByType('resource').forEach(entry=>{if(!['script','iframe','xmlhttprequest','fetch','beacon','img'].includes(entry.initiatorType))return;addResource(cleanUrl(entry.name));});
 };
 const payload=()=>JSON.stringify({cookies:[...cookies].sort(),scripts:[...resources].sort(),overflow});
 const post=body=>fetch(window.pmcbBrowserScanUrl,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive:true,body:new URLSearchParams(body)});
 const status=(message,counts)=>{
  const text=overlayRoot?.querySelector('[data-pmcb-runtime-status]');if(text)text.textContent=message;
  const found=overlayRoot?.querySelector('[data-pmcb-runtime-counts]');if(found)found.textContent=fmt('runtime_counts',counts?.cookies??cookies.size,counts?.scripts??resources.size);
 };
 const finish=async()=>{
  finishing=true;clearTimeout(advanceTimer);status(tr('runtime_classifying'));sample();
  try{
   const response=await post({action:'pmcb_browser_scan_finish',nonce:state.finish_nonce,report:payload()});const result=await response.json();
   if(!response.ok||!result.success)throw new Error(result.data?.message||tr('runtime_finish_error'));
   completed=true;location.assign(result.data.admin_url||state.admin_url);
  }catch(error){finishing=false;status(error.message+' '+tr('runtime_try_again'));}
 };
 const advance=async()=>{
  if(!state||continuing||finishing||completed)return;advanceAt=0;sample();status(fmt('runtime_saving',state.page_index+1,state.pages_total));
  try{
   const response=await post({action:'pmcb_browser_scan_report',nonce:state.nonce,report:payload(),advance:'1',page_index:String(state.page_index)});const result=await response.json();
   if(!response.ok||!result.success)throw new Error(result.data?.message||tr('runtime_page_error'));
   if(result.data.done){state.completed_pages=result.data.completed_pages;await finish();return;}
   continuing=true;location.assign(result.data.next_url);
  }catch(error){status(error.message+' '+tr('runtime_retry'));advanceTimer=setTimeout(advance,8000);}
 };
 const skipPage=async()=>{
  if(!state||continuing||finishing||completed)return;clearTimeout(advanceTimer);
  try{
   const response=await post({action:'pmcb_browser_scan_skip',nonce:state.nonce,page_index:String(state.page_index),page_url:location.origin+location.pathname});const result=await response.json();
   if(!response.ok||!result.success)throw new Error(result.data?.message||tr('runtime_page_error'));
   if(result.data.done){await finish();return;}
   continuing=true;location.assign(result.data.next_url);
  }catch(error){status(error.message+' '+tr('runtime_retry'));}
 };
 const interrupt=()=>{
  if(!state?.interrupt_nonce||continuing||finishing||completed)return;
  const body=new URLSearchParams({action:'pmcb_browser_scan_interrupt',nonce:state.interrupt_nonce});
  if(navigator.sendBeacon)navigator.sendBeacon(window.pmcbBrowserScanUrl,body);else fetch(window.pmcbBrowserScanUrl,{method:'POST',credentials:'same-origin',keepalive:true,body});
 };
 const overlay=()=>{
  const host=document.createElement('div');host.className='pmcb-runtime-scan-host';
  const hostStyles={all:'initial',position:'fixed',display:'block','z-index':'2147483646',right:'16px',bottom:'16px',width:'min(420px, calc(100vw - 32px))',height:'auto',margin:'0',padding:'0',border:'0',transform:'none','box-sizing':'border-box'};
  Object.entries(hostStyles).forEach(([name,value])=>host.style.setProperty(name,value,'important'));
  overlayRoot=host.attachShadow({mode:'open'});
  const root=document.createElement('aside');root.className='pmcb-runtime-scan';root.setAttribute('role','status');
  const heading=document.createElement('strong');heading.textContent=tr('runtime_keep_open');root.appendChild(heading);
  const current=document.createElement('p');current.setAttribute('data-pmcb-runtime-status','');root.appendChild(current);
  const counts=document.createElement('small');counts.setAttribute('data-pmcb-runtime-counts','');root.appendChild(counts);
  const warning=document.createElement('p');warning.className='pmcb-runtime-warning';warning.textContent=tr('runtime_warning');root.appendChild(warning);
  const skip=document.createElement('button');skip.type='button';skip.className='pmcb-runtime-skip';skip.textContent=tr('runtime_skip');skip.addEventListener('click',skipPage);root.appendChild(skip);
  const style=document.createElement('style');style.textContent='*{box-sizing:border-box}.pmcb-runtime-scan{display:grid;gap:12px;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);overflow:auto;padding:24px;border:2px solid #79459b;border-radius:16px;background:#fff;color:#07070c;box-shadow:0 16px 48px rgba(7,7,12,.22);font:14px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;letter-spacing:normal;text-align:start;overflow-wrap:anywhere}.pmcb-runtime-scan strong{display:block;margin:0;font-size:18px;line-height:1.4;font-weight:700}.pmcb-runtime-scan p{margin:0}.pmcb-runtime-scan small{display:block;color:#52606d;font-size:12px;line-height:1.5}.pmcb-runtime-scan .pmcb-runtime-warning{margin-top:4px;padding:12px;border-radius:10px;background:#fff1f2;color:#9f1239;font-weight:600}@media(max-width:480px){.pmcb-runtime-scan{padding:20px;gap:10px}}';
  style.textContent+='.pmcb-runtime-skip{justify-self:start;min-height:40px;padding:8px 14px;border:1px solid #79459b;border-radius:8px;background:#fff;color:#79459b;font:600 13px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;cursor:pointer}.pmcb-runtime-skip:hover,.pmcb-runtime-skip:focus-visible{background:#f7f3fc}';
  overlayRoot.append(style,root);document.body.appendChild(host);
  status(fmt('runtime_scanning',state.page_index+1,state.pages_total),state);
 };
 document.addEventListener('pmcb-cookie-observed',event=>{const name=event.detail?.name;if(/^[A-Za-z0-9_.-]{1,128}$/.test(name))addCookie(name);sample();if(state)status(fmt('runtime_scanning',state.page_index+1,state.pages_total));});
 // A redirect can drop the scan marker; a missing marker is sent as -1 (never 0), so the server
 // recovers the page from the administrator's scan session instead of looping.
 const rawIndex=new URL(location.href).searchParams.get('pmcb_runtime_page');
 const queryIndex=rawIndex!==null&&/^[0-9]{1,4}$/.test(rawIndex)?rawIndex:'-1';
 const pageUrl=location.origin+location.pathname;
 post({action:'pmcb_browser_scan_context',nonce:window.pmcbBrowserScanContextNonce||'',page_index:queryIndex,page_url:pageUrl}).then(response=>response.json()).then(result=>{
  if(!result.success)throw new Error(result.data?.message||tr('runtime_no_scan'));
  state=result.data;
  if(state.redirect_url){continuing=true;location.assign(state.redirect_url);return;}
  if(state.done){finish();return;}
  sample();overlay();
  const observer=new MutationObserver(sample);observer.observe(document.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['src','data-pmcb-src']});
  advanceAt=Date.now()+6000;advanceTimer=setTimeout(()=>{observer.disconnect();advance();},6000);
  // Keeps the session alive while a slow page or a background tab delays the timer.
  heartbeat=setInterval(()=>{if(!continuing&&!finishing&&!completed)post({action:'pmcb_browser_scan_context',nonce:window.pmcbBrowserScanContextNonce||'',page_index:String(state.page_index),page_url:pageUrl}).catch(()=>{});},20000);
 }).catch(error=>{console.warn('PMS Cookie Banner:',error.message);});
 window.addEventListener('beforeunload',event=>{if(state&&!continuing&&!finishing&&!completed){event.preventDefault();event.returnValue='';}});
 window.addEventListener('pagehide',interrupt);
 // A throttled background tab may fire its timer late; continue as soon as it is visible.
 document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible'&&state&&advanceAt&&Date.now()>=advanceAt&&!continuing&&!finishing&&!completed){clearTimeout(advanceTimer);advance();}});
})();
