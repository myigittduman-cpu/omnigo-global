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
