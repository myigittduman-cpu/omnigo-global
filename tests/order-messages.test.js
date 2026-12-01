import test from 'node:test';
import assert from 'node:assert/strict';
import {orderMessagesPage,orderMessagesView} from '../public/order-messages.js';
import {workspaceNavigation,clientPages} from '../public/workspace-navigation.js';
import {customerCan} from '../public/customer-access.js';

const state=()=>({user:{id:1,role:'admin'},view:orderMessagesView,company:1,
 companies:[{id:1,name:'Birinci mağaza'},{id:2,name:'İkinci mağaza'}],
 data:{channels:[{name:'Hepsiburada',status:'active',connection:'connected'}]}});
const names={inbox:'Pazaryeri Soruları',orderMessages:'Sipariş Mesajları'};

test('Sipariş Mesajları ayrı bir yönetici sayfasıdır; müşteri yetkileri genişlemez',()=>{
 const admin=state(),before=structuredClone(admin);
 const nav=workspaceNavigation(names,admin);
 assert.equal((nav.match(/data-nav="orderMessages"/g)||[]).length,1);
 assert.equal((nav.match(/data-nav="inbox"/g)||[]).length,1);
 assert.match(nav,/data-menu-group="operations"/);
 assert.equal(customerCan(admin,orderMessagesView),true);
 assert.equal(customerCan(admin,orderMessagesView,'create'),false);
 assert.deepEqual(admin,before);
 const client={...state(),user:{id:2,role:'client'},data:{workspaceAccess:{pages:{orderMessages:'shown'},grants:{orderMessages:{view:true}}}}};
 assert.equal(customerCan(client,orderMessagesView),false);
 assert.ok(!clientPages.includes(orderMessagesView));
 assert.doesNotMatch(workspaceNavigation(names,client),/data-nav="(?:orderMessages|inbox)"/);
 assert.doesNotMatch(orderMessagesPage(client),/Birinci mağaza|data-order-messages|<table/);
});

test('Hazırlık alanı soru verilerini sohbet diye göstermez ve gönderim sunmaz',()=>{
 const input=state();
 Object.defineProperty(input,'inboxData',{get(){throw new Error('Pazaryeri Soruları verisi okunmamalı');}});
 const html=orderMessagesPage(input);
 assert.match(html,/API erişimi bekleniyor/);
 assert.match(html,/Henüz canlı sohbet mesajı alınmıyor/);
 assert.match(html,/Mesajlarım \/ Sohbetler/);
 assert.equal((html.match(/scope="col"/g)||[]).length,5);
 assert.doesNotMatch(html,/<(?:form|textarea|button)\b|data-inbox|0 (?:mesaj|kayıt)|Son kontrol/);
});

test('Mağaza değişimi güncel bağlamı kullanır; bağlantısız mağazaya hazır etiketi verilmez',()=>{
 const input=state();
 assert.match(orderMessagesPage(input),/Birinci mağaza/);
 input.company=2;input.data={channels:[]};
 const html=orderMessagesPage(input);
 assert.match(html,/İkinci mağaza/);
 assert.match(html,/Hepsiburada bağlantısı bulunmuyor/);
 assert.doesNotMatch(html,/Birinci mağaza|API erişimi bekleniyor/);
 input.companies[1].name='<img src=x onerror=alert(1)>';
 assert.doesNotMatch(orderMessagesPage(input),/<img src=x/);
 assert.match(orderMessagesPage(input),/&lt;img src=x/);
 input.company=999;
 assert.doesNotMatch(orderMessagesPage(input),/data-order-messages|İkinci mağaza/);
 assert.match(orderMessagesPage(input),/Önce çalışmak istediğiniz mağazayı seçin/);
});
