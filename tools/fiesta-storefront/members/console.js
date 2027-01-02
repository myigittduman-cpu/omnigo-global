import {escapeWebsite as escape,websiteMoney as money} from './website-format.js';
import {siteLink} from './panel-navigation.js';
import {loadCustomers} from './customers.js';
const esc=value=>escape(String(value??''));
const time=value=>new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'});
const icon=path=>'<svg width="20" height="20" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linejoin="round" stroke-linecap="round" stroke-width="1.7"><path d="'+path+'"/></svg>';
const paths={
  bell:'M5 10a7 7 0 0 1 14 0v4l2 3H3l2-3zM10 21h4',
  monitor:'M2 4h20v13H2zM8 21h8m-4-4v4',
  settings:'M5 5h14M3 12h18M5 19h14M8 3v4m8 3v4m-6 3v4',
  assistant:'M12 3v3M5 6h14a2 2 0 0 1 2 2v10H3V8a2 2 0 0 1 2-2M8 11v2m8-2v2M9 21h6',
  report:'M3 18l6-7 4 3 8-10m-6 0h6v6',cache:'M3 15h18v5H3zM5 15V4h14v11M7 9h10',
  shop:'M4 10v11h16V10M2 10l3-7h14l3 7zM10 21v-6h4v6',more:'M4 12h1m6 0h1m6 0h1'};
