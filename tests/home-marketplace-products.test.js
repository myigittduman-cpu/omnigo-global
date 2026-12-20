import test from 'node:test';
import assert from 'node:assert/strict';
import {homeMarketplaceChannels,productTable} from '../public/home-marketplace-products.js';

const state={
 company:2,user:{id:3,companyId:2,role:'client'},
 data:{
  company:{id:2},channels:[{name:'Pazarama',status:'active'}],operationShortcuts:{marketplaces:[{name:'Koçtaş'}]},
  workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true,viewSales:false}}},
  inventoryLayout:{marketplaceChannels:['Shopify','idefix','n11','n11','Hepsiburada','Teknosa','Other']}
 }
};

test('the home directory uses current seller connections, user grants and store identity',()=>{
 assert.deepEqual(homeMarketplaceChannels(state),['Hepsiburada','n11','idefix','Teknosa']);
 assert.deepEqual(homeMarketplaceChannels({...state,company:3}),[]);
 assert.deepEqual(homeMarketplaceChannels({...state,user:{role:'client',companyId:8}}),[]);
 assert.deepEqual(homeMarketplaceChannels({...state,data:{...state.data,inventoryLayout:{}}}),[]);
 assert.deepEqual(homeMarketplaceChannels({...state,data:{...state.data,workspaceAccess:{}}}),[]);
 assert.deepEqual(homeMarketplaceChannels({...state,data:{...state.data,inventoryLayout:{marketplaceChannels:['n11']}}}),['n11']);
 assert.deepEqual(homeMarketplaceChannels({...state,user:{role:'admin'}}),['Hepsiburada','n11','idefix','Teknosa']);
});

const row={name:'<img src=x>',brand:'Test',sku:'ABC',barcode:'0001',listingKey:'a',quantity:7,priceCents:15123};
const sample={provider:'idefix',ready:true,complete:true,filter:'active',unverifiedCount:0,items:[row]};
test('seller table escapes content, keeps identifiers, redacts prices and distinguishes absent values',()=>{
 const table=productTable(sample,false,true);
 assert.match(table,/data-price-cents="15123"/);
 assert.match(table,/data-quantity="7"/);
 assert.match(table,/data-product-code-copy="0001"/);
 assert.doesNotMatch(table,/<img src=x>/);
 assert.doesNotMatch(productTable(sample,false,false),/data-price-cents|Satış fiyatı|15123/);
 assert.match(productTable({...sample,items:[{...row,priceCents:null}]},false,true),/Doğrulanamadı/);
});
test('unknown sales, stale snapshots and partial coverage never imply a verified empty store',()=>{
 const empty={...sample,items:[]};
 assert.match(productTable(empty,false,true),/stoklu ürün bulunamadı/);
 assert.match(productTable({...empty,unverifiedCount:5},false,true),/satış durumu doğrulanamadı/);
 assert.match(productTable({...empty,complete:false},false,true),/tamamlanmadı/);
 assert.match(productTable({...empty,ready:false},false,true),/katalog henüz doğrulanamadı/);
 assert.doesNotMatch(productTable({...sample,filter:'unknown'},false,true),/Satışa açık/);
});
