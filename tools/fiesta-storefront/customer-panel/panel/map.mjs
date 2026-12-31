import {pathToFileURL} from 'node:url';
import path from 'node:path';
import assert from 'node:assert/strict';

const slug=text=>text.toLocaleLowerCase('tr').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('&',' ve ').replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'');
export async function routes(source){
 const {siteDirectory}=await import(pathToFileURL(path.resolve(source,'website-directory.js')));
 const {websiteEditorAreas}=await import(pathToFileURL(path.resolve(source,'website-management-links.js')));
 const pages={},lookup=new Map();
 function add(path,target){
  const u=new URL(target,'https://store.invalid');
  for(const key of ['site','company','panel'])u.searchParams.delete(key);
  u.searchParams.sort();
  const id=u.pathname+u.search+u.hash;
  if(lookup.has(id))return;
  let key='/admin'+(path?'/'+path:'');
  if(pages[key])key+='-detay';
  assert(!pages[key]&&!['/admin/login','/admin/parasut'].includes(key));
  lookup.set(id,key);
  pages[key]=id;
 }
 const home='/website-management.html';
 add('',home);add('siparisler','/website-orders.html');add('siparisler/klasik','/website-orders.html?layout=classic');
 add('iadeler','/website-returns.html');add('raporlar/satis',home+'?view=reports');add('urunler/katalog-kontrolu',home+'#catalog-audit');
 const names={products:'urunler',categories:'kategoriler',brands:'markalar',content:'sayfalar',contact:'iletisim',menu:'tasarim/menu',theme:'tasarim/tema',components:'tasarim/ana-sayfa',seo:'seo',payment:'odeme-yontemleri',appearance:'tasarim/gorunum',catalog:'katalog'};
 for(const [area,props] of Object.entries(websiteEditorAreas))add(names[area]||slug(props.title),'/website-builder.html?area='+area);
 add('tasarim/duzenle','/website-builder.html');
 const menu=siteDirectory(4,'0'.repeat(32),false);
 for(const group of menu)for(const section of group.sections){
  const base=slug(group.label)+'/'+slug(section.name);
  add(base,section.url);
  for(const item of section.items)if(item.href)add(base+'/'+slug(item.title),item.href);
 }
 for(const report of ['pending','customers','items','cities','allOrders','chart','returnChart','finance'])add('raporlar/'+slug(report),home+'?report='+report);
 assert(lookup.size>80);
 return pages;
}
