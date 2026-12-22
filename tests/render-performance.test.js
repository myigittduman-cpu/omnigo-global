import test from 'node:test';
import assert from 'node:assert/strict';
import {html,text,setLanguage} from '../public/i18n.js';
import {setCustomerLanguage} from '../public/customer-language.js';
import {money} from '../public/ui.js';
import {notificationTime} from '../public/notification-time.js';

test('Repeated renders keep interpolated values, wording and locale isolated',()=>{
 const row=value=>html`<b>Pazaryeri / Hakediş Bildirimleri</b><span>${value}</span>`;
 const title=value=>text`Pazaryeri / Hakediş Bildirimleri ${value}`;
 try{
  setLanguage('tr',{persist:false});
  for(const role of ['client','admin','client']){
   setCustomerLanguage(role);
   const label=role==='client'?'Hakediş Bildirimleri':'Pazaryeri / Hakediş Bildirimleri';
   for(const value of ['Alpha','Beta','Yönetici','{0}']){
    assert.equal(row(value),'<b>'+label+'</b><span>'+value+'</span>');
    assert.equal(title(value),label+' '+value);
   }
  }
  for(const [language,locale] of [['en','en-GB'],['de','de-DE'],['tr','tr-TR']]){
   setLanguage(language,{persist:false});
   assert.equal(money(125430),new Intl.NumberFormat(locale,{style:'currency',currency:'TRY',maximumFractionDigits:2}).format(1254.30));
   assert.match(notificationTime('2026-01-01 20:03:00'),/23:03/);
  }
 }finally{setLanguage('tr',{persist:false});setCustomerLanguage('admin');}
});
