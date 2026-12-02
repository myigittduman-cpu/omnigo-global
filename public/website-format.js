export const escapeWebsite=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
export const websiteMoney=value=>new Intl.NumberFormat('tr-TR',{style:'currency',currency:'TRY'}).format(value/100);
export const websiteId=()=>Array.from(crypto.getRandomValues(new Uint8Array(32)),v=>v.toString(16).padStart(2,'0')).join('');
export function websiteTarget(row){const value=String(row.target||'');return row.kind==='external'?(/^https:\/\//.test(value)?value:'#home'):row.kind==='home'?'#home':row.kind==='catalog'?'#catalog':'#'+row.kind+'/'+encodeURIComponent(value);}
