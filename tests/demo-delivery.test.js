import test from 'node:test';
import assert from 'node:assert/strict';
import {company,providers,today} from '../public/demo/data.js';
import {delivery} from '../public/demo/delivery.js';
import {deliverySelectionEntries,selectPageDeliveries} from '../public/delivery-dispatch-selection.js';
import {deliveryFields} from '../public/delivery-fields.js';
import {createDeliveryPdf} from '../public/delivery-pdf.js';
import {ready} from '../public/delivery-view.js';
import {cityProductRows} from '../public/city-products-view.js';

const get=(route,query='')=>delivery(route,new URLSearchParams(query),{},'GET');
const documentFor=data=>delivery('/delivery/pdf-data',new URLSearchParams({company:company.id}),data,'POST');

test('Teslimat örnekleri il, tarih, arama ve pazaryeri seçimine göre süzülür',()=>{
 const all=get('/delivery/orders','limit=all');
 assert.equal(all.total,18);
 assert.ok(all.items.every(ready));
 assert.deepEqual(all.providers,providers);
 assert.equal(get('/delivery/revision').revision,all.revision);
 assert.equal(all.cities[0].productCount,all.items.reduce((n,row)=>n+row.products[0].quantity,0));
 assert.equal(get('/delivery/orders','cities[]=Ankara&cities[]=Kayseri').total,6);
 for(const provider of providers){
  const first=all.items.find(row=>row.provider===provider);
  const day=first.createdAt.slice(0,10);
  const selected=get('/delivery/orders',{provider,city:first.city,query:first.orderNumber,from:day,to:day});
  assert.deepEqual(selected.items,[first]);
  assert.equal(selected.cities[0].count,1);
 }
 assert.equal(get('/delivery/orders','to=2000-01-01').total,0);
 const history=get('/delivery/orders','mode=delivered&limit=10&page=1');
 assert.equal(history.total,all.queues.delivered);
 assert.equal(history.items.length,8);
 assert.ok(history.items.every(row=>!ready(row)&&row.queue==='delivered'));
});

test('Şehir dışı ürünlerin sayfaları, sıralaması ve dışa aktarımı aynı siparişleri içerir',()=>{
 const path='/city-products',q='group=order&city=all&sort=city';
 const all=get(path,q+'&export=1'),first=get(path,q),second=get(path,q+'&page=1');
 assert.deepEqual([...first.items,...second.items],all.items);
 assert.equal(all.total,18);
 assert.match(cityProductRows(first),/Örnek Alıcı/);
 const cities=all.items.map(row=>row.deliveries[0].city);
 assert.deepEqual(cities,[...cities].sort(new Intl.Collator('tr').compare));
 for(const city of all.cities)assert.equal(get(path,{group:'order',city,sort:'newest'}).total,3);
 assert.throws(()=>get(path,'group=order&city=unknown'));
});

test('Seçilen örnek sipariş gerçek PDF üreticisiyle açılabilir ve gönderici bilgisi kurgusaldır',async()=>{
 const items=get('/delivery/orders','city=Ankara').items;
 const orders=deliverySelectionEntries(items,selectPageDeliveries(items.slice(0,1),true));
 const snapshot=documentFor({city:'Ankara',cities:['Ankara'],deliveryDate:today(),orders});
 assert.equal(snapshot.companyId,company.id);
 assert.deepEqual(snapshot.orders.map(row=>row.id),[items[0].id]);
 const fields=deliveryFields(snapshot.orders[0],snapshot.sender,snapshot.companyId);
 assert.equal(fields[1][1],'Örnek telefon');
 const pdf=createDeliveryPdf(snapshot,{[items[0].provider]:{}});
 assert.equal(await pdf.slice(0,5).text(),'%PDF-');
});

test('Demo boş, eski, tekrar eden ve kapsam dışındaki evrakları engeller',()=>{
 const row={id:1000,version:1},valid={city:'Ankara',deliveryDate:today(),orders:[row]};
 for(const data of [{},{...valid,orders:[]},{...valid,orders:[row,row]},{...valid,orders:[{...row,version:2}]},
   {...valid,orders:[{...row,id:1100}]},{...valid,city:'Kayseri'},{...valid,cities:['Kayseri']},
   {...valid,deliveryDate:'2025-02-30'},{...valid,company:1}])assert.throws(()=>documentFor(data),{status:403});
 assert.equal(get('/admin/delivery/orders'),undefined);
 assert.equal(delivery('/delivery/orders',new URLSearchParams(),{},'POST'),undefined);
});
