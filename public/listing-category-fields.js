import {categoryControls as storeCategoryControls} from './listing-store-category-fields.js';
export {bindCategoryFields} from './listing-store-category-fields.js';

const washerCategories={
 pttavm:['38','Elektronik › Beyaz Eşya › Çamaşır Makineleri'],
 hepsiburada:['155121','Beyaz Eşya / Mutfak › Beyaz Eşya & Ankastre › Çamaşır Makineleri'],
 n11:['1000208','Beyaz Eşya › Çamaşır Makinesi'],
 idefix:['230156015','Teknoloji › Beyaz Eşya & Ankastre › Çamaşır Makineleri'],
 pazarama:['a9c34ac7-9742-4d51-8e07-be7485f5b3d0','Elektronik › Beyaz Eşyalar › Çamaşır Makinesi']
};

export function categoryControls(provider,item,detailed=false){
 const matchesWasher=[item.sku,item.title].some(value=>/\bCGA242X3TR\b/i.test(value||''));
 return storeCategoryControls(provider,item,detailed,matchesWasher?washerCategories[provider]:null);
}
