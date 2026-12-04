import test from 'node:test';
import assert from 'node:assert/strict';
import {customerCan} from '../public/customer-access.js';
import {content} from '../public/views.js';
test('Kapalı rapor menüsü erişim vermez ve eski veri HTML olarak çalışmaz',()=>{
 const state={user:{role:'client'},view:'reports',data:{reports:[{id:1,title:'<script>başlık</script>',content:'<img src=x onerror=alert(1)>',month:'2026-10',status:'published'}]}};
 const html=content(state);assert.match(html,/data-report="1"/);assert.doesNotMatch(html,/data-edit|data-add|<script>|<img src=x/);assert.match(html,/&lt;img/);
 for(const role of ['admin','client'])assert.equal(customerCan({...state,user:{role}},'reports'),false);
 assert.match(content({...state,data:{reports:[]}}),/Ekibiniz raporu yayımladığında/);
});
