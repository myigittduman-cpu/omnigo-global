import test from 'node:test';
import assert from 'node:assert/strict';
import {deliveryFields} from '../public/delivery-fields.js';
import {createDeliveryWorkbook} from '../public/delivery-workbook.js';
import {Workbook} from '../public/vendor/report-xlsx-070.js';
import {bindDeliveryTracking} from '../public/delivery-tracking.js';

test('Şehir dışı teslimat evrakında gönderici telefonu mağazadan bağımsızdır',()=>{
 const order={phone:'0500 000 00 01'};
 for(const sender of [{name:'Mağaza A',phone:'0500 000 00 02'},{name:'Mağaza B'}]){
  const fields=new Map(deliveryFields(order,sender));
  assert.equal(fields.get('Gönderici Adı'),sender.name);
  assert.equal(fields.get('Gönderici Telefon'),'0 554 898 27 77');
  assert.equal(fields.get('Ev/Cep Telefonu'),order.phone);
 }
});

test('Evrak ve Excel aynı sekiz haneli kodu metin olarak korur',async()=>{
 const order={provider:'n11',city:'Ankara',orderNumber:'ORDER-1',deliveryCode:'00123456',products:[{sku:'SKU',title:'Test ürünü',quantity:1}]};
 assert.deepEqual(deliveryFields(order).slice(8),[['Takip Numarası','00123456']]);
 const workbook=new Workbook();
 const blob=await createDeliveryWorkbook({company:{name:'Örnek Mağaza'},city:'Ankara',orders:[order]},{});
 await workbook.xlsx.load(await blob.arrayBuffer());
 const sheet=workbook.getWorksheet('n11');let found=false,foundPhone=false;
 sheet.eachRow(row=>row.eachCell(cell=>{
  if(cell.value==='00123456'){found=true;assert.equal(cell.numFmt,'@');}
  if(cell.value==='0 554 898 27 77')foundPhone=true;
  assert.ok(!cell.hyperlink);
 }));
 assert.ok(found);
 assert.ok(foundPhone);
 assert.ok(!deliveryFields({...order,deliveryCode:undefined}).some(([label])=>label==='Takip Numarası'));
});

function fixture(){
 const handlers={},elements={};
 const form={elements:{code:{value:'00123456'}},reportValidity:()=>true,
  querySelector:()=>elements.button,addEventListener:(name,fn)=>{handlers[name]=fn;},
  setAttribute(){},removeAttribute(){}};
 for(const id of ['tracking-feedback','tracking-result','result-code','result-status','result-detail','close-result','new-query'])elements[id]={textContent:'',hidden:true,dataset:{}};
 const dialog=elements['tracking-result'],progress={};
 Object.assign(form.elements.code,{focus(){},select(){}});
 Object.assign(dialog,{open:false,querySelectorAll:()=>[],querySelector:()=>progress,
  showModal(){this.open=true;},addEventListener(name,fn){this[name+'Handler']=fn;},
  close(value){this.returnValue=value;this.open=false;this.closeHandler();}});
 elements.button={disabled:false};
 return {elements,handlers,form,root:{querySelector:selector=>selector==='#tracking-form'?form:elements[selector.slice(1)]}};
}

test('Web takibi yalnız Enter/Ara gönderiminde çalışır, kodu URL veya oturuma yazmaz',async()=>{
 const f=fixture();let calls=0;
 bindDeliveryTracking(f.root,async(url,options)=>{
  calls++;assert.equal(url,'/api/delivery-tracking');assert.equal(options.method,'POST');assert.equal(options.credentials,'omit');
  assert.deepEqual(JSON.parse(options.body),{code:'00123456'});
  return {ok:true,json:async()=>({code:'00123456',status:'delivered',statusLabel:'Teslim edildi'})};
 });
 assert.equal(calls,0);assert.deepEqual(Object.keys(f.handlers),['submit']);
 await f.handlers.submit({preventDefault(){}});
 assert.equal(calls,1);assert.equal(f.elements['result-code'].textContent,'00123456');
 assert.equal(f.elements['result-status'].textContent,'Teslim edildi');assert.equal(f.elements['tracking-result'].open,true);
 assert.equal(f.elements.button.disabled,false);
});

test('Hatalı kod ve başarısız sorgu eski teslimat sonucunu göstermez',async()=>{
 const f=fixture();let calls=0;
 bindDeliveryTracking(f.root,async()=>{calls++;return {ok:false,json:async()=>({error:'Teslimat kodu bulunamadı.'})};});
 f.form.elements.code.value='123';await f.handlers.submit({preventDefault(){}});assert.equal(calls,0);
 f.form.elements.code.value='00123456';await f.handlers.submit({preventDefault(){}});
 assert.equal(f.elements['tracking-result'].open,false);assert.equal(f.elements['tracking-feedback'].textContent,'Teslimat kodu bulunamadı.');
 assert.equal(f.elements.button.disabled,false);
});

test('New search clears the previous code and hides the result dialog',async()=>{
 const f=fixture();
 bindDeliveryTracking(f.root,async()=>({ok:true,json:async()=>({code:'00123456',status:'review',statusLabel:'Kontrol ediliyor'})}));
 await f.handlers.submit({preventDefault(){}});
 const dialog=f.elements['tracking-result'];
 assert.equal(dialog.open,true);
 assert.equal(dialog.querySelector('ol').hidden,true);
 f.elements['new-query'].onclick();
 assert.equal(dialog.open,false);
 assert.equal(f.form.elements.code.value,'');
 assert.equal(f.elements['result-code'].textContent,'');
});

test('Only Vizyona shows the tracking link; carrier stores omit the code and link from PDF and Excel',async()=>{
 const {createDeliveryPdf}=await import('../public/delivery-pdf.js');
 const order={provider:'n11',orderNumber:'A',deliveryCode:'00123456',products:[{sku:'SKU',title:'Test',quantity:1}]};
 for(const [companyId,slug] of [[1,'vizyona'],[2,'terzioglushop'],[4,'fiestaankastre']]){
  const url='https://takip.omnigoglobal.com/'+slug;
  const snapshot={companyId,company:{name:'Test'},city:'Ankara',orders:[order]};
  const fields=deliveryFields(order,{},companyId);
  if(companyId===1)assert.deepEqual(fields.slice(8).map(row=>row[1]),[order.deliveryCode,url]);
  else assert.equal(fields.length,8);
  const xlsx=await createDeliveryWorkbook(snapshot,{});
  const book=new Workbook();await book.xlsx.load(await xlsx.arrayBuffer());
  const sheet=book.worksheets[0];let linkRow=0;
  sheet.eachRow(row=>{if(row.getCell(3).hyperlink===url)linkRow=row.number;});
  if(companyId===1){assert.ok(linkRow>1);assert.equal(sheet.getRow(linkRow-1).getCell(3).value,order.deliveryCode);}
  else assert.doesNotMatch(JSON.stringify(sheet.getSheetValues()),/00123456|takip\.omnigoglobal|Takip Numarası/);
  const pdf=createDeliveryPdf(snapshot,{n11:{}});
  const bytes=Buffer.from(await pdf.arrayBuffer());
  assert.equal(bytes.includes(Buffer.from('/URI ('+url+')')),companyId===1);
  if(companyId!==1)assert.equal(deliveryFields(order,{},String(companyId)).length,8);
 }
 assert.equal(deliveryFields(order,{},999).length,9);
 assert.equal(deliveryFields({...order,deliveryCode:null},{},1).length,8);
});
