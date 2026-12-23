import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {hasValidGtin} from './direct-listing-publication.js';
import {esc} from './ui.js';
import {t} from './i18n.js';

const text=value=>typeof value==='string'?value.trim():'';
const tokens=value=>text(value).toUpperCase().replaceAll('İ','I').match(/[\p{L}\p{N}]+/gu)??[];
const code=value=>tokens(value).join('');
const sku=value=>text(value).toUpperCase();
const gtin=value=>hasValidGtin(text(value))?text(value).padStart(14,'0'):'';
const modelToken=word=>word.length>=4&&/[A-Z]/.test(word)&&/\d/.test(word)&&!/^\d+(KG|LT|CM|MM|W|ML|L)$/.test(word);
const colors=new Set(['BEYAZ','SIYAH','GRI','KIRMIZI','INOX','MAVI','KREM']);

// Corpus and vectors live only for this request within the selected store.
function similarities(documents){
 const frequency=new Map();
 for(const words of documents){
  for(const term of new Set(words))frequency.set(term,(frequency.get(term)??0)+1);
 }
 const vectors=documents.map(words=>{
  const vector=new Map();
  for(const word of words)vector.set(word,(vector.get(word)??0)+1);
  let sum=0;
  for(const [term,n] of vector){
   const weight=(1+Math.log(n))*(1+Math.log((documents.length+1)/(frequency.get(term)+1)));
   vector.set(term,weight);
   sum+=weight*weight;
  }
  if(sum)for(const [term,value] of vector)vector.set(term,value/Math.sqrt(sum));
  return vector;
 });
 const target=vectors.shift();
 return vectors.map(vector=>{
  let score=0;
  for(const [term,value] of vector)score+=value*(target.get(term)??0);
  return Math.min(1,score);
 });
}

function signature(product,title){
 const words=tokens(title);
 const inferred=words.filter(word=>modelToken(word)||(/^\d{4,}$/.test(word)&&!hasValidGtin(word)));
 return {words,brand:code(product.brand),model:code(product.model),models:new Set(inferred),
  colors:new Set(words.filter(word=>colors.has(word))),barcode:text(product.barcode),sku:sku(product.sku)};
}
const different=(left,right)=>left.size&&right.size&&
 (left.size!==right.size||[...left].some(value=>!right.has(value)));
function evidence(a,b,similarity){
 if(a.brand&&b.brand&&a.brand!==b.brand)return null;
 if(a.barcode&&b.barcode&&a.barcode!==b.barcode&&(!gtin(a.barcode)||gtin(a.barcode)!==gtin(b.barcode)))return null;
 if(a.model&&b.model&&a.model!==b.model)return null;
 if(different(a.colors,b.colors)||different(a.models,b.models))return null;
 const contains=(words,model)=>words.some((_,start)=>{
  let candidate='';
  for(let i=start;i<words.length&&candidate.length<model.length;i++)candidate+=words[i];
  return candidate===model;
 });
 if(a.model&&!b.model&&!contains(b.words,a.model))return null;
 if(b.model&&!a.model&&!contains(a.words,b.model))return null;
 if(a.brand&&!b.brand&&!contains(b.words,a.brand))return null;
 if(b.brand&&!a.brand&&!contains(a.words,b.brand))return null;
 const sameCode=Boolean(a.sku&&a.sku===b.sku);
 const sameGtin=Boolean(gtin(a.barcode)&&gtin(a.barcode)===gtin(b.barcode));
 const model=a.model||b.model;
 const sameModel=Boolean(model?model.length>=4&&/\d/.test(model):
  a.models.size===1&&b.models.size===1&&modelToken([...a.models][0]));
 const brand=Boolean(a.brand||b.brand);
 if(!sameGtin&&!(sameModel&&(brand||similarity>=0.55))&&!(sameCode&&brand&&similarity>=0.8&&a.words.length>=3))return null;
 const reasons=[sameGtin&&'GTIN',sameModel&&'Model',brand&&'Marka',sameCode&&'Stok kodu'].filter(Boolean);
 return {sameCode,reasons,similarity:Math.round(similarity*100),
  score:similarity+(sameGtin?3:0)+(sameModel?2:0)+(sameCode?1:0)};
}

