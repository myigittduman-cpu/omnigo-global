const files={
 'yurtici':'yurtici.jpg','yurticikargo':'yurtici.jpg',
 'aras':'aras.jpg','araskargo':'aras.jpg',
 'hepsijet':'hepsijet.jpg','hepsijetxl':'hepsijet.jpg',
 'surat':'surat.jpg','suratkargo':'surat.jpg',
 'kolaygelsin':'kolaygelsin.jpg',
 'trendyolexpress':'trendyolexpress.jpg','tex':'trendyolexpress.jpg',
 'ptt':'ptt.jpg','pttkargo':'ptt.jpg',
 'ups':'ups.jpg','upskargo':'ups.jpg',
 'dhlecommerce':'dhlecommerce.png','dhl':'dhl.jpg','dhlexpress':'dhl.jpg',
 'fedex':'fedex.jpg','aramex':'aramex.jpg',
 'horoz':'horoz.svg','horozlojistik':'horoz.svg','horozkargo':'horoz.svg','horozlogistics':'horoz.svg',
 'ceva':'ceva.svg','cevalojistik':'ceva.svg','cevalogistics':'ceva.svg','cevakargo':'ceva.svg',
 'mng':'dhlecommerce.png','mngkargo':'dhlecommerce.png',
};

export function carrierLogoFile(carrier){
 if(typeof carrier!=='string')return null;
 const key=carrier.toLocaleLowerCase('tr-TR').normalize('NFD').replace(/\p{M}/gu,'')
  .replaceAll('ı','i').replace(/[^a-z0-9]/g,'').replace(/marketplace$/,'');
 const file=files[key]??(/^(horoz|ceva)(lojistik|logistics)?(kargohizmetleri|tasimacilik|kargo|ticaret|as)/.test(key)?files[key.startsWith('horoz')?'horoz':'ceva']:null);
 return file?'carrier-'+file:null;
}

export function deliveryCarrierLogo(logos,carrier){
 return logos?.get(carrierLogoFile(carrier));
}

export function primaryDeliveryCarrierLogo(logos,labels){
 const carriers=(labels??[]).map(label=>label.carrier).filter(Boolean);
 const files=new Set(carriers.map(carrierLogoFile));
 return files.size===1?logos?.get(files.values().next().value):null;
}
