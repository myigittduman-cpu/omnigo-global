import {whatsappIcon} from './document-share.js';
import {html,t} from './i18n.js';
import {esc,icon} from './ui.js';
import {workspaceIcon} from './workspace-icons.js';

const printerIcon='<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8V3h10v5M7 17H4V9h16v8h-3M7 14h10v7H7zM16.5 11h.5"/></svg>';
const downloadIcon='<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M4 16v5h16v-5"/></svg>';
const chevron='<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

function outputButton(action,label,symbol,kind){
  if(!action)return '';
  if(!/^data-[a-z][a-z0-9-]*$/.test(action.attr))throw new TypeError('Belge düğmesinin işlem alanı geçersiz.');
  const attribute=action.value==null?action.attr:`${action.attr}="${esc(action.value)}"`;
  const caption=esc(t(action.label||label));
  return html`<button class="btn document-output-button" type="button" ${attribute} data-output-kind="${kind}" aria-label="${caption}" ${action.disabled?'disabled':''} ${action.title?`title="${esc(t(action.title))}"`:''}>${symbol}<span>${caption}</span></button>`;
}

export function documentOutputActions({excel,pdf,print,share}){
  if(!excel&&!pdf&&!print&&!share)return '';
  const downloads=excel||pdf?html`<span class="document-download"><button type="button" class="btn document-output-button document-download-trigger" data-download-menu-toggle aria-expanded="false">${downloadIcon}<span>İndir</span>${chevron}</button><span class="document-download-options" role="group" aria-label="İndirme seçenekleri" popover="auto" hidden>${outputButton(excel,'Excel indir',workspaceIcon('excel'),'excel')}${outputButton(pdf,'PDF İndir',icon('reports'),'pdf')}</span></span>`:'';
  return html`<span class="document-output-actions" role="group" aria-label="Belge işlemleri">${downloads}${outputButton(print,'Yazdır',printerIcon,'print')}${outputButton(share,'WhatsApp ile paylaş',whatsappIcon,'share')}</span>`;
}
