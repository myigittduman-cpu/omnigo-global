import test from 'node:test';import assert from 'node:assert/strict';
import {systemHealthContent} from '../public/system-health.js';
import {systemHealthGuide,systemHealthGuides} from '../public/system-health-guides.js';
test('Bakım tablosu durumları ve kayıt tarihini gösterir; hata metni HTML çalıştırmaz',()=>{
 const html=systemHealthContent({checkedAt:'2026-12-02T12:00:00Z',alerts:1,checks:[{label:'Yedek',state:'error',message:'<script>x</script>',lastSuccessAt:null}]});
 assert.match(html,/health-error/);assert.match(html,/Müdahale gerekli/);assert.match(html,/&lt;script&gt;/);assert.doesNotMatch(html,/<script>/);assert.match(html,/Şimdi kontrol et/);
});
test('Her bakım kontrolünün müdahale adımları vardır; yalnız güvenli inceleme bağlantısı sunulur',()=>{
 for(const key of ['backup','restore','transfers','commands','disk','monitor']){assert.ok(systemHealthGuides[key].steps.length>=3);assert.match(systemHealthGuide(key),/Ne yapmalıyım/);}
 assert.match(systemHealthGuide('transfers'),/view=connections/);assert.doesNotMatch(systemHealthGuide('backup'),/data-delete|data-restore/);assert.equal(systemHealthGuide('unknown'),'');
});
