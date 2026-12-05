import {esc,initials} from './ui.js';

// Shared presentation rule: administrator artwork never depends on a personal upload or selected store.
export const adminPortraitUrl='/assets/omnigo-profile-v1.png';
export const hasUserPortrait=user=>user?.role==='admin'||Boolean(user?.avatarVersion);
export const portraitUrl=user=>user?.role==='admin'?adminPortraitUrl:'/api/account/portraits/'+Number(user?.id)+'?v='+Number(user?.avatarVersion||0);

export const companyWordmarkClass=name=>{
 const label=String(name??'').normalize('NFC').trim().toLocaleLowerCase('tr-TR');
 if(/^vizyona(?: beyaz eşya)?$/u.test(label))return ' vizyona-wordmark';
 return /^f[iı]esta ankastre$/u.test(label)?' fiesta-wordmark':'';
};

export function userPortraitMarkup(user,{fallbackName=user?.name,alt='',companyName}={}){
 const wordmark=user?.role==='client'?companyWordmarkClass(companyName):'';
 const storeLogo=user?.role==='client';
 const source=portraitUrl(user)+(storeLogo?'&fit=1':'');
 return hasUserPortrait(user)?'<img src="'+esc(source)+'" alt="'+esc(alt)+'"'+(wordmark?' class="'+wordmark.trim()+'"':'')+(storeLogo?' data-company-logo-frame':'')+'>':esc(initials(fallbackName));
}
