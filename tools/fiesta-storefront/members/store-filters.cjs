'use strict';

// Keep refinements in the route so back navigation and shared catalog links agree.
function refine(m,products,params,cat,brand,childIds,q){
 const {shop,media}=m;
 const enabled=shop.features?.filters!==false;
 const config=m.s.modules?.filters?.[0];
 const prices=enabled&&config?.min!==false;
 const ordering=enabled&&config?.sort!==false;
 const picture=enabled&&config?.hasImage!==false;
 const read=k=>{
  const n=Number(params.get(k));
  return prices&&Number.isFinite(n)&&n>0?Math.round(n*100):0;
 };
 const lower=read('min'),upper=read('max');
 const [lo,hi]=upper&&lower>upper?[upper,lower]:[lower,upper];
 const inStock=enabled&&params.get('stock')==='1',photo=picture&&params.get('photo')==='1';
 const labels=new Set(enabled&&!brand?params.getAll('label'):[]);
 const relevant=shop.brands.map(b=>({...b,prefix:fold(b.name)+' ',count:0}));
 const filtered=[];
 for(const p of products){
  if(cat&&!childIds.has(p.categoryId)||q&&!match(p,q))continue;
  if(inStock&&m.data.stockFlags?.[p.key]!==true)continue;
  if(photo&&!(p.cover||media[p.imageKey]))continue;
  if((lo||hi)&&(!(p.priceCents>0)||p.priceCents<lo||hi&&p.priceCents>hi))continue;
  const title=fold(p.title.trim().replace(/^[a-z]{0,5}\d{4,}\s*[-–—]\s*/i,''));
  const row=relevant.find(b=>b.id===p.brandId)||relevant.find(b=>title.startsWith(b.prefix));
  if(brand&&row?.id!==brand.id)continue;
  if(row)row.count++;
  if(labels.size&&!labels.has(row?.name))continue;
  filtered.push(p);
 }
 const check=(name,text,checked)=>'<label><input type="checkbox" name="'+name+'" value="1"'+(checked?' checked':'')+'> '+text+'</label>';
 const controls=check('stock','Yalnız stokta olanlar',inStock)+(picture?check('photo','Görseli olanlar',photo):'');
 const brands=brand?'':relevant.filter(b=>b.count||labels.has(b.name)).map(b=>'<label><input type="checkbox" name="label" value="'+e(b.name)+'"'+(labels.has(b.name)?' checked':'')+'> '+e(b.name)+' <small>('+b.count+')</small></label>').join('');
 return {filtered,prices,ordering,min:lo/100,max:hi/100,controls,brands};
}

function listing(text,once){
 const from=text.indexOf(' const min=Math.max(0,Number(params.get(');
 const to=text.indexOf(" if(sort==='az')",from);
 if(from<0||to<=from)throw Error('Catalog filter boundary changed');
 text=once(text,text.slice(from,to),
  ' const {filtered,prices,ordering,min,max,controls,brands}=refine(m,products,params,cat,brand,childIds,q);\n');
 text=once(text,' const sort=params.get(\'sort\'),childIds=', ' const childIds=');
 text=once(text," if(sort==='az')"," const sort=ordering?params.get('sort'):'';\n if(sort==='az')");
 const a=text.indexOf('<form class="scope">'),b=text.indexOf('<button class="gold">Uygula',a);
 const end=text.indexOf('</details>',a);
 if(a<0||b<=end||end<=a)throw Error('Catalog fields changed');
 text=once(text,text.slice(a,b),'<form class="scope">${controls}${prices?`'+text.slice(a+'<form class="scope">'.length,end+'</details>'.length)+'`:\'\'}\n'+
  '${brands?`<details open><summary>Markalar</summary>${brands}</details>`:\'\'}\n ');
 const start=text.indexOf('<select name="sort"'),stop=text.indexOf('</select>',start);
 if(start<0||stop<=start)throw Error('Catalog ordering changed');
 text=once(text,text.slice(start,stop+9),'${ordering?`'+text.slice(start,stop+9)+'`:\'\'}');
 return text+'\n'+refine.toString()+'\n';
}
function storefront(text,once){
 return once(text,"['min','max','label','p']","['min','max','label','p','stock','photo']");
}
module.exports={listing,storefront,refine};
