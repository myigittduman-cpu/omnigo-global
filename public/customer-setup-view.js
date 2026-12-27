import {missingConnection} from './customer-transfer-plan.js';
import {shippingScopeFields} from './shipping-scope.js';
import {setupOperationSummary} from './customer-setup-operations.js';
import {t as i18nT,text as i18nText,html as i18nHtml,labelList} from './i18n.js';
import {esc,platform} from './ui.js';
export const setupSteps=labelList(['Başlangıç','Firma bilgileri','Kullanıcı hesabı','Pazaryerleri','API bağlantıları','Son kontrol']);
export const setupMarketStatus=market=>i18nT(!market.selected?'Ekle':market.configured?'Bağlı · Pazaryeri ayarları':'API bekleniyor');
const field=(label,name,value='',type='text',extra='')=>i18nHtml`<label>${i18nT(label)}<input name="${name}" value="${esc(value)}" type="${type}" ${extra}></label>`;
export const setupProfileFields=(name,p={})=>i18nHtml`${shippingScopeFields(p.shippingScope)}${field(i18nT('Firma adı'),'name',name,'text','required maxlength="150"')}${field(i18nT('Yetkili kişi'),'contactName',p.contactName,'text','maxlength="100"')}${field(i18nT('Telefon'),'phone',p.phone,'tel','maxlength="40"')}${field(i18nT('İletişim e-postası'),'email',p.email,'email','maxlength="200"')}${field(i18nT('Adres'),'address',p.address,'text','maxlength="500"')}<label>Yönetici notu<textarea name="notes" maxlength="3000" rows="3">${esc(p.notes)}</textarea></label>`;
export function setupView(company,data,markets,{provider=null,initialStep=provider?4:0,canManageAccounts=false,creationForm=null,newCustomer=false}={}){
 const p=data.profile;
 return i18nHtml`<div class="setup-layout"><nav class="setup-progress" aria-label="Kurulum adımları">${setupSteps.map((label,index)=>!provider||index>=4?i18nHtml`<span data-step-label="${index}"><b>${provider?index-3:index+1}</b>${label}</span>`:'').join('')}</nav><div class="setup-main">
 <p class="setup-customer">${i18nT(newCustomer?'Yeni mağaza':'Seçili mağaza')}${company.name?i18nHtml`: <strong>${esc(company.name)}</strong>`:i18nHtml` <strong>oluşturuluyor</strong>`}</p>
 <section data-step="0" ${initialStep===0?'':'hidden'}><span class="eyebrow">MAĞAZA KURULUMU</span><h3>${i18nT(newCustomer?'Yeni mağaza kurulumunu başlatın':'Seçili mağazanın kurulumunu başlatın')}</h3><p>${i18nT(newCustomer?'Firma bilgilerini girerek yeni bir çalışma alanı oluşturun. Ardından kullanıcı hesabını ve pazaryeri bağlantılarını hazırlayın.':'Bu alan ilk kurulum ve eksik adımları tamamlamak içindir. Firma bilgileri, kullanıcı hesabı ve pazaryeri bağlantılarını sırayla hazırlayın.')}</p><div class="setup-guide-grid"><article><h4>Hazır bulundurun</h4><p>Firma ve yetkili bilgileri ile pazaryeri API bilgileri.</p></article><article><h4>Canlı aktarımı başlatma</h4><p>Bağlantılar yalnızca kurulumdaki müşteriye ait olur. API bilgilerini hazırladıktan sonra Son kontrol adımında aktarımı başlatabilirsiniz.</p></article><article><h4>API bilgisi henüz yoksa</h4><p>“Daha sonra ekle” ile devam edebilirsiniz. Her pazaryerinde kopyalanabilir bir destek talebi bulunur. Bağlanmamış mağaza hazır gösterilmez.</p></article><article><h4>Kurulumdan sonra</h4><p>Günlük değişiklikler için Firma ayarları veya Pazaryeri ayarları bölümünü kullanın. Eksik bağlantıları Pazaryeri ayarlarından tamamlayabilirsiniz.</p></article></div><p class="form-help">Her Kaydet işlemi onayınızla uygulanır. Kaydedilmemiş değişikliklerle adım değiştirir veya pencereyi kapatırsanız nasıl devam edeceğiniz sorulur.</p></section>
 <section data-step="1" ${initialStep===1?'':'hidden'}><h3>Firma bilgileri</h3>${creationForm??i18nHtml`<form data-setup-profile class="form-grid">${setupProfileFields(company.name,p)}</form><hr><h4>Mağaza logosu · isteğe bağlı</h4><form data-setup-logo class="form-grid"><label>Logo dosyası<input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required></label><button type="submit" class="btn">Logoyu yükle</button><small class="form-help full-width">Öneri: şeffaf PNG, 512 × 512 piksel. PNG, JPEG veya WebP; en fazla 1 MB ve 2048 × 2048 piksel. Oranı korunur ve İş Ortağım’a yansır.</small></form>`}</section>
 <section data-step="2" ${initialStep===2?'':'hidden'}><h3>Mağaza kullanıcı hesabı</h3><div data-setup-accounts>${accountsView(data.users)}</div>
  ${canManageAccounts?i18nHtml`<button type="button" class="btn" data-setup-manage-accounts>Kullanıcı hesaplarını ve yetkilerini yönet</button><p class="form-help">Bu mağazanın hesap ayarlarını tamamladıktan sonra bu adıma geri dönebilirsiniz.</p>`:i18nHtml`<p class="form-help">Mağaza kullanıcılarını Mağazalar → Kullanıcı Yetkileri bölümünden yönetin.</p>`}
 </section>
 <section data-step="3" ${initialStep===3?'':'hidden'}><h3>Çalışılan pazaryerlerini seçin</h3>
  <p>Pazaryeri eklemek için işaretleyin. API bağlantısı henüz kaydedilmemiş bir pazaryerini işaretini kaldırarak çıkarabilirsiniz. Kayıtlı API bilgilerini Pazaryeri ayarlarından yönetin.</p>
  <form data-setup-markets class="form-grid setup-market-selection">${markets.map(item=>i18nHtml`<label>
   <input type="checkbox" name="market_${item.provider}" data-setup-market="${item.provider}" ${item.selected?'checked':''} ${item.selected&&item.configured?'disabled':''}>
   ${platform(item.name)}<small data-setup-market-status>${setupMarketStatus(item)}</small>
  </label>`).join('')}</form>
 </section>
 <section data-step="4" ${initialStep===4?'':'hidden'}><h3>Mağaza ve API bilgileri</h3>
  <p>${i18nT(provider?'API bilgilerini kaydettiğinizde bağlantı kontrolü sıraya alınır.':'API bilgilerini hazırlayın. Son kontrolde “Kaydet ve Aktarımı Başlat” düğmesine basarak bağlantı kontrolünü sıraya alın.')}</p>
  <p class="form-help">Önce pazaryerindeki mağaza adını kaydedin. API alanlarına yalnızca o mağazanın entegrasyon bilgilerini girin.</p>
  <div data-setup-connections></div><button type="button" class="text-btn" data-defer-api>Daha sonra ekle ve son kontrole geç</button>
 </section>
 <section data-step="5" ${initialStep===5?'':'hidden'}><h3>Son kontrol</h3><p class="form-help">Aktarım sıraya alındıktan sonra “Bağlantı durumlarını yenile” ile sonucu kontrol edin. Hizmetlerin son aktarım saatlerini Bağlantı kontrolü ekranında görebilirsiniz.</p><div data-setup-review></div>
  <div class="setup-review-actions">
   <button type="button" class="btn" data-setup-refresh>Bağlantı durumlarını yenile</button>
   ${provider?'':i18nHtml('<button type="button" class="btn primary" data-setup-start>Kaydet ve Aktarımı Başlat</button>')}
  </div>
 </section>
 <p class="form-error" data-setup-error role="alert"></p><p class="form-help" data-setup-status role="status"></p>
 <footer class="setup-footer"><button type="button" class="btn" data-setup-back>Geri</button><span data-setup-counter></span><button type="button" class="btn primary" data-setup-next>İlerle</button></footer></div></div>`;
}
export function accountsView(users){return users.filter(u=>Number(u.active)).map(u=>i18nHtml`<p class="setup-check">✓ ${esc(u.name)} · ${esc(u.email)}</p>`).join('')||i18nHtml('<p>Bu mağazada henüz aktif kullanıcı hesabı yok.</p>');}
function credentialField([name,label,type,max],status,direct){
 if(type==='select'&&name==='environment'){
  return i18nHtml`<label>API ortamı<select name="environment" required><option value="production">Canlı</option></select></label>`;
 }
 const inputType=type==='optional'||type==='url'?'text':type;
 return field(label,name,inputType==='password'||direct?'':status?.[name]||'',inputType,`required maxlength="${Number(max)}" autocomplete="new-password" spellcheck="false"${inputType==='number'?' min="1" step="1"':''}`);
}
export function connectionForm(provider,market,status,company,{deferred=false}={}){
 if(deferred&&market.configured)return i18nHtml`<details class="setup-connection" data-setup-provider="${provider.key}"><summary>${platform(provider.name)}<span data-connection-status>API kayıtlı</span></summary><p>Kayıtlı API bilgilerini Pazaryeri ayarlarından yönetebilirsiniz.</p><p data-provider-message role="status"></p></details>`;
 return i18nHtml`<details class="setup-connection" data-setup-provider="${provider.key}"><summary>${platform(provider.name)}<span data-connection-status>Durum yükleniyor…</span></summary><form class="form-grid" data-setup-store="${provider.key}">${field(i18nT('Mağaza adı'),'storeName',market.storeName,'text','required maxlength="150"')}<p class="form-error full-width" data-provider-error role="alert"></p><button class="btn" type="submit">Mağaza adını kaydet</button></form><form class="form-grid" data-setup-credentials="${provider.key}">${provider.fields.map(entry=>credentialField(entry,status,market.direct)).join('')}<p class="form-help full-width">Satıcı paneline giriş şifrenizi kullanmayın. API anahtarları kaydedildiğinde sunucuda şifreli tutulur.</p><p class="form-error full-width" data-provider-error role="alert"></p><button type="submit" class="btn primary">${i18nT(deferred?'Aktarım için hazırla':'API bilgilerini kaydet ve aktarımı başlat')}</button></form><p data-provider-message role="status"></p><div class="setup-help template-actions"><button class="btn" type="button" data-template="access">API bilgisi için destek talebi</button><button class="btn" type="button" data-template="permissions">API yetkileri için destek talebi</button></div></details>`;
}
const inventoryLabels={marketplace:'Pazaryeri stoğu',store:'Mağaza stoğu',both:'Pazaryeri ve mağaza stoğu',horoz:'Horoz ortak stok'};
const inventoryStartLabels={scheduled:'Stok aktarımı başarılı API kontrolünü bekliyor.',active:'Canlı stok aktarımı açık.',manual:'Mağaza stoğu elle takip ediliyor.',disabled:'Stok Yönetimi bu müşteride kapalı.',waiting_connections:'Stok aktarımı için seçili bağlantıların tamamlanması bekleniyor.'};
const serviceLabels={catalog:'Ürün ve stok okuması',questions:'Sorular',payouts:'Hakediş',requests:'İptal ve iade talepleri'};
const statusLabels={manual:'Manuel takip',ready:'Güncel',running:'Aktarım sürüyor',stale:'Güncel veri bekleniyor',retry:'Yeniden denenecek',error:'Kontrol gerekli',missing_queue:'Kuyruk eksik',not_configured:'Bağlantı bekleniyor',waiting:'İlk kontrol bekleniyor',probe:'Kısmi kapsam',inactive:'Kapalı',no_records:'Kayıt yok',seller_panel:'Satıcı panelinde',idle:'Aktarım başlatılmadı',unverified:'API kapsamı doğrulanmadı',on_demand:'İstek üzerine',inbox_open:'Sekme açıldığında',scan_queued:'Sırada',unused:'Kullanılmıyor'};
const updateLabels={ready:'Doğrulandı',updating:'Güncelleniyor',error:'Kontrol gerekli',stock_only:'Fiyat bekleniyor',price_only:'Stok bekleniyor'};
function setupServiceNotes(item){
 const notes=[];
 for(const [key,label] of Object.entries(serviceLabels)){
  const service=item?.services?.[key];
  if(!service)continue;
  let status=Object.hasOwn(statusLabels,service.status)?statusLabels[service.status]:'Henüz doğrulanmadı';
  if(key==='payouts'&&service.status==='probe'&&service.readVerified===true){
   if(service.coverage==='estimated_payouts')status='Tahmini ödeme takvimi okundu';
   else if(item.channel==='idefix')status='Sipariş kazancı okundu. Ödeme takvimi doğrulanmadı.';
  }
  notes.push([label,status]);
 }
 if(item?.updatesEnabled===true){
  const status=Object.hasOwn(updateLabels,item.updateResult)?updateLabels[item.updateResult]:'Henüz doğrulanmadı';
  notes.push(['Stok ve fiyat gönderimi',status]);
 }
 return notes;
}
export function reviewView(markets,health,users,{plan=null,configuration=null,started=null,setupRun=null,operations=null}={}){
 const selected=markets.filter(m=>m.selected),active=users.some(u=>Number(u.active));
 const inventory=configuration?.inventory?.mode;
 const missing=plan?selected.filter(m=>missingConnection(m,plan)):[];
 const showRun=setupRun&&selected.length&&!['error','waiting_connections'].includes(started?.inventory)&&!missing.length&&!plan?.count&&!Object.values(started?.markets??{}).some(row=>row.state==='error'||row.state==='waiting');
 return i18nHtml`<p>${active?i18nT('✓ Aktif mağaza hesabı hazır.'):i18nT('Mağaza hesabı bekleniyor.')}</p>
  ${setupOperationSummary(operations?.stockSourceModel,operations?.servicePreferences)}
  ${!operations?.servicePreferences&&inventory?i18nHtml`<p>Stok modeli · <strong>${i18nT(inventoryLabels[inventory])}</strong></p>`:''}
  ${started?i18nHtml`<p role="status">${esc(started.inventoryError||i18nT(inventoryStartLabels[started.inventory]||''))}</p>`:''}
  ${plan&&missing.length?i18nHtml`<p class="form-error" role="alert">Canlı aktarımı başlatmak için eksik bağlantıları tamamlayın.</p>
   <ul>${missing.map(m=>i18nHtml`<li><strong>${esc(m.name)}</strong> · ${i18nT(missingConnection(m,plan))}</li>`).join('')}</ul>`:''}
  ${plan&&!missing.length&&plan.count?i18nHtml`<p class="form-help">Hazırlanan API bilgileri yalnızca aktarımı başlattığınızda kaydedilir. Kayıtlı bağlantılar korunur.</p>`:''}
  ${showRun?i18nHtml`<p role="status">${i18nT(setupRun.state==='complete'?'Mağaza kurulumu tamamlandı.':'Mağaza kurulumu başladı. İlk canlı aktarımlar doğrulanıyor.')}</p>
   ${setupRun.waiting?.length?i18nHtml`<details><summary>Doğrulama bekleyen aktarımlar</summary><ul>${setupRun.waiting.map(reason=>i18nHtml`<li>${esc(reason)}</li>`).join('')}</ul></details>`:''}`:''}
  ${selected.length?i18nHtml`<ul class="setup-review-list">${selected.map(m=>{
    const item=health?.items.find(i=>i.channel===m.name),result=started?.markets?.[m.provider];
    const text=['error','waiting'].includes(result?.state)?result.message:plan?.has(m.provider)?i18nT(plan.matches(m)?'API bilgileri aktarım için hazır':'API bilgilerini yeniden hazırlayın.'):
      !m.configured?result?.message||i18nT('API bilgileri daha sonra eklenecek'):item?.message||result?.message||i18nT('Bağlantı durumu doğrulanamadı.');
    const services=setupServiceNotes(item);
    return i18nHtml`<li><strong>${esc(m.name)}</strong><span>${esc(text)}</span><small>${esc(m.storeName||i18nT('Mağaza adı bekleniyor'))}</small>
     ${m.configured&&services.length?i18nHtml`<div class="setup-service-notes">${services.map(([label,status])=>i18nHtml`<small>${i18nT(label)} · ${i18nT(status)}</small>`).join('')}</div>`:''}</li>`;
   }).join('')}</ul>`:i18nHtml('<p>Pazaryeri seçilmedi.</p>')}
  <p><a href="https://portal.omnigoglobal.com/" target="_blank" rel="noopener">Mağaza kullanıcı girişi</a></p>`;
}
