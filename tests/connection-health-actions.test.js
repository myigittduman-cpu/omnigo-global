import test from 'node:test';import assert from 'node:assert/strict';
import {healthActionButtons,healthActionProvider,connectionControlContent} from '../public/connection-health-actions.js';
test('Yalnız etkin, kayıtlı ve desteklenen bağlantıya manuel okuma kontrolü sunulur',()=>{
 assert.equal(healthActionProvider({channel:'n11',active:true,status:'error'}),'n11');
 for(const item of [{channel:'n11',active:false,status:'error'},{channel:'n11',active:true,status:'not_configured'},{channel:'Bilinmeyen',active:true,status:'error'}])assert.equal(healthActionProvider(item),null);
 const html=healthActionButtons({channel:'n11',active:true,status:'ready'});assert.match(html,/data-health-refresh/);assert.match(html,/data-health-manual="n11"/);
});
test('Manuel kontrol hata ve tarihleri gösterir; anahtar düzenlemez ve sağlıklı sonucunu uydurmaz',()=>{
 const html=connectionControlContent('n11',{configured:true,sync:{lastSuccessAt:'2026-12-02T02:56:25Z'},job:{error:'<script>hata</script>',next_run:1796180233}});
 assert.match(html,/05:56:25/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>|name="apiKey"|name="apiSecret"/);assert.match(html,/Okuma aktarımını yeniden dene/);assert.match(html,/Entegra bağlantısını/);
});
