import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {workspaceToken,sameWorkspace} from '../public/workspace-context.js';
import {mutationPrompt} from '../public/action-confirmation.js';

const source=name=>readFileSync(new URL('../public/'+name,import.meta.url),'utf8').replace(/^import .*;\r?\n/gm,'').replace(/^export \{.*\};\r?\n/gm,'').replaceAll('export ','');
const html=(parts,...values)=>typeof parts==='string'?parts:parts.reduce((text,part,i)=>text+part+(values[i]??''),'');
const state=()=>({user:{id:10,role:'admin'},company:1,contextRevision:0,companies:[{id:1,name:'Birinci'},{id:2,name:'İkinci'}]});
const control=(value='')=>({value,disabled:false,checked:false,addEventListener(type,handler){this[type]=handler;}});
function fixture(){
 const current=state(),calls=[],dialogs=[],setup=[];let selection,allow=true,fail=false;
 const catalog={items:[
  {provider:'n11',name:'n11',storeName:'İkinci mağaza',selected:true,version:4},
  {provider:'trendyol',name:'Trendyol',selected:false,version:0},
 ],directConnections:[
  {provider:'amazontr',name:'Amazon Türkiye',selected:false,configured:false,version:0},
  {provider:'ciceksepeti',name:'Çiçeksepeti',selected:true,configured:false,version:1},
  {provider:'mediamarkt',name:'MediaMarkt Türkiye',selected:true,configured:false,version:1},
 ]};
 const api=async(path,method='GET',data)=>{
  calls.push({path,method,data});
  if(fail&&method==='POST')throw new Error('Kaydedilemedi');
  return method==='GET'?structuredClone(catalog):{selected:true,configured:false,storeName:data.storeName,version:1};
 };
 const makeCard=provider=>{
  const tick={hidden:true},visibility={...control(),setAttribute(name,value){this[name]=value;}},status={};
  const add={...control(),setAttribute(){},querySelector:()=>tick};
  const config={...control(),focus(){}},credentials=control();
  return {dataset:{marketplace:provider},isConnected:true,add,config,credentials,tick,status,visibility,
   querySelector:key=>({'[data-marketplace-add]':add,'[data-marketplace-configure]':config,'[data-marketplace-api]':credentials,'[data-marketplace-visibility]':visibility,'[data-marketplace-credentials]':status})[key]};
 };
 const openManagementScreen=(_screen,title)=>{
  const cards=Object.fromEntries(['n11','trendyol','amazontr','ciceksepeti','mediamarkt'].map(provider=>[provider,makeCard(provider)]));
  const body={innerHTML:'',querySelectorAll:key=>key==='[data-marketplace]'?Object.values(cards):[]};
  const dialog={title,open:true,cards,querySelector:()=>body,addEventListener(){}};
  dialogs.push(dialog);return dialog;
 };
 const deps={openManagementScreen,api,confirmAction:async()=>true,showFeedback(){},fitMarketplacePages:()=>()=>{},ensureMarketplaceAccess:async()=>true,finishAccessCover(){},
  i18nT:x=>x,workspaceToken,sameWorkspace,toast(){},canLeaveDialogDrafts:async()=>allow,
  openMarketEditor:async options=>setup.push(options),
  openMarketplaceStoreName:options=>setup.push(options),
  marketplaceSettingsView:()=>'',managementCompanySelector:()=>'',bindManagementCompany:(_dialog,_companies,id,options)=>selection={id,...options}};
 const run=Function(...Object.keys(deps),source('customer-marketplaces.js')+';return customerMarketplaces;')(...Object.values(deps));
 return {current,calls,dialogs,setup,run:id=>run(current,async()=>{},id),get selection(){return selection;},setAllow:value=>allow=value,setFail:value=>fail=value};
}

test('Pazaryeri ayarları seçim yapılmadan müşteri verisi yüklemez',async()=>{
 const f=fixture();await f.run();assert.equal(f.calls.length,0);assert.equal(f.selection.id,null);
 await f.selection.onSelect(2);assert.equal(f.calls[0].path,'/management/marketplaces?company=2');assert.match(f.dialogs.at(-1).title,/İkinci/);assert.equal(f.current.company,1);
});
test('Mağaza ekleme pencerenin müşterisinde ve ad girilince kaydedilir',async()=>{
 const f=fixture();await f.run(2);
 const card=f.dialogs.at(-1).cards.trendyol;
 await card.add.onclick();assert.equal(f.calls.length,1);
 const editor=f.setup[0];assert.equal(editor.action,'add');
 f.setFail(true);await assert.rejects(editor.save('Yeni mağaza'),/Kaydedilemedi/);assert.equal(card.tick.hidden,true);
 f.setFail(false);const update=await editor.save('Yeni mağaza');update();
 assert.deepEqual(f.calls.at(-1),{path:'/management/marketplaces/trendyol?company=2',method:'POST',data:{action:'add',storeName:'Yeni mağaza',version:0}});
 assert.equal(card.tick.hidden,false);assert.equal(card.add.disabled,true);assert.equal(f.current.company,1);
});
test('Mağaza ayarları ve API bağlantısı doğru adımları açar',async()=>{
 const f=fixture();await f.run(2);const card=f.dialogs.at(-1).cards.n11;
 f.setAllow(false);await card.config.onclick();assert.equal(f.setup.length,0);
 f.setAllow(true);await card.config.onclick();await card.credentials.onclick();
 assert.deepEqual(f.setup.map(options=>options.initialStep),[0,1]);
 assert.ok(f.setup.every(options=>options.company.id===2&&options.item.provider==='n11'));
 await f.setup[0].change('hide');assert.equal(f.calls.at(-1).path,'/management/marketplaces/n11?company=2');
});
test('Müşteri hesabı, geçersiz müşteri veya değişmiş çalışma alanı işlem yapamaz',async()=>{
 const f=fixture();f.current.user.role='client';await f.run(2);assert.equal(f.calls.length,0);
 f.current.user.role='admin';await f.run(999);assert.equal(f.calls.length,0);
 await f.run(2);f.current.contextRevision++;await f.dialogs.at(-1).cards.trendyol.add.onclick();assert.equal(f.setup.length,0);
});
test('Yeni bağlantı kartında mağaza tanımı ve API kaydı ayrı görünür',async()=>{
 const f=fixture();await f.run(2);const card=f.dialogs.at(-1).cards.amazontr;
 await card.credentials.onclick();assert.equal(f.setup.length,0);
 await card.add.onclick();const store=f.setup[0];(await store.save('Amazon mağazası'))();
 assert.equal(card.tick.hidden,false);
 assert.equal(card.status.textContent,'API bilgileri bekleniyor.');
 await card.config.onclick();assert.equal(f.setup[1].initialStep,0);
 await card.credentials.onclick();const editor=f.setup[2];assert.equal(editor.company.id,2);assert.equal(editor.initialStep,1);
 editor.onSaved({selected:true,configured:true,storeName:'Amazon mağazası',version:2});
 assert.equal(card.status.textContent,'API bilgileri kayıtlı.');
 assert.ok(mutationPrompt(f.calls[1].path,'POST',f.calls[1].data));
});

