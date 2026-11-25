(()=>{
 'use strict';const rules=window.pmcbCookieRules;if(!Array.isArray(rules))return;
 const allowed=rule=>rule.category==='necessary'||window.PMCookieBanner?.canRunService(rule.id)===true;
 const descriptor=Object.getOwnPropertyDescriptor(Document.prototype,'cookie')||Object.getOwnPropertyDescriptor(HTMLDocument.prototype,'cookie');
 const matches=(name,pattern)=>pattern.endsWith('*')?name.startsWith(pattern.slice(0,-1)):name===pattern;
 if(descriptor?.get&&descriptor?.set)try{Object.defineProperty(document,'cookie',{configurable:true,enumerable:true,
  get(){return descriptor.get.call(document);},
  set(value){
   const name=String(value).split('=',1)[0].trim();
   const applicable=rules.filter(rule=>(rule.cookies||[]).some(pattern=>matches(name,pattern)));
   const denied=applicable.some(rule=>!allowed(rule));
   document.dispatchEvent(new CustomEvent('pmcb-cookie-observed',{detail:{name,blocked:denied}}));
   const deletion=/(?:^|;)\s*max-age\s*=\s*(?:0|-[0-9]+)\s*(?:;|$)/i.test(String(value))||(()=>{const m=String(value).match(/(?:^|;)\s*expires\s*=\s*([^;]+)/i);return m&&Date.parse(m[1])<=Date.now();})();
   if(denied&&!deletion){document.dispatchEvent(new CustomEvent('pmcb-cookie-blocked',{detail:{name}}));return;}
   descriptor.set.call(document,value);
  }
 });}catch{}

 // Scripts and iframes created later by themes or other plugins (for example the
 // YouTube API loaded by Elementor) are held as inert PMS-managed elements.
 const log=window.pmcbResourceLog=window.pmcbResourceLog||[];
 const hostMatches=(host,domain)=>!!domain&&(host===domain||host.endsWith('.'+domain));
 const ruleFor=url=>{
  let parsed;try{parsed=new URL(url,location.href);}catch{return null;}
  if(!/^https?:$/.test(parsed.protocol))return null;
  const host=parsed.hostname.toLowerCase();
  return rules.find(rule=>(rule.domains||[]).some(domain=>hostMatches(host,String(domain).toLowerCase()))||(rule.script_rules||[]).some(r=>hostMatches(host,String(r.domain||'').toLowerCase())&&(!r.path_contains||parsed.pathname.includes(r.path_contains))))||null;
 };
 const record=(el,url,rule,blocked)=>{
  let origin='';try{origin=new URL(url,location.href).origin;}catch{}
  if(!origin||origin===location.origin)return;
  const type=el.tagName.toLowerCase();
  if(log.length<100&&!log.some(entry=>entry.origin===origin&&entry.type===type&&entry.service===(rule?.id||'')))log.push({type,origin,service:rule?.id||'',managed:!!rule,blocked});
  if(blocked)document.dispatchEvent(new CustomEvent('pmcb-resource-blocked',{detail:{type,origin,service:rule.id,category:rule.category}}));
 };
 if(typeof Element==='undefined')return;
 const setAttribute=Element.prototype.setAttribute;
 const hold=(el,url)=>{
  const rule=ruleFor(url);const blocked=!!rule&&!allowed(rule);record(el,url,rule,blocked);
  if(!blocked)return false;
  setAttribute.call(el,'data-pmcb-src',String(url));setAttribute.call(el,'data-pmcb-category',rule.category);setAttribute.call(el,'data-pmcb-service',rule.id);
  if(el.tagName==='SCRIPT'){if((el.getAttribute('type')||'').toLowerCase()==='module')setAttribute.call(el,'data-pmcb-type','module');setAttribute.call(el,'type','text/plain');}
  return true;
 };
 const guarded=el=>(el.tagName==='SCRIPT'||el.tagName==='IFRAME')&&!el.hasAttribute('data-pmcb-executed');
 try{
  Element.prototype.setAttribute=function(name,value){
   if(String(name).toLowerCase()==='src'&&guarded(this)&&hold(this,value))return;
   return setAttribute.call(this,name,value);
  };
  for(const Type of [window.HTMLScriptElement,window.HTMLIFrameElement]){
   const src=Type&&Object.getOwnPropertyDescriptor(Type.prototype,'src');
   if(!src?.set)continue;
   Object.defineProperty(Type.prototype,'src',{configurable:true,enumerable:src.enumerable,get(){return src.get.call(this);},set(value){if(guarded(this)&&hold(this,value))return;src.set.call(this,value);}});
  }
 }catch{}
})();
