import {api} from './api.js';

const messages={not_sent:'PttAVM’ye henüz gönderilmedi.',queued:'PttAVM’ye gönderim sırada.',checking:'Gönderim sonucu PttAVM’den kontrol ediliyor.',accepted:'PttAVM kabul etti; fatura kaydı doğrulanıyor.',succeeded:'Fatura PttAVM’ye gönderildi ve kaydı doğrulandı.',present:'PttAVM’de fatura zaten mevcut. Üzerine yazılmadı.',uncertain:'Sonuç doğrulanamadı. Mükerrer gönderim yapılmadı.',failed:'Fatura gönderimi tamamlanamadı.'};
export function mountPttavmInvoiceTransfer({dialog,row,model,endpoint,current}){
 if(row.provider!=='PTT AVM'||(model.canManage!==true&&model.canSetCancellation!==true)||dialog.querySelector('[data-ptt-invoice-transfer]'))return;
 const panel=document.createElement('section');panel.className='shipment-document-option';
 panel.dataset.pttInvoiceTransfer='';
 const title=document.createElement('h3');title.textContent='PttAVM fatura aktarımı';
 const text=document.createElement('p');text.setAttribute('role','status');
 const button=document.createElement('button');button.type='button';button.className='btn';button.textContent='PttAVM’ye gönder';button.disabled=true;
 panel.append(title,text,button);dialog.querySelector('.shipment-document-options')?.append(panel);
 const path=()=>endpoint(row.id+'/documents/invoice/transfer',row);let timer,busy=false,last=null;
 const alive=()=>current()&&dialog.open&&panel.isConnected;
 const paint=data=>{last=data;clearTimeout(timer);text.textContent=data.error||messages[data.state]||'Aktarım durumu alınamadı.';button.hidden=!data.enabled;button.textContent=data.state==='uncertain'?'Sonucu kontrol et':data.state==='failed'?'Yeniden dene':'PttAVM’ye gönder';button.disabled=busy||!['not_sent','failed','uncertain'].includes(data.state);if(['queued','checking','accepted'].includes(data.state))timer=setTimeout(read,5000);};
 async function read(){try{const data=await api(path());if(alive())paint(data);}catch(error){if(alive()){text.textContent=error.message;button.disabled=true;}}}
 button.onclick=async()=>{if(busy||!alive())return;busy=true;button.disabled=true;try{await api(path(),'POST',{});if(alive())await read();}catch(error){if(alive())text.textContent=error.message;}finally{busy=false;if(alive()&&last)paint(last);}};
 dialog.addEventListener('close',()=>clearTimeout(timer),{once:true});void read();
}
