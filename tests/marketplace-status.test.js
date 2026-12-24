import test from 'node:test';
import assert from 'node:assert/strict';
import {marketplaceSummary,marketplaceMatrix,marketplacePages,marketplaceDetail,listingSources} from '../public/marketplace-status-view.js';
import {changesView} from '../public/marketplace-changes.js';
import {stockCardsView} from '../public/stock-cards-view.js';

function sample(){
 const providers=['Hepsiburada','n11','idefix','Koçtaş','PTT AVM','Shopify'].map(name=>({
  name,code:name.toLowerCase(),ready:name!=='PTT AVM',complete:name!=='PTT AVM',checkedAt:null,activeCount:5,totalQuantity:100,
 }));
 const offer={status:'active',quantity:3,priceCents:145020};
 const item={key:'a'.repeat(64),name:'Örnek & <b>ürün</b>',sku:'TEST-01',barcode:'123',markets:{
  Hepsiburada:{...offer,offers:[offer]},n11:{...offer,offers:[offer]},idefix:{status:'closed',quantity:0,priceCents:198800},
  'Koçtaş':{status:'not_found',offers:[]},'PTT AVM':{status:'unknown'},Shopify:{status:'not_found'},
 }};
 return {providers,provider:'n11',cardCount:52,items:[item],pageSize:10,total:15,page:0};
}

test('the stock card comparison respects the current permission and never grants editing',()=>{
 const model={admin:true,section:'menu',categoryOptions:[],managedCategories:[]};
 assert.match(stockCardsView(model),/data-marketplace-status[^>]*>.*?Pazaryeri Analizi/);
 assert.doesNotMatch(stockCardsView({...model,admin:false}),/data-marketplace-status/);
 assert.doesNotMatch(stockCardsView({...model,capabilities:{viewMarketplaceStocks:false}}),/data-marketplace-status/);
 const data=sample();
 assert.doesNotMatch(marketplaceDetail(data,data.items[0],false),/data-create-market|data-comparison-source/);
});

test('comparison separates verified absence from unavailable data, protects titles and puts the source first',()=>{
 const data=sample(),matrix=marketplaceMatrix(data),summary=marketplaceSummary(data);
 assert.match(summary,/5 aktif · 100 adet/);
 assert.match(summary,/Veri bekleniyor/);
 assert.match(summary,/data-channel="n11" aria-pressed="true"/);
 assert.ok(matrix.indexOf('>n11</th>')<matrix.indexOf('>Hepsiburada</th>'));
 assert.match(matrix,/&lt;b&gt;ürün&lt;\/b&gt;/);
 assert.match(matrix,/Satışa açık/);
 assert.match(matrix,/Satışa kapalı/);
 assert.match(matrix,/İlan yok/);
 assert.match(matrix,/Doğrulanamadı/);
 assert.match(matrix,/0 adet/);
 assert.match(matrix,/1\.450,20/);
 assert.doesNotMatch(matrix+summary,/Shopify|<b>ürün/);
 assert.match(marketplacePages(data),/data-comparison-page="1"/);
 assert.doesNotMatch(marketplaceMatrix({...data,showPrices:false}),/1\.450,20/);
});

test('presence comparison pins the source and target, including closed and ambiguous listings',()=>{
 const data={...sample(),presence:'all',target:'idefix',showPrices:false};
 const {markets}=data.items[0];
 markets.n11.presence='present';
 markets.idefix.presence='present';
 markets['Koçtaş'].presence='missing';
 markets.Hepsiburada={status:'unmatched',presence:'review'};
 markets['PTT AVM'].presence='unknown';
 const matrix=marketplaceMatrix(data);
 assert.match(matrix,/>n11<\/th>[\s\S]*>idefix<\/th>[\s\S]*>Hepsiburada<\/th>/);
 assert.equal(matrix.match(/data-presence="present"/g).length,2);
 assert.match(matrix,/data-presence="present"><strong[^>]*>Var<\/strong>.*Satışa kapalı[\s\S]*0 adet/);
 assert.match(matrix,/data-presence="missing"><strong[^>]*>Yok<\/strong>/);
 assert.match(matrix,/data-presence="review"><strong[^>]*>Kontrol<\/strong>/);
 assert.match(matrix,/data-presence="unknown"><strong[^>]*>Veri yok<\/strong>/);
 assert.doesNotMatch(matrix,/Shopify|1\.450,20|1\.988,00|İlan yok|Doğrulanamadı|data-create-market/);
 markets.n11.status='out_of_stock';
 markets.n11.offers.push({...markets.n11.offers[0]});
 markets['PTT AVM'].presence='bad"><script>';
 const updated=marketplaceMatrix(data);
 assert.match(updated,/Var<\/strong>.*Stok yok[\s\S]*2 ilan/);
 assert.match(updated,/data-presence="unknown"/);
 assert.doesNotMatch(updated,/<script>/);
 assert.doesNotMatch(marketplaceMatrix({...data,presence:''}),/data-presence=/);
});

