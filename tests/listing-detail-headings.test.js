import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {transferProgressPanel} from '../public/marketplace-transfer-progress.js';

test('Gönderim sonuçları ve kanal düzenleme tabloları yalnız kendi kaydırma alanında başlık sabitler',async()=>{
 const source=file=>readFile(new URL('../public/'+file,import.meta.url),'utf8');
 const editor=await source('marketplace-listing-editor.js');
 const css=await source('marketplace-listing-editor.css');
 for(const [markup,wrapper] of [[transferProgressPanel,'transfer-progress-table'],[editor,'listing-editor-table']]){
  const fragment=markup.split('class="'+wrapper+' corporate-table-viewport"')[1]?.split('</table>')[0];
  assert.match(fragment,/<table class="corporate-table" data-local-sticky-head>\s*<thead>/);
  assert.ok(css.split('.listing-detail-body>:is(')[1].split(')')[0].includes('.'+wrapper));
 }
 assert.match(css,/\.listing-detail-body\{[^}]*display:flex;flex-direction:column/);
 assert.match(css,/\.listing-detail-body>:is\([^)]+\)\{[^}]*overflow:auto;isolation:isolate/);
 assert.match(css,/table\[data-local-sticky-head\]>thead\{[^}]*position:sticky!important;inset-block-start:0;z-index:[1-9]\d*;background:/);
});
