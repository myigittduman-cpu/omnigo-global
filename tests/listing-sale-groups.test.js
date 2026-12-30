import test from 'node:test';
import assert from 'node:assert/strict';
import {listingSaleRow,saleOfferGroups,setSaleChoice} from '../public/listing-sale.js';

const offer=(key,overrides={})=>({key,provider:'Hepsiburada',sku:'TEST-01',active:true,writable:true,...overrides});
const card=offers=>({item:{title:'Test',sku:'STOCK-1'},offers,draft:new Map(),statuses:new Map(),requests:new Set()});
const render=row=>listingSaleRow(row,['Hepsiburada','n11']);

test('Sıfır stok satış anahtarını değiştirmeden açıklanır',()=>{
 const row=card([offer('a',{outOfStock:true})]);
 assert.match(render(row),/İlan etkin · Stok yok[^>]*checked/);
 assert.match(render(row),/<small>Stok yok<\/small>/);
 assert.equal(row.draft.size,0);
 setSaleChoice(row,'a',false);
 assert.deepEqual([...row.draft],[['a',false]]);
 assert.doesNotMatch(render(row),/İlan etkin/);
 assert.doesNotMatch(render(card([offer('a',{outOfStock:true}),offer('b',{outOfStock:false})])),/Stok yok/);
});

test('Aynı kart, pazaryeri ve kod için bir seçim görünür, her ilan anahtarı en fazla bir kez değişir',()=>{
 const row=card([offer('a'),offer('a'),offer('b')]);
 const html=render(row);
 assert.equal(html.match(/data-sale-offer=/g)?.length,1);
 assert.equal(html.match(/<small>TEST-01<\/small>/g)?.length,1);
 assert.match(html,/2 ilan · Satışa açık/);
 assert.match(html,/ checked/);
 assert.ok(setSaleChoice(row,'a',false));
 assert.deepEqual([...row.draft],[['a',false],['b',false]]);
 assert.match(render(row),/2 ilan değişecek/);
 assert.ok(setSaleChoice(row,'a',true));
 assert.equal(row.draft.size,0);
 assert.deepEqual(row.offers.map(item=>item.active),[true,true,true]);
});

test('Karma seçim kısmen açık görünür ve yalnız farklı durumdaki ilan için taslak oluşur',()=>{
 const row=card([offer('a',{active:false}),offer('b')]);
 assert.match(render(row),/data-sale-mixed/);
 assert.match(render(row),/Kısmen satışa açık/);
 setSaleChoice(row,'a',true);
 assert.deepEqual([...row.draft],[['a',true]]);
 assert.doesNotMatch(render(row),/data-sale-mixed/);
 assert.match(render(row),/1 ilan değişecek/);
 setSaleChoice(row,'a',false);
 assert.deepEqual([...row.draft],[['b',false]]);
});

test('Farklı kart, kanal, kod, büyük/küçük harf ve kodu olmayan ilanlar birleştirilmez',()=>{
 const row=card([offer('a'),offer('b',{provider:'n11'}),offer('c',{sku:'test-01'}),offer('d',{sku:''}),offer('e',{sku:''})]);
 const other=card([offer('a')]);
 assert.equal(saleOfferGroups(row.offers).length,5);
 assert.equal(render(row).match(/data-sale-offer=/g)?.length,5);
 setSaleChoice(row,'a',false);
 assert.deepEqual([...row.draft],[['a',false]]);
 assert.equal(other.draft.size,0);
});

test('Yetkisiz, belirsiz veya birden fazla kayda ait anahtar için toplu değişiklik hazırlanmaz',()=>{
 for(const entry of [offer('b',{active:null}),offer('b',{writable:false}),offer('a',{provider:'n11'}),offer('a',{active:false})]){
  const row=card([offer('a'),entry]);
  assert.ok(saleOfferGroups(row.offers).every(group=>!group.writable));
  assert.equal(setSaleChoice(row,'a',false),false);
  assert.equal(row.draft.size,0);
 }
});

test('Bekleyen ve kaydedilen ürünlerde seçim korunur, satış durumu yeniden okunduğunda güncel değer gösterilir',()=>{
 const row=card([offer('a'),offer('b')]);
 for(const guard of [{saving:true},{pending:true},{requests:new Set(['id'])}]){
  assert.equal(setSaleChoice({...row,...guard},'a',false),false);
  assert.match(render({...row,...guard}),/data-sale-offer="a"[^>]+disabled/);
 }
 row.offers=[offer('a',{active:false}),offer('b',{active:false})];
 assert.doesNotMatch(render(row),/ checked|data-sale-mixed/);
 assert.match(render(row),/2 ilan · Satışa kapalı/);
});
