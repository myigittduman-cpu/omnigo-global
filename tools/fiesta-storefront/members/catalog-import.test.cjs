'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs/promises');
const vm=require('node:vm');
const JSZip=require('jszip');

async function check(archive){
  const zip=await JSZip.loadAsync(await fs.readFile(archive),{checkCRC32:true});
  const [entry]=zip.file(/^admin\/ui\/panel-[a-f0-9]+\/website-batch\.js$/);
  assert(entry,'Expected a web panel package');
  const source=(await entry.async('string')).replace(/^import .+$/m,'const esc=String;').replaceAll('export ','');
  const api=vm.runInNewContext(source+'\n;({mergeProducts,mergeTables,exportTables,xmlData,galleryJobs})',{}, {timeout:2000});
  const catalog=Array.from({length:479},(_,i)=>({
    title:'Test '+i,sku:i<14?'':i<16?'AB':'Q'+i,key:(i+1).toString(16).padStart(64,'0'),
    description:'Ürün '+i,specifications:'Test',priceCents:i*101,categoryId:'first'
  }));
  const site={catalog,shop:{products:catalog.map(({key,categoryId})=>({key,categoryId})),
    categories:[{id:'first'},{id:'second'}],brands:[],pages:[]},richText:{'catalog.0.title':'Test 0','catalog.0.description':'Ürün 0'}};
  const [[name,columns,rows]]=api.exportTables(site,false);
  assert.equal(columns.length,7);
  assert(api.xmlData(catalog).includes('<webKey>'+catalog[0].key+'</webKey>'));
  const snapshot=structuredClone(site);
  api.mergeTables(site,new Map([[name,[columns,...rows.slice().reverse()]]]),false);
  assert.deepEqual(site,snapshot);
  const changes=rows.slice(0,16).map((row,index)=>row.map((v,i)=>i===4?'Detay '+index:i===3?'second':v));
  api.mergeProducts(site,changes);
  for(let i=0;i<changes.length;i++){
    assert.equal(site.catalog[i].description,'Detay '+i);
    assert.equal(site.shop.products[i].categoryId,'second');
  }
  assert.deepEqual(site.richText,{'catalog.0.title':'Test 0'});
  const old=rows[20].slice(0,6);
  old[4]='Eski şablon';
  api.mergeTables(site,new Map([[name,[columns.slice(0,6),old]]]),false);
  assert.equal(catalog[20].description,old[4]);
  for(const batch of [[rows[0].slice(0,6)],[rows[14].slice(0,6)],[rows[16],rows[16]],Array(1001).fill(rows[10])]){
    assert.throws(()=>api.mergeProducts(structuredClone(site),batch));
  }
  for(const index of [0,1,2,3,6]){
    const row=rows[22].slice();
    row[index]=index===2?'999':'unknown';
    assert.throws(()=>api.mergeProducts(structuredClone(site),[row]));
  }
  const image=name=>({name:name+'.webp',size:1234});
  const jobs=files=>api.galleryJobs(files.map(image),catalog,'sku');
  assert.equal(jobs(['web-'+catalog[0].key])[0].row,catalog[0]);
  assert.equal(jobs(['web-'+catalog[15].key+'__1'])[0].slot,1);
  assert.throws(()=>jobs(['AB']));
  assert.throws(()=>jobs(['Q22','web-'+catalog[22].key]));
  console.log('Verified 479 rows, legacy imports, duplicate and missing SKUs, immutable fields, formatting and image matches.');
}
check(process.argv[2]).catch(error=>{console.error(error.message.slice(0,350));process.exitCode=1;});
