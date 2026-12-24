import {api} from './api.js';
import {esc,money} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {parseMoneyAmount} from './money-value.js';
import {priceFloor,setProjection} from './inventory-set-projection.js';

function table(columns,rows){
 return '<div class="comparison-scroll" tabindex="0"><table class="comparison-table"><thead><tr>'+
  columns.map(name=>'<th scope="col">'+esc(name)+'</th>').join('')+'</tr></thead><tbody>'+
  rows.map(row=>'<tr>'+row.map(value=>'<td>'+esc(String(value))+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>';
}

export function bindSetAnalysis(dialog,{endpoint,company,alive}){
 const section=dialog.querySelector('[data-set-analysis]'),body=section.querySelector('div');
 const chosen=new Set(),drafts=new Map();
 let request=null,timer=null,offset=0,filter='',query='';
 const cancel=()=>{clearInterval(timer);request?.abort();request=null;};
 function render({cards,providers,issues,prices,costs,sets}){
  const index=new Map(cards.map(card=>[card.key,card]));
  if(!costs)drafts.clear();
  const label=card=>card.sku+' · '+card.name;
  body.innerHTML='<p>Son doğrulanmış ilanlara göre her bileşenden bir adet kullanılır. En düşük stok set adedini belirler.'+
   (prices?' Aynı kanaldaki birim fiyatlar toplanır.':'')+' Eksik veya belirsiz veriler çizgiyle gösterilir. Analiz kayıtları değiştirmez.</p>'+
   (sets.length?'<label>Web sitesi setleri<select data-sets><option value="">Set seçin</option>'+
   sets.map((set,i)=>'<option value="'+i+'">'+esc(set.sku)+'</option>').join('')+'</select></label>':'')+
   '<div class="form-grid"><label>Stok kodu, barkod veya ürün adı<input type="search" data-search autocomplete="off"></label>'+
   '<label>Bileşen ekle<select data-add></select></label></div>'+
   '<p data-selected></p><div data-output aria-live="polite"></div>'+
   '<div data-policy></div>'+
   '<h3>Eşleşme ve fark kontrolü</h3><p>Kanal fiyatları kampanya veya komisyon nedeniyle farklı olabilir.</p>'+
   '<label>Stok kodu, kanal veya bulgu ara<input type="search" data-find autocomplete="off"></label>'+
   '<div data-issues></div><nav class="comparison-pages"><button class="btn" data-prev type="button">Önceki</button>'+
   '<span data-range></span><button class="btn" data-next type="button">Sonraki</button></nav>';
  const field=name=>body.querySelector('[data-'+name+']');
  const search=field('search'),add=field('add'),find=field('find');
  const match=(name,text)=>name.toLocaleLowerCase('tr').includes(text.trim().toLocaleLowerCase('tr'));
  search.value=query;find.value=filter;
  function options(){
   query=search.value;
   add.innerHTML='<option value="">Kart seçin</option>'+cards.filter(card=>!chosen.has(card.key)&&match(label(card)+' '+card.barcode,query))
    .map(card=>'<option value="'+esc(card.key)+'">'+esc(label(card))+'</option>').join('');
   add.disabled=chosen.size>=20;
  }
  function preview(){
   const panel=field('policy');
   panel.replaceChildren();
   if(!costs||!prices||!chosen.size||!providers.length)return;
   const parts=[...chosen].map(key=>index.get(key));
   if(parts.some(card=>!card))return;
   const signature=[...chosen].sort().join(':');
   const draft=drafts.get(signature)??new Map();
   drafts.set(signature,draft);
   const amount=parts.every(card=>card.costCents>0)?parts.reduce((sum,card)=>sum+card.costCents,0):null;
   const input=(id,label,defaultValue='')=>'<label>'+esc(label)+'<input type="text" maxlength="20" inputmode="decimal" autocomplete="off" data-margin="'+esc(id)+'" value="'+esc(draft.get(id)??defaultValue)+'"></label>';
   panel.innerHTML='<h3>Zarar önleme · Fiyat simülasyonu</h3><p>KDV dahil alış toplamı <strong>'+
    (amount?money(amount):'Eksik')+'</strong>. Öneri, maliyet tabanı ile kanal hedefinden yüksek olanıdır. Komisyon ve kargo dahil değildir. Fiyatlarınız değişmez.</p>'+
    '<div class="form-grid">'+input('cost','Maliyet üzerine (%)','10')+input('web','Web satış fiyatı (TL, isteğe bağlı)')+
    providers.map(name=>input('channel:'+name,name+' · Web fiyatı üzerine (%)','10')).join('')+
    '</div><div data-calculation aria-live="polite"></div>';
   const result=field('calculation');
   function calculate(){
    if(!amount){result.textContent='Hesaplamak için her bileşene geçerli bir alış fiyatı girilmelidir.';return;}
    try{
     const rate=id=>parseMoneyAmount(draft.get(id)??'10',{rate:true});
     const web=parseMoneyAmount(draft.get('web'),{optional:true});
     const rows=providers.map(name=>{
      const value=priceFloor(amount,rate('cost'),web,web===null?0:rate('channel:'+name));
      if(!value)throw new Error('Web satış fiyatı sıfırdan büyük olmalıdır.');
      const current=parts.length===1?parts[0].markets[name]?.priceCents:setProjection(parts,name).priceCents;
      return [name,current?money(current):'—',money(value.minimum),value.target===null?'—':money(value.target),money(value.suggested),
       !current?'Doğrulanamadı':current<value.minimum?'Taban altında':current<value.suggested?'Kanal hedefinin altında':'Uygun'];
     });
     result.innerHTML=table(['Kanal',parts.length===1?'Satış fiyatı':'Bileşen toplamı','Taban','Web hedefi','Öneri','Durum'],rows);
    }catch(error){result.textContent=error.message;}
   }
   panel.oninput=event=>{
    const id=event.target.dataset.margin;
    if(id){draft.set(id,event.target.value);calculate();}
   };
   calculate();
  }
  function draw(){
   preview();
   options();
   field('selected').innerHTML=[...chosen].map(key=>'<button type="button" class="btn" data-remove="'+esc(key)+'">'+
    esc(index.get(key)?.sku||'Kart bulunamadı')+' ×</button>').join(' ');
   field('output').innerHTML=chosen.size<2?'2 ile 20 arasında farklı bileşen seçin.':!providers.length?'Bağlı kanal yok.':
    table(['Kanal','Set adedi',...(prices?['Birim fiyatlar toplamı']:[]),'Sınırlayan bileşen'],
     providers.map(name=>{
      const value=setProjection([...chosen].map(key=>index.get(key)),name);
      return [name,value.quantity??'—',...(prices?[value.priceCents===null?'—':money(value.priceCents)]:[]),value.limiting.join(', ')||'—'];
     }));
  }
  function results(){
   filter=find.value;
   const hits=issues.filter(row=>match(row.join(' '),filter));
   offset=Math.max(0,Math.min(offset,Math.floor((hits.length-1)/10)*10));
   field('issues').innerHTML=hits.length?table(['Stok kodu','Kanal','Bulgu'],hits.slice(offset,offset+10)):
    (filter?'Eşleşen bulgu yok.':'Bağlı ilanlarda bulgu yok.');
   field('prev').disabled=offset===0;field('next').disabled=offset+10>=hits.length;
   field('range').textContent=hits.length?(offset+1)+'–'+Math.min(offset+10,hits.length)+' / '+hits.length:'0';
  }
  if(sets.length)field('sets').onchange=event=>{
   const set=sets[event.target.value];if(!set)return;
   chosen.clear();set.keys.forEach(key=>chosen.add(key));event.target.value='';draw();
  };
  field('selected').onclick=event=>{const key=event.target.closest('[data-remove]')?.dataset.remove;if(key){chosen.delete(key);draw();}};
  add.onchange=()=>{if(index.has(add.value)&&chosen.size<20){chosen.add(add.value);search.value='';draw();}};
  search.oninput=options;find.oninput=()=>{offset=0;results();};
  field('prev').onclick=()=>{offset-=10;results();};
  field('next').onclick=()=>{offset+=10;results();};
  draw();results();
 }
 async function refresh(){
  if(request||!section.open||!alive()||document.hidden||!section.getClientRects().length)return;
  const controller=request=new AbortController();
  if(!body.children.length)body.innerHTML=loadingState('İlanlar karşılaştırılıyor…');
  try{
   const data=await api(endpoint('/set-analysis'),'GET',undefined,{signal:controller.signal});
   if(!alive()||request!==controller)return;
   if(data.company!==Number(company))throw new Error('Mağaza doğrulanamadı.');
   const focused=body.contains(document.activeElement)?document.activeElement:null;
   const saved=focused&&['search','find'].find(name=>focused.hasAttribute('data-'+name));
   const margin=focused?.dataset.margin;
   const cursor=saved||margin?focused.selectionStart:0;
   const select=focused&&['add','sets'].find(name=>focused.hasAttribute('data-'+name));
   render(data);
   if(select)body.querySelector('[data-'+select+']')?.focus({preventScroll:true});
   if(saved||margin){
    const input=margin?[...body.querySelectorAll('[data-margin]')].find(item=>item.dataset.margin===margin):body.querySelector('[data-'+saved+']');
    if(!input)return;
    input.focus({preventScroll:true});input.setSelectionRange(cursor,cursor);
   }
  }catch(error){if(alive()&&request===controller)body.innerHTML=contentError(error.message);}
  finally{if(controller===request)request=null;}
 }
 section.ontoggle=()=>{
  cancel();body.replaceChildren();
  if(section.open&&alive()){void refresh();timer=setInterval(refresh,45000);}
 };
 dialog.addEventListener('close',cancel,{once:true});
}
