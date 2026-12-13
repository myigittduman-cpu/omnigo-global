import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

test('uygulama yönetimi ve oluşturucu geniş, sabit ve responsive bir pencere kullanır',()=>{
 const settings=fs.readFileSync(new URL('../public/settings-layout.css',import.meta.url),'utf8');
 const builder=fs.readFileSync(new URL('../public/application-page-builder.css',import.meta.url),'utf8');
 assert.match(settings,/width:min\(1400px,calc\(100vw - 32px\)\)/);
 assert.match(settings,/transition:none;transform:none/);
 assert.match(builder,/grid-template-rows:auto minmax\(0,1fr\) auto/);
 assert.match(builder,/\[data-page-editor-host\]\{[^}]*overflow:auto/);
 assert.match(builder,/@media\(max-width:760px\)/);
});

test('ayar kartları sağa taşmadan tek alanda düzenlenir',()=>{
 const settings=fs.readFileSync(new URL('../public/settings-layout.css',import.meta.url),'utf8');
 assert.match(settings,/\.customer-action-grid\{\s*grid-template-columns:repeat\(4,minmax\(0,1fr\)\)/);
 assert.match(settings,/\.customer-action:hover svg\{transform:none\}/);
 assert.match(settings,/@media\(max-width:480px\)\{\s*[^{}]+\.customer-action-grid\{grid-template-columns:minmax\(0,1fr\)/);
 assert.match(settings,/\.settings-section-heading::after\{\s*content:"";flex:1 0 24px;block-size:1px/);
 assert.doesNotMatch(settings,/\.settings-nav/);
});
