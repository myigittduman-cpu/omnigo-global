import assert from 'node:assert/strict';
import test from 'node:test';
import {readFileSync} from 'node:fs';
import {customerNotificationSettings} from '../public/customer-notifications.js';

test('notification rows also fit older store markup without a recipient or inline row count',()=>{
 const css=readFileSync(new URL('../public/notification-audiences.css',import.meta.url),'utf8');
 const view=customerNotificationSettings({pages:{},notifications:{}});
 const counts=[...view.matchAll(/<section aria-label="[^"]+"><h4>([\s\S]*?)<\/section>/g)]
  .map(match=>match[1].split('<fieldset').length);
 assert.deepEqual(counts,[9,9]);
 assert.doesNotMatch(css,/var\(--notification-rows\)/);
 assert.match(css,/grid-template-rows:repeat\(9,auto\)/);
 assert.match(css,/:nth-child\(10\).*\{\s*grid-template-rows:repeat\(10,auto\)/);
 assert.match(css,/:not\(:has\(> section > :nth-child\(11\)\)\) > section\s*\{\s*grid-row:1\/-1;\s*grid-template-rows:subgrid/);
 assert.match(css,/@media \(max-width:900px\)[\s\S]*grid-template-columns:minmax\(0,1fr\)/);
});

import {permissionDirectoryReturn} from '../public/permission-user-directory.js';
test('return from another store keeps the preview bound to the edited membership',()=>{
 const source={scope:'all',page:2,changed:true,preview:{company:4,id:'9'}};
 const result=permissionDirectoryReturn({companyId:2,id:7},source);
 assert.equal(result.companyId,2);
 assert.deepEqual(result.directoryState,{...source,preview:{company:2,id:'7'}});
 assert.equal(source.preview.company,4);
});
