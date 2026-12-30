import test from 'node:test';
import assert from 'node:assert/strict';
import {fiestaPreview,fiestaSite} from './public/fiesta-shell.js';
import {readFile} from 'node:fs/promises';

test('Fiesta preview shares the published assets and restricts product keys',()=>{
 const html=fiestaPreview('f'.repeat(64));
 assert.match(html,/data-preview data-product="f{64}"/);
 assert.doesNotMatch(fiestaPreview('"><img>'),/data-product|<img>/);
 for(const name of ['fa261230-store.css','fiesta-checkout.css','fiesta-store.js'])assert(html.includes(name));
 assert.match(fiestaSite,/^[a-f0-9]{32}$/);
});

test('Independent storefront bundle has a guarded entry point and a single card destination',async()=>{
 const read=file=>readFile(new URL('./public/'+file,import.meta.url),'utf8');
 const entry=await read('website-entry.js');
 assert(entry.includes('site===fiestaSite')&&entry.includes("import('./website-live.js')"));
 const checkout=await read('fiesta-checkout.js');
 assert(checkout.includes('if(preview||submitting')&&checkout.includes('submit.disabled=preview'));
 assert(checkout.includes('q.stockReady!==true')&&checkout.includes("form.action='/api/website-public/paytr-card'"));
 assert(!/card_number|merchantKey|merchantSalt|expiry_month|name="cvv"/.test(checkout));
 assert((await read('website.html')).includes('name="referrer" content="same-origin"'));
});

