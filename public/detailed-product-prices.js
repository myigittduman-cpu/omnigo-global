import {api} from './api.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';

const scale=1000000;
const toLira=(amount,rate)=>amount===null?null:Number((BigInt(amount)*BigInt(rate)+500000n)/1000000n);
const lira=value=>'₺'+displayMoneyAmount(value);

function rateUnits(value){
 const raw=value.trim().replace(',','.');
 if(!/^\d{1,5}(?:\.\d{1,6})?$/.test(raw))throw new Error('Bir birim dövizin TL karşılığını girin.');
 const [whole,fraction='']=raw.split('.');
 const units=Number(whole)*scale+Number(fraction.padEnd(6,'0'));
 if(units<1||units>10000000000)throw new Error('Kur izin verilen aralığın dışında.');
 return units;
}

export function previewListingPrice(read,provider){
 let field='price-'+provider;
 try{
  const entered=read(field);
  if(!entered)field='salePrice';
  const price=parseMoneyAmount(read(field),{optional:true});
  field='rate';
  const units=read('currency')==='TRY'?scale:rateUnits(read('rate'));
  if(price===null)return {cents:null};
  let cents=toLira(price,units);
  const type=read('discountType');
  if(provider==='n11'&&type&&type!=='none'){
   field='discountValue';
   const value=parseMoneyAmount(read(field),{rate:type==='percent'});
   const final=type==='percent'?Math.round(cents*(10000-value)/10000):
    type==='amount'?cents-toLira(value,units):toLira(value,units);
   if(!value||final<=0||final>cents)return {field,error:'n11 indirim değerini kontrol edin'};
   cents=final;
  }
  field='criticalPrice';
  const critical=toLira(parseMoneyAmount(read(field),{optional:true}),units);
  if(critical!==null&&cents<critical)return {field:'price-'+provider,error:'Satış fiyatı kritik fiyatın altında'};
  return {cents};
 }catch(error){
  return {field,error:error.message};
 }
}

export function bindDetailedPrices(form,{endpoint,alive,signal,channels}){
 const fields=form.elements,currency=fields.currency,rate=fields.rate,discount=fields.discountType;
 const rateGroup=form.querySelector('[data-rate-fields]'),discountGroup=form.querySelector('[data-discount-field]');
 const quote=form.querySelector('[data-rate-status]'),output=form.querySelector('[data-price-preview]');
 const refresh=form.querySelector('[data-refresh-rate]');
 let revision=0,suggested=null;
 const money=name=>parseMoneyAmount(fields.namedItem(name).value,{optional:true});
 function values(){
  const code=currency.value,units=code==='TRY'?scale:rateUnits(rate.value);
  const common=money('salePrice'),type=discount.value;
  const value=type==='none'?0:parseMoneyAmount(fields.discountValue.value,{rate:type==='percent'});
  if(type==='percent'&&(value<=0||value>=10000))throw new Error('n11 indirim oranı 0 ile 100 arasında olmalı.');
  const prices=Object.fromEntries(channels().map(({id})=>[id,money('price-'+id)??common]));
  return {currency:code,rateUnits:units,rateDate:suggested?.rateUnits===units?suggested.date:null,
   purchaseCents:money('purchasePrice'),criticalPriceCents:money('criticalPrice'),prices,n11Discount:{type,value}};
 }
 function preview(){
  const foreign=currency.value!=='TRY',withDiscount=discount.value!=='none';
  rateGroup.hidden=!foreign;rate.required=foreign;
  fields.discountValue.required=withDiscount;discountGroup.hidden=!withDiscount;
  output.textContent='';
  if(!foreign&&!withDiscount)return;
  try{
   const data=values(),notes=[];
   if(foreign){
    const shared=money('salePrice'),inLira=toLira(shared,data.rateUnits);
    if(inLira!==null)notes.push('Ortak satış fiyatı '+lira(inLira));
    const purchase=toLira(data.purchaseCents,data.rateUnits);
    if(purchase!==null)notes.push('Alış fiyatı '+lira(purchase));
   }
   const price=toLira(data.prices.n11??null,data.rateUnits);
   if(price!==null&&withDiscount){
    const value=data.n11Discount.value;
    const final={amount:price-toLira(value,data.rateUnits),
     percent:Math.round(price*(10000-value)/10000),sale_price:toLira(value,data.rateUnits)}[data.n11Discount.type];
    notes.push(final>0&&final<=price?'n11 satış fiyatı '+lira(final)+' · Liste '+lira(price):'n11 indirim değerini kontrol edin.');
   }
   output.textContent=notes.join(' · ');
  }catch{}
 }
 async function loadRate(){
  const code=currency.value;
  if(code==='TRY')return;
  const request=++revision;
  refresh.disabled=true;quote.textContent='TCMB satış kuru okunuyor…';
  try{
   const path=endpoint('/publication-exchange-rate');
   const found=await api(path+(path.includes('?')?'&':'?')+'currency='+encodeURIComponent(code),'GET',undefined,{signal});
   if(!alive()||request!==revision||code!==currency.value)return;
   if(found.currency!==code||!Number.isInteger(found.rateUnits)||!found.date)throw new Error('TCMB kuru doğrulanamadı.');
   suggested=found;
   rate.value=(found.rateUnits/scale).toLocaleString('tr-TR',{useGrouping:false,maximumFractionDigits:6});
   quote.textContent=found.date.split('-').reverse().join('.')+' tarihli TCMB döviz satış kuru';
   rate.dispatchEvent(new Event('change',{bubbles:true}));
   preview();
  }catch(error){if(alive()&&request===revision)quote.textContent=error.message;}
  finally{if(alive()&&request===revision)refresh.disabled=false;}
 }
 currency.onchange=()=>{
  ++revision;suggested=null;rate.value='';quote.textContent='';refresh.disabled=false;
  preview();
  if(currency.value!=='TRY')void loadRate();
 };
 rate.oninput=()=>{++revision;suggested=null;quote.textContent='Girilen kur kullanılacak.';refresh.disabled=false;preview();};
 discount.onchange=()=>{fields.discountValue.value='';preview();};
 refresh.onclick=()=>void loadRate();
 form.addEventListener('input',event=>{
  if(event.target.matches('[name=discountValue],[name=salePrice],[name=purchasePrice],[name^=price-]'))preview();
 },{signal});
 preview();
 return {values,preview};
}
