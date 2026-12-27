import {company} from './data.js';
import {access,cityProducts,deliveries} from './workspace-data.js';
import {demoFinancialView} from './visibility.js';

function deny(){
 throw Object.assign(new Error('Yalnızca geçerli örnek teslimatlar için evrak oluşturabilirsiniz.'),{status:403});
}

function documentSnapshot(data){
 const {city,cities,orders,deliveryDate}=data??{};
 const permissions=access.grants.deliveries;
 if(!permissions?.view||!permissions.selectDocuments||!permissions.export)deny();
 if(!Array.isArray(orders)||!orders.length||!['all',...access.cities].includes(city))deny();
 if(typeof deliveryDate!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(deliveryDate))deny();
 const date=new Date(deliveryDate);
 if(!Number.isFinite(date.getTime())||date.toISOString().slice(0,10)!==deliveryDate)deny();
 const scope=new URLSearchParams({city});
 if(cities!==undefined){
  if(!Array.isArray(cities)||!cities.length||cities.length>access.cities.length||
     cities.some(name=>!access.cities.includes(name)||(city!=='all'&&city!==name)))deny();
  for(const name of cities)scope.append('cities[]',name);
 }
 // Only resolve current local records, never render submitted names, addresses or labels.
 const available=new Map(deliveries(scope).items.map(row=>[row.id,row]));
 if(orders.length>available.size)deny();
 const selected=orders.map(entry=>{
  const row=available.get(entry?.id);
  if(!row||row.version!==entry.version)deny();
  available.delete(row.id);
  return {...row,receiptFields:[['Belge','Tanıtım örneği']],shippingLabels:[
   {format:'CODE128',value:row.orderNumber,packageId:row.orderNumber}
  ]};
 });
 return {companyId:company.id,company,sender:{...company,phone:'Örnek telefon'},deliveryDate,
  city:cities?.join(', ')||(city==='all'?'Tüm şehirler':city),orders:selected,cargoReceipt:false};
}

export function delivery(route,q,data,method){
 if(!['/delivery/orders','/delivery/revision','/delivery/pdf-data','/city-products'].includes(route))return;
 if((q.has('company')&&q.get('company')!==String(company.id))||
    (data?.company!=null&&Number(data.company)!==company.id))deny();
 if(method==='POST'&&route==='/delivery/pdf-data')return documentSnapshot(data);
 if(method!=='GET')return;
 if(route==='/delivery/orders')return demoFinancialView(deliveries(q));
 if(route==='/delivery/revision')return {revision:'demo-1'};
 if(route==='/city-products')return cityProducts(q);
}
