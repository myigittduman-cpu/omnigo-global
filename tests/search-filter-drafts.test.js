import test from 'node:test';
import assert from 'node:assert/strict';
import {readSearchFilters} from '../public/search-input.js';

for(const [page,fieldName,changed] of [
 ['Dosya Merkezi','query',{brand:'profilo',sort:'name_asc'}],
 ['Siparişler','query',{provider:'n11',province:'Ankara'}],
 ['İptal Talepleri','search',{provider:'n11',type:'cancellation',status:'pending'}],
])test(page+': filtre değişimi taslak aramayı uygulamaz; Enter/Ara uygular',context=>{
 context.mock.method(globalThis,'FormData',class {constructor(form){return new Map(Object.entries(form.values));}});
 const applied=Object.freeze({[fieldName]:'önceki arama'}),form={values:{[fieldName]:'henüz gönderilmedi',...changed}};
 const filtered=readSearchFilters(form,applied,{fieldName});
 assert.equal(filtered[fieldName],'önceki arama');
 for(const [key,value]of Object.entries(changed))assert.equal(filtered[key],value);
 assert.equal(form.values[fieldName],'henüz gönderilmedi');
 assert.equal(readSearchFilters(form,applied,{fieldName,commitSearch:true})[fieldName],'henüz gönderilmedi');
 form.values[fieldName]='';
 assert.equal(readSearchFilters(form,applied,{fieldName})[fieldName],'önceki arama','Taslağı silmek de filtre değişiminde uygulanmamalı');
 assert.equal(readSearchFilters(form,applied,{fieldName,commitSearch:true})[fieldName],'','Arama yalnız açık gönderimde temizlenmeli');
});

test('Yeni mağazanın filtreleri önceki mağazanın arama taslağını kullanmaz',context=>{
 context.mock.method(globalThis,'FormData',class {constructor(form){return new Map(Object.entries(form.values));}});
 const form={values:{query:'önceki mağazada kalan metin',provider:'n11'}};
 assert.deepEqual(readSearchFilters(form,{}),{query:'',provider:'n11'});
});
