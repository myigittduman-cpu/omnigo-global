export async function themePage({box,session,scope}){
  const path='/websites?'+scope+'&desk=storeTheme';
  let {version,rows}=await session.request(path);
  const options={classic:'Lacivert ve altın',graphite:'Antrasit ve altın',ocean:'Petrol ve turkuaz'};
  box.innerHTML='<h2>Tema yönetimi</h2><p>Renkleri aşağıda karşılaştırın. Uyguladığınızda mağazanın renkleri değişir. İçerikler ve ürün yerleşimi korunur.</p>'+
    '<form><div class="og-themes">'+Object.entries(options).map(([key,title])=>
      '<label class="og-theme-choice" data-og-theme="'+key+'"><div class="og-sample">Fiesta <span>Sepete ekle</span></div><span><input type="radio" name="scheme" value="'+key+'">'+title+'</span></label>').join('')+
    '</div><button type="submit">Mağazaya uygula</button><p role="status"></p></form>';
  const form=box.querySelector('form'),status=form.querySelector('[role=status]'),apply=form.querySelector('button');
  let current=rows[0]?.scheme??'classic';
  const update=()=>{apply.disabled=form.elements.scheme.value===current;status.textContent='Etkin tema · '+options[current];};
  form.elements.scheme.value=current;form.onchange=update;update();
  form.onsubmit=async event=>{
    event.preventDefault();
    const scheme=form.elements.scheme.value;
    if(scheme===current)return;
    form.inert=true;
    try{
      const saved=await session.request(path,'PATCH',{version,rows:[{scheme}]});
      version=saved.version;current=scheme;update();
    }catch(error){status.textContent=error.message;}
    finally{form.inert=false;}
  };
}

export function setupService({form,session,endpoint,tool,draft,values,guard}) {
  const controls=form.querySelector('.desk-actions');
  const isOffer=tool==='servicecardOffer';
  let enabled;
  if(isOffer){
    const description=form.querySelector('p');
    description.textContent='PayTR kartlı ödemelerinde alt sınırı ve indirim tavanını uygular. Kuponla birleşmez. Bayi ve kampanya indirimleri arasından yüksek olan geçerlidir.';
    const label=document.createElement('label');
    enabled=document.createElement('input');enabled.type='checkbox';
    enabled.checked=draft.enabled===true;
    label.append(enabled,' Kart indirimini etkinleştir');
    controls.before(label);
    form.querySelector('strong').textContent='PayTR · Kart kampanyası';
    form.querySelector('[type=submit]').textContent='Kampanyayı kaydet';
    controls.querySelector('[type=button]').addEventListener('click',()=>{
      if(!form.closest('[data-desk-dirty]'))enabled.checked=draft.enabled===true;
    });
    enabled.addEventListener('change',()=>guard(true));
  }
  const test=document.createElement('button');
  test.type='button';test.textContent='Ayarları test et';
  const status=document.createElement('p');status.setAttribute('role','status');
  status.className='og-diagnostic';
  controls.append(test);controls.after(status);
  const extra=()=>enabled?{enabled:enabled.checked}:{};
  form.addEventListener('input',()=>{status.textContent='';});
  test.onclick=async()=>{
    if(form.getAttribute('aria-busy')==='true'||!form.reportValidity())return;
    const input=values();
    const parts=Array.from(form.querySelectorAll('button,input,select,textarea')).filter(c=>!c.disabled);
    form.setAttribute('aria-busy','true');parts.forEach(c=>c.disabled=true);
    status.textContent='Kontrol ediliyor…';
    try{
      const result=await session.request(endpoint,'PATCH',{revision:draft.revision,values:input,validateOnly:true,...extra()});
      if(typeof result.validation!=='string')throw Error('Test sonucu alınamadı. Sayfayı yenileyin.');
      status.textContent='Yapılandırma geçerli. '+result.validation;
    }catch(error){status.textContent=error.message;}
    finally{form.removeAttribute('aria-busy');parts.forEach(c=>c.disabled=false);}
  };
  const clear=document.createElement('button');
  clear.type='button';
  clear.textContent='Taslağı temizle';
  clear.hidden=!draft.values.length;
  controls.append(clear);
  clear.dataset.clearDraft='';
  clear.onclick=async()=>{
    if(form.getAttribute('aria-busy')==='true')return;
    if(draft.enabled){status.textContent='Önce etkin kampanyayı kapatıp kaydedin.';return;}
    if(!confirm('Bu hizmetin kayıtlı taslağı ve kaydedilmemiş değişiklikler temizlensin mi? Sağlayıcı hesabı korunur.'))return;
    form.setAttribute('aria-busy','true');form.inert=true;
    try{
      const result=await session.request(endpoint,'PATCH',{clearDraft:true,revision:draft.revision});
      Object.assign(draft,result.draft);
      guard(false);
      clear.hidden=true;
      controls.querySelector('[type=button]').click();
      form.querySelector('.og-version').textContent='Henüz kaydedilmedi';
      status.textContent='Taslak temizlendi.';
    }catch(error){status.textContent=error.message;}
    finally{form.inert=false;form.removeAttribute('aria-busy');}
  };
  return extra;
}

export async function mediaControl({box,scope,session}) {
  const endpoint='/websites?'+scope+'&desk=mediaEpoch';
  const pane=document.createElement('section');
  pane.className='og-service';
  pane.innerHTML='<h2>Mağaza görselleri</h2><p>Sonraki sayfa açılışında ürün ve galeri görsellerini yeniden yükletir. Sepetler ve oturumlar korunur.</p><div class="desk-actions"><button type="button" disabled>Görselleri yenile</button></div><p role="status"></p>';
  box.prepend(pane);
  const button=pane.querySelector('button'),status=pane.querySelector('[role=status]');
  let version;
  try{
    ({version}=await session.request(endpoint));
    status.textContent='Görsel sürümü · '+version;button.disabled=false;
  }catch(error){status.textContent=error.message;return;}
  button.onclick=async()=>{
    button.disabled=true;
    try{
      ({version}=await session.request(endpoint,'PATCH',{version}));
      status.textContent='Görsel sürümü güncellendi · '+version;
    }catch(error){status.textContent=error.message;}
    finally{button.disabled=false;}
  };
}