export function matchSuggestions(item,offers){
 const rows=offers.filter(row=>row?.status==='active'&&Number.isSafeInteger(row.quantity)&&row.quantity>0&&
  text(row.listingKey)&&text(row.name)&&text(row.sku));
 const target=signature(item,item.title);
 const candidates=rows.map(row=>signature(row,row.name));
 const scores=similarities([target.words,...candidates.map(candidate=>candidate.words)]);
 return rows.flatMap((row,i)=>{
  const facts=evidence(target,candidates[i],scores[i]);
  return facts?[{...facts,name:row.name,sku:row.sku}]:[];
 }).sort((a,b)=>b.score-a.score).slice(0,3);
}

export async function readSuggestions(item,provider,read){
 const model=text(item.model)||tokens(item.title).find(modelToken);
 const keys=[item.sku,hasValidGtin(item.barcode)?item.barcode:'',model].map(text)
  .filter(value=>value&&value.length<=120);
 const rows=new Map();
 let partial=false;
 for(const query of new Set(keys)){
  const params=new URLSearchParams({provider,filter:'active',query,page:0,pageSize:100});
  const page=await read('/marketplace-products?'+params);
  if(page?.provider!==provider||page.filter!=='active'||page.ready!==true||page.page!==0||
     !Array.isArray(page.items)||page.items.length>100||!Number.isSafeInteger(page.total)||page.total<page.items.length)
   throw new Error('catalogue');
  if(!page.complete||page.total>page.items.length)partial=true;
  for(const offer of page.items)if(text(offer?.listingKey))rows.set(offer.listingKey,offer);
 }
 return {partial,items:matchSuggestions(item,[...rows.values()])};
}

function preview({items,partial}){
 const summary=items.length?items.map(({name,sku,reasons,similarity,sameCode})=>
  '<p class="inventory-sku"><strong>'+esc(name)+'</strong><br>'+esc(t('Stok kodu'))+' · '+esc(sku)+
  '<br>'+esc(t('Ortak bilgiler'))+' · '+reasons.map(reason=>esc(t(reason))).join(', ')+
  '<br>'+esc(t('Ad benzerliği'))+' · %'+similarity+
  (sameCode?'':'<br>'+esc(t('Stok kodu farklı. Yalnızca inceleme için.')))+ '</p>'
 ).join(''):'<p class="muted">'+esc(t('Güvenilir bir aday bulunamadı.'))+'</p>';
 return summary+(partial?'<p class="muted">'+esc(t('Katalogun yalnızca bir bölümü incelendi.'))+'</p>':'')+
  '<p class="muted">'+esc(t('Öneriler seçimlerinizi değiştirmez. Eşleştirme için stok kodlarının aynı olması gerekir.'))+'</p>';
}

export function bindMatchSuggestions(dialog,item,{providers,canSuggest,endpoint}){
 const panels=dialog.querySelectorAll('[data-product-matching] .inventory-provider');
 providers.forEach((provider,index)=>{
  const panel=panels[index];
  if(!panel||!canSuggest(provider)||panel.querySelector('input[type=checkbox]')?.disabled)return;
  const details=document.createElement('details');
  details.className='inventory-coverage';
  details.innerHTML='<summary>'+esc(t('Eşleşme önerileri'))+'</summary><div aria-live="polite"></div>';
  const output=details.lastElementChild;
  let controller;
  details.ontoggle=async()=>{
   controller?.abort();
   output.replaceChildren();
   if(!details.open||!dialog.open||!canSuggest(provider))return;
   controller=new AbortController();
   const {signal}=controller;
   const active=()=>!signal.aborted&&details.open&&dialog.open&&panel.isConnected&&canSuggest(provider);
   output.innerHTML=loadingState('İlanlar karşılaştırılıyor…',{compact:true});
   try{
    const result=await readSuggestions(item,provider,path=>{
     if(!active())throw new Error('scope');
     return api(endpoint(path),'GET',undefined,{signal});
    });
    if(active())output.innerHTML=preview(result);
   }catch{
    if(active())output.innerHTML=contentError(t('İlanlar doğrulanamadı. Tekrar denemek için önerileri kapatıp açın.'));
   }finally{
    if(!signal.aborted&&!active())output.replaceChildren();
   }
  };
  dialog.addEventListener('close',()=>controller?.abort(),{once:true});
  panel.append(details);
 });
}
