import {api} from './api.js';

const endpoint='/commerce/parasut/connection-check?company=4';
const states={document_pending:'Belge bekleniyor',document_review:'Belge kontrolü',stock_waiting:'Depo bekleniyor',syncing:'Stok eşitleme',issued:'Resmî belge',offered:'Onay bekliyor',approved:'İç onay verildi',review:'İnceleme',cancelled:'İptal / iade',queued:'Sırada',sending:'Aktarılıyor',manual:'Yerel taslak'};
const docs={e_archive:'e-Arşiv',e_invoice:'e-Fatura'};
const money=n=>(n/100).toLocaleString('tr-TR',{style:'currency',currency:'TRY'});
const date=t=>new Date(t*1000).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'});
const today=()=>new Date(Date.now()+10800000).toISOString().slice(0,10);
const el=(tag,text='',cls='')=>{const n=document.createElement(tag);n.className=cls;n.textContent=text;return n;};
const group=(cls,...children)=>{const n=el('div','',cls);n.append(...children);return n;};
function button(label,fn,accent=false){
 const b=el('button',label,'fa-btn'+(accent?' fa-gold':''));b.type='button';b.onclick=fn;return b;
}
function select(label,values,current){
 const s=el('select');s.setAttribute('aria-label',label);
 for(const [k,v] of Object.entries(values))s.add(new Option(v,k,false,k===current));
 if(!current&&Object.hasOwn(values,''))s.value='';
 return s;
}
function field(title,control,cls=''){
 const l=el('label',title,cls);l.append(control);return l;
}
function input(value='',type='text',max=200){
 const n=el('input');n.type=type;n.value=value??'';n.maxLength=max;n.autocomplete='off';return n;
}
function formCard(title,...children){
 const box=el('section','','fa-card');box.append(el('h2',title),...children);return box;
}
function fiscalPanels(job,send,changed){
 const {order:o,fiscal:f,approval,state}=job;
 if(!approval||!['approved','document_pending','document_review','stock_waiting','syncing','issued'].includes(state))return [];
 const buyer=job.correction??o.buyer,kind=docs[approval.type],options=f?.options??{};
 const labels={tax:'VKN / TCKN',city:'İl',district:'İlçe',scenario:'Fatura senaryosu',shipping:'Teslim şekli',carrier:'Kargo firması',
  carrierTax:'Kargo VKN',shipDate:'Gönderim tarihi',url:'Satış sitesi',payment:'Ödeme yöntemi',platform:'Ödeme kanalı',paidOn:'Ödeme tarihi',online:'Satış türü'};
 const choices={shipping:{'':'Seçin',cargo:'Kargo',pickup:'Elden teslim'},scenario:{basic:'Temel',commercial:'Ticari'},
  payment:{'':'Seçin','KREDIKARTI/BANKAKARTI':'Kredi kartı / banka kartı','EFT/HAVALE':'EFT / havale','KAPIDAODEME':'Kapıda ödeme',ODEMEARACISI:'Ödeme aracısı'},
  online:{yes:'İnternet satışı',no:'Mağaza satışı'}};
 const pair=(title,v)=>group('',el('small',title),el('strong',v));
 const reopen=button('Belge türünü değiştir',()=>void send('reopen',{}));
 if(state==='approved'&&!f){
  const values={tax:input(buyer.tax,'text',11),city:input(buyer.city,'text',80),district:input(buyer.district,'text',80),
   scenario:select(labels.scenario,choices.scenario,'basic'),shipping:select(labels.shipping,choices.shipping,''),
   carrier:input('', 'text',140),carrierTax:input('','text',10),shipDate:input('','date'),online:select(labels.online,choices.online,'yes'),
   url:input('','url'),payment:select(labels.payment,choices.payment,''),platform:input('', 'text',100),paidOn:input('','date')};
  values.tax.readOnly=!!buyer.tax;
  values.tax.inputMode=values.carrierTax.inputMode='numeric';
  values.paidOn.max=today();values.shipDate.min=o.date;
  const grid=group('fa-grid',...Object.entries(values).map(([k,n])=>field(labels[k],n)));
  const toggle=()=>{
   values.scenario.parentElement.hidden=approval.type!=='e_invoice';
   values.online.parentElement.hidden=o.source!=='omnigo';
   for(const k of ['carrier','carrierTax','shipDate'])values[k].parentElement.hidden=values.shipping.value!=='cargo';
   for(const k of ['url','payment','platform','paidOn'])values[k].parentElement.hidden=values.online.value==='no';
   for(const n of Object.values(values))n.required=!n.parentElement.hidden;
  };
  values.shipping.onchange=values.online.onchange=toggle;toggle();grid.oninput=changed;
  const prepare=button('Alıcıyı ve stoğu doğrula',()=>{
   if(Object.values(values).some(n=>!n.parentElement.hidden&&!n.reportValidity()))return;
   const options=Object.fromEntries(Object.entries(values).map(([k,n])=>[k,n.value.trim()]));
   options.online=options.online==='yes';
   void send('prepare',{options});
  },true);
  return [formCard(kind+' · Belge hazırlığı',el('small','Paraşüt’te alıcının e-belge kaydı, satış teklifi ve ana depo kontrol edilir. Bu adım fatura kesmez.'),
   grid,group('fa-actions',prepare,reopen))];
 }
 if(state==='approved'){
  const grid=group('fa-grid',pair('Fatura tarihi',f.date),pair('Toplam',money(o.total)),pair('Alıcı',buyer.name));
  if(f.to)grid.append(pair('e-Fatura posta kutusu',f.to));
  for(const [k,v] of Object.entries(options)){
   if(!v||!labels[k]||k==='online'||k==='scenario'&&approval.type!=='e_invoice'||options.shipping!=='cargo'&&['carrier','carrierTax','shipDate'].includes(k)||
      !options.online&&['url','payment','platform','paidOn'].includes(k))continue;
   grid.append(pair(labels[k],choices[k]?.[v]??v));
  }
  for(const [id,n] of Object.entries(f.levels)){
   const line=o.lines.find(l=>String(l.id)===id);
   grid.append(pair((line?.sku??id)+' · Ana depo',n+' → '+(n-job.hold[id])+' adet'));
  }
  const reference=input('','text',100);
  const issue=button('Resmî '+kind+' kes',()=>{
   if(reference.value!==o.reference||Date.now()>=f.expires*1000){issue.disabled=true;return;}
   if(window.confirm(buyer.name+' · '+o.reference+' · '+money(o.total)+'\nFiesta adına gerçek '+kind+' kesilecek ve ana depoda stok hareketi oluşacak. Kesimi onaylıyor musunuz?'))
    void send('issue',{reference:reference.value,irreversible:true});
  },true);
  issue.disabled=true;
  reference.oninput=()=>{issue.disabled=reference.value!==o.reference||Date.now()>=f.expires*1000;};
  return [formCard('Son kontrol · '+kind,grid,
   el('p','Bu işlem gerçek belge oluşturur. Onay '+date(f.expires)+' tarihine kadar geçerlidir.','fa-callout'),
   field('Kesim için sipariş numarasını yazın · '+o.reference,reference),
   group('fa-actions',issue,button('Kontrolü yenile',()=>void send('prepare',{options})),reopen))];
 }
 const card=formCard(kind+' · Belge takibi',group('fa-grid',pair('Paraşüt fatura kaydı',f.invoice??'Bekleniyor'),
  pair('Resmî numara',f.number??'Henüz doğrulanmadı'),pair('Kesim isteği',date(job.issueAttempt))));
 if(['document_pending','document_review','stock_waiting'].includes(state))
  card.append(button('Belge ve depo durumunu sorgula',()=>void send('refresh',{})));
 if(!job.sync)return [card];
 const info={ready:'Gönderim kapalı',missing:'İlan yok',ambiguous:'Birden fazla ilan',stale:'Veri eski',busy:'Önceki işlem açık',
  barcode:'Barkod farklı',identity:'Kimlik doğrulanamadı',inactive:'İlan kapalı',equal:'Adet eşit',verified:'Doğrulandı',sending:'Gönderiliyor',
  accepted:'Sonuç bekleniyor',blocked:'Durduruldu',uncertain:'Kontrol gerekiyor'};
 const table=formCard('Pazaryeri stokları',el('small','Ana depoda kalan adetten diğer açık rezervasyonlar ayrılır. Faturalanan adet ikinci kez düşülmez.'));
 for(const target of job.sync.targets)table.append(group('fa-grid',pair('Kanal / stok kodu',target.provider+' · '+target.sku),
  pair('İlan → hedef',(target.from??'—')+' → '+target.quantity),pair('Durum',target.state==='ready'&&job.sync.enabled?'Sırada':info[target.state]??'Kontrol gerekiyor')));
 return [card,table];
}


