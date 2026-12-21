import {html,t} from './i18n.js';

export function tableSizeControl(current=20,initial=20){
 const size=Number.isSafeInteger(Number(current))&&Number(current)>0?Number(current):20;
 const sizes=[...new Set([size,initial,20,50,100].filter(n=>Number.isSafeInteger(n)&&n>0))].sort((a,b)=>a-b);
 return html`<label class="table-size-control"><span>${t('Sayfa başına')}</span><select data-table-size aria-label="${t('Sayfa başına')}">${sizes.map(n=>`<option value="${n}"${n===size?' selected':''}>${n}</option>`).join('')}</select></label>`;
}
