'use strict';
const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm');
const {cartExtras,tagCheckout}=require('./campaigns.cjs');
test('Only registered attribution labels go to checkout',()=>{
 const out=new URL('https://example.invalid/?site=original');
 const rules={tracking:[{code:'FI1'}],ads:[{source:'Ocak'}]};
 tagCheckout(out,new URLSearchParams('campaign=other&site=wrong&access=secret'),rules);
 assert.equal(out.search,'?site=original');
 tagCheckout(out,new URLSearchParams('campaign=FI1&utm_source=Ocak&email=example'),rules);
 assert.equal(out.search,'?site=original&campaign=FI1&utm_source=Ocak');
});
test('Recommendations exclude unknown stock, duplicate, unavailable and basket items',()=>{
 const view=vm.runInNewContext('('+cartExtras.toString()+')',{money:n=>n+'kr',e:s=>s,grid:(_,p)=>p.map(x=>'['+x.key+']').join('')});
 const products=['x','y','z','a','b'].map(key=>({key,priceCents:1200,soldOut:key==='b'}));
 const model={products,items:new Map(products.map(p=>[p.key,p])),data:{stockFlags:{x:true,y:true,z:true,b:true}},s:{}};
 const state={cart:new Map([['x',1]]),viewed:['x','z','a']};
 assert.equal(view(model,state,1200),'');
 model.s.modules={cartProducts:[{product:'y'}],checkoutProducts:[{product:'y'}],freeShipping:[{threshold:2000}]};
 assert.deepEqual(view(model,state,1200).match(/\[.\]/g),['[y]','[z]']);
 assert.match(view(model,state,1200,true),/800kr/);
 assert.doesNotMatch(view(model,state,1200,true),/\[.\]/);
 assert.match(view(model,state,2000),/ulaştınız/);
 assert.equal(view(model,{cart:new Map()},0),'');
});
