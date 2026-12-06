import {esc} from './ui.js';

const states={healthy:'Doğrulandı',warning:'İncelenmeli',error:'Müdahale gerekli'};

export function securityScanResult(scan){
 if(!scan)return '<p>Henüz güvenlik taraması yapılmadı.</p>';
 const checked=new Date(scan.checkedAt).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'});
 return `<p>Son tarama · ${esc(checked)}</p>
 <div class="table-wrap"><table aria-label="Güvenlik taraması sonuçları"><thead>
 <tr><th>Kontrol</th><th>Durum</th><th>Sonuç</th></tr></thead><tbody>
 ${scan.checks.map(check=>{
  const state=Object.hasOwn(states,check.state)?check.state:'warning';
  return `<tr><th scope="row">${esc(check.label)}</th><td><strong class="health-state health-${state}">${states[state]}</strong></td><td>${esc(check.message)}</td></tr>`;
 }).join('')}</tbody></table></div>`;
}

export function securityScanPanel(scan){
 return `<section class="system-health-guide" aria-labelledby="securityScanTitle">
 <h3 id="securityScanTitle">Güvenlik taraması</h3>
 <p class="settings-note">İki portalın HTTPS başlıklarını, ayrı oturum yapılandırmasını ve yönetici MFA kapsamını kontrol eder.</p>
 <button class="btn" type="button" data-security-scan-run>Taramayı başlat</button>
 <p role="status" data-security-scan-status></p>
 <div data-security-scan-result>${securityScanResult(scan)}</div>
 </section>`;
}
