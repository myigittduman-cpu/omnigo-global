import {escapeWebsite as esc} from './website-format.js';
import {labels} from './terms.js';
import {provinces} from './provinces.js';
const specs={
  geo:[['country','Ülke kodu'],['target','Açılış sayfası',{home:'Ana sayfa',catalog:'Ürünler',contact:'İletişim'}]],
  words:[['label','Mağaza metni',labels],['value','Gösterilecek metin']],
  localPrices:[['region','Bölge'],['sku','Ürün kodu'],['amount','Fiyat (TL)']],
  customs:[['country','Ülke kodu'],['rate','Gümrük oranı (%)']]
};
export async function rules({tool,box,scope,session,data}){
  const path='/websites?'+scope+'&desk='+tool;
  let {rows,version}=await session.request(path);
  const fields=specs[tool];
  const hint={geo:'Ülke kodunu TR, DE gibi iki harfle girin. Ülke bilgisi mevcutsa mağazaya ilk girişte seçili sayfa açılır. Doğrudan ürün bağlantıları korunur.',words:'Üyelik, menü, ürün, sepet ve teslimat metinlerini düzenleyin. Satırı kaldırınca varsayılan Türkçe metin geri gelir.',localPrices:'Türkiye teslimatlarında fiyat il seçildikten sonra uygulanır. İl kuralı önceliklidir. Aynı ili kapsayan bölgelerde ilk etkin satır kullanılır. Kaydettiğiniz etkin fiyatlar hemen geçerli olur.',customs:'Gümrük taslağı. Hesaplanan tutar yalnızca önizlemede gösterilir, siparişe yansıtılmaz.'};
  box.innerHTML='<p>'+hint[tool]+'</p><form><div data-lines></div><button type="button" data-add>Satır ekle</button> <button type="submit">Kaydet</button><p role="status"></p></form>';
  const list=box.querySelector('[data-lines]'),status=box.querySelector('[role=status]');
  if(tool==='localPrices'){
    for(const [id,values] of [['region',[...provinces,...(data.site.modules?.regions??[]).map(r=>r.name)]],['sku',data.site.catalog.filter(p=>p.priceCents>0).map(p=>p.sku)]]){
      const suggestions=document.createElement('datalist');suggestions.id='og-'+id;
      for(const label of new Set(values))suggestions.append(new Option(label,label));
      box.append(suggestions);
    }
  }
  const dirty=()=>{box.dataset.deskDirty='';status.textContent='Kaydedilmemiş değişiklikler';};
  const unload=e=>{if(box.hasAttribute('data-desk-dirty')){e.preventDefault();e.returnValue='';}};
  window.addEventListener('beforeunload',unload);
  function add(row={}){
    const line=document.createElement('div');line.className='og-member-toolbar';
    line.innerHTML=fields.map(([key,title,options])=>'<label>'+title+(options?'<select name="'+key+'">'+Object.entries(options).map(([id,label])=>'<option value="'+id+'" '+(row[key]===id?'selected':'')+'>'+label+'</option>').join('')+'</select>':'<input name="'+key+'" value="'+esc(row[key]||'')+'" required>')+'</label>').join('')+
      (tool==='customs'?'<label>Örnek tutar (TL)<input type="number" min="0" value="1000" step="0.01"></label><output></output>':'')+'<button type="button">Kaldır</button>';
    if(tool==='localPrices'){
      for(const name of ['region','sku'])line.querySelector('[name='+name+']').setAttribute('list','og-'+name);
      const label=document.createElement('label');
      label.innerHTML='<input type="checkbox" name="enabled"> Etkin';
      label.firstChild.checked=row.enabled===true;
      line.querySelector('button').before(label);
    }
    line.querySelector('button').onclick=()=>{line.remove();dirty();};
    if(tool==='customs'){
      const rate=line.querySelector('[name=rate]'),base=line.querySelector('[type=number]');
      const preview=()=>{line.querySelector('output').textContent='Vergi '+((Number(rate.value.replace(',','.'))||0)*Number(base.value)/100).toLocaleString('tr-TR',{style:'currency',currency:'TRY'});};
      line.oninput=preview;preview();
    }
    list.append(line);
  }
  rows.forEach(add);if(!rows.length)add();
  box.querySelector('[data-add]').onclick=()=>{add();dirty();};
  list.oninput=dirty;
  box.querySelector('form').onsubmit=async event=>{
    event.preventDefault();
    const button=event.target.querySelector('[type=submit]');
    button.disabled=true;list.inert=true;box.querySelector('[data-add]').disabled=true;
    try{
      const changes=Array.from(list.children,line=>Object.fromEntries(fields.map(([field])=>{
        let value=line.querySelector('[name='+field+']').value.trim();
        if(field==='country')value=value.toUpperCase();
        if(field==='amount'||field==='rate')value=value.replace(',','.');
        if(field==='sku'&&!data.site.catalog.some(p=>p.sku===value))throw Error('Katalogdaki ürün kodunu girin.');
        return [field,value];
      })));
      if(tool==='localPrices')changes.forEach((r,i)=>{r.enabled=list.children[i].querySelector('[name=enabled]').checked;});
      const response=await session.request(path,'PATCH',{rows:changes,version});
      version=response.version;box.removeAttribute('data-desk-dirty');status.textContent='Kaydedildi.';
    }catch(error){status.textContent=error.message;}finally{button.disabled=false;list.inert=false;box.querySelector('[data-add]').disabled=false;}
  };
}
