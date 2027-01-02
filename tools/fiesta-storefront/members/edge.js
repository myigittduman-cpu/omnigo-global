async function shopperAccount(request) {
 const url=new URL(request.url);
 const headers=new Headers({...privateHeaders,'Content-Type':'application/json; charset=utf-8'});
 const send=(data,status=200)=>new Response(JSON.stringify(data),{status,headers});
 if(request.method!=='POST'||url.protocol!=='https:'||!['fiestaankastre.com',loginSite.host].includes(url.hostname)||
    request.headers.get('Origin')!==url.origin||request.headers.get('Content-Type')!=='application/json'||
    !/^\d{1,4}$/.test(request.headers.get('Content-Length')||'')||Number(request.headers.get('Content-Length'))>4096) {
   return send({error:'İstek doğrulanamadı.'},403);
 }
 const body=await request.json().catch(()=>null);
 if(!body||!['code','register','reset','login','profile','logout','current','options'].includes(body.action))return send({error:'İşlem seçin.'},400);
 const name='__Host-fiesta_customer';
 const session=requestCookie(request,name);
 const valid=/^[a-f0-9]{64}$/.test(session);
 if(body.action==='current'&&!valid)return send({customer:null});
 const outgoing={'Content-Type':'application/json','Cache-Control':'no-store'};
 if(valid)outgoing['X-Shop-Session']=session;
 // Persist only an explicit login choice, never the password or form values.
 const cookie=value=>{
   const lifetime=!value?'; Max-Age=0':body.action==='login'&&body.remember===true?'; Max-Age=604800':'';
   headers.append('Set-Cookie',name+'='+value+'; Secure; HttpOnly; SameSite=Lax; Path=/'+lifetime);
 };
 const {remember,...fields}=body;
 try {
   const result=await fetch(festApi,{method:'POST',redirect:'error',headers:outgoing,signal:AbortSignal.timeout(22000),
      body:JSON.stringify({...fields,channel:'shop-account'})});
   const payload=await result.json();
   if(!result.ok&&body.action==='logout')cookie('');
   if(!result.ok)return send({error:result.status<500&&typeof payload.error==='string'?payload.error:'Üyelik servisine ulaşılamadı. Lütfen tekrar deneyin.'},result.status);
   if(body.action==='options')return send({landing:payload.geo?.find(rule=>rule.country===request.cf?.country)?.target,words:payload.words||[]});
   if(['login','register','reset'].includes(body.action)) {
     if(!payload.customer||!/^[a-f0-9]{64}$/.test(payload.token||''))throw Error('session');
     cookie(payload.token);
   }else if(body.action==='logout'||(body.action==='current'&&!payload.customer))cookie('');
   const customer=payload.customer;
   return send(body.action==='code'?{sent:payload.sent===true}:{customer:customer?{name:customer.name,email:customer.email,phone:customer.phone}:null});
 }catch{
   if(body.action==='logout')cookie('');
   return send({error:'Üyelik servisine bağlanılamadı. Lütfen tekrar deneyin.'},503);
 }
}
