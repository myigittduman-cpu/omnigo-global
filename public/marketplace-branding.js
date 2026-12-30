import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
// Original artwork is kept intact. Wide marks use a separate presentation frame.
const brands={
 'Hepsiburada':{file:'hepsiburada-080.png',shape:'square'},
 'n11':{file:'n11-080.jpg',shape:'square'},
 'idefix':{file:'idefix-080.png',shape:'square'},
 'PTT AVM':{file:'pttavm-official-09118.svg',shape:'wide'},
 'Pazarama':{file:'pazarama-wordmark-20261031.jpg',shape:'wide'},
 'Koçtaş':{file:'koctas-classic-20261031.svg',shape:'wide'},
 'Vizyona Web':{file:'vizyona-web.webp',shape:'wide'},
 'Fiesta Web':{file:'fiesta-web.png',shape:'wide',framing:'fiesta-web'},
 'Shopify':{file:'shopify-primary.svg',shape:'wide'},
 'Teknosa':{file:'teknosa-080.jpg',shape:'wide'},
 'Trendyol':{file:'trendyol-provided-09144.webp',shape:'square',framing:'trendyol-app'},
 'Amazon Türkiye':{file:'amazon-tr-mark.png',shape:'wide'},
 'Çiçeksepeti':{file:'ciceksepeti-mark.png',shape:'wide'},
 'MediaMarkt Türkiye':{file:'mediamarkt-tr-mark.svg',shape:'wide'},
};
export const vizyonaWeb='Vizyona Web';
export const isVizyonaStore=company=>Number(company?.id)===1&&/^v[iİı]zyona$/iu.test(company.name?.trim()??'');
const xmlWeb=Object.freeze({id:'vizyona-web',label:vizyonaWeb,ordersPath:'/vizyona-web/orders'});
const fiestaWeb=Object.freeze({id:'website',label:'Fiesta Web',ordersPath:'/fiesta-web/orders'});
export function webChannel(company){
 if(isVizyonaStore(company))return xmlWeb;
 if(Number(company?.id)===4&&/^f[iİı]esta\s+ankastre$/iu.test(company.name?.trim()??''))return fiestaWeb;
 return null;
}
export const isWebLabel=name=>name===xmlWeb.label||name===fiestaWeb.label;
export const marketplaceBrand=name=>Object.hasOwn(brands,name)?brands[name]:null;
export function marketplaceLogo(name,label=name){
 const brand=marketplaceBrand(name);
 return brand?i18nHtml`<span class="marketplace-mark marketplace-mark--${brand.shape}${brand.framing?` marketplace-mark--${brand.framing}`:''}"><img src="assets/${brand.file}" alt="${label}" title="${label}" decoding="async"></span>`:'';
}

const orderBrands={
 hepsiburada:['Hepsiburada','dan'],n11:['n11','den'],idefix:['idefix','ten'],pttavm:['PTT AVM','den'],
 pazarama:['Pazarama','dan'],koctas:['Koçtaş','tan'],teknosa:['Teknosa','dan'],trendyol:['Trendyol','dan'],
 amazontr:['Amazon Türkiye','den'],amazon:['Amazon Türkiye','den'],ciceksepeti:['Çiçeksepeti','nden'],mediamarkt:['MediaMarkt Türkiye','den']
};
export const orderProviders=Object.freeze(Object.fromEntries(Object.entries(orderBrands).map(([key,[name]])=>[key,name])));
export function orderProviderSource(code){
 if(!Object.hasOwn(orderBrands,code))return 'Pazaryerinden';
 const [name,suffix]=orderBrands[code];
 return name+'’'+suffix;
}