function buyerEditor(b={}){
 const kind=select('Müşteri tipi',{person:'Bireysel',company:'Kurumsal'},b.kind);
 const fields={kind,name:input(b.name),email:input(b.email,'email',160),tax:input(b.tax,'text',11),office:input(b.office,'text',100),
  city:input(b.city,'text',80),district:input(b.district,'text',80),address:input(b.address,'text',600)};
 const labels={kind:'Müşteri tipi',name:'Ad soyad veya unvan',email:'E-posta',tax:'Vergi numarası',office:'Vergi dairesi',city:'İl',district:'İlçe',address:'Fatura adresi'};
 const wrap=group('fa-grid',...Object.entries(fields).map(([k,n])=>field(labels[k],n,k==='address'?'fa-wide':'')));
 const toggle=()=>{for(const key of ['office','tax'])fields[key].parentElement.hidden=kind.value!=='company';};
 kind.onchange=toggle;toggle();
 return {view:formCard('Müşteri bilgileri',wrap),read:()=>Object.fromEntries(Object.entries(fields).map(([k,n])=>[k,n.value.trim()]))};
}
function totals(net,total){
 return group('fa-totals',group('',el('span','Ara toplam'),el('strong',money(net))),group('',el('span','KDV'),el('strong',money(total-net))),
  group('',el('span','Genel toplam'),el('strong',money(total))));
}
function summary(job){
 const o=job.order,b=job.correction??o.buyer;
 const cells=(...entries)=>group('fa-grid',...entries.map(([title,value])=>group('',el('small',title),el('strong',value||'—'))));
 const header=formCard('Belge bilgileri',cells(['Sipariş / taslak',o.reference],['Tarih',o.date],['Paraşüt teklifi',job.offer?'#'+job.offer:'—'],
  ['Belge türü',docs[job.approval?.type??o.type]],['Vade',o.due],['Rezerve adet',Object.values(job.hold??{}).reduce((a,q)=>a+q,0).toString()]));
 if(o.note)header.append(el('p',o.note));
 if(job.reason)header.append(el('p',job.reason,'fa-callout'));
 if(job.approval)header.append(el('p','Omnigo iç onayı · '+date(job.approval.at)+' · Yönetici #'+job.approval.by,'fa-callout'));
 const buyer=formCard('Fatura alıcısı',cells(['Ad soyad / unvan',b.name],['E-posta',b.email],['Vergi numarası / dairesi',[b.tax,b.office].filter(Boolean).join(' · ')],
  ['Fatura adresi',b.address],['İlçe / il',[b.district,b.city].filter(Boolean).join(' / ')],['Müşteri tipi',b.kind==='company'?'Kurumsal':b.kind==='person'?'Bireysel':'—']));
 const lines=formCard('Ürün ve hizmetler');
 let net=0,sum=0;
 for(const i of o.lines){
  net+=i.net??Math.round(i.gross*100/(100+i.vat));sum+=i.gross;
  lines.append(group('fa-line',group('',el('strong',i.title),el('small',i.sku+' · '+i.quantity+' adet')),
   el('span',(i.price?money(i.price):String(i.unit).replace('.',',')+' TL')+' / adet'+(i.discount?' · %'+i.discount+' indirim':'')),
   el('span','KDV %'+i.vat),el('strong',money(i.gross))));
 }
 if(o.lines.length&&o.total===sum)lines.append(totals(net,o.total));
 else lines.append(el('p','Sipariş toplamı '+money(o.total)+' · Kalemler doğrulanamadı.'));
 return [header,buyer,lines];
}

