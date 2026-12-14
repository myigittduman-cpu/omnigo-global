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
};

export function carrierLogoFile(carrier){
 if(typeof carrier!=='string')return null;
 const key=carrier.toLocaleLowerCase('tr-TR').normalize('NFD').replace(/\p{M}/gu,'')
  .replaceAll('ı','i').replace(/[^a-z0-9]/g,'').replace(/marketplace$/,'');
 return Object.hasOwn(files,key)?'carrier-'+files[key]:null;
}

export function deliveryCarrierLogo(logos,carrier){
 return logos?.get(carrierLogoFile(carrier));
}