const action=(id,title,svg='',label='')=>'<button type="button" data-pop="'+id+'" aria-label="'+esc(title)+'" title="'+esc(title)+'">'+(svg?icon(paths[svg]):'')+(label?'<span>'+label+'</span>':'')+'</button>';
const link=(href,title)=>'<a href="'+esc(siteLink(href))+'">'+esc(title)+'</a>';
export function attachTools({bar,nav,side,session,scope,data,menu,box,menuSearch,normalize,list,hub,orders}){
  // The header wraps on narrow screens. Use its rendered border box for the sidebar and anchor offsets.
  const syncHeight=()=>{
    const height=bar.getBoundingClientRect().height;
    if(height>0)document.documentElement.style.setProperty('--og-head-height',height+'px');
  };
  const observer=new ResizeObserver(syncHeight);
  observer.observe(bar,{box:'border-box'});
  window.addEventListener('web-signed-out',()=>{
    observer.disconnect();
    document.documentElement.style.removeProperty('--og-head-height');
  },{once:true});
  const pages=menu.flatMap(g=>g.sections.flatMap(s=>s.items)).filter(i=>i.href);
  const find=id=>pages.find(i=>i.id===id)?.href;
  const jump=(id,label)=>find(id)?link(find(id),label):'';
  const stats=()=>session.request('/websites?'+scope+'&desk=shopMetrics');
  const userKey='og.visitor.read.'+scope;
  const oldLinks=[...nav.querySelectorAll('a')];
  const signout=nav.querySelector('button');
  const more=document.createElement('div');
  more.className='og-fly';more.hidden=true;
  const toolLink=(url,label,name,text='')=>'<a title="'+label+'" aria-label="'+label+'" href="'+esc(siteLink(url))+'">'+icon(paths[name])+(text?'<span>'+text+'</span>':'')+'</a>';
  nav.replaceChildren();
  nav.classList.add('og-utilities');
  nav.innerHTML=action('assistant','Görev Asistanı','assistant','Asistan')+
    toolLink(find('reports'),'Canlı rapor','report','<small>CANLI</small>Rapor')+
    toolLink(find('desk-connection'),'Omnigo bağlantısı','shop','<small>OMNIGO</small>'+esc(data.company))+
    toolLink(find('desk-cache'),'Önbellek yönetimi','cache','<small>ÖNBELLEK</small>Yönetimi')+
    toolLink(find('appearance'),'Genel ayarlar','settings')+
    '<a href="/" target="_blank" rel="noopener" title="Mağazayı aç" aria-label="Mağazayı aç">'+icon(paths.monitor)+'</a>'+
    action('bell','Bildirimler','bell')+action('more','Hesap ve kısayollar','more');
  const bell=nav.querySelector('[data-pop=bell]'),count=document.createElement('b');
  count.hidden=true;bell.append(count);
  const short=document.createElement('section');
  short.className='og-shortcuts';
  short.innerHTML=action('updates','Altyapı yenilikleri','','Altyapı yenilikleri')+
    '<a href="https://mail.google.com/" target="_blank" rel="noopener noreferrer">Gmail ↗</a>'+
    action('assistant','Görev Asistanı','','Görev Asistanı')+action('support','Destek Merkezi','','Destek Merkezi')+
    action('more','Hesabım','shop',esc(data.site.brand));
  side.append(short);
  bar.append(more);
  const close=()=>{more.hidden=true;more.replaceChildren();};
  const show=(title,body)=>{
    more.innerHTML='<div><strong>'+esc(title)+'</strong>'+action('hide','Kapat','','×')+'</div>'+body;
    more.hidden=false;
  };
  let metrics;
  function notices(){
    let seen={};
    try{seen=JSON.parse(localStorage.getItem(userKey)||'{}')||{};}catch{}
    const values={customers:metrics?.members?.total||0,...metrics?.pending};
    const rows=Object.entries(values).map(([id,value])=>{
      const difference=Math.max(0,value-(Number(seen[id])||0));
      const title=({customers:'Yeni üyeler',restock:'Stok bildirimleri',requests:'Fiyat talepleri',reviews:'Ürün yorumları'})[id];
      return {difference,html:jump(id==='customers'?id:'desk-'+id,title+' · '+difference)};
    });
    const total=rows.reduce((n,row)=>n+row.difference,0);
    count.textContent=total>99?'99+':String(total);count.hidden=!total;
    return {values,body:rows.map(item=>item.html).join('')};
  }
  async function refresh(){
    try{metrics=await stats();notices();}catch{metrics=null;count.hidden=true;}
  }
  void refresh();
  const tick=setInterval(()=>{if(!document.hidden)void refresh();},60000);
  window.addEventListener('web-signed-out',()=>clearInterval(tick),{once:true});
  syncHeight();
  const utilities=nav.innerHTML;
  async function open(id) {
    if(id==='hide')return close();
    if(id==='more'){
      show('Mağaza hesabı','<div class="og-all-tools">'+utilities+'</div>'+jump('desk-account','Kullanıcı bilgilerim')+jump('desk-grants','Kullanıcı yetkilerim')+jump('desk-history','Giriş ve işlem geçmişi'));
      more.querySelector('[data-pop=more]')?.remove();
      more.append(...oldLinks,signout);
    }else if(id==='assistant'){
      const missing=data.site.catalog.filter(p=>!p.imageKey||!p.description||!p.priceCents).length;
      show('Görev Asistanı','<p>Mağaza kontrolleri</p>'+jump('audit',missing+' ürünün görsel, açıklama veya fiyat alanı eksik')+jump('pending','Sonuçlanmamış siparişler')+jump('desk-restock','Stok bildirim talepleri')+jump('desk-requests','Fiyat talepleri')+jump('desk-reviews','Ürün yorumları')+jump('customers','Üyeleri yönet'));
    }else if(id==='updates'){
      show('Altyapı yenilikleri','<p>Doğrulama koduyla müşteri kaydı, hesap yönetimi, üye araması ve canlı üye istatistikleri kullanıma sunuldu.</p>'+jump('customers','Müşterileri aç')+jump('desk-history','Güncelleme geçmişi'));
    }else if(id==='support'){
      show('Destek Merkezi','<p>Giriş ve rol bilgilerinizi, bağlantı durumunu ve mağaza geçmişini kontrol edebilirsiniz.</p>'+jump('desk-account','Hesabım')+jump('desk-connection','Bağlantı kontrolü')+'<a href="https://omnigoglobal.com/" target="_blank" rel="noopener noreferrer">Omnigo Global ↗</a>');
    }else if(id==='read'){
      try{localStorage.setItem(userKey,JSON.stringify(notices().values));notices();close();}
      catch{show('Bildirimler','<p>Tarayıcı bildirim tercihini kaydedemedi.</p>');}
    }else if(id==='bell'){
      show('Bildirimler','<p>Kontrol ediliyor…</p>');
      await refresh();
      if(more.hidden||more.querySelector('strong')?.textContent!=='Bildirimler')return;
      show('Bildirimler',metrics?notices().body+action('read','Hepsini okudum','','Hepsini okudum')+jump('desk-notifications','Müşteri bildirim geçmişi'):'<p>Bildirimler alınamadı.</p>');
    }
  }
  document.addEventListener('click',event=>{
    const target=event.target.closest('[data-pop]');
    if(target){void open(target.dataset.pop);return;}
    if(!more.contains(event.target)||event.target.closest('a'))close();
  });
  document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});
  let timer,lookup,expires=0,revision=0;
  window.addEventListener('web-signed-out',()=>{revision++;clearTimeout(timer);lookup=null;list.replaceChildren();},{once:true});
  menuSearch.addEventListener('input',()=>{
    const cycle=++revision;
    clearTimeout(timer);
    const term=normalize(menuSearch.value.trim());
    if(term.length<2)return;
    timer=setTimeout(async()=>{
      try{
        const order=/^(og-)?[a-f0-9]{2,24}$/.test(term);
        if(find('customers')&&(!lookup||Date.now()>=expires)){
          expires=Date.now()+55000;
          lookup=loadCustomers(session,scope).catch(()=>[]);
        }
        const [people,results]=await Promise.all([lookup,order?session.request('/websites/orders?'+scope+'&ref='+encodeURIComponent(term)).catch(()=>null):null]);
        if(cycle!==revision||!list.isConnected||list.hidden||term!==normalize(menuSearch.value.trim()))return;
        const hits=(people||[]).filter(r=>normalize([r.name,r.email,r.phone,r.code].join(' ')).includes(term)).slice(0,4);
        if(hits.length||results?.items?.length)list.querySelector('p')?.remove();
        for(const r of hits){
          const a=document.createElement('a');a.href=siteLink(find('customers'));a.textContent='Üye · '+r.name+' · #'+r.id;
          a.onclick=()=>{try{sessionStorage.setItem('og.customer.focus.'+scope,String(r.id));}catch{}};
          list.prepend(a);
        }
        for(const r of results?.items?.slice(0,4)||[])list.insertAdjacentHTML('afterbegin',link(orders+'&order='+r.key,'Sipariş · '+r.reference));
      }catch{/* Basic menu and product results remain available. */}
    },280);
  });
}

