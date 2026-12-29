import test from 'node:test';
import assert from 'node:assert/strict';
import {overviewSections} from '../public/overview-sections.js';
import {analysisShell} from '../public/report-view.js';

const workspace=(role='client')=>({
 company:1,month:'2026-12',user:{role,companyId:1},
 data:{company:{id:1,name:'VİZYONA'},channels:[{name:'n11',status:'active'}],
  workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
});

function pages(state){
 return [overviewSections({...state,view:'overview'},{summary:'Özet',sales:'Satışlar'}),
  analysisShell({...state,view:'analytics'})];
}

test('Vizyona website orders stay separate from report channels and sales totals',()=>{
 for(const role of ['admin','client']){
  const state=workspace(role);
  for(const page of pages(state)){
   assert.equal(page.match(/data-vizyona-web-orders/g)?.length,1);
   assert.match(page,/pazaryeri toplamlarına dahil değildir/);
   assert.match(page,/vizyona-web.webp/);
   if(page.includes('report-filter'))assert.match(page,/value="vizyona-web"/);
  }
  assert.deepEqual(state.data.channels,[{name:'n11',status:'active'}]);
  assert.doesNotMatch(analysisShell({...state,view:'shopify'}),/data-vizyona-web-orders/);
 }
});

test('Other stores, mismatched accounts, demos and missing order grants have no website action',()=>{
 for(const change of [
  state=>{state.company=4;state.data.company={id:4,name:'Fiesta Ankastre'};state.user.companyId=4;},
  state=>{state.user.companyId=2;},
  state=>{state.company=2;},
  state=>{state.demo=true;},
  state=>{state.data.publicDemo=true;},
  state=>{state.data.workspaceAccess.grants.orders.view=false;}
 ]){
  const state=workspace();
  change(state);
  for(const page of pages(state))assert.doesNotMatch(page,/data-vizyona-web-orders|web siparişleri/);
 }
});
test('Vizyona Web top products count only accepted items in the requested period',async()=>{
 const {webTopProducts}=await import('../public/overview-sections.js');
 const rows=['pending','approved','returned','completed','cancelled'].map(status=>({status,date:'2026-11-10',items:[{sku:'A',name:'Test',quantity:2}]}));
 assert.equal(webTopProducts(rows,'2026-11-01','2026-11-30')[0].quantity,4);
 assert.deepEqual(webTopProducts(rows,'2026-12-01','2026-12-31'),[]);
});
