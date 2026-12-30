import test from 'node:test';
import assert from 'node:assert/strict';
import {fileCenterProducts,statusLabel} from '../public/file-center-view.js';
import {fileCenterListPath,fileCenterPageReads} from '../public/file-center.js';
import {capturePagePosition,clearPageSnapshots,pageSnapshot,stagePagePosition} from '../public/workspace-page-cache.js';

test('Dosya Merkezi görünümü sadece ürün sorgusuna eklenir ve eski oturumda stoklu ürünlerle başlar',()=>{
 const model={fileCenterTab:'products',query:'Krom & Çelik',brand:'Teka',sort:'name_desc',page:2};
 for(const [filter,expected] of [[undefined,'stocked'],['stocked','stocked'],['other','other'],['all','all'],['invalid','stocked']]){
  const [path,search]=fileCenterListPath(4,{...model,filter}).split('?');
  assert.equal(path,'/file-center/products');
  assert.deepEqual(Object.fromEntries(new URLSearchParams(search)),{
   company:'4',page:'2',query:model.query,brand:model.brand,sort:model.sort,availability:expected,
  });
 }
 assert.equal(fileCenterListPath(4,{...model,fileCenterTab:'archive',filter:'all'}),'/file-center/archive?company=4&page=2');
});

test('Dosya Merkezi görünümü sayfa dönüşünde korunur ve başka mağazaya taşınmaz',t=>{
 t.after(clearPageSnapshots);
 const state={user:{id:12,role:'client'},company:4,view:'fileCenter'};
 const snapshot=pageSnapshot(state,state.view,['filter','page']);
 snapshot.save({filter:'other',page:3});
 const position=capturePagePosition(state);
 clearPageSnapshots();
 stagePagePosition(state,position);
 const model={fileCenterTab:'products',query:'',brand:'',sort:'stable',filter:'stocked',page:0};
 assert.equal(pageSnapshot({...state,company:5},state.view,[]).restore(model),false);
 assert.equal(snapshot.restore(model),true);
 assert.match(fileCenterListPath(4,model),/page=3&.*availability=other$/);
});

test('Dosya Merkezi sayfalaması sessiz okumayı keser ve yalnız son tıklamayı uygular',()=>{
 const model={fileCenterTab:'products',query:'A & B',sort:'sku',brand:'Teka',filter:'other',page:0,data:{page:0,items:[{key:'old'}]}};
 const reads=fileCenterPageReads(model,()=>true,4);
 const polling=reads.begin();
 assert.equal(reads.begin(),null);
 assert.equal(reads.move(1),true);
 assert.equal(model.data,null);
 const first=reads.begin();
 assert.ok(polling.signal.aborted);
 assert.equal(polling.active(),false);
 assert.equal(reads.move(1),false);
 assert.equal(reads.move(3),true);
 const last=reads.begin();
 assert.equal(first.signal.aborted,true);
 assert.equal(first.finish(),false);
 assert.equal(model.loading,true);
 assert.equal(last.path,'/file-center/products?company=4&page=3&query=A+%26+B&brand=Teka&sort=sku&availability=other');
 assert.equal(last.active(),true);
 reads.show({page:3,items:[{key:'new'}]});
 assert.equal(last.finish(),true);
 assert.equal(model.loading,false);
 assert.equal(model.data.items[0].key,'new');
});

test('Sayfa hatasında son geçerli liste korunur, filtre veya sekme değişince eski satırlar kullanılamaz',()=>{
 const data={page:1,items:[{key:'old'}]};
 const model={fileCenterTab:'products',page:1,data,busy:true};
 const reads=fileCenterPageReads(model,()=>true,3);
 assert.equal(reads.move(2),false);
 model.busy=false;
 for(const page of [-1,NaN,1.5,1])assert.equal(reads.move(page),false);
 assert.equal(reads.move(2),true);
 reads.restore();
 assert.equal(model.data,data);
 assert.equal(model.page,1);
 reads.reset();
 reads.restore();
 assert.equal(model.data,null);
 assert.equal(reads.move(2),false);
});

