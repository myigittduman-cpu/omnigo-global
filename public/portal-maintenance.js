import {createMaintenanceClock} from './portal-maintenance-clock.js';

const dialog = globalThis.document?.getElementById('portalMaintenance');
const login = dialog?.querySelector('[data-maintenance-login]');
const clock = dialog?.querySelector('[data-countdown]');
const message = dialog?.querySelector('[data-maintenance-status]');
const reopening = dialog?.querySelector('[data-maintenance-end]');
let endCheck;
let clockState = null;
let blocked = false;
let loginRequested = false;
let request = null;
let hasWorkspace = () => false;
let retainedWorkspace = false;
let premium;
function customerScreen(enabled) {
  if (enabled && !premium) {
    const host = document.createElement('div');
    premium = host.attachShadow({mode:'open'});
    premium.innerHTML = `<link rel="stylesheet" href="/customer-maintenance.css"><div class="screen">
<header><strong>OMNIGO GLOBAL</strong><span><i></i><span role="status">Bakım devam ediyor</span></span></header>
<main><article><aside>PLANLI BAKIM</aside><h1>Omnigo’yu<br><em>güncelliyoruz.</em></h1><p>Yeni özellikleri devreye alıyoruz. Çalışma tamamlandığında panelinize yeniden erişebilirsiniz.</p><small>Tahmini kalan süre</small><section><div><b>08</b>Saat</div><u>:</u><div><b>00</b>Dakika</div><u>:</u><div><b>00</b>Saniye</div></section></article>
<figure><i></i><img src="/assets/omnigo-logo.png" alt="Omnigo Global"><i></i></figure></main>
<footer>Bakım sona erdiğinde bu ekran otomatik olarak kapanacak.<span>Omnigo Global &nbsp; • &nbsp; Müşteri Portalı</span></footer>
    </div>`;
    dialog.append(host);
  }
  if (!premium) return;
  premium.host.hidden = !enabled;
  dialog.querySelector('.og-maintenance-stage').style.display = enabled ? 'none' : '';
  if (enabled) dialog.setAttribute('aria-label','Planlı bakım');
  else dialog.removeAttribute('aria-label');
}

export function registerMaintenanceWorkspace(isMounted) { hasWorkspace = isMounted; }

export function portalMaintenanceBlocked() { return blocked; }

function renderClock() {
  if (!clockState || !dialog.open) return;
  const {seconds, text, progress} = clockState();
  if (premium && !premium.host.hidden) {
    const digits = text.split(':');
    premium.querySelectorAll('b').forEach((node,i)=>{
      if (node.textContent !== digits[i]) node.textContent = digits[i];
    });
    const status = premium.querySelector('[role=status]');
    if (!seconds) status.textContent = 'Erişim kontrol ediliyor…';
  }
  if (clock.textContent !== text) {
    clock.textContent = text;
    clock.dateTime = 'PT' + seconds + 'S';
  }
  dialog.style.setProperty('--remaining', progress * 100 + '%');
  const label = seconds ? 'Bakım devam ediyor' : 'Erişim kontrol ediliyor…';
  if (message.textContent !== label) message.textContent = label;
}

export function applyPortalMaintenance(status) {
  if (!dialog || typeof status?.active !== 'boolean') return;
  clearTimeout(endCheck);
  const wasBlocked = blocked;
  blocked = status.active;
  customerScreen(blocked && status.customerScreen === true);
  if (!blocked) {
    clockState = null;
    loginRequested = false;
    if (dialog.open) dialog.close();
    if (wasBlocked && !retainedWorkspace && !hasWorkspace()) location.reload();
    retainedWorkspace = false;
    return;
  }
  if (!wasBlocked) retainedWorkspace = hasWorkspace();
  clockState = createMaintenanceClock(status);
  const delay = status.endsAt - status.serverNow;
  if (delay > 0) endCheck = setTimeout(checkPortalMaintenance, delay + 100);
  if (reopening && Number.isFinite(status.endsAt)) {
    const end = new Date(status.endsAt);
    if (end.toISOString() !== reopening.dateTime) {
      reopening.dateTime = end.toISOString();
      reopening.textContent = end.toLocaleString('tr-TR', {
        timeZone: 'Europe/Istanbul', day: 'numeric', month: 'long', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
      }) + ' TSİ';
      reopening.parentElement.hidden = false;
    }
  }
  if (loginRequested && status.allowLogin) return;
  loginRequested = false;
  login.hidden = !status.allowLogin;
  const update = document.getElementById('webUpdateDialog');
  if (update?.open) update.close();
  if (!dialog.open) {
    window.getSelection()?.removeAllRanges();
    dialog.showModal();
  }
  renderClock();
}

export function checkPortalMaintenance() {
  if (!dialog) return Promise.resolve();
  request ??= fetch('/api/maintenance', {
    cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout(8000),
  }).then(response => response.ok ? response.json() : null)
    .then(applyPortalMaintenance)
    .catch(() => {})
    .finally(() => { request = null; });
  return request;
}

if (dialog) {
  for (const type of ['cancel', 'contextmenu', 'selectstart', 'copy', 'dragstart']) {
    dialog.addEventListener(type, event => event.preventDefault());
  }
  dialog.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && ['a','c','x'].includes(event.key.toLowerCase())) {
      event.preventDefault();
      event.stopPropagation();
    }
  });
  login.addEventListener('click', () => {
    loginRequested = true;
    dialog.close();
    document.querySelector('#app input')?.focus();
  });
  window.addEventListener('online', checkPortalMaintenance);
  window.addEventListener('omnigo-application-ready', checkPortalMaintenance);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) void checkPortalMaintenance();
  });
  setInterval(renderClock, 250);
  setInterval(() => { if (!document.hidden) void checkPortalMaintenance(); }, 15000);
  void checkPortalMaintenance();
}
