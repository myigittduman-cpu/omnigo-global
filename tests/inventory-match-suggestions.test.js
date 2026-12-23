import test from 'node:test';
import assert from 'node:assert/strict';
import {matchSuggestions,readSuggestions} from '../public/inventory-match-suggestions.js';
import {inventoryRowActions} from '../public/inventory-row-actions.js';

const item=Object.freeze({manual:true,brand:'Teka',title:'Teka DFS 46760 WH Beyaz Bulaşık Makinesi',
 model:'DFS 46760 WH',sku:'FA-120',barcode:'4006381333931'});
const exact=Object.freeze({name:item.title,brand:'TEKA',sku:'fa-120',barcode:'04006381333931',status:'active',quantity:1,listingKey:'id1'});
const review={...exact,sku:'OTHER-55',listingKey:'id2',name:'Teka DFS 46760 WH Solo Beyaz Bulaşık Makinesi'};
const result=changes=>matchSuggestions(item,[{...exact,...changes}]);

test('Same GTIN or model can explain an alternate SKU but cannot change selections',()=>{
 const alternate={...review,barcode:''};
 const matches=matchSuggestions(item,[alternate,exact]);
 assert.equal(matches.length,2);
 assert.equal(matches[0].sameCode,true);
 assert.equal(matches[0].similarity,100);
 assert.deepEqual(matches[0].reasons,['GTIN','Model','Marka','Stok kodu']);
 assert.equal(matches[1].sameCode,false);
 assert.ok(matches[1].similarity>0&&matches[1].similarity<100);
 assert.deepEqual(matches[1].reasons,['Model','Marka']);
 const gtin=matchSuggestions({...item,model:''},[{...review,name:'Teka Bulaşık Makinesi'}]);
 assert.ok(gtin[0].reasons.includes('GTIN'));
 assert.equal(gtin[0].sameCode,false);
 assert.deepEqual(Object.keys(gtin[0]).sort(),['name','reasons','sameCode','score','similarity','sku']);
});

test('A conflicting variant, brand, barcode or model overrides identifier and title scores',()=>{
 for(const changes of [{brand:'Teka Home'},{brand:'Bosch'},{barcode:'5901234123457'},{barcode:'wrong'},
  {model:'DFS 46761 WH'},{name:'Teka DFS 46761 WH Beyaz Bulaşık Makinesi'},
  {name:'Teka DFS 46760 BK Beyaz Bulaşık Makinesi'},{name:'Teka DFS 46760 WH Siyah Bulaşık Makinesi'},
  {status:'unknown'},{quantity:0},{quantity:'1'},{sku:''},{listingKey:''}]){
  assert.deepEqual(result(changes),[],JSON.stringify(changes));
 }
 assert.deepEqual(matchSuggestions({...item,model:''},[{...exact,name:item.title.replace('46760','46761')}]),[]);
});

test('A title match alone cannot justify an unrelated listing, even with a shared invalid barcode',()=>{
 const product={...item,title:'Teka Solo Beyaz Bulaşık Makinesi',model:'',barcode:'123'};
 const offer={...review,name:product.title,barcode:'123'};
 assert.deepEqual(matchSuggestions(product,[offer]),[]);
 assert.equal(matchSuggestions(product,[{...offer,sku:product.sku}]).length,1);
});

test('Only the selected marketplace is read, and duplicate listings are collapsed',async()=>{
 const searches=[];
 const page={provider:'PTT AVM',page:0,total:2,items:[exact,review],ready:true,complete:true,filter:'active'};
 const read=async path=>{
  const url=new URL(path,'https://example.test');
  assert.equal(url.pathname,'/marketplace-products');
  assert.equal(url.searchParams.get('provider'),page.provider);
  assert.equal(url.searchParams.get('filter'),'active');
  assert.equal(url.searchParams.get('pageSize'),'100');
  searches.push(url.searchParams.get('query'));
  return page;
 };
 const result=await readSuggestions(item,page.provider,read);
 assert.deepEqual(searches,[item.sku,item.barcode,item.model]);
 assert.equal(result.items.length,2);
 assert.equal(result.partial,false);
 assert.equal((await readSuggestions(item,page.provider,async()=>({...page,total:120}))).partial,true);
 for(const override of [{provider:'n11'},{ready:false},{page:1},{filter:'unknown'},{items:null}]){
  await assert.rejects(readSuggestions(item,page.provider,async()=>({...page,...override})),/catalogue/);
 }
});

test('The existing entry is restricted to authorized live manual stock cards',()=>{
 const actions=(record,operator,online)=>inventoryRowActions(record,operator,{online});
 assert.match(actions(item,true,true),/data-stock-matching/);
 assert.doesNotMatch(actions(item,false,true),/data-stock-matching/);
 assert.doesNotMatch(actions(item,true,false),/data-stock-matching/);
 assert.doesNotMatch(actions({...item,removed:true},true,true),/data-stock-matching/);
 assert.doesNotMatch(actions({...item,manual:false},true,true),/data-stock-matching/);
});
