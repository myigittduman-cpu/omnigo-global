const test=require('node:test'),assert=require('node:assert/strict');
test('Only explicit one-hop variants share distinct pictures, without overwriting covers',async()=>{
 const {applyVariantMedia}=await import('./variant-media.js');
 const items=new Map([['one',{imageKey:'A',galleryKeys:['photo'],cover:'thumb'}],['two',{imageKey:'B'}],['three',{imageKey:'C'}]]);
 const rows=[{product:'one',related:'two'},{product:'two',related:'three'}];
 const media={A:'a',B:'b',C:'c',photo:'detail'};
 applyVariantMedia(items,media,rows,{});
 assert(!items.get('two').additional);
 applyVariantMedia(items,media,rows,{childToParent:'on',parentToChild:'on',parentCover:'on'});
 assert.equal(items.get('one').cover,'thumb');
 assert.deepEqual(items.get('two').additional,['detail','a','c']);
 assert.deepEqual(items.get('three').additional,['b']);
 assert.deepEqual(items.get('one').additional,['b']);
});
