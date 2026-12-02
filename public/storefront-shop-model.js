export function shopContext(data){
 const shop=data.site.shop,media=data.media||{},meta=new Map((shop.products||[]).map(p=>[p.key,p])),overrides=new Map(data.site.products.map(p=>[p.key,p.imageKey]));
 const products=data.products.map(p=>({...p,...meta.get(p.key),key:p.key,title:p.title,sku:p.sku,priceCents:p.priceCents,available:p.available,imageUrl:media[overrides.get(p.key)]||p.imageUrl}));
 return {data,shop,media,products,categories:shop.categories||[],brands:shop.brands||[],pages:shop.pages||[]};
}
export function shopSafeUrl(value){try{const url=new URL(value);return url.protocol==='https:'&&!url.username&&!url.password?url.href:'';}catch{return '';}}
export function shopProducts(context,state){
 const {products,categories}=context,query=String(state.query||'').toLocaleLowerCase('tr-TR');
 const ids=new Set([state.category,...categories.filter(c=>c.parentId===state.category).map(c=>c.id)]);
 const list=products.filter(p=>(!state.category||ids.has(p.categoryId))&&(!state.brand||p.brandId===state.brand)&&(!query||[p.title,p.sku].some(t=>String(t||'').toLocaleLowerCase('tr-TR').includes(query)))&&(state.route!=='favorites'||state.favorites.has(p.key)));
 if(state.sort==='price-asc')list.sort((a,b)=>a.priceCents-b.priceCents);if(state.sort==='price-desc')list.sort((a,b)=>b.priceCents-a.priceCents);if(state.sort==='title')list.sort((a,b)=>a.title.localeCompare(b.title,'tr'));return list;
}