export function liveStats(panel,session,scope) {
  const target=document.createElement('section');
  target.className='og-numbers';
  panel.querySelector('h1')?.after(target);
  const update=async()=>{
    try{
      const {members:m,sales:s}=await session.request('/websites?'+scope+'&desk=shopMetrics');
      target.innerHTML=cards([['Bugünkü brüt tutar',money(Number(s.gross||0))],['İptal ve iadeler hariç',money(Number(s.net||0))],['Ortalama sipariş',money(s.valid?Math.round(s.net/s.valid):0)],['Net sipariş',s.valid],['Yeni müşteri',m.registrations],['Giriş yapan üye',m.logins]]);
    }catch{target.textContent='Günlük özet alınamadı.';}
  };
  void update();
  const id=setInterval(()=>{if(!target.isConnected)clearInterval(id);else if(!document.hidden)void update();},30000);
}
function cards(rows){
  return rows.map(([name,value])=>'<div><small>'+esc(name)+'</small><strong>'+esc(value??'—')+'</strong></div>').join('');
}
export async function connection({box,data,scope,session,hub}) {
  const {site,company,domain,version,publishedVersion,updated}=data;
  const shop=site.shop;
  const go=(section,desk,label)=>link(hub+'&section='+section+'&desk='+desk,label);
  const edit=(area,label)=>link('/website-builder.html?'+scope+'&area='+area,label);
  box.innerHTML='<section class="og-numbers">'+cards([['Bağlantı','Yanıt alındı'],['Omnigo ID',company],['Son istek',time(Date.now())],['Ürün',site.catalog.length],['Kategori',shop.categories.length],['Marka',shop.brands.length]])+'</section><div class="og-switch"></div><div class="og-connection"></div>';
  const tabs=box.querySelector('.og-switch'),body=box.querySelector('.og-connection');
  const sections=[
    ['Ayarlar',()=>'<article><h2>Bağlantı</h2><p>'+esc(domain)+'</p><p>Mağaza no. '+esc(company)+'</p>'+edit('publication','Yayın ve alan adı')+'</article>'+
      '<article><h2>Ürün fotoğrafları</h2>'+go('1-2','productPhotos','Toplu görsel yükleme')+go('1-0','variants','Varyantlar')+go('3-3','optimize','Görsel optimizasyonu')+'</article>'+
      '<article><h2>Sipariş ve ödeme</h2>'+edit('payment','Ödeme yöntemleri')+go('3-2','cod','Kapıda ödeme onayı')+link('/website-orders.html?'+scope,'Sipariş aktarım durumu')+'</article>'],
    ['Omnigo’dan gelen ayarlar',()=>'<article><h2>'+esc(site.brand)+'</h2><p>Yayın sürümü '+esc(publishedVersion||'—')+'</p><p>Taslak '+esc(version)+'</p><p>Son güncelleme '+esc(time(updated))+'</p></article><article><h2>Mağaza özellikleri</h2>'+Object.entries(shop.features||{}).map(([key,value])=>'<p>'+esc(({search:'Arama',compare:'Karşılaştırma',favorites:'Favoriler',cart:'Sepet'})[key]||key)+' · '+(value?'Aktif':'Pasif')+'</p>').join('')+'</article>'],
    ['Kurulum tanımları',()=>'<article><h2>Mağaza kurulumu</h2>'+edit('contact','İletişim ve firma bilgileri')+go('3-4','shipping','Kargo yönetimi')+edit('appearance','Genel ayarlar')+go('3-3','hosting','Sunucu yönetimi')+'</article>'],
    ['İşlem geçmişi',()=>'<article><h2>Kayıtlar</h2>'+go('5-0','history','Yönetici işlemleri')+go('5-0','notifications','Müşteri bildirimleri')+'</article>']
  ];
  const show=index=>{
    if(body.querySelector('[data-desk-dirty]')&&!confirm('Kaydedilmemiş fotoğraf ayarları kapatılsın mı?'))return;
    tabs.querySelectorAll('button').forEach((item,i)=>item.setAttribute('aria-pressed',String(i===index)));
    body.innerHTML=sections[index][1]();
    if(index===0){
      const [details,photos]=body.querySelectorAll('article');
      const status=document.createElement('p');
      const sync=data.mainWarehouse||data.sharedCatalog;
      status.textContent=sync?.checkedAt?'Stok kontrolü · '+time(sync.checkedAt)+(sync.current?'':' · Güncelleme bekliyor'):'Stok kontrol bilgisi yok';
      details.append(status);
      const holder=document.createElement('div');
      photos.querySelector('h2').after(holder);
      void photoPanel(holder,session,scope);
    }
    if(index===3){
      const log=document.createElement('article');log.className='og-activity';
      log.innerHTML='<h2>Üyelik ve ayar işlemleri</h2>';body.append(log);
      session.request('/websites?'+scope+'&desk=memberLog').then(({items})=>{
        if(!items?.length)log.insertAdjacentHTML('beforeend','<p>Henüz kayıt yok.</p>');
        for(const item of items||[])log.insertAdjacentHTML('beforeend','<p>'+esc(time(item.created))+' · '+esc(item.action)+'</p>');
      }).catch(()=>{log.textContent='İşlem geçmişi alınamadı.';});
    }
  };
  sections.forEach(([title],i)=>{const button=document.createElement('button');button.type='button';button.textContent=title;button.onclick=()=>show(i);tabs.append(button);});show(0);
}

