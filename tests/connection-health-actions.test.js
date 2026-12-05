import test from 'node:test';import assert from 'node:assert/strict';
import {healthActionButtons,healthActionProvider,connectionControlContent} from '../public/connection-health-actions.js';
test('Etkin ve desteklenen bağlantının manuel kontrolü API kaydı beklerken de açılır',()=>{
 assert.equal(healthActionProvider({channel:'n11',active:true,status:'error'}),'n11');
 for(const [channel,provider] of [['Pazarama','pazarama'],['PTT AVM','pttavm']]){
  const item={channel,active:true,status:'not_configured'};
  assert.equal(healthActionProvider(item),provider);
  assert.match(healthActionButtons(item),/Manuel kontrol/);
 }
 for(const item of [{channel:'n11',active:false,status:'error'},{channel:'Bilinmeyen',active:true,status:'error'}])assert.equal(healthActionProvider(item),null);
 const html=healthActionButtons({channel:'n11',active:true,status:'ready'});assert.match(html,/data-health-refresh/);assert.match(html,/data-health-manual="n11"/);
});
test('Manuel kontrol hata ve tarihleri gösterir; anahtar düzenlemez ve sağlıklı sonucunu uydurmaz',()=>{
 const html=connectionControlContent('n11',{configured:true,sync:{lastSuccessAt:'2026-12-02T02:56:25Z'},job:{error:'<script>hata</script>',next_run:1796180233}});
 assert.match(html,/05:56:25/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>|name="apiKey"|name="apiSecret"/);assert.match(html,/Okuma aktarımını yeniden dene/);assert.match(html,/Entegra bağlantısını/);
});
test('Manuel kontrol aktarım sorununu ve düzelmenin doğrulanmasını bağlantı kartından alır',()=>{
 const data={configured:true,sync:{},job:{state:'pending',error:null}};
 const incident={status:'error',label:'Kontrol gerekli',message:'Son aktarım sorununun düzeldiği henüz doğrulanmadı.'};
 const needsCheck=connectionControlContent('n11',data,incident);
 assert.match(needsCheck,/health-badge error">Kontrol gerekli/);
 assert.match(needsCheck,/Son aktarım sorununun düzeldiği henüz doğrulanmadı/);
 assert.doesNotMatch(needsCheck,/Hata kaydı yok/);
 const recovered=connectionControlContent('n11',data,{status:'ready',label:'Aktarım sağlıklı',message:'Son sipariş aktarımı başarılı.'});
 assert.match(recovered,/health-badge ready">Aktarım sağlıklı/);
 assert.doesNotMatch(recovered,/Kontrol gerekli/);
});
