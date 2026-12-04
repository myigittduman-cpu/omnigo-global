const services=new Map([
 ['/workspace/revision','workspace'],['/dashboard','overview'],['/orders','orders'],
 ['/inventory','inventory'],['/shipments','shipments'],['/delivery/orders','deliveries'],
 ['/returns','returns'],['/inbox/notifications','questions'],['/payments/calendar','payments']
]);
const pending=new Map();
let nextReport=0,reporting=false;

export function resetPortalReadHealth(){
 pending.clear();
 nextReport=0;
}

export function notePortalRead(path,status){
 const url=new URL(path,'https://local.invalid');
 const service=services.get(url.pathname.replace(/^\/admin\//,'/'));
 const company=Number(url.searchParams.get('company'));
 if(!service||!Number.isSafeInteger(company)||company<1||document.hidden)return;
 if(![0,200,403,429].includes(status)&&(status<500||status>599))return;
 if(!pending.has(company))pending.set(company,new Map());
 const readings=pending.get(company);
 const previous=readings.get(service);
 const at=Math.floor(Date.now()/1000);
 readings.set(service,{at,status,lastSuccess:status===200?at:previous?.lastSuccess??null});
}

export async function flushPortalReadHealth(company,send){
 const readings=pending.get(Number(company));
 if(reporting||!readings?.size||Date.now()<nextReport)return;
 reporting=true;
 nextReport=Date.now()+30000;
 const batch=[...readings];
 try{
  await send(Object.fromEntries(batch));
  for(const [service,sample] of batch)if(readings.get(service)===sample)readings.delete(service);
 }catch{
  // Leave the last observation available for the next successful connection.
 }finally{
  reporting=false;
 }
}
