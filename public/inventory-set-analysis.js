import {api} from './api.js';
import {esc,money} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {confirmAction} from './action-confirmation.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {priceFloor,setProjection} from './inventory-set-projection.js';

function table(columns,rows,action=false){
 return '<div class="comparison-scroll" tabindex="0"><table class="comparison-table"><thead><tr>'+
  columns.map(name=>'<th scope="col">'+esc(name)+'</th>').join('')+'</tr></thead><tbody>'+
  rows.map((row,i)=>'<tr>'+row.map(value=>'<td>'+esc(String(value))+'</td>').join('')+
   (action?'<td><button class="btn" type="button" data-inspect="'+i+'">İlanları incele</button></td>':'')+'</tr>').join('')+'</tbody></table></div>';
}

export function bindSetAnalysis(dialog,{endpoint,company,alive,inspect}){
 const section=dialog.querySelector('[data-set-analysis]'),body=section.querySelector('div');
 const chosen=new Set(),drafts=new Map();
 let request=null,timer=null,offset=0,filter='',query='';
 let showMatches=false;
 let activeId='',version=0,recipeName='',dirty=false,saving=false,notice='';
 const signature=()=>activeId||[...chosen].sort().join(':');
 const cancel=()=>{clearInterval(timer);request?.abort();request=null;};
 function render({cards,providers,issues,prices,costs,sets,matches=[],saved=[],canSave=false}){
  function choose(item){
   activeId=item?.id||'';version=item?.version||0;recipeName=item?.sku||'';
   dirty=false;notice='';
   chosen.clear();item?.keys.forEach(key=>chosen.add(key));
   if(item?.id&&costs){
    const values=new Map([['cost',displayMoneyAmount(item.costPoints,{rate:true})],['web',displayMoneyAmount(item.webCents)]]);
    for(const [name,value] of Object.entries(item.channelPoints))values.set('channel:'+name,displayMoneyAmount(value,{rate:true}));
    drafts.set(activeId,values);
   }
  }
  const source=saved.find(item=>item.id===activeId);
  if(source&&!dirty&&source.version!==version){const message=notice;choose(source);notice=message;}
  if(source&&dirty&&source.version!==version)notice='Bu reçete değişti. Kayıtlı sürümü yeniden yükleyin.';
  const editable=canSave&&prices&&costs;
  const index=new Map(cards.map(card=>[card.key,card]));
  if(!costs)drafts.clear();
  if(!editable)dirty=false;
  const label=card=>card.sku+' · '+card.name;
  body.innerHTML='<p>Son doğrulanmış ilanlara göre her bileşenden bir adet kullanılır. En düşük stok set adedini belirler.'+
   (prices?' Aynı kanaldaki birim fiyatlar toplanır.':'')+' Eksik veya belirsiz veriler çizgiyle gösterilir. Stok ve fiyat gönderimi yapılmaz.</p>'+
   (saved.length?'<label>Kayıtlı reçeteler<select data-saved><option value="">Yeni analiz</option>'+
    saved.map(item=>'<option value="'+esc(item.id)+'">'+esc(item.sku)+'</option>').join('')+'</select></label>':'')+
   (sets.length?'<label>Web sitesi setleri<select data-sets><option value="">Set seçin</option>'+
   sets.map((set,i)=>'<option value="'+i+'">'+esc(set.sku)+'</option>').join('')+'</select></label>':'')+
   '<div class="form-grid"><label>Stok kodu, barkod veya ürün adı<input type="search" data-search autocomplete="off"></label>'+
   '<label>Bileşen ekle<select data-add></select></label></div>'+
   '<p data-selected></p><div data-output aria-live="polite"></div>'+
   '<div data-policy></div>'+
   (editable?'<div class="form-grid"><label>Reçete adı<input data-recipe maxlength="80" autocomplete="off"></label>'+
    '<div class="dialog-actions"><button type="button" class="btn" data-reset>Yeni reçete</button>'+
    '<button type="button" class="btn" data-reload>Kayıtlı sürüme dön</button>'+
    '<button type="button" class="btn primary" data-save>Reçeteyi kaydet</button></div></div>'+
    '<p role="status" data-notice></p>':'')+
   '<h3>Eşleşme ve fark kontrolü</h3><p>Kanal fiyatları kampanya veya komisyon nedeniyle farklı olabilir.</p>'+
   '<div class="dialog-actions"><button type="button" class="btn" data-findings>Bulgular ('+issues.length+')</button>'+
   '<button type="button" class="btn" data-matches>Tekil eşleşmeler ('+matches.length+')</button></div>'+
   '<p data-guide></p><p data-inspect-status role="status"></p>'+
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
   const draft=drafts.get(signature())??new Map();
   drafts.set(signature(),draft);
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
    if(id){markDirty();draft.set(id,event.target.value);calculate();}
   };
   calculate();
  }
  function markDirty(){
   dirty=true;notice='';
   if(editable)field('notice').textContent='';
  }
  function draw(){
   if(saved.length)field('saved').value=activeId;
   if(editable){
    field('recipe').value=recipeName;
    field('reload').hidden=!activeId;
    field('notice').textContent=notice;
    field('save').disabled=chosen.size<2||[...chosen].some(key=>!index.has(key));
   }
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
  const verified=matches.filter(item=>index.has(item.key)).map(item=>[
   item.sku,item.evidence.join(' · '),item.missing.length?'Eksik ilan · '+item.missing.join(', '):'Doğrulanmış eksik yok',item.key
  ]);
  for(const name of ['findings','matches'])field(name).onclick=()=>{
   showMatches=name==='matches';offset=0;results();
  };
  function results(){
   filter=find.value;
   field('findings').setAttribute('aria-pressed',String(!showMatches));
   field('matches').setAttribute('aria-pressed',String(showMatches));
   field('inspect-status').textContent='';
   field('guide').textContent=showMatches?'Aktif ilanın stok kodu veya geçerli barkodu tek bir kartla eşleşti. Eksik ilanlar yalnızca tam kataloglarda belirlenir. Otomatik işlem yapılmaz.':'';
   const hits=(showMatches?verified:issues).filter(row=>match(row.slice(0,3).join(' '),filter));
   offset=Math.max(0,Math.min(offset,Math.floor((hits.length-1)/10)*10));
   const page=hits.slice(offset,offset+10);
   const canInspect=showMatches&&prices&&typeof inspect==='function';
   const columns=showMatches?['Stok kodu','Kaynak ve kanıt','Öneri',...(canInspect?['Detay']:[])]:['Stok kodu','Kanal','Bulgu'];
   field('issues').innerHTML=hits.length?table(columns,page.map(row=>row.slice(0,3)),canInspect):
    (showMatches?'Tekil eşleşme bulunamadı.':filter?'Eşleşen bulgu yok.':'Bağlı ilanlarda bulgu yok.');
   field('issues').onclick=async event=>{
    const button=event.target.closest('[data-inspect]');
    if(!button||!alive()||button.disabled||!canInspect)return;
    const key=page[Number(button.dataset.inspect)]?.[3];
    if(!index.has(key))return;
    button.disabled=true;
    const message=field('inspect-status');
    message.textContent='İlanlar doğrulanıyor…';
    try{
     const data=await api(endpoint('/marketplace-status?'+new URLSearchParams({key})));
     if(!alive()||!body.contains(button)||!section.open)return;
     const item=data.items?.[0];
     if(data.showPrices===false||data.items?.length!==1||item?.key!==key||item.sku!==index.get(key).sku||
        item.barcode!==index.get(key).barcode||!inspect(item,button)){
      throw new Error('Kart doğrulanamadı. Tekrar deneyin.');
     }
     message.textContent='';
    }catch(error){if(alive()&&body.contains(button))message.textContent=error.message;}
    finally{button.disabled=false;}
   };
   field('prev').disabled=offset===0;field('next').disabled=offset+10>=hits.length;
   field('range').textContent=hits.length?(offset+1)+'–'+Math.min(offset+10,hits.length)+' / '+hits.length:'0';
  }
  async function switchTo(item){
   if(editable&&dirty&&!await confirmAction('Kaydedilmemiş reçete değişikliklerinden vazgeçmek istiyor musunuz?')){
    if(saved.length)field('saved').value=activeId;
    return;
   }
   if(!alive()||!body.contains(add))return;
   choose(item);draw();
  }
  if(saved.length)field('saved').onchange=event=>void switchTo(saved.find(item=>item.id===event.target.value));
  if(editable){
   field('recipe').oninput=event=>{recipeName=event.target.value;markDirty();};
   field('reset').onclick=()=>void switchTo(null);
   field('reload').onclick=()=>void switchTo(saved.find(item=>item.id===activeId));
   field('save').onclick=async()=>{
    if(!alive()||saving)return;
    if(request){request.abort();request=null;}
    saving=true;
    try{
     if(!recipeName.trim())throw new Error('Reçeteye bir ad verin.');
     const draft=drafts.get(signature())??new Map();
     const rate=id=>parseMoneyAmount(draft.get(id)??'10',{rate:true});
     const payload={id:activeId,version,sku:recipeName.trim(),keys:[...chosen],costPoints:rate('cost'),
      webCents:parseMoneyAmount(draft.get('web'),{optional:true}),channelPoints:Object.fromEntries(providers.map(name=>[name,rate('channel:'+name)]))};
     if(payload.webCents===0)throw new Error('Web satış fiyatı sıfırdan büyük olmalıdır.');
     if(!await confirmAction('Set bileşenleri ve simülasyon oranları bu mağazaya kaydedilsin mi? Stok ve fiyatlar değişmez.'))return;
     if(!alive()||!body.contains(add)||!section.open)return;
     body.inert=true;
     const receipt=await api(endpoint('/set-analysis'),'POST',payload,{confirmed:true});
     if(!alive()||receipt.company!==Number(company))return;
     activeId=receipt.id;version=0;dirty=false;
     notice='Reçete kaydedildi.';
    }catch(error){
     notice=error.message;
     if(body.contains(add))field('notice').textContent=notice;
    }finally{body.inert=false;saving=false;}
    if(alive()&&section.open)void refresh();
   };
  }
  if(sets.length)field('sets').onchange=event=>{
   const set=sets[event.target.value];if(!set)return;
   event.target.value='';void switchTo(set);
  };
  field('selected').onclick=event=>{const key=event.target.closest('[data-remove]')?.dataset.remove;if(key){markDirty();chosen.delete(key);draw();}};
  add.onchange=()=>{if(index.has(add.value)&&chosen.size<20){markDirty();chosen.add(add.value);search.value='';draw();}};
  search.oninput=options;find.oninput=()=>{offset=0;results();};
  field('prev').onclick=()=>{offset-=10;results();};
  field('next').onclick=()=>{offset+=10;results();};
  draw();results();
 }
 async function refresh(){
  if(saving||request||!section.open||!alive()||document.hidden||!section.getClientRects().length)return;
  const controller=request=new AbortController();
  if(!body.children.length)body.innerHTML=loadingState('İlanlar karşılaştırılıyor…');
  try{
   const data=await api(endpoint('/set-analysis'),'GET',undefined,{signal:controller.signal});
   if(!alive()||request!==controller)return;
   if(data.company!==Number(company))throw new Error('Mağaza doğrulanamadı.');
   const focused=body.contains(document.activeElement)?document.activeElement:null;
   const saved=focused&&['search','find','recipe'].find(name=>focused.hasAttribute('data-'+name));
   const margin=focused?.dataset.margin;
   const cursor=saved||margin?focused.selectionStart:0;
   const select=focused&&['add','sets','saved'].find(name=>focused.hasAttribute('data-'+name));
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
