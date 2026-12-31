const assert=require('node:assert/strict');
module.exports=function adapt(name,body){
 function fix(from,to){
  assert(body.includes(from),name+' changed: '+from.slice(0,60));body=body.replaceAll(from,()=>to);
 }
 if(['website-management.js','website-orders.js','website-builder.js'].includes(name)){
  fix('const params=new URL(location.href).searchParams','const params=await panelParams()');
  body="import {siteLink,panelParams} from './panel-navigation.js';\n"+body;
 }
 // Keep the existing page and menu fades. Native transitions also try to capture the private page at sign-out.
 if(name==='website-passage-v1.css')fix('@view-transition{navigation:auto}','@view-transition{navigation:none}');
 if(name==='website-management-links.js')fix("...(new URLSearchParams(globalThis.location?.search).get('panel')==='1'?{panel:'1'}:{})","panel:'1'");
 if(name==='website-session.js'){
  fix("'/api/website-session/panel/","'/admin/api/");
  fix("let panelEntry=panelRoot;","let panelEntry='/admin/login';");
  body=body.replace(/export const storeEntry=key=>[^\n]+/,"export const storeEntry=()=>'/admin/login';");
  fix("if(new URLSearchParams(location.search).get('panel')==='1'){","if(location.pathname.startsWith('/admin')){");
  fix("if(company===4&&error.status===401){","if(error.status===401){");
  body=body.replace(/error.panelLogin=storeEntry[^\n]+/,"error.panelLogin='/admin/login';");
 }
 if(name==='website-management.js'){
  fix('const url=new URL(value,location.href);','const url=new URL(siteLink(value),location.href);');
  fix("a.getAttribute('href')===selected.url","new URL(siteLink(a.href),location.href).pathname===siteLink(selected.url)");
  fix("const link=(href,label)=>'<a href=\"'+esc(href)","const link=(href,label)=>'<a href=\"'+esc(siteLink(href))");
  fix('homeLink.href=hub;',"homeLink.href='/admin';");
  fix("esc(item.url)","esc(siteLink(item.url))");
  fix("esc(item.href)","esc(siteLink(item.href))");
 }
 if(name==='website-builder.js'){
  fix("anchor.href='/website-builder.html?'+websiteScope(company,key)+'&area='+id;","anchor.dataset.area=id;anchor.href=siteLink('/website-builder.html?'+websiteScope(company,key)+'&area='+id);");
  fix("new URL(a.href).searchParams.get('area')","a.dataset.area");
  fix("websiteManagementHref(company,key)","'/admin'");
 }
 if(name==='website-orders.js')fix('websiteManagementHref(company,site)',"'/admin'");
 if(name==='website-desk.js')fix("'/api/'+(session.panel?'website-session/panel/manage':session.required?'website-session/manage':'websites')","'/admin/api/manage'");
 if(name==='website-preview.js')fix("'/website-frame.html'","'/admin/onizleme'");
 if(name==='website-batch.js')fix("'/api/website-public?site='","'/admin/katalog-verisi?site='");
 return body.replaceAll('/assets/omnigo-logo.png','/admin/ui/omnigo-logo.png').replaceAll('/assets/site-favicon.png','/admin/ui/icon.png');
}
