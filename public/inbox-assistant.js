import {replyAssistantEnabled} from './assistant-settings.js';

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
 stock:'Güncel stok durumunu kontrol edebilmemiz için ilgilendiğiniz modelin kodunu paylaşabilir misiniz?',
 warranty:'Garanti kapsamını doğru kontrol edebilmemiz için ürünün tam model kodunu iletebilir misiniz?',
 install:'Kurulum koşullarını kontrol edebilmemiz için ürünün model kodunu ve bulunduğunuz ili paylaşabilir misiniz?',
 damage:'Yaşadığınız sorun için üzgünüz. Siparişinizin destek bölümünden ürünün ve ambalajın fotoğraflarını iletebilir misiniz?',
 size:'Hangi ölçüye ihtiyacınız olduğunu belirtir misiniz? Ürün ve montaj ölçüleri farklı olabilir.',
 compatibility:'Uyumluluğu kontrol edebilmemiz için kullanacağınız cihazın marka ve tam model kodunu iletebilir misiniz?',
 unknown:'Size doğru bilgi verebilmemiz için talebinizi biraz daha detaylandırabilir misiniz?'
};
const facts={
 color:/\b(?:beyaz|siyah|inox|gri|kirmizi|antrasit|bej|gumus)\b/g,
 capacity:/\b\d{1,4}(?:[.,]\d{1,2})?\s*(?:kg|litre|lt|l)\b/g,
 programs:/\b\d{1,2}\s*programli\b/g
};
export function suggestReply(question,title){
 const intent=classify(question);
 let body=responses[intent];
 if(Object.hasOwn(facts,intent)){
  const values=[...new Set(normalize(title).match(facts[intent]))];
  const value=values[0];
  const display=({kirmizi:'kırmızı',gumus:'gümüş',inox:'Inox'})[value]||value?.replace('programli','programlı');
  body=values.length===1?'Ürün başlığında “'+display+'” olarak belirtilmiştir.':'Doğru ürün bilgisini kontrol edebilmemiz için tam model kodunu paylaşabilir misiniz?';
 }
 return 'Merhaba efendim, '+body+' İyi günler dileriz.';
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
