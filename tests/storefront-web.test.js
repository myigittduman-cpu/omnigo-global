import {websiteLoginHref,websiteLoginTarget} from '../public/website-management-links.js';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {storefrontWebHref,storefrontWebIntent,prepareStorefrontWeb} from '../public/storefront-web-link.js';
test('Web önizlemesi yalnız sayısal mağazayla açılır, dönüş adresi başka bir kaynağa yönlenemez',()=>{
 assert.equal(storefrontWebHref(2),'/storefront-web.html?company=2');
 for(const value of [0,-1,'2&token=secret','https://bad.test/',2147483648,Infinity])assert.throws(()=>storefrontWebHref(value));
 assert.deepEqual(storefrontWebIntent('https://admin.test/?sitePreview=2'),{kind:'preview',company:2});
 assert.deepEqual(storefrontWebIntent('https://admin.test/?siteEditor=2'),{kind:'editor',company:2});
 for(const query of ['sitePreview=2x','sitePreview=0','sitePreview=9000000000','sitePreview=https://bad.test/'])assert.equal(storefrontWebIntent('https://admin.test/?'+query),null);
 assert.equal(storefrontWebIntent('https://admin.test/other?sitePreview=2'),null);
});
test('Tarayıcı sekmesinin opener erişimi kesilir; yalnız kaydetme tamamlanınca önizleme açılır',async()=>{
 const navigations=[],tab={opener:{},closed:false,close(){this.closed=true;},location:{replace:url=>navigations.push(url)}};
 const opened=[];const handle=prepareStorefrontWeb(2,{open:(...args)=>{opened.push(args);return tab;}});
 assert.equal(tab.opener,null);assert.deepEqual(navigations,[]);assert.deepEqual(opened,[['about:blank','_blank']]);
 await handle.open();assert.deepEqual(navigations,['/storefront-web.html?company=2']);handle.close();assert.equal(tab.closed,true);
 assert.throws(()=>prepareStorefrontWeb(2,{open:()=>null}),/engelledi/);
});
test('Windows yalnız sabit önizleme işlemini alır; tarayıcıya oturum veya parola aktarılmaz',async()=>{
 const calls=[],handle=prepareStorefrontWeb(2,{__OMNIGO_DESKTOP__:true,__TAURI_INTERNALS__:{invoke:async(...args)=>calls.push(args)}});
 await handle.open();assert.deepEqual(calls,[['desktop_action',{action:'storefront_preview:2'}]]);
 const old=prepareStorefrontWeb(2,{__OMNIGO_DESKTOP__:true,__TAURI_INTERNALS__:{invoke:async()=>{throw Error('unsupported');}}});await assert.rejects(()=>old.open(),/güncelleyip/);
});
test('Girişsiz web görünümü özel veri içermez; oturum olmadan API dışındaki içerik gösterilmez',()=>{
 const html=fs.readFileSync(new URL('../public/storefront-web.html',import.meta.url),'utf8'),js=fs.readFileSync(new URL('../public/storefront-web.js',import.meta.url),'utf8');
 assert.match(html,/noindex,nofollow/);assert.match(html,/Gerçek satış kapalı/);assert.doesNotMatch(html,/Terzioğlu|Vizyona|Fiesta|password|token=/);
 assert.match(js,/error.status===401/);assert.match(js,/editing:true/);assert.doesNotMatch(js,/\/test-orders|localStorage|sessionStorage/);
});
test('Site yönetimi giriş dönüşü yalnız Omnigo içinde doğrulanmış sayfaları korur',()=>{
 const origin='https://portal.example.test',site='a'.repeat(32);
 const target='/website-builder.html?company=4&site='+site+'&area=home';
 assert.equal(websiteLoginTarget(target,origin),target);
 assert.equal(websiteLoginTarget('/website-management.html',origin),'/website-management.html');
 assert.equal(new URL(websiteLoginHref(origin+target),origin).searchParams.get('websiteReturn'),target);
 for(const value of ['//other.test','/\\other.test','https://other.test/website-builder.html','/admin','/website-builder.html?company=4','/website-orders.html?company=4294967295&site='+site])assert.equal(websiteLoginTarget(value,origin),null);
 assert.equal(websiteLoginTarget(target+'&unexpected=1#other',origin),target);
});
