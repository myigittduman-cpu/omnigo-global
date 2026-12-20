import test from 'node:test';
import assert from 'node:assert/strict';
import {fileCenterProducts} from '../public/file-center-view.js';
import {fileCenterListPath} from '../public/file-center.js';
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

test('Dosya Merkezi katalogda var, kapalı, yok ve teyit bekleyen ilanları ayırır',()=>{
 const providers=['n11','Hepsiburada','idefix','Pazarama','Koçtaş','Trendyol'];
 const states=[
  {listed:true,status:'active'},
  {listed:true,status:'closed'},
  {listed:false,status:'not_found'},
  {listed:false,status:'awaiting'},
  {listed:true,status:'out_of_stock'},
  {listed:false,status:'unmatched'},
 ];
 const result=fileCenterProducts({
  providers:providers.map(name=>({name,ready:true})),
  items:[{key:'123',sku:'SKU',name:'Ürün',markets:Object.fromEntries(providers.map((name,index)=>[name,states[index]]))}],
  page:0,pageSize:10,total:1,
 });
 const cells=[...result.matchAll(/<td class="file-market-cell">.*?<\/td>/g)].map(entry=>entry[0]);
 assert.equal(cells.length,6);
 const marks=cell=>[...cell.matchAll(/data-market-icon="([^"]+)"/g)].map(entry=>entry[1]);
 assert.deepEqual(cells.map(marks),[['present'],['present','closed'],['missing'],['unverified'],['present'],['unverified']]);
 const titles=cell=>[...cell.matchAll(/data-market-icon="[^"]+" aria-hidden="true" title="([^"]+)"/g)].map(entry=>entry[1]);
 assert.deepEqual(cells.map(titles),[
  ['Satışa Açık'],['Katalogda var','Satışa Kapalı'],['Pazaryerinde tanımlı değil'],['Katalog kaydı doğrulanmadı'],['Ürün mevcut, stok yok.'],['Ürün eşleşmesi bekliyor'],
 ]);
 assert.match(cells[1],/aria-label="Satışa Kapalı"/);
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
