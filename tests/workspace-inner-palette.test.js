import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const css=readFileSync(new URL('../public/workspace-layout-refinements.css',import.meta.url),'utf8');
const home=readFileSync(new URL('../public/workspace-home.css',import.meta.url),'utf8');
const palette=css.split('/* Inner surfaces reuse')[1];

test('inner palette is scoped to classic screen surfaces and contains colors only',()=>{
 assert.match(palette,/@media screen and \(forced-colors:none\)/);
 assert.match(palette,/html:root\[data-theme=classic-navy\] body:has\(#app .workspace\)/);
 assert.match(palette,/#app .workspace > .main,dialog:not\(#webUpdateDialog,.mandatory-update-dialog\)/);
 assert.ok(palette.includes('&#dialog:not([style*="background"],[class*="print"],[class*="update"]){background-image:none!important}'));
 assert.doesNotMatch(palette,/data-home-hub|\.home-card|@media print|url\(/);
 const properties=[...palette.matchAll(/^\s*([\w-]+):[^\n]+;/gm)].map(match=>match[1]);
 assert.ok(properties.length>20);
 for(const key of properties)assert.match(key,/^(?:--[\w-]+|background-color|background-image|border-color|color)$/);
});

test('inner panels share the launcher gold and gradient, preserving stateful controls',()=>{
 const gold=home.match(/--home-gold:([^;]+);/)[1];
 assert.ok(palette.includes('--inner-gold:'+gold+';'));
 for(const color of ['#131a27','#212c3d','#222d3e','#2b374b','#3f4c60'])assert.ok(palette.includes(color));
 assert.ok(palette.includes(home.match(/linear-gradient\(120deg,var\(--home-shine\),var\(--home-surface\)\)/)[0].replace('--home-shine','--inner-shine').replace('--home-surface','--inner-card')));
 for(const selector of ['[data-workspace-heading]','.dialog-head','.report-filter','.orders-filters','.health-card','.workspace > .topbar','.corporate-table','[data-status]','[aria-invalid=true]','[data-marketplace-status]'])assert.ok(palette.includes(selector));
});