export function orderCenter(root,openHistory,{scroller,openSettings}={}){
 let generation=0,active=false,filter='',page=0,dirty=false,pending=false;
 let view='list',editingKey=null,listTop=0;
 const scrollTo=top=>{
  if(scroller)scroller.scrollTop=top;
  else root.scrollIntoView({block:'start',behavior:'instant'});
 };
 const area=el('div','','fa-stack'),message=el('p','','fa-error');
 message.setAttribute('role','alert');
 const beforeUnload=event=>{if(dirty){event.preventDefault();event.returnValue='';}};
 const clear=()=>{dirty=false;area.replaceChildren();message.textContent='';};
 function guard(){return !dirty||window.confirm('Kaydetmediğiniz taslaktan çıkılsın mı?');}
 async function request(step,data,done){
  if(!active||pending)return;
  const token=generation;
  message.textContent='';pending=step;root.setAttribute('aria-busy','true');
  const disabled=[...root.querySelectorAll('button:not(:disabled,[data-fiesta-history])')];
  disabled.forEach(b=>b.disabled=true);
  try{
   const result=await api(endpoint,'POST',{action:'orderQueue',mode:'live',step,...data});
   if(active&&generation===token){
    if(scroller&&view==='list'&&step!=='list')listTop=scroller.scrollTop;
    clear();done(result);
   }
  }catch(error){
   if(active&&generation===token){message.textContent=error.message;
    if(step==='list'&&view==='list'){area.replaceChildren(button('Yeniden dene',list));}
    message.scrollIntoView({block:'nearest'});}
  }finally{if(generation===token){pending=false;root.removeAttribute('aria-busy');disabled.forEach(b=>b.disabled=false);}}
 }
 function list(){if(guard())void request('list',{filter,page},renderList);}
 function inspect(key){void request('detail',{key},renderJob);}
 function renderList(data,loading=false){
  const returning=view!=='list';
  view='list';editingKey=null;
  page=data.page;
  const counts=data.counts;
  const metrics=group('fa-metrics');
  for(const [k,title] of [['offered','Onay bekliyor'],['review','İnceleme'],['approved','İç onay verildi'],['manual','Yerel taslak']]){
   const b=button('',()=>{filter=filter===k?'':k;page=0;list();});
   b.setAttribute('aria-pressed',String(filter===k));b.append(el('span',title),el('strong',loading?'–':String(counts[k]??0)));metrics.append(b);
  }
  const dropdown=select('Durum filtresi',{'':'Tüm kayıtlar',...states},filter);
  dropdown.onchange=()=>{filter=dropdown.value;page=0;list();};
  const box=group('fa-card',group('fa-toolbar',el('h2','Siparişler ve taslaklar'),group('fa-actions',dropdown,button('Yenile',list))));
  if(loading){
   dropdown.disabled=true;
   const progress=el('small','Siparişler yükleniyor…');
   progress.setAttribute('role','status');
   box.append(progress,group('fa-empty'));
   area.append(metrics,box);
   return;
  }
  const check=data.checked&&Date.now()/1000-data.checked<480?'Son kontrol '+date(data.checked):'Otomatik kontrol bekleniyor';
  box.append(el('small',check+' · Başlangıç '+date(data.since)+' · '+data.total+' kayıt'));
  if(!data.fresh)box.append(el('p','Ana depo verisi güncel değil. Aktarım durduruldu.','fa-callout'));
  if(!data.items.length){
   box.append(group('fa-empty',el('strong',filter?'Bu durumda kayıt yok':'Henüz yeni sipariş yok'),
    el('span',filter?'Diğer kayıtları görmek için tüm durumları seçin.':'Yeni siparişler burada görünür. Doğrulananlar Fiesta’nın Paraşüt hesabına satış teklifi olarak aktarılır.')));
  }else{
   for(const item of data.items){
    box.append(group('fa-record',group('',el('strong',item.reference),el('small',data.channels[item.source]??item.source)),
     group('',el('span',date(item.at)),el('small',item.offer?'Teklif #'+item.offer:'—')),el('strong',money(item.total)),
     el('span',states[item.state],'fa-chip '+item.state),button('İncele',()=>inspect(item.key))));
   }
   if(data.total>20){
    const prev=button('Önceki',()=>{page--;list();}),next=button('Sonraki',()=>{page++;list();});
    prev.disabled=!page;next.disabled=(page+1)*20>=data.total;
    box.append(group('fa-actions',prev,el('span',String(page+1)+' / '+Math.ceil(data.total/20)),next));
   }
  }
  area.append(metrics,box);
  if(returning)scrollTo(listTop);
 }
 function renderJob({job}){
  view='detail';editingKey=null;
  const {key,version,state}=job;
  const top=group('fa-toolbar',button('← Listeye dön',list),el('strong',states[state],'fa-chip '+state));
  area.append(top,...summary(job));
  const send=(step,data)=>request(step,{key,version,confirm:true,...data},renderJob);
  area.append(...fiscalPanels(job,send,()=>{dirty=true;}));
  if(state==='offered'){
   const type=select('Belge türü',docs,'e_archive');
   const confirm=button('İç onay ver',()=>{
    if(window.confirm(job.order.reference+' · '+money(job.order.total)+' · '+docs[type.value]+'\nBu iç onay yalnız Omnigo’ya kaydedilir. Fatura kesilmez. Onaylıyor musunuz?'))void send('approve',{type:type.value});
   },true);
   area.append(formCard('Fatura ön kontrolü',group('fa-actions',type,confirm),el('small','Belge türü tercihtir. Onay sırasında Paraşüt teklifi yeniden doğrulanır.')));
  }else if(state==='review'&&!job.attempted&&!job.order.problem&&Object.keys(job.hold).length){
   const editor=buyerEditor(job.correction??job.order.buyer);
   editor.view.oninput=()=>dirty=true;
   editor.view.append(button('Bilgileri tamamla ve sıraya al',()=>{
    if(window.confirm('Doğrulanmış siparişin bu alıcı bilgileriyle Fiesta Paraşüt hesabına satış teklifi olarak aktarılmasını onaylıyor musunuz?'))void send('billing',{buyer:editor.read()});
   },true));area.append(editor.view);
  }else if(state==='review'&&job.blocked&&!job.offer){
   area.append(button('Aynı teklifi yeniden kontrol et',()=>{if(window.confirm('Mevcut anahtarla teklif aktarımı yeniden denensin mi?'))void send('retry',{});}));
  }else if(state==='manual')area.append(button('Taslağı düzenle',()=>edit(job),true));
  scrollTo(0);
 }
 function edit(job=null){
  if(!guard())return;
  void request('catalog',{},({items})=>{
   view='editor';editingKey=job?.key??null;
   const o=job?.order??{};
   const buyer=buyerEditor(o.buyer),type=select('Belge türü',docs,o.type??'e_archive');
   const issued=input(o.date??today(),'date'),due=input(o.due??today(),'date'),note=input(o.note,'text',500);
   const head=formCard('Fatura taslağı',group('fa-grid',field('Belge türü',type),field('Düzenleme tarihi',issued),field('Vade tarihi',due),field('Belge notu',note,'fa-wide')));
   const rows=group('fa-stack'),total=group(''),data=new Map(),catalog=new Map(items.map(i=>[i.id,i]));
   const opts={'':'Ürün seçin'};
   for(const i of items)opts[i.id]=(i.sku||'Kodsuz')+' · '+i.title+' · #'+i.id;
   function calculate(){
    let net=0,gross=0;
    for(const read of data.values()){
     const i=read(),n=Math.round(i.quantity*i.price*(100-i.discount)/100);
     net+=n;gross+=n+Math.round(n*(catalog.get(i.id)?.vat??0)/100);
    }
    total.replaceChildren(totals(net,gross));
   }
   function add(line={}){
    const product=select('Ürün',opts,line.id??''),qty=input(line.quantity??1,'number'),discount=input(line.discount??0,'number'),price=input(line.price?(line.price/100).toFixed(2).replace('.',','):'');
    qty.min='1';qty.max='10000';discount.min='0';discount.max='99';price.inputMode='decimal';
    const vat=el('small','KDV %'+(catalog.get(product.value)?.vat??'—'));
    const row=group('fa-editor',field('Ana depo ürünü',product),field('Adet',qty),field('Birim fiyat (KDV hariç)',price),field('İndirim %',discount),vat);
    row.append(button('Kaldır',()=>{data.delete(row);row.remove();dirty=true;calculate();}));
    product.onchange=()=>{
     const item=catalog.get(product.value);vat.textContent='KDV %'+(item?.vat??'—');
     price.value=item?.price?(item.price/100).toFixed(2).replace('.',','):'';
     calculate();
    };
    data.set(row,()=>({id:product.value,quantity:Number(qty.value),price:/^\d{1,7}(?:[,.]\d{1,2})?$/.test(price.value)?Math.round(Number(price.value.replace(',','.'))*100):0,discount:Number(discount.value)}));
    rows.append(row);row.oninput=calculate;calculate();
   }
   for(const i of o.lines??[{}])add(i);
   const save=button('Omnigo’ya taslak kaydet',()=>{
    void request('draft',{...(job?{key:job.key,version:job.version}:{}),type:type.value,date:issued.value,due:due.value,
     note:note.value,buyer:buyer.read(),lines:[...data.values()].map(read=>read())},renderJob);
   },true);
   const lines=formCard('Ürün ve hizmetler',el('small','Karttan gelen birim fiyatı KDV hariç tutar olarak kontrol edin. Ürün kartı değişmez.'),rows,button('+ Satır ekle',()=>{if(data.size<40){dirty=true;add();}}),total);
   const wrap=group('fa-stack',group('fa-toolbar',button('← Listeye dön',list),el('strong','Yalnız Omnigo’da saklanır','fa-chip')),head,buyer.view,lines,
    group('fa-toolbar',el('span','Manuel taslaklar Paraşüt’e gönderilmez ve stok ayırmaz.'),save));
   wrap.oninput=()=>dirty=true;area.append(wrap);scrollTo(0);
  });
 }
 function activate(visible){
  if(visible===active)return;
  generation++;active=visible;pending=false;root.hidden=!visible;clear();root.replaceChildren();
  window.removeEventListener('beforeunload',beforeUnload);
  view='list';editingKey=null;listTop=0;root.removeAttribute('aria-busy');
  if(!visible)return;
  window.addEventListener('beforeunload',beforeUnload);
  const link=button('Bağlantı ayarları',openSettings);
  link.dataset.invoiceSettings='';
  const heading=scroller?[]:[group('',el('small','FİESTA ANKASTRE   /   FİNANS'),el('h1','Paraşüt · Faturalar'))];
  const history=button('Geçmiş',async()=>{
   if(!active||history.hasAttribute('aria-busy'))return;
   const token=generation;
   history.setAttribute('aria-busy','true');
   try{await openHistory();}
   catch{if(active&&generation===token)message.textContent='Paraşüt geçmişi açılamadı.';}
   finally{history.removeAttribute('aria-busy');}
  });
  history.dataset.fiestaHistory='';
  history.setAttribute('aria-haspopup','dialog');
  history.setAttribute('aria-controls','dialog');
  root.append(group('fa-toolbar',...heading,group('fa-actions',link,history,button('+ Yeni taslak',()=>edit(),true))),
   el('p','Yeni doğrulanmış siparişler satış teklifi olarak aktarılır. Resmî kesim için ayrıca yönetici onayı gerekir. Pazaryerlerine stok gönderimi kapalı.','fa-callout'),message,area);
  renderList({page,counts:{}},true);
  list();
 }
 const canLeave=()=>!['draft','billing','retry','approve','prepare','issue','refresh','reopen'].includes(pending)&&guard();
 function back(){
  if(view==='list')return false;
  if(!pending){
   if(editingKey){if(guard())inspect(editingKey);}
   else list();
  }
  return true;
 }
 return {activate,canLeave,back};
}