test('Arşiv okuması yalnız bağlı mağazada ve seçili kapsamda kalır, aynı sayfa yeniden güncellenebilir',()=>{
 let active=true;
 const model={fileCenterTab:'archive',page:0,data:{page:0,items:[]}};
 const reads=fileCenterPageReads(model,()=>active,7,true);
 const first=reads.begin();
 assert.equal(first.path,'/file-center/archive?company=7&page=0&scope=shopify');
 assert.equal(first.finish(),true);
 const next=reads.begin();
 assert.equal(next.path,first.path);
 assert.notEqual(next.signal,first.signal);
 active=false;
 assert.equal(next.active(),false);
 reads.cancel();
 assert.ok(next.signal.aborted);
 const general=fileCenterPageReads({...model},()=>true,8);
 assert.equal(general.begin().path,'/file-center/archive?company=8&page=0');
 general.cancel();
});

test('Dosya Merkezi katalogda var, kapalı, yok ve teyit bekleyen ilanları ayırır',()=>{
 const providers=['n11','Hepsiburada','idefix','Pazarama','Koçtaş','Trendyol','PTT AVM','Amazon Türkiye','Çiçeksepeti'];
 const states=[
  {listed:true,status:'active'},
  {listed:true,status:'closed'},
  {listed:false,status:'not_found'},
  {listed:false,status:'awaiting'},
  {listed:true,status:'out_of_stock'},
  {listed:false,status:'unmatched'},
  {listed:true,status:'depleted'},
  {listed:true,status:'unknown_stock'},
  {listed:true,status:'unknown'},
 ];
 const result=fileCenterProducts({
  providers:providers.map(name=>({name,ready:true})),
  items:[{key:'123',sku:'SKU',name:'Ürün',imageUrl:'/api/inventory/image',markets:Object.fromEntries(providers.map((name,index)=>[name,states[index]]))}],
  page:0,pageSize:10,total:1,
 });
 assert.match(result,/<img [^>]*loading="lazy"[^>]*fetchpriority="low"/);
 const cells=[...result.matchAll(/<td class="file-market-cell">.*?<\/td>/g)].map(entry=>entry[0]);
 assert.equal(cells.length,providers.length);
 assert.match(result,/file-market-legend[\s\S]*Satışa kapalı veya stok yok/);
 const marks=cell=>[...cell.matchAll(/data-market-icon="([^"]+)"/g)].map(entry=>entry[1]);
 assert.deepEqual(cells.map(marks),[['present'],['present','closed'],['missing'],['unverified'],['present','closed'],['unverified'],['present','closed'],['unverified'],['unverified']]);
 const titles=cell=>[...cell.matchAll(/data-market-icon="[^"]+" aria-hidden="true" title="([^"]+)"/g)].map(entry=>entry[1]);
 assert.deepEqual(cells.map(titles),[
  ['Satışa açık'],['Katalogda var','Satışa kapalı'],['Pazaryerinde tanımlı değil'],['Katalog aktarımı bekleniyor'],['Katalogda var','Stok yok'],['Ürün eşleşmesi bekliyor'],
  ['Katalogda var','Stok tükendi'],['Stok doğrulanamadı'],['Satış durumu doğrulanamadı'],
 ]);
 assert.match(cells[1],/aria-label="Satışa kapalı"/);
 assert.match(cells[4],/aria-label="Stok yok"/);
 assert.equal(statusLabel('depleted'),'Stok tükendi');
 assert.match(cells[2],/aria-label="Pazaryerinde tanımlı değil"/);
 assert.match(cells[5],/data-listed="false"[^>]*aria-label="Ürün eşleşmesi bekliyor"/);
});

test('Dosya Merkezi yalnızca alış fiyatı görme yetkisiyle stok kartı fiyatını gösterir',()=>{
 const data={providers:[],items:[{key:'123',sku:'SKU',name:'Ürün',purchasePriceCents:123456}],page:0,pageSize:10,total:1};
 const visible=fileCenterProducts({...data,showPurchasePrice:true});
 assert.match(visible,/<th[^>]*>Alış fiyatı \(KDV dahil\)<\/th>/);
 assert.match(visible,/<td class="file-center-purchase-price">[^<]*1[.,]234[.,]56/);
 assert.doesNotMatch(fileCenterProducts(data),/file-center-purchase-price/);
});
