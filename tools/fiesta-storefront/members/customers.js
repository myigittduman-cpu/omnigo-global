import {escapeWebsite as escape,websiteMoney as money} from './website-format.js';
import {siteLink} from './panel-navigation.js';

const esc=value=>escape(String(value??''));
const norm=value=>String(value??'').toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
const date=value=>value?new Date(Number(value)*1000).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'}):'—';
const stateLabels={active:'Aktif',inactive:'Pasif',archived:'Arşivde'};
const btn=(id,title)=>'<button type="button" data-do="'+id+'">'+esc(title)+'</button>';

export async function loadCustomers(session,scope) {
  const items=[];
  for(let offset=0;;offset+=200) {
    const page=await session.request('/websites?'+scope+'&desk=shoppers&offset='+offset);
    if(!Array.isArray(page.items)||page.more&&page.items.length!==200)throw Error('Üye listesi okunamadı.');
    items.push(...page.items);
    if(!page.more)return items;
  }
}

function exportRows(rows,columns) {
  const cell=v=>'"'+String(v??'').replace(/^[\s]*[+\-=@]/,"'$&").replaceAll('"','""')+'"';
  const lines=[columns.map(c=>c[0]),...rows.map(r=>columns.map(c=>c[1](r)))];
  const file=URL.createObjectURL(new Blob(['\uFEFF'+lines.map(line=>line.map(cell).join(';')).join('\r\n')],{type:'text/csv;charset=utf-8'}));
  const anchor=document.createElement('a');
  anchor.href=file;anchor.download='Fiesta-musteriler.csv';anchor.click();
  setTimeout(()=>URL.revokeObjectURL(file),1500);
}

function customerEditor(row,save,refresh) {
  const dialog=document.createElement('dialog');
  dialog.className='og-member-edit';dialog.setAttribute('aria-label',row?'Müşteri düzenle':'Yeni müşteri');
  const fields=[['name','Ad soyad','text',120],['email','E-posta','email',160],['phone','Telefon','tel',24],['code','Müşteri kodu','text',40],['business','İşletme / marka','text',120],['group','Müşteri grubu','text',65],['city','İl','text',80],['birthday','Doğum tarihi','date',10],['note','Yönetici notu','text',500]];
  dialog.innerHTML='<form><header><h2>'+(row?'Müşteri düzenle':'Yeni müşteri ekle')+'</h2>'+btn('close','Kapat')+'</header><div class="og-member-fields">'+fields.map(([name,label,type,max])=>'<label>'+label+'<input type="'+type+'" name="'+name+'" maxlength="'+max+'" value="'+esc(row?.[name])+'" '+(['name','email'].includes(name)?'required ':'')+(row&&name==='email'?'readonly':'')+'></label>').join('')+'</div><p>'+(row?'E-posta kimlik doğrulaması için kullanılır. Grup alanı yalnızca sınıflandırma içindir.':'Müşteri ilk girişte “Şifremi unuttum” üzerinden e-posta adresini doğrulayıp kendi şifresini oluşturabilir.')+'</p><div role="alert"></div><button type="submit">'+(row?'Değişiklikleri kaydet':'Müşteriyi oluştur')+'</button></form>';
  document.body.append(dialog);
  dialog.addEventListener('close',()=>dialog.remove(),{once:true});
  dialog.querySelector('[data-do=close]').onclick=()=>dialog.close();
  dialog.addEventListener('submit',async e=>{
    e.preventDefault();
    const button=dialog.querySelector('[type=submit]');
    if(button.disabled)return;
    button.disabled=true;
    try{
      await save({action:row?'update':'create',id:row?.id,revision:row?.revision,...Object.fromEntries(new FormData(e.target))});
      dialog.close();await refresh();
    }catch(error){dialog.querySelector('[role=alert]').textContent=error.message;}
    finally{button.disabled=false;}
  });
  dialog.showModal();
}

