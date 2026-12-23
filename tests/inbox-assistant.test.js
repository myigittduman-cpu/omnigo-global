import test from 'node:test';
import assert from 'node:assert/strict';
import {suggestReply} from '../public/inbox-assistant.js';

test('uses only typed facts from the current listing',()=>{
 const title='ABC Beyaz 7 Programlı 9 kg';
 for(const [question,value] of [['hangi renk','beyaz'],['kaç kg','9 kg'],['kaç programlı','7 programlı']]){
  const draft=suggestReply(question,title);
  assert.ok(draft.includes(value));
  assert.doesNotMatch(draft,/ABC/);
 }
 assert.doesNotMatch(suggestReply('rengi nedir','Beyaz / Siyah'),/Beyaz|Siyah/i);
});
test('does not invent terms, repeat personal data or include free-form input',()=>{
 for(const q of ['kaç yıl garantili','ücretsiz kurulum var mı','teslimat yapıyor musunuz','<b>abc</b> 05555555555','uyumlu mu']){
  const d=suggestReply(q,'<img src=x> 50 yıl garantili');
  assert.match(d,/^Merhaba efendim, .*İyi günler dileriz\.$/);
  assert.doesNotMatch(d,/\d|<|ücretsiz|garantilidir|uyumludur/);
 }
 assert.match(suggestReply('teslimat yapıyor musunuz'),/il ve ilçe/);
});
test('multi-intent answers use only unambiguous listing claims',()=>{
 const result=suggestReply('Rengi, ölçüleri ve garanti süresi nedir?','Model Beyaz 60 × 84 × 55 cm 2 Yıl Garantili');
 for(const fact of ['beyaz','60 × 84 × 55 cm','2 yıl garantili'])assert.ok(result.includes(fact));
 assert.doesNotMatch(suggestReply('Garanti kaç yıl?','Motor 5 Yıl Garantili'),/5/);
 assert.doesNotMatch(suggestReply('Garanti kaç yıl?','2+3 Yıl Garantili'),/3/);
 assert.doesNotMatch(suggestReply('kaç litre','9 kg'),/9/);
 assert.doesNotMatch(suggestReply('kaç kg','10/6 kg'),/6/);
 assert.doesNotMatch(suggestReply('Rengi nedir','Beyaz Eşya'),/beyaz/);
 assert.doesNotMatch(suggestReply('montaj ölçüleri nedir','60x70x80 cm'),/60/);
});
test('delivery and service drafts avoid asking for a known province or promising service',()=>{
 for(const q of ['İstanbul’a teslimat var mı','Ankaraya kargo var mı','IZMIR montaj var mı','Urfa’ya gönderiyor musunuz']){
  const result=suggestReply(q);
  assert.doesNotMatch(result,/il ve ilçe|bulunduğunuz ili|yapıyoruz|ücretsiz/);
  assert.match(result,/kontrol|servis bölgesine/);
 }
 assert.match(suggestReply('Bu cihazla uyumlu mu?'),/marka ve tam model/);
 assert.match(suggestReply('Ürün hasarlı geldi, garanti ve teslimat nasıl olacak?'),/üzgünüz/);
});