async function photoPanel(holder,session,scope){
  window.addEventListener('beforeunload',event=>{
    if(holder.isConnected&&holder.querySelector('[data-desk-dirty]')){event.preventDefault();event.returnValue='';}
  });
  const endpoint='/websites?'+scope+'&desk=mediaRules';
  const options=[['childToParent','Varyant fotoğrafları ana üründe görünsün'],['parentToChild','Ana ürünün ek fotoğrafları varyantlarda görünsün'],['parentCover','Ana ürün kapağı varyant galerisine eklensin']];
  try{
    let {version,rows}=await session.request(endpoint);
    const state=Object.fromEntries(rows.map(r=>[r.photoKey,r.value]));
    holder.innerHTML='<form class="og-media-options">'+options.map(([id,label])=>'<label>'+label+'<input role="switch" type="checkbox" name="'+id+'" '+(state[id]==='on'?'checked':'')+'></label>').join('')+
      '<label>Fotoğraf kalitesi<select name="resolution"><option value="standard">Dengeli</option><option value="original">Yüksek</option></select></label><small>Yalnızca tanımlı varyantlar arasında fotoğraf paylaşılır. Ürün kapakları korunur.</small><button type="submit" disabled>Kaydet</button><div role="status"></div></form>';
    const form=holder.querySelector('form'),save=form.querySelector('button'),status=form.querySelector('[role=status]');
    form.elements.namedItem('resolution').value=state.resolution||'standard';
    form.onchange=()=>{save.disabled=false;form.dataset.deskDirty='';status.textContent='Kaydedilmemiş ayarlar';};
    form.onsubmit=async event=>{
      event.preventDefault();
      if(save.disabled)return;
      save.disabled=true;
      const changes=options.map(([photoKey])=>({photoKey,value:form.elements.namedItem(photoKey).checked?'on':'off'}));
      changes.push({photoKey:'resolution',value:form.elements.namedItem('resolution').value});
      for(const field of form.querySelectorAll('input,select'))field.disabled=true;
      try{
        const saved=await session.request(endpoint,'PATCH',{version,rows:changes});
        version=saved.version;
        form.removeAttribute('data-desk-dirty');status.textContent='Mağaza fotoğraf ayarları güncellendi.';
      }catch(error){save.disabled=false;status.textContent=error.message;}
      finally{for(const field of form.querySelectorAll('input,select'))field.disabled=false;}
    };
  }catch{holder.textContent='Fotoğraf ayarları alınamadı.';}
}
