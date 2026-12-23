import {replyAssistantEnabled} from './assistant-settings.js';
import {turkeyCities} from './turkey-cities.js';

// Local nearest-neighbour intent classifier. Only allowlisted product facts enter drafts.
const samples={
 delivery:['teslimat yapıyor musunuz','ilçeye gönderim var mı','adrese teslim mi','eve teslimatınız var mı','hangi illere gönderim yapıyorsunuz'],
 timing:['ne zaman kargoya verilir','kaç günde gelir','ne zaman teslim edilir','kargo süresi nedir'],
 stock:['stokta var mı','stok var mı','elinizde mevcut mu','ürün ne zaman gelecek'],
 warranty:['garanti süresi nedir','kaç yıl garantili','garantisi var mı','yetkili servis garantili mi'],
 install:['montaj dahil mi','kurulumu kim yapıyor','ücretsiz kurulum var mı'],
 damage:['hasarlı geldi','kırık geldi','ürün bozuk','paket hasarlı','ürün çalışmıyor'],
 color:['hangi renk','rengi nedir','beyaz mı','siyah mı','inox mu'],
 capacity:['kaç kilogram','kaç kg','kaç litre','kapasitesi nedir','hacmi ne kadar'],
 compatibility:['uyumlu mu','bu modele olur mu','cihazımla çalışır mı','hangi modeller ile uyumlu'],
 programs:['kaç programlı','program sayısı nedir'],
 size:['ölçüleri nedir','eni boyu kaç cm','genişliği kaç','boyutları nedir']
};
const normalize=s=>String(s??'').slice(0,2000).toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
function features(input){
 const tokens=new Set();
 for(const word of normalize(input).match(/[a-z0-9]+/g)||[]){
  if(/^(merhaba|selam|efendim|urun|bu|mi|mu|iyi|gunler|tesekkurler)$/.test(word))continue;
  tokens.add('='+word);
  const padded='^'+word+'$';
  for(let i=0;i<=padded.length-3;i++)tokens.add(padded.slice(i,i+3));
 }
 return [...tokens];
}
const training=Object.entries(samples).flatMap(([intent,list])=>list.map(text=>({intent,terms:features(text)})));
const counts=new Map();
for(const {terms} of training)for(const t of terms)counts.set(t,(counts.get(t)||0)+1);
function vector(terms){
 const weights=new Map(terms.map(t=>[t,1+Math.log((training.length+1)/(1+(counts.get(t)||0)))]));
 const norm=Math.hypot(...weights.values())||1;
 for(const [t,w] of weights)weights.set(t,w/norm);
 return weights;
}
const model=training.map(({intent,terms})=>({intent,v:vector(terms)}));
function classify(question){
 const q=vector(features(question));
 const best=new Map();
 for(const {intent,v} of model){
  let score=0;
  for(const [t,w] of v)score+=w*(q.get(t)||0);
  best.set(intent,Math.max(score,best.get(intent)||0));
 }
 const [first,second]=[...best].sort((a,b)=>b[1]-a[1]);
 return first[1]>=0.32&&first[1]-second[1]>=0.07?first[0]:'unknown';
}
const responses={
 delivery:'Teslimat seçeneğini kontrol edebilmemiz için il ve ilçe bilgisini paylaşabilir misiniz?',
 timing:'Tahmini teslimat aralığını pazaryerindeki sipariş veya ürün sayfasından kontrol edebilirsiniz.',
 stock:'Güncel stok bilgisini doğrulamadan ürünün satışa hazır olduğunu teyit edemiyoruz.',
 warranty:'Garanti süresi ve kapsamı için ürünün garanti belgesini kontrol etmemiz gerekiyor.',
 install:'Kurulum ve montaj koşulları modele ve servis bölgesine göre değişebilir.',
 damage:'Yaşadığınız sorun için üzgünüz. Siparişinizin destek bölümünden ürünün ve ambalajın fotoğraflarını iletebilir misiniz?',
 size:'Hangi ölçüye ihtiyacınız olduğunu belirtir misiniz? Ürün ve montaj ölçüleri farklı olabilir.',
 compatibility:'Uyumluluğu kontrol edebilmemiz için kullanacağınız cihazın marka ve tam model kodunu iletebilir misiniz?',
 unknown:'Size doğru bilgi verebilmemiz için talebinizi biraz daha detaylandırabilir misiniz?'
};
const facts={
 color:/\b(?:beyaz|siyah|inox|gri|kirmizi|antrasit|bej|gumus)\b/g,
 capacity:/\b\d{1,4}(?:[.,]\d{1,2})?\s*(?:kg|litre|lt|l)\b/g,
 programs:/\b\d{1,2}\s*programli\b/g,
 size:/\b\d{1,3}(?:[.,]\d)?\s*[x×]\s*\d{1,3}(?:[.,]\d)?\s*[x×]\s*\d{1,3}(?:[.,]\d)?\s*(?:cm|mm)\b/g,
 warranty:/\b(?:[1-5]\s*yil|(?:12|24|36|48|60)\s*ay)\s+garantili\b/g
};
const cityPattern=new RegExp('\\b(?:'+turkeyCities.map(normalize).join('|')+'|afyon|maras|urfa)(?:[yn]?[ae]|[dt][ae]n?)?\\b');
const cues={
 damage:/\b(?:hasarli|kirik|bozuk|calismiyor)\b/,
 compatibility:/\b(?:uyumlu\w*|uyar mi|sigar mi|modele olur mu)\b/,
 color:/\b(?:reng\w*|renk\w*|beyaz mi|siyah mi|inox mu)\b/,
 capacity:/\b(?:kapasite\w*|hacmi|kac\s*(?:kg|kilogram|litre|lt))\b/,
 programs:/\bprogram(?:li|i| sayisi)?\b/,
 size:/\b(?:olcu\w*|boyut\w*|genislik|genisligi|derinligi|yuksekligi|kac cm)\b/,
 warranty:/\bgaranti\w*/,
 install:/\b(?:kurulum\w*|montaj\w*)/,
 timing:/\b(?:kac gun\w*|ne zaman (?:teslim|kargo\w*|gelir)|kargo suresi)\b/,
 delivery:/\b(?:teslimat\w*|gonderim\w*|teslim|kargo\w*|gonderiyor\w*)\b/,
 stock:/\bstok\w*/
};
const modelRequest='Doğru ürün bilgisini kontrol edebilmemiz için tam model kodunu paylaşabilir misiniz?';
function attribute(intent,title,question){
 if(/[<>]|\b(?:degil|haric|yok|garantisiz|veya)\b/.test(title))return null;
 if(intent==='color'&&/\bbeyaz esya\b/.test(title))return null;
 if(intent==='capacity'&&/\d\s*[-/+]\s*\d/.test(title))return null;
 const values=[...new Set(title.match(facts[intent]))];
 if(values.length!==1)return null;
 const value=values[0];
 if(intent==='capacity'){
  if(/\b(?:agirlik|agirligi|paket|kargo|ambalaj)\b/.test(title))return null;
  if(/kg|kilogram/.test(question)&&!value.endsWith('kg'))return null;
  if(/litre|\blt\b/.test(question)&&value.endsWith('kg'))return null;
 }
 if(intent==='size'&&/montaj|nis olcu|kutu|ambalaj/.test(title+' '+question))return null;
 if(intent==='warranty'&&(/\b(?:motor\w*|kompresor\w*|ek|ilave|uzatilmis|parca\w*)\b/.test(title+' '+question)||
  /\d\s*[.,+/-]\s*\d+\s*(?:yil|ay)|\d\s*(?:yil|ay)\s*[+/-]/.test(title)))return null;
 return ({kirmizi:'kırmızı',gumus:'gümüş',inox:'Inox'})[value]||value.replace('programli','programlı').replace('yil','yıl').replace(/\s+/g,' ');
}
export function suggestReply(question,title){
 const q=normalize(question);
 const product=typeof title==='string'&&title.length<=2000?normalize(title):'';
 const intents=Object.keys(cues).filter(key=>cues[key].test(q));
 if(cityPattern.test(q)&&/\b(?:gelir mi|var mi|geliyor mu)\b/.test(q)&&!intents.length)intents.push('delivery');
 if(!intents.length){
  const inferred=classify(q);
  // A weak lexical match must never introduce an unrequested attribute.
  intents.push(Object.hasOwn(facts,inferred)?'unknown':inferred);
 }
 const parts=new Set();
 if(intents.includes('damage'))return 'Merhaba efendim, '+responses.damage+' İyi günler dileriz.';
 for(const intent of intents){
  if(intent==='delivery'&&intents.includes('timing')&&!cityPattern.test(q))continue;
  if(intent==='delivery'&&cityPattern.test(q)){
   parts.add('Belirttiğiniz bölgenin teslimat kapsamı kontrol edilmeden kesin bilgi veremiyoruz.');
   continue;
  }
  if(Object.hasOwn(facts,intent)){
   const display=attribute(intent,product,q);
   if(display){
    parts.add('Ürün başlığında “'+display+'” ifadesi yer alıyor.');
    continue;
   }
   if(intent==='size'&&/genislig|yukseklig|derinlig|montaj/.test(q)){
    parts.add('İstenen ölçünün teknik çizimden doğrulanması gerekiyor.');
    continue;
   }
  }
  parts.add(responses[intent]||modelRequest);
 }
 return 'Merhaba efendim, '+[...parts].join(' ')+' İyi günler dileriz.';
}
export function bindReplyAssistant(form,source,current,state){
 const field=form.elements.body;
 if(!field?.after||field.disabled||field.hidden||form.hidden||!current()||!replyAssistantEnabled(state)||!source()?.question?.trim()||form.querySelector('[data-assist]'))return;
 const button=document.createElement('button');
 button.type='button';
 button.className='text-btn';
 button.dataset.assist='reply';
 button.textContent='YZ ile taslak hazırla';
 button.title='Cihazda hazırlanır. Göndermeden önce bilgileri kontrol edin.';
 const sync=()=>{button.disabled=!!field.value.trim()||field.disabled;};
 field.addEventListener('input',sync);
 sync();
 button.onclick=()=>{
  if(!current()||!replyAssistantEnabled(state)||field.disabled||field.hidden||form.hidden||field.value.trim())return;
  const item=source();
  if(!item?.question?.trim())return;
  field.value=suggestReply(item.question,item.title);
  field.dispatchEvent(new Event('input',{bubbles:true}));
  field.focus({preventScroll:true});
 };
 (field.closest('label')||field).after(button);
}
