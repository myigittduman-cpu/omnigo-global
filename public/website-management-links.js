export const websiteEditorAreas = Object.freeze({
 home: {title:'Ana sayfa tasarımı',groups:['Ana sayfa içeriği','Ana sayfa bölümleri']},
 appearance: {title:'Tema ve görünüm',groups:['Site bilgileri','İletişim']},
 menu: {title:'Menü yönetimi',groups:['Üst menü']},
 catalog: {title:'Ürün ve katalog',groups:['Bağımsız ürünler','Kategoriler']},
 pages: {title:'İçerik ve SEO',groups:['Sayfalar','Arama motoru']},
 settings: {title:'Ödeme ve yayın ayarları',groups:['Ödeme yöntemleri','Yayın ve alan adı']},
});
export const websiteScope = (company,site)=>new URLSearchParams({company,site}).toString();
export const websiteManagementHref = (company,site)=>'/website-management.html?'+websiteScope(company,site);

const websitePages=new Set(['/website-management.html','/website-builder.html','/website-orders.html','/website-returns.html']);
export function websiteLoginTarget(value,origin){
 if(typeof value!=='string'||!value.startsWith('/')||value.startsWith('//')||value.includes('\\'))return null;
 const target=new URL(value,origin);
 if(target.origin!==origin||!websitePages.has(target.pathname))return null;
 const params=target.searchParams,company=params.get('company'),site=params.get('site');
 if(company===null&&site===null&&target.pathname==='/website-management.html')return target.pathname;
 if(!/^[1-9][0-9]{0,9}$/.test(company||'')||Number(company)>2147483647||!/^[a-f0-9]{32}$/.test(site||''))return null;
 const clean=new URLSearchParams({company,site});
 if(target.pathname==='/website-management.html'&&params.get('view')==='reports')clean.set('view','reports');
 const area=params.get('area');
 if(target.pathname==='/website-builder.html'&&Object.hasOwn(websiteEditorAreas,area))clean.set('area',area);
 return target.pathname+'?'+clean;
}
export function websiteLoginHref(href=location.href){
 const url=new URL(href);
 const target=websiteLoginTarget(url.pathname+url.search,url.origin);
 return target?'/?'+new URLSearchParams({websiteReturn:target}):'/';
}
