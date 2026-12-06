export const parasutCheckKey='omnigo-parasut-connection-check';

export function readParasutResponse(query){
 if(!query.size)return {kind:'direct'};
 if(query.has('error'))return {kind:'cancelled'};
 const codes=query.getAll('code'),states=query.getAll('state');
 if(codes.length!==1||states.length!==1||!codes[0]||codes[0].length>4096||
    !/^[a-f0-9]{64}$/.test(states[0]))return {kind:'invalid'};
 return {kind:'callback',code:codes[0],state:states[0]};
}

export async function completeParasutResponse(api,setCsrf,mode,{code,state}){
 if(!['live','test'].includes(mode))throw Error();
 const session=await api('/me');
 if(session?.user?.role!=='admin'||!session.csrf)throw Object.assign(Error(),{status:401});
 setCsrf(session.csrf);
 const context=await api('/commerce/oauth/context','POST',{state,mode});
 if(context?.mode!==mode||!Number.isSafeInteger(context.company)||context.company<1)throw Error();
 return api('/commerce/oauth/complete?company='+context.company,'POST',{code,state,mode});
}

async function showReturn(root){
 const query=new URLSearchParams(location.search);
 if(location.search||location.hash)history.replaceState(null,'',location.pathname);
 const response=readParasutResponse(query);
 const status=root.querySelector('[data-oauth-status]');
 if(response.kind==='direct')return;
 if(response.kind==='cancelled'){status.textContent='Paraşüt yetkilendirmesi tamamlanmadı.';return;}
 if(response.kind==='invalid'){status.textContent='Yetkilendirme bilgileri geçersiz. Bağlantıyı Yönetici Portalı’ndan yeniden başlatın.';return;}
 status.textContent='Omnigo oturumu ve yetkilendirme doğrulanıyor…';
 try{
  const {api,setCsrf}=await import('./api.js');
  const mode=root.dataset.parasutMode;
  const pending=JSON.parse(sessionStorage.getItem(parasutCheckKey)||'null');
  if(pending?.state===response.state&&pending.mode===mode&&Number.isSafeInteger(pending.company)&&pending.company>0){
   sessionStorage.removeItem(parasutCheckKey);
   const session=await api('/me');
   if(session?.user?.role!=='admin'||!session.csrf)throw Object.assign(Error(),{status:401});
   setCsrf(session.csrf);
   const result=await api('/commerce/parasut/connection-check?company='+pending.company,'POST',{
    action:'complete',mode,code:response.code,state:response.state,
   });
   status.textContent=result.message;
   return;
  }
  await completeParasutResponse(api,setCsrf,mode,response);
  status.textContent='Paraşüt yetkilendirmesi doğrulanmak üzere sıraya alındı.';
 }catch(error){
  status.textContent=error.status===401?'Yönetici Portalı’nda giriş yapıp Paraşüt yetkilendirmesini yeniden başlatın.':
   error.status===404||error.status===503?'Paraşüt bağlantısı bu ortamda henüz etkin değil.':
   (error.message||'Yetkilendirme doğrulanamadı. Bağlantıyı Yönetici Portalı’ndan yeniden başlatın.');
 }
}

if(typeof document!=='undefined'){
 const root=document.querySelector('[data-parasut-mode]');
 if(root)void showReturn(root);
}
