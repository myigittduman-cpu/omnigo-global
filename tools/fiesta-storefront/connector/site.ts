const esc=(t:unknown)=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
function baseHeaders():Headers{
  return new Headers({
    'Content-Type':'text/html; charset=utf-8','Cache-Control':'private, no-store, max-age=0','Pragma':'no-cache','Referrer-Policy':'no-referrer',
    'X-Robots-Tag':'noindex, nofollow, noarchive','X-Frame-Options':'DENY','X-Content-Type-Options':'nosniff',
    'Content-Security-Policy':"default-src 'none'; base-uri 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self'; frame-ancestors 'none'; form-action 'self' https://id.parasut.com https://uygulama.parasut.com https://*.parasut.com",
    'Permissions-Policy':'camera=(), geolocation=(), microphone=()'
  });
}
const sendTo=(h:Headers,url:string)=>{h.set('Location',url);return new Response(null,{status:303,headers:h})};
const dateStamp=(when:number)=>new Intl.DateTimeFormat('tr-TR',{day:'numeric',month:'long',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Istanbul'}).format(when*1000);
const action=(path:string,title:string,kind='')=>`<form method="post" action="${home}/${path}"><button class="${kind}">${esc(title)}</button></form>`;
function checksTable(list:Check[]):string{
  return list.map(c=>`<div class="row"><div><strong>${esc(c.label)}</strong><small>${esc(c.note)}</small></div><b class="${c.ok?'ok':'warn'}">${c.ok?'Doğrulandı':'Kontrol gerekli'}</b></div>`).join('');
}
const style=`*{box-sizing:border-box}body{margin:0;background:#eff2f5;color:#102743;font:15px/1.55 Inter,system-ui,sans-serif}
header{background:#0a1a2f;border-bottom:3px solid #c19d5c}header div,main{width:min(92%,864px);margin:auto}
header div{padding:21px 0;display:flex;justify-content:space-between;align-items:center;gap:14px}header img{width:min(195px,42vw);height:auto}
header span{color:#ebd3a5;font-size:12px;letter-spacing:.1em;text-transform:uppercase;text-align:right}
main{padding:30px 0 60px}section{background:white;border:1px solid #dce2eb;border-radius:17px;padding:clamp(19px,4vw,34px);margin-bottom:18px;box-shadow:0 8px 20px #0b254307}
p,small{color:#495e70}small{display:block;font-size:13px}h1,h2,p{margin:0 0 12px}h1{font-size:clamp(23px,4vw,31px);font-weight:680;line-height:1.2;letter-spacing:-.04em}h2{font-size:20px}
.tag{color:#835b20;letter-spacing:.12em;font-weight:650;font-size:11px;text-transform:uppercase;margin:0 0 13px}
.row,.actions{display:flex;justify-content:space-between;align-items:center;gap:15px;flex-wrap:wrap}.row{padding:15px 0;border-top:1px solid #edf0f5}.row div{flex:1;min-width:min(100%,220px)}
.actions{margin-top:16px;justify-content:flex-start}b{padding:4px 10px;border-radius:7px;font-size:12px}.ok{background:#e5f6ef;color:#076441}.warn{background:#fff1d8;color:#804e00}
button{font:inherit;font-size:14px;font-weight:630;border:1px solid #132d4b;padding:12px 18px;color:#ffe1a2;background:#102743;border-radius:9px;cursor:pointer}
button.alt{background:white;color:#102743;border-color:#ced6df}button:hover{border-color:#bc8e38;box-shadow:0 3px 7px #081a3214}button:focus-visible,input:focus-visible{outline:3px solid #cd9e52;outline-offset:3px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:15px 0}input{font:inherit;font-size:16px;display:block;padding:11px;border-radius:7px;border:1px solid #b9c9d9;width:100%;margin-top:6px;min-width:0}label{min-width:0;font-weight:580;font-size:13px}
aside{background:#fff7e7;border-left:4px solid #bc8e38;margin-bottom:18px;padding:14px 17px;border-radius:7px;overflow-wrap:anywhere}a{color:#164980}
@media(max-width:570px){.grid{grid-template-columns:1fr}body{font-size:14px}main{padding:19px 0}.actions form,.actions button,form>button{width:100%}header span{font-size:10px}.row{gap:8px}}`;
function page(headers:Headers,profile:Profile|null,notice='',demo=false,ready=true,status=200):Response{
  headers.set('Referrer-Policy','same-origin');
  const signed=profile!==null;
  const steps=demo?simulation():[];
  const content=`<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/fonts.css"><title>Fiesta Ankastre · Paraşüt fatura kontrolü</title><style>${style}</style></head>
<body><header><div><img src="/fiesta-logo.webp" alt="Fiesta Ankastre"><span>Paraşüt &nbsp; / &nbsp; Faturalar</span></div></header>
<main>${notice?'<aside role="status">'+esc(notice)+'</aside>':''}
<section><div class="tag">Fiesta Ankastre · Sipariş ve teklif</div><h1>${signed?'Paraşüt bağlantısı':'Fatura kontrolü'}</h1>
${profile?`<p>${profile.grant.offline?'Çevrimdışı erişim ve yenileme doğrulandı.':'Süreli erişim etkin. Çevrimdışı yetki doğrulanamadı.'} Son kontrol · ${esc(dateStamp(profile.checked))} (Türkiye saati)</p>${checksTable(profile.checks)}
<div class="actions">${action('kontrol','Erişimi yeniden kontrol et')}${action('kapat','Bu tarayıcıdan çık','alt')}</div>`:`<p>Fiesta hesabınızla satış faturalarına, depolara ve ürünlere erişimi kontrol edin. Yeni doğrulanmış siparişlerden müşteri kartı ve satış teklifi oluşturulabilir. Resmî e-Fatura veya e-Arşiv yalnız yetkili yöneticinin siparişe özel ikinci onayıyla düzenlenir. Stok gönderimi kapalıdır.</p>
${ready?action('baglan','Paraşüt ile bağlan'):'<b class="warn">Üretim ayarları bekleniyor</b>'}`}</section>
${signed?`<section><h2>Satış faturasını doğrula</h2><p>Mevcut bir belgeyi ödenmiş ve onaylanmış sipariş bilgileriyle karşılaştırın. Bu kontrol siparişi değiştirmez.</p>
<form method="post" action="${home}/eslestir" autocomplete="off"><div class="grid">
<label>Paraşüt kayıt ID’si<input required name="id" inputmode="numeric" maxlength="24" pattern="[1-9][0-9]{0,23}"></label>
<label>Sipariş numarası<input name="order" required maxlength="27" placeholder="OG-…" pattern="OG-[A-Fa-f0-9]{24}"></label>
<label>Sipariş tarihi<input name="issued" type="date" max="${todayTR()}" required></label>
<label>Sipariş toplamı (TL)<input name="amount" required maxlength="12" inputmode="decimal" placeholder="0,00"></label></div>
<button>Faturayı karşılaştır</button></form></section>`:''}
<section><div class="tag">Deneme · Örnek veriler</div><h2>Fatura provası</h2>
<p>Örnek sipariş ile KDV, belge ve iade kontrollerini deneyin. Bu prova Paraşüt’e veri göndermez, fatura kesmez ve stokları etkilemez.</p>
${checksTable(steps)}<div class="actions">${action('prova',demo?'Provayı tekrarla':'Provayı çalıştır','alt')}</div></section>
<small>Fiesta Ankastre · Yalnızca şirket yetkilileri içindir. Paylaşılan cihazda işiniz bittiğinde çıkış yapın.</small></main></body></html>`;
  return new Response(content,{status,headers});
}
function loadProfile(value:Fields|null):Profile|null{
  if(!value||!isObj(value.grant)||!Array.isArray(value.checks)||typeof value.checked!=='number'||typeof value.grant.valid!=='number'||value.grant.valid<=seconds())return null;
  return value as Profile;
}
function problemCode(e:unknown):number{return e instanceof Upstream?[400,401,403,404,429,502,503].includes(e.status)?e.status:502:500;}
async function service(request:Request,env:Env):Promise<Response>{
  const u=new URL(request.url),p=u.pathname.replace(/\/$/,'');
  const returning=p===callback||p===callback.slice(0,-5);
  const h=baseHeaders(),fail=(status:number)=>new Response(null,{status,headers:h});
  if(u.origin!==domain)return fail(404);
  const c=configuration(env);
  if(!c||!env.FIESTA_DB)return returning?sendTo(h,home):page(h,null,'Fiesta bağlantı ayarları hazır değil.',false,false,503);
  try{
    const k=await key(c),db=env.FIESTA_DB;
    if(p===home+'/kopru')return await bridge(request,db,c,k);
    if(returning){
      if(request.method!=='GET')return fail(405);
      const state=await openSession(request,k,authCookie);
      const query=u.searchParams;
      if(!state||typeof state.expires!=='number'||state.expires<seconds()||typeof state.verifier!=='string'||
        query.getAll('state').length!==1||query.get('state')!==state.state)return sendTo(h,home+'?durum=oturum');
      clearSession(h,authCookie);
      if(query.has('error'))return sendTo(h,home+'?durum=iptal');
      const code=query.get('code');
      if(!code||query.getAll('code').length!==1||!/^[!-~]{1,4096}$/.test(code))return sendTo(h,home+'?durum=oturum');
      let stage='auth';
      try{
        const grant=await exchange(c,{code,verifier:state.verifier});
        const profile:Profile={grant,checked:0,checks:[]};
        stage='read';await probe(c,profile);
        stage='store';await register(db,profile,h,k);
        return sendTo(h,home+'?durum=bagli');
      }catch(e){
        const detail=e instanceof Upstream?e.reason+'-'+e.status:'internal';
        return sendTo(h,home+'?durum='+problemCode(e)+'&adim='+stage+'-'+detail);
      }
    }
    const sid=await browserId(request),profile=await getBrowser(db,k,sid);
    if(request.method==='GET'&&p===home){
      const result=u.searchParams.get('durum')||'';
      const note=result==='oturum'?'Bağlantıyı bu tarayıcıda yeniden başlatın.':result==='iptal'?'Paraşüt yetkilendirmesi tamamlanmadı.':
        result==='bagli'?(profile?'Fiesta hesabına erişim doğrulandı.':'Oturum görünmüyor. Sayfayı yenileyin.'):
        /^\d{3}$/.test(result)?explanation(Number(result)):'';
      const step=u.searchParams.get('adim')||'';
      const label=step.startsWith('auth-')?'Oturum onayı':step.startsWith('store-')?'Yetki kaydı':step.startsWith('read-warehouses-')?'Depolar':step.startsWith('read-products-')?'Ürünler':step.startsWith('read-sales_invoices-')?'Satış faturaları':'';
      return page(h,profile,label&&/^\d{3}$/.test(result)?label+' · '+note:note);
    }
    if(request.method!=='POST')return fail(405);
    if(request.headers.get('Origin')!==domain||request.headers.get('Sec-Fetch-Site')&&request.headers.get('Sec-Fetch-Site')!=='same-origin')return fail(403);
    if(p===home+'/kapat'){if(sid&&profile){await withGrant(db,k,sid,async active=>{active.loggedOut=true;});}clearSession(h,loginCookie);clearSession(h,authCookie);return sendTo(h,home);}
    if(p===home+'/prova')return page(h,profile,'Örnek siparişin provası tamamlandı. Gerçek fatura oluşturulmadı.',true);
    if(p===home+'/baglan'){
      const state=encode64(random(32)),verifier=encode64(random(48));
      const challenge=encode64(new Uint8Array(await crypto.subtle.digest('SHA-256',encoder.encode(verifier))));
      await seal(h,k,authCookie,{state,verifier,expires:seconds()+600},600);
      const q=new URLSearchParams({client_id:c.client,redirect_uri:domain+callback,response_type:'code',scope:'openid offline_access',state,
        code_challenge:challenge,code_challenge_method:'S256',kc_idp_hint:'parasut'});
      return sendTo(h,issuer+'/auth?'+q.toString().replaceAll('+','%20'));
    }
    if(!profile||!sid)return sendTo(h,home+'?durum=oturum');
    try{
      if(p===home+'/kontrol'){
        if(seconds()-profile.checked<15)return page(h,profile,'Yeni kontrol için 15 saniye bekleyin.');
        await withGrant(db,k,sid,active=>probe(c,active));
        return sendTo(h,home);
      }
      if(p===home+'/eslestir'){
        if(!request.headers.get('Content-Type')?.startsWith('application/x-www-form-urlencoded')||
           !Number.isInteger(Number(request.headers.get('Content-Length'))) || Number(request.headers.get('Content-Length')||9999)>1024)return fail(400);
        const form=new URLSearchParams(await request.text());
        const id=form.get('id')||'';
        let order:WebOrder;
        try{
          order={reference:(form.get('order')||'').toUpperCase(),issued:form.get('issued')||'',total:pennies(form.get('amount')),approved:true,state:'paid'};
          validateOrder(order);if(!digits(id))throw new Error('id');
        }catch{return page(h,profile,'Sipariş bilgilerini ve belge numarasını kontrol edin.');}
        const row=await withGrant(db,k,sid,active=>readVerified(c,active,'sales_invoices',id));

        try{
          const result=matchInvoice(order,id,row);
          return page(h,profile,'Eşleşti · '+result.number+' · '+result.date+' · '+(result.total/100).toLocaleString('tr-TR',{minimumFractionDigits:2})+' TL');
        }catch{return page(h,profile,'Belge eşleşmedi. Sipariş numarasını, tutarı, tarihi ve fatura durumunu kontrol edin.');}
      }
      return fail(404);
    }catch(e){
      const status=problemCode(e);
      if([400,401,403].includes(status)){clearSession(h,loginCookie);return sendTo(h,home+'?durum='+status);}

      return page(h,profile,explanation(status),false,true,status);
    }
  }catch{return returning?sendTo(h,home+'?durum=500'):page(h,null,'İşlem tamamlanamadı. Lütfen tekrar bağlanın.',false,true,500);}
}