test('presence summary exposes Istanbul check times, partial reads and unavailable channels',()=>{
 const data={...sample(),presence:'missing'};
 data.providers[0].checkedAt='2026-12-24T09:04:00Z';
 data.providers[0].complete=false;
 data.providers[0].listingCount=17;
 data.providers[1].listingCount=0;
 data.providers[4].listingCount=null;
 const summary=marketplaceSummary(data);
 assert.match(summary,/<strong>17 ürün<\/strong>/);
 assert.match(summary,/<strong>0 ürün<\/strong>/);
 assert.doesNotMatch(summary,/5 aktif/);
 assert.match(summary,/Kısmi katalog[\s\S]*<small class="comparison-checked">Son kontrol · [^<]*12:04<\/small>/);
 assert.match(summary,/Veri bekleniyor[\s\S]*Son kontrol · —<\/small>/);
 assert.equal(summary.match(/class="comparison-checked"/g).length,5);
 assert.doesNotMatch(marketplaceSummary({...data,presence:''}),/class="comparison-checked"/);
});

test('only a verified absent target with one active source offers the create action',()=>{
 const data=sample(),item=data.items[0],view=()=>marketplaceDetail(data,item,true);
 assert.deepEqual(listingSources(data,item),['n11','Hepsiburada']);
 assert.match(view(),/data-create-market="Koçtaş"/);
 assert.doesNotMatch(view(),/Shopify/);
 assert.equal(view().match(/data-create-market=/g).length,1);
 data.providers[3].complete=false;
 assert.doesNotMatch(view(),/data-create-market/);
 data.providers[3].complete=true;
 item.markets.n11.offers.push({...item.markets.n11.offers[0],sku:'OTHER'});
 assert.deepEqual(listingSources(data,item),['Hepsiburada']);
 item.markets.Hepsiburada.status='conflict';
 assert.deepEqual(listingSources(data,item),[]);
 assert.doesNotMatch(view(),/data-create-market/);
 assert.match(view(),/OTHER/);
});

test('the single live offer drives the matrix and other offers stay within its detail row',()=>{
 const data=sample(),item=data.items[0];
 const active={sku:'TEST-01',barcode:'',catalogId:'HB-LIVE',status:'active',quantity:1,priceCents:1211600};
 const closed={...active,catalogId:'HB-OLD<svg>',status:'closed',quantity:0,priceCents:1095334};
 item.markets.Hepsiburada={...active,offers:[active],otherOffers:[closed]};
 data.providers=data.providers.filter(p=>['Hepsiburada','Koçtaş'].includes(p.name));
 const matrix=marketplaceMatrix(data),detail=marketplaceDetail(data,item,true);
 assert.match(matrix,/1 adet/);
 assert.match(matrix,/12\.116,00/);
 assert.doesNotMatch(matrix,/10\.953,34|HB-OLD|2 ilan|Satışa kapalı|Diğer ilan kayıtları/);
 assert.equal(detail.match(/<tr>/g).length,3);
 assert.doesNotMatch(detail,/rowspan="2"|data-create-market|data-comparison-source|<svg>/);
 assert.match(detail,/HB-LIVE[\s\S]*<details><summary>Diğer ilan kayıtları \(1\)<\/summary>/);
 assert.match(detail,/Satışa kapalı[\s\S]*HB-OLD&lt;svg&gt;[\s\S]*0 adet[\s\S]*10\.953,34[\s\S]*<\/details>[\s\S]*12\.116,00/);
 assert.deepEqual(listingSources(data,item),[]);
 item.markets.Hepsiburada.otherOffers.push({...closed,status:'out_of_stock',catalogId:'HB-THIRD'});
 assert.match(marketplaceDetail(data,item,false),/Diğer ilan kayıtları \(2\)[\s\S]*Stok yok[\s\S]*HB-THIRD/);
 data.showPrices=false;
 assert.doesNotMatch(marketplaceMatrix(data)+marketplaceDetail(data,item,true),/10\.953,34|12\.116,00|Satış fiyatı/);
});

test('the view does not combine unresolved or multiple offers on its own',()=>{
 const data=sample(),item=data.items[0];
 const active={sku:'TEST-01',barcode:'000011',catalogId:'HB-LIVE',status:'active',quantity:1,priceCents:12000};
 for(const other of [{sku:'OTHER',status:'closed'},{barcode:'000022',status:'closed'},{status:'active'},{status:'unknown'}]){
  item.markets.Hepsiburada={status:'conflict',offers:[active,{...active,catalogId:'HB-SECOND',...other}]};
  const detail=marketplaceDetail(data,item,false);
  assert.match(detail,/rowspan="2"/);
  assert.match(detail,/HB-LIVE[\s\S]*HB-SECOND/);
  assert.doesNotMatch(detail,/Diğer ilan kayıtları/);
  assert.match(marketplaceMatrix(data),/2 ilan/);
 }
});

test('marketplace history keeps old and new values together without exposing markup',()=>{
 const data={at:'2026-12-20T09:40:00Z',provider:'n11',sku:'ABC',title:'<img onerror="x">',status:'changed',
  changes:[{field:'Stok adedi',before:3,after:0},{field:'Ürün adı',before:'<b>Ürün</b>',after:'Yeni ürün'}]};
 const output=changesView([data,{...data,status:'removed',changes:[]}]);
 assert.match(output,/rowspan="2"/);
 assert.match(output,/Stok adedi<\/td><td>3<\/td><td>0<\/td>/);
 assert.match(output,/Katalogda görünmüyor/);
 assert.match(output,/&lt;b&gt;Ürün/);
 assert.doesNotMatch(output,/<img onerror|<b>Ürün/);
 assert.match(changesView([]),/kayıtlı değişiklik yok/);
 const marked=changesView([{...data,highlighted:true},data]);
 assert.equal(marked.match(/Bildirimdeki değişiklik/g).length,1);
 assert.match(marked,/<tbody class="comparison-highlight">/);
 assert.doesNotMatch(output,/comparison-marker/);
});
