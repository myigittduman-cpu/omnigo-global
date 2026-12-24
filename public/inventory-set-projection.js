// Round upward to the next kuruş, including for fractional percentages.
export function priceFloor(grossCents,costPoints,webCents,channelPoints){
 const positive=value=>Number.isSafeInteger(value)&&value>0&&value<=2000000000000;
 const valid=value=>Number.isSafeInteger(value)&&value>=0&&value<=10000;
 if(!positive(grossCents)||!valid(costPoints))return null;
 if(webCents!==null&&(!positive(webCents)||!valid(channelPoints)))return null;
 const raised=(amount,points)=>amount+Number((BigInt(amount)*BigInt(points)+9999n)/10000n);
 const minimum=raised(grossCents,costPoints);
 const target=webCents===null?null:raised(webCents,channelPoints);
 return {minimum,target,suggested:Math.max(minimum,target??0)};
}

/** One unit of each unique component, on one market, using integer kuruş. */
export function setProjection(cards,provider){
 const empty={quantity:null,priceCents:null,limiting:[]};
 if(cards.length<2||cards.length>20||cards.some(card=>!card?.key)||new Set(cards.map(card=>card.key)).size!==cards.length)return empty;
 const offers=cards.map(card=>card.markets[provider]);
 const quantity=offers.every(row=>Number.isSafeInteger(row?.quantity)&&row.quantity>=0)?Math.min(...offers.map(row=>row.quantity)):null;
 const price=offers.every(row=>Number.isSafeInteger(row?.priceCents)&&row.priceCents>0)?offers.reduce((sum,row)=>sum+row.priceCents,0):null;
 const limiting=quantity===null?[]:cards.filter((_,i)=>offers[i].quantity===quantity).map(card=>card.sku);
 return {quantity,priceCents:Number.isSafeInteger(price)?price:null,limiting};
}
