import test from 'node:test';import assert from 'node:assert/strict';
import {systemHealthContent,systemHealthDetail} from '../public/system-health.js';
import {systemHealthGuide,systemHealthGuides} from '../public/system-health-guides.js';
test('Bakım tablosu durumları ve kayıt tarihini gösterir; hata metni HTML çalıştırmaz',()=>{
 const html=systemHealthContent({checkedAt:'2026-12-02T12:00:00Z',alerts:1,checks:[{label:'Yedek',state:'error',message:'<script>x</script>',lastSuccessAt:null}]});
 assert.match(html,/health-error/);assert.match(html,/Müdahale gerekli/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>/);assert.match(html,/Şimdi kontrol et/);
});
test('Her bakım kontrolünün müdahale adımları vardır; yalnız güvenli inceleme bağlantısı sunulur',()=>{
 for(const key of ['backup','restore','transfers','commands','disk','monitor']){assert.ok(systemHealthGuides[key].steps.length>=3);assert.match(systemHealthGuide(key),/<ol>/);}
 assert.match(systemHealthGuide('transfers'),/data-health-connections/);assert.doesNotMatch(systemHealthGuide('backup'),/data-delete|data-restore/);assert.equal(systemHealthGuide('unknown'),'');
});

test('Bakım eylemi satırı genişletmez ve ayrıntılar mağazaya göre okunur',()=>{
 const check={label:'Aktarım',id:'transfers',message:'1 hata',state:'error',details:[{company:'<Örnek>',job:'n11',reason:'Yetki reddedildi',action:'Bağlantıyı inceleyin',attempts:2}]};
 const table=systemHealthContent({alerts:1,checks:[check]});
 assert.match(table,/Son başarılı kayıt<\/th><th>İşlem/);
 assert.match(table,/İşlem Yap/);
 assert.doesNotMatch(table,/<details>|Yetki reddedildi/);
 const dialog=systemHealthDetail(check);
 assert.match(dialog,/&lt;Örnek&gt; · n11/);
 assert.match(dialog,/Yetki reddedildi/);
 assert.match(dialog,/data-health-connections/);
});
