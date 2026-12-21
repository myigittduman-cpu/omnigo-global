import test from 'node:test';
import assert from 'node:assert/strict';
import {tableSizeControl} from '../public/table-size.js';
import {marketplacePages} from '../public/marketplace-status-view.js';
import {paginate} from '../public/demo/record-filters.js';

test('Page size choices remain stable across changes and keep the original default',()=>{
 for(const original of [3,8,10,15,20,25,50]){
  for(const n of [original,20,50,100]){
   const html=tableSizeControl(n,original);
   assert.match(html,/select data-table-size aria-label=/);
   assert.deepEqual([...html.matchAll(/option value="(\d+)"/g)].map(m=>Number(m[1])),[...new Set([original,20,50,100])].sort((a,b)=>a-b));
   assert.ok(html.includes('value="'+n+'" selected'));
  }
 }
});

test('Marketplace status pager and demo records agree for a partial last page',()=>{
 const items=Array.from({length:291},(_,i)=>i);
 for(const size of [20,50,100]){
  const result=[];
  for(let page=0;page<Math.ceil(items.length/size);page++){
   const data=paginate(items,new URLSearchParams({page,pageSize:size}),10);
   result.push(...data.items);
   const markup=marketplacePages(data);
   assert.ok(markup.includes('data-comparison-page="'+page+'"'));
   assert.ok(markup.includes('value="'+size+'" selected'));
  }
  assert.deepEqual(result,items);
 }
});
