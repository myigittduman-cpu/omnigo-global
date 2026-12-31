import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {applyPreferences,loadSetupTheme,preferenceDefaults,themeLabels} from '../public/user-preferences.js';

test('the assigned web palette is cleared on account switch and cannot be enabled by a URL',()=>{
 const values=Object.freeze({...preferenceDefaults(),theme:'omnigo-web-light'});
 const location={search:'?onizleme=omnigo-web-acik'};
 const root={dataset:{},ownerDocument:{location},toggleAttribute(name,value){this[name]=value;}};
 applyPreferences(values,root);
 assert.equal(root.dataset.theme,'light');
 assert.equal(root['data-omnigo-web-light'],true);
 assert.equal(values.theme,'omnigo-web-light');
 applyPreferences({...values,theme:'omnigo-web'},root);
 assert.equal(root['data-omnigo-web-light'],false);
 assert.equal(root.dataset.theme,'omnigo-web');
});
import {settingsContent,settingsSections} from '../public/settings-view.js';
import {menuStyles} from '../public/menu-appearance.js';

test('Dört menü stili iki rolde seçilir; renk ve tablo tercihinden bağımsızdır',()=>{
 for(const style of Object.keys(menuStyles)){
  const root={dataset:{}};applyPreferences({theme:'burgundy',menuStyle:style},root);
  assert.equal(root.dataset.menuStyle,style);assert.equal(root.dataset.theme,'burgundy');assert.equal(root.dataset.fontFamily,'system');
  for(const role of ['admin','client'])assert.ok(settingsContent('theme',{role},{menuStyle:style}).includes('value="'+style+'" selected'));
 }
 const root={dataset:{}};applyPreferences({menuStyle:'unknown'},root);assert.equal(root.dataset.menuStyle,'modern');
});
test('Kurumsal görünüm tüm hesaplarda ortaktır; erişilebilirlik tercihi korunur',()=>{
 const root={dataset:{}};applyPreferences({theme:'petrol',fontSize:'larger',fontFamily:'arial',density:'compact',reducedMotion:true},root);
 assert.equal(root.dataset.theme,'classic-navy');assert.equal(root.dataset.fontFamily,'system');assert.equal(root.dataset.fontSize,'standard');assert.equal(root.dataset.density,'comfortable');assert.equal(root.dataset.reducedMotion,'true');applyPreferences(preferenceDefaults(),root);assert.equal(root.dataset.theme,'classic-navy');assert.equal(root.dataset.density,'comfortable');
 applyPreferences({theme:'bad',fontSize:'bad'},root);assert.equal(root.dataset.theme,'classic-navy');assert.equal(root.dataset.fontSize,'standard');
 applyPreferences({theme:'light'},root);assert.equal(root.dataset.theme,'light');assert.equal(root.dataset.density,'comfortable');
 applyPreferences({theme:'parliament'},root);assert.equal(root.dataset.theme,'classic-navy');
 applyPreferences(preferenceDefaults(),root);assert.equal(root.dataset.theme,'classic-navy');
});
test('Klasik lacivert ve diğer renk temaları iki rolün aynı tema seçicisinde kullanılabilir',()=>{
 const root={dataset:{}};
 for(const key of ['classic-navy','omnigo-web','burgundy','petrol-smoke','graphite-copper']){
  applyPreferences({theme:key},root);
  assert.equal(root.dataset.theme,key);
  for(const role of ['admin','client']){
   const markup=settingsContent('theme',{role},{theme:key});
   assert.ok(markup.includes('value="'+key+'" selected>'+themeLabels[key]));
  }
 }
});
test('Omnigo Web bağımsız ayar ekranında yalnız izinli tercihle ve stil hazır olunca uygulanır',async()=>{
 const root={dataset:{}},links=[];
 const doc={documentElement:root,head:{append:link=>links.push(link)},createElement:()=>({})};
 await loadSetupTheme(doc,async()=>{throw Error('Offline')});
 for(const theme of ['classic-navy','other'])await loadSetupTheme(doc,async()=>({preferences:{theme}}));
 assert.equal(links.length,0);
 await loadSetupTheme(doc,async path=>{
  assert.equal(path,'/account/preferences');
  return {preferences:{theme:'omnigo-web'}};
 });
 assert.equal(links.length,1);
 assert.equal(links[0].href,'/omnigo-web.css');
 assert.equal(root.dataset.theme,undefined);
 links[0].onload();
 assert.equal(root.dataset.theme,'omnigo-web');
});
test('Public help pages only adopt the assigned light palette and keep guest and dark styles intact',async()=>{
 const links=[];
 const root={dataset:{},toggleAttribute(name,value){this[name]=value;}};
 const doc={documentElement:root,head:{append:link=>links.push(link)},createElement:()=>({})};
 const options={lightOnly:true};
 await loadSetupTheme(doc,async()=>{throw Error('Not signed in');},options);
 for(const theme of ['omnigo-web','light','classic-navy'])await loadSetupTheme(doc,async()=>({preferences:{theme}}),options);
 assert.equal(links.length,0);
 await loadSetupTheme(doc,async()=>({preferences:{theme:'omnigo-web-light'}}),options);
 assert.equal(links.length,1);
 assert.equal(links[0].href,'/light-theme.css');
 assert.equal(root.dataset.theme,undefined);
 links[0].onload();
 assert.equal(root.dataset.theme,'light');
 assert.equal(root['data-omnigo-web-light'],true);
});
test('Omnigo Web ekranlarda ortak yazı düzenini ve mevcut varsayılanı korur',()=>{
 const read=name=>readFileSync(new URL('../public/'+name,import.meta.url),'utf8');
 assert.match(read('welcome-screen.css'),/omnigo-web\.css/);
 const web=read('omnigo-web.css');
 assert.match(web,/@media screen and \(forced-colors:none\)/);
 assert.match(web,/html:root\[data-theme=omnigo-web\]/);
 assert.match(web,/data-preview-theme=omnigo-web/);
 assert.doesNotMatch(web,/\b(?:font-family|line-height|letter-spacing|transform)\s*:/);
 assert.match(web,/\.home-profile\s*\{[^}]*text-overflow:ellipsis/);
 assert.equal(web.match(/text-overflow\s*:/g)?.length,1,'Yalnız dar profil başlığı kısalabilir');
 assert.match(web,/strong\[data-sales-center-value\]\s*\{[^}]*font-size:[^}]*cqi[^}]*white-space:nowrap/);
 assert.equal(preferenceDefaults().theme,'classic-navy');
});
test('Eski Parliament yüzeyi yalnız geriye dönük varlık olarak tutulur',()=>{
 const welcome=readFileSync(new URL('../public/welcome-screen.css',import.meta.url),'utf8');
 const loader=readFileSync(new URL('../public/portal-styles.js',import.meta.url),'utf8');
 const theme=readFileSync(new URL('../public/parliament-theme.css',import.meta.url),'utf8');
 assert.match(welcome,/parliament-theme\.css/);
 assert.match(loader,/parliament-theme\.css/);
 assert.match(theme,/:root\[data-theme=parliament\]/);
 assert.doesNotMatch(theme,/font-size\s*:/);
});
test('Her ayarın açıklaması vardır; gizlilik ve silme bağlantıları Hesap sekmesindedir',()=>{
 const user={role:'client',name:'<test>',email:'client@example.test'};
 assert.match(settingsContent('account',user,{}),/data-password-area/);assert.doesNotMatch(settingsContent('account',user,{}),/<test>/);
 assert.deepEqual(Object.keys(settingsSections),['account','sessions','tables','theme','language']);
 assert.match(settingsContent('theme',user,{theme:'light'}),/value="light" selected>Fildişi \(açık\)/);
 assert.match(settingsContent('theme',{role:'admin'},{}),/value="classic-navy" selected>Omnigo Klasik Lacivert \(varsayılan\)/);
 assert.match(settingsContent('tables',user,{shipmentLayouts:{1:'grouped'}},{id:1,name:'Örnek'}),/value="grouped" selected/);
 assert.equal(settingsContent('appearance',user,{}),'');assert.equal(settingsContent('history',user,{}),'');assert.match(settingsContent('sessions',user,{}),/data-settings-activity="sessions"/);
 assert.match(settingsContent('account',user,{}),/href="\/privacy.html"/);
 assert.match(settingsContent('account',user,{}),/href="\/account-deletion.html"/);
 for(const [label,description] of Object.values(settingsSections))assert.ok(label&&description);
});