test('Yeni pazaryerlerinin ortak mağaza ayarları seçilen mağazaya bağlıdır',async()=>{
 const f=fixture();f.current.companies[1].name='FİESTA ANKASTRE';
 for(const id of [1,2]){
  await f.run(id);
  for(const provider of ['ciceksepeti','mediamarkt']){
   await f.dialogs.at(-1).cards[provider].config.onclick();
   const editor=f.setup.at(-1);assert.equal(editor.direct,true);assert.equal(editor.initialStep,0);
   assert.equal(editor.company.id,id);assert.equal(editor.item.provider,provider);
  }
 }
 assert.equal(f.calls.filter(call=>call.method==='POST').length,0);
});

test('Karttan görünürlük seçimi yalnız ayarlarda açık olan mağazaya yazılır',async()=>{
 const f=fixture();await f.run(2);
 const card=f.dialogs.at(-1).cards.n11;
 await card.visibility.onclick();
 assert.deepEqual(f.calls.at(-1),{path:'/management/marketplaces/n11?company=2',method:'POST',data:{action:'hide',version:4}});
 assert.equal(card.visibility['aria-pressed'],'false');
 assert.equal(card.visibility.textContent,'Kartı göster');
 await card.visibility.onclick();
 assert.deepEqual(f.calls.at(-1).data,{action:'show',version:5});
 assert.equal(card.visibility['aria-pressed'],'true');
 assert.equal(card.visibility.textContent,'Kartı gizle');
 assert.equal(f.current.company,1);
});

test('API kurulumundaki yükleme, bağlantı ve son kontrol aynı müşteriyi kullanır',async()=>{
 const current=state(),calls=[],mounts=[],fields={};let passwordCompany,back;
 const field=key=>fields[key]??=(Object.assign(control(),{dataset:{},append(){},querySelector:()=>null,querySelectorAll:()=>[],setAttribute(){},removeAttribute(){},focus(){},reset(){}}));
 const layout={...field('.setup-layout'),isConnected:true,querySelector:field};
 const dialog={open:true,contains:()=>true,querySelector:key=>key==='.setup-layout'?layout:field(key),querySelectorAll:()=>[],addEventListener(){}};
 const deps={preserveDialogView:dialog=>()=>{dialog.open=true;return true;},protectManagementDialog:d=>{d.dispatchEvent=()=>true;},closeDialogThen:async(d,next)=>{d.close?.();await next?.();},ensureMarketplaceAccess:async()=>true,finishAccessCover(){},bindShippingScope:()=>({value:()=>({mode:'regional',regionalCities:['Ankara']})}),bindInitialPassword:(form,scope)=>({refresh:async()=>passwordCompany=scope(),value:()=>({})}),addDialogBack:(d,cb)=>back=cb,customerPermissions(){},i18nT:x=>x,i18nText:html,i18nHtml:html,api:async(path)=>{calls.push(path);return {profile:{},users:[],items:[{provider:'n11',selected:true}]};},upload(){},openDialog:()=>dialog,toast:message=>{throw new Error(message);},workspaceToken,sameWorkspace,setupView:()=>'',setupSteps:new Array(6),accountsView:()=>'',reviewView:()=>'',mountSetupConnections:async(root,options)=>mounts.push(options),canLeaveDialogDrafts:async()=>true,document:{createElement:()=>field('permissionButton')}};
 Object.assign(deps,{
  openManagementScreen:()=>dialog,
  acceptDialogFieldDefaults(){},
  FormData:class {[Symbol.iterator](){return [][Symbol.iterator]();}},
  window:{addEventListener(){},removeEventListener(){}},
  paintContent(target,markup){target.innerHTML=markup;},
 });
 const run=Function(...Object.keys(deps),source('customer-setup.js')+';return customerSetup;')(...Object.values(deps));
 await run(current,()=>{},{provider:'n11',companyId:2,onBack:()=>{}});
 assert.equal(passwordCompany,undefined);assert.equal(mounts[0].company.id,2);assert.equal(mounts[0].plan,null);assert.equal(typeof back,'function');
 await field('[data-defer-api]').onclick();assert.ok(calls.includes('/admin/connection-health?company=2'));assert.ok(calls.every(path=>path.endsWith('company=2')));assert.equal(current.company,1);
});
