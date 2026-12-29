import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

test('Workspace tabs retain existing back handlers in full pages, root dialogs and child dialogs',()=>{
 const css=readFileSync(new URL('../public/workspace-tabs.css',import.meta.url),'utf8');
 const header=css.slice(0,css.indexOf('nav.workspace-tabbar'));
 assert.match(header,/\.workspace-content-actions > \[data-workspace-heading\],\s*[^{}]*dialog[^{}]*\[data-workspace-page\]\[open\] > \[data-workspace-heading\]\{[^]*?--workspace-back-width/);
 assert.match(header,/:is\(\[data-workspace-page-back\],\[data-full-page-back\]\):not\(\[hidden\]\)\{\s*display:inline-flex!important/);
 for(const rule of header.matchAll(/([^{}]+)\{\s*display:none!important/g)){
  assert.doesNotMatch(rule[1],/\[data-workspace-heading\]\s*(?:,|$)|\[data-workspace-page-back\]/);
 }
});