export async function customerPage({box,session,scope,hub}) {
  const save=data=>session.request('/websites?'+scope+'&desk=shoppers','PATCH',data);
  const key='og.customer.focus.'+scope;
  let focus;
  try{focus=sessionStorage.getItem(key);sessionStorage.removeItem(key);}catch{}
  focus=location.hash.match(/^#customer-(\d+)$/)?.[1]||focus;
  let members=[],visible=[],page=0,orderRows=[],notice='',guests=false;
  const fields=[
    ['Müşteri',r=>r.name],['E-posta',r=>r.email],['Telefon',r=>r.phone],['Grup',r=>r.group],
    ['Siparişler',r=>r.count??'—'],['Toplam',r=>r.count?money(r.totalCents):'—'],['Doğrulama',r=>r.guest?'—':r.verified?'Doğrulandı':'Bekliyor'],
    ['Durum',r=>r.guest?'Misafir':stateLabels[r.status]],['Son sipariş',r=>r.lastOrder?date(Date.parse(r.lastOrder)/1000):'—'],['Kayıt',r=>date(r.created)],['Son giriş',r=>date(r.last_login)],
    ['Müşteri kodu',r=>r.code],['İşletme',r=>r.business],['İl',r=>r.city],['Doğum tarihi',r=>r.birthday],['ID',r=>r.id]
  ];
  box.classList.add('og-customers');
  box.innerHTML='<div class="og-table-head"><div><h1>Müşteriler</h1><p role="status"></p></div><div>'+btn('refresh','Yenile')+btn('export','Excel (CSV)')+btn('new','+ Yeni müşteri ekle')+'</div></div>'+
    '<div class="og-member-toolbar"><input type="search" placeholder="Ad, e-posta, telefon veya kod" aria-label="Müşteri ara"><select aria-label="Durum"><option value="">Üyeler</option><option value="active">Aktif</option><option value="inactive">Pasif</option><option value="archived">Arşivde</option><option value="guest">Üye olmayan alıcılar</option></select><select aria-label="Sıralama"><option value="new">Yeni kayıtlar</option><option value="name">Ad soyad</option><option value="login">Son giriş</option><option value="orders">Sipariş sayısı</option></select><details><summary>Sütunlar</summary><div>'+fields.map(([name],i)=>'<label><input type="checkbox" '+(![3,5,6].includes(i)&&i<11?'checked':'')+(i===0?' disabled':'')+'>'+esc(name)+'</label>').join('')+'</div></details></div>'+
    '<div role="alert"></div><div class="shop-scroll" tabindex="0" aria-label="Müşteri listesi"><table></table></div><div class="og-member-pages"></div>';
  const input=box.querySelector('input'),[status,sort]=box.querySelectorAll('select');
  const columns=()=>fields.filter((_,i)=>box.querySelectorAll('details input')[i].checked);
  const error=box.querySelector('[role=alert]');
  function render(){
    const selected=columns(),q=norm(input.value.trim());
    guests=status.value==='guest';
    const current=members.filter(r=>guests?!!r.guest:!r.guest&&(status.value?r.status===status.value:r.status!=='archived'));
    visible=current.filter(r=>norm([r.name,r.email,r.phone,r.code,r.business,r.id?'#'+r.id:''].join(' ')).includes(q));
    visible.sort((a,b)=>sort.value==='name'?a.name.localeCompare(b.name,'tr'):sort.value==='login'?b.last_login-a.last_login:sort.value==='orders'?b.count-a.count:b.id-a.id);
    const pages=Math.max(1,Math.ceil(visible.length/20));page=Math.min(page,pages-1);
    box.querySelector('[role=status]').textContent=visible.length+' kayıt · '+(guests?'Sipariş veren misafirler':'Mağaza üyeleri')+(notice?' · '+notice:'');
    box.querySelector('table').innerHTML='<thead><tr>'+selected.map(([name])=>'<th>'+esc(name)+'</th>').join('')+'<th>İşlemler</th></tr></thead><tbody>'+
    (visible.slice(page*20,page*20+20).map((r,i)=>'<tr data-index="'+(page*20+i)+'">'+selected.map(([name,value])=>'<td>'+(name==='Durum'?'<span class="og-member-state '+esc(r.status)+'">'+esc(value(r))+'</span>':esc(value(r)??'—'))+'</td>').join('')+
      '<td>'+(r.orderKey?'<a href="'+esc(siteLink('/website-orders.html?'+scope+'&order='+r.orderKey))+'">Son siparişi aç</a> ':'')+btn('copy','E-postayı kopyala')+(r.phone?btn('phone','Telefonu kopyala'):'')+(r.guest?'':btn('edit','Düzenle')+(r.status==='active'?btn('inactive','Pasif yap'):btn('active','Aktif yap'))+(r.status==='active'?btn('revoke','Oturumları kapat'):'')+(r.status!=='archived'?btn('archived','Arşivle'):''))+'</td></tr>').join('')||'<tr><td colspan="'+(selected.length+1)+'">Bu görünümde kayıt bulunamadı.</td></tr>')+'</tbody>';
    box.querySelector('.og-member-pages').innerHTML=(page?btn('prev','Önceki'):'')+'<span>'+ (page+1)+' / '+pages+'</span>'+(page+1<pages?btn('next','Sonraki'):'');
  }
  async function refresh(){
    error.textContent='';
    box.querySelector('[role=status]').textContent='Müşteriler okunuyor…';
    try{
      const [records,orders]=await Promise.all([loadCustomers(session,scope),session.request('/websites?'+scope+'&desk=shoppers&buyers=1').catch(()=>null)]);
      orderRows=orders?.rows||[];
      notice=!orders?'Sipariş özeti alınamadı':orders.truncated?'Son 500 geçerli sipariş':'İptal ve iadeler hariç';
      const byEmail=new Map(orderRows.map(r=>[r.code.toLowerCase(),r]));
      members=records.map(record=>{
        const key=record.email.toLowerCase(),order=byEmail.get(key);
        byEmail.delete(key);
        return {...record,count:orders?(order?.count??0):undefined,totalCents:order?.totalCents||0,lastOrder:order?.lastOrder,orderKey:order?.orderKey};
      });
      for(const order of byEmail.values())members.push({guest:true,name:order.label,email:order.code,status:'guest',count:order.count,totalCents:order.totalCents,lastOrder:order.lastOrder,orderKey:order.orderKey});
      if(focus){const row=members.find(r=>r.id===Number(focus));if(row){input.value=row.email;status.value=row.status;}focus=null;}
      render();
    }catch(e){error.textContent=e.message;box.querySelector('[role=status]').textContent='Liste alınamadı.';}
  }
  box.oninput=()=>{page=0;render();};
  box.addEventListener('click',async event=>{
    const button=event.target.closest('[data-do]');
    if(!button||button.disabled)return;
    const action=button.dataset.do,row=visible[Number(button.closest('tr')?.dataset.index)];
    button.disabled=true;
    try{
      if(action==='refresh')return await refresh();
      if(action==='export')return exportRows(visible,columns());
      if(action==='new'||action==='edit')return customerEditor(row,save,refresh);
      if(action==='copy'||action==='phone'){await navigator.clipboard.writeText(action==='copy'?row.email:row.phone);button.textContent='Kopyalandı';return;}
      if(action==='prev'||action==='next'){page+=action==='prev'?-1:1;render();return;}
      if(row&&confirm(row.name+' için “'+button.textContent+'” işlemini onaylıyor musunuz?')){
        await save({action,id:row.id,revision:row.revision});await refresh();
      }
    }catch(e){error.textContent=e.message;}
    finally{button.disabled=false;}
  });
  await refresh();
}
