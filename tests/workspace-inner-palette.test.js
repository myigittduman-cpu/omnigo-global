import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const css=readFileSync(new URL('../public/workspace-layout-refinements.css',import.meta.url),'utf8');
const home=readFileSync(new URL('../public/workspace-home.css',import.meta.url),'utf8');
test('narrow screens keep scrollable returns and connection tables with visible headers',()=>{
 for(const [file,table,wrap] of [['returns','return-table','return-table-wrap'],['reporting','health-matrix','report-table-scroll']]){
  const source=readFileSync(new URL('../public/'+file+'.css',import.meta.url),'utf8');
  const screen=source.split('@media print and')[0];
  assert.ok(screen.includes('.'+wrap+'{min-width:0;max-width:100%;overflow-x:auto;'));
  assert.ok(screen.includes('.'+table+'{min-width:'));
  assert.ok(!screen.includes('.'+table+' thead{position:absolute'));
  assert.ok(!screen.includes('.'+table+' thead {position:absolute'));
 }
 assert.ok(css.includes('.health-matrix-detail:not([hidden])'));
 assert.ok(css.includes('tr[data-shipment-row][class=""]:not(:hover,[aria-selected=true],[data-status])'));
});

const palette=css.split('/* Inner surfaces reuse')[1];

test('inner palette is scoped to classic screen surfaces and contains colors only',()=>{
 assert.match(palette,/@media screen and \(forced-colors:none\)/);
 assert.match(palette,/html:root\[data-theme=classic-navy\] body:has\(#app .workspace\)/);
 assert.match(palette,/#app .workspace > .main,dialog:not\(#webUpdateDialog,.mandatory-update-dialog\)/);
 assert.ok(palette.includes('&#dialog:not([style*="background"],[class*="print"],[class*="update"]){background-image:none!important}'));
 assert.doesNotMatch(palette,/data-home-hub|\.home-card|@media print|url\(/);
 const properties=[...palette.matchAll(/^\s*([\w-]+):[^\n]+;/gm)].map(match=>match[1]);
 assert.ok(properties.length>20);
 for(const key of properties)assert.match(key,/^(?:--[\w-]+|background-color|background-image|border-color|box-shadow|color)$/);
});

test('inner panels share the launcher gold and gradient, preserving stateful controls',()=>{
 const gold=home.match(/--home-gold:([^;]+);/)[1];
 assert.ok(palette.includes('--inner-gold:'+gold+';'));
 for(const color of ['#131a27','#212c3d'])assert.ok(palette.includes(color));
 assert.ok(palette.includes(home.match(/linear-gradient\(120deg,var\(--home-shine\),var\(--home-surface\)\)/)[0].replace('--home-shine','--inner-shine').replace('--home-surface','--inner-card')));
 for(const selector of ['[data-workspace-heading]','.dialog-head','.report-filter','.orders-filters','.health-card','.workspace > .topbar','.corporate-table','[data-status]','[aria-invalid=true]','[data-marketplace-status]'])assert.ok(palette.includes(selector));
});

test('stock and dialog surfaces follow the same home tokens and featured pattern',()=>{
 for(const name of ['surface','shine','line','text','muted']){
  const value=home.match(new RegExp('--home-'+name+':([^;]+);'))[1];
  assert.ok(palette.includes('--inner-'+(name==='surface'?'card':name)+':'+value.replace('--home-surface','--inner-card')+';'));
 }
 assert.ok(palette.includes(home.match(/background:(repeating-radial-gradient[^;]+);color:#25303c/)[1]));
 for(const key of ['.stock-menu-group','.delivery-search','.calendar-day','.payment-day-dialog','.admin-login-surface','.management-module-card','.portal-calendar','.listing-sale-table','.inventory-card-action-list[popover]'])assert.ok(palette.includes(key));
});

test('overview expands lone summaries and adapts measures to card width',()=>{
 assert.match(css,/\[data-overview-sections\] > \.stats:has\(> \.stat:only-child\)\s*\{\s*grid-template-columns:minmax\(0,1fr\)/);
 assert.match(css,/\.stat:has\(> \.turnover-card-rows\)[^}]+grid-column:1\/-1/);
 assert.match(css,/@container \(max-width:370px\)[\s\S]*?flex-basis:100%/);
 assert.match(css,/html:root:not\(\[data-font-size=large\],\[data-font-size=larger\]\)[^{]*\{\s*--workspace-title-size:clamp/);
});

test('menu shortcuts keep their lift and use four static gold corners',()=>{
 const stock=css.split('/* Keep the stock shortcut arrow')[1].split('/* Inner surfaces reuse')[0];
 assert.match(stock,/prefers-reduced-motion:no-preference/);
 assert.match(stock,/not\(\[data-reduced-motion=true\]\)/);
 assert.match(stock,/btn:enabled:not\(\[aria-busy=true\],\[aria-disabled=true\]\)/);
 assert.match(stock,/translate:0 -2px/);
 const corners=home.split('/* Static accents')[1].split('.inventory-connection-snapshot')[0];
 for(const target of ['.stock-menu','.home-card','[data-home-market]','.top-actions'])assert.ok(corners.includes(target));
 for(const edge of ['top left','top right','bottom left','bottom right'])assert.ok(corners.includes('radial-gradient(circle at '+edge+',var(--corner-gold))'));
 assert.match(corners,/mask-composite:exclude/);
 assert.doesNotMatch(corners,/animation:|conic-gradient/);
 assert.doesNotMatch(home,/home-rim-pass|home-rim-angle/);
 assert.doesNotMatch(stock,/animation:/);
});

test('home heading and daily highlights respect both motion settings',()=>{
 for(const name of ['daily-rim-pulse','home-heading-glint']){
  const rule=home.slice(0,home.indexOf('animation:'+name)).split('@media').at(-1);
  assert.match(rule,/prefers-reduced-motion:no-preference/);
  assert.match(rule,/forced-colors:none/);
  assert.match(rule,/not\(\[data-reduced-motion=true\]\)/);
 }
 assert.match(home,/\.home-daily-rim\{display:none\}/);
 assert.match(home,/pointer-events:none;[^}]*animation:daily-rim-pulse [\d.]+s ease-in-out infinite/);
 assert.doesNotMatch(home,/daily-rim-orbit|stroke-dashoffset/);
 assert.match(home,/animation:home-heading-glint 10s linear infinite/);
});

test('shared page gutters, pill actions and scrolling search surfaces stay coordinated',()=>{
 assert.ok(home.includes('--edge:var(--workspace-gutter,'));
 assert.ok(css.includes('--heading-inset:var(--workspace-gutter)'));
 assert.match(css,/dialog#dialog\[data-workspace-page\]\[open\][^{]* > \.dialog-body\{\s*flex:1 0 auto;min-block-size:auto;max-block-size:none/);
 assert.match(palette,/&\[data-workspace-page\][^{]*\{\s*background-color:var\(--inner-card\)!important/);
 assert.match(palette,/& input:is\(\[type=search\][^{]*\{\s*background-color:var\(--inner-shine\)/);
 assert.match(palette,/form\[role=search\][^{]*\{\s*background-color:var\(--inner-shine\)/);
 assert.match(css,/border-radius:999px!important;[^}]*background:linear-gradient/);
 assert.match(home,/prefers-reduced-motion:no-preference\) and \(forced-colors:none\)\{\s*html:not\(\[data-reduced-motion=true\]\) \.inventory-connection-snapshot[^@]*animation:home-caption-glint 1\.2s/);
});

test('gold navigation pills use dark ink and dynamic menus share the portal font',()=>{
 assert.ok(css.includes('color:#172237!important;-webkit-text-fill-color:currentColor!important'));
 assert.doesNotMatch(css,/workspace-page-title,[^}]*data-full-page-back[^}]*color:var\(--inner-gold\)/);
 assert.ok(css.includes('.custom-pages,.page-builder-workspace)>nav button'));
 assert.ok(css.includes('font:500 var(--portal-menu-size)/1.35 var(--corporate-font)'));
 assert.ok(css.includes('font:400 var(--portal-copy-size)/1.45 var(--corporate-font)'));
 assert.ok(home.includes('stroke-width:1px;stroke-linecap:round'));
});
