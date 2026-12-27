import assert from 'node:assert/strict';
import test from 'node:test';
import {dailyOrderFigures} from '../public/home-daily-orders.js';
import {money} from '../public/ui.js';

test('daily orders preserve unknown amounts and fill connected channels with zero recorded orders',()=>{
 const rows=[{channel:'n11',orders:2,grossCents:12549},{channel:'Trendyol',orders:1,grossCents:null}];
 const html=dailyOrderFigures({channels:rows,showAmounts:true},['n11','Trendyol','PTT AVM','Shopify']);
 assert(html.includes('<strong>3 sipariş · —</strong>'));
 assert(html.includes('2 · '+money(12549)));assert(html.includes('PTT AVM <b>0 · '+money(0)));
 assert(html.includes('<span data-daily-sales="positive">n11 <b>2'));
 assert(html.includes('<span data-daily-sales="zero">PTT AVM <b>0'));
 assert(html.includes('<span data-daily-sales="positive">Trendyol <b>1 · —'));
 assert(!html.includes('Shopify'));assert.equal(html.split('n11').length,2);
 assert(!dailyOrderFigures({channels:rows,showAmounts:false}).includes('₺'));
 const empty=dailyOrderFigures({channels:[],showAmounts:true});
 assert(empty.includes('<strong>0 sipariş · '+money(0)+'</strong>'));
});
