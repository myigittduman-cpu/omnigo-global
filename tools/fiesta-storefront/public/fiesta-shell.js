export const fiestaSite='911adc486e89d8de30d32593c3d41066';
const head=`<meta name="theme-color" content="#101a2c">
<meta name="description" content="Fiesta Ankastre mutfak ürünlerini karşılaştırın. Ankastre, soğutucu, eviye ve batarya modellerini Kayseri showroomumuzda inceleyin.">
<link rel="icon" href="./fa261230-fiesta-fa.svg">
<link rel="preload" href="./fa261230-inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="./fa261230-inter-latin-ext-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="./fa261230-store.css">
<link rel="stylesheet" href="./fiesta-checkout.css">`;
const body='<div id="app"><div id="mast"></div><main tabindex="-1"></main><div id="end"></div></div><dialog aria-label="Mağaza paneli"></dialog><div role="status"></div>';

export function fiestaPreview(product){
 const item=/^[a-f0-9]{64}$/.test(product||'')?' data-product="'+product+'"':'';
 return `<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Fiesta Ankastre</title>${head}</head><body data-preview${item}>${body}<script src="./fiesta-store.js" type="module"></script></body></html>`;
}

export async function mountFiesta(){
 document.title='Fiesta Ankastre';
 document.head.querySelector('link[href="./website-site.css"]')?.remove();
 document.head.insertAdjacentHTML('beforeend',head);
 document.body.innerHTML=body;
 document.documentElement.classList.add('inside');
 await import('./fiesta-store.js');
}

