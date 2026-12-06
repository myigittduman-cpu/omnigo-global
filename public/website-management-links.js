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
