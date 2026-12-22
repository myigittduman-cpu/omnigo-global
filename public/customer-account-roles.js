import {html,t} from './i18n.js';

export function customerAccountRoleLabel(user){
 return t(user.role==='admin'?'Omnigo':'Mağaza Yetkilisi');
}

export function customerAccountRoleField(){
 return html`<label data-store-role>Mağaza rolü
  <input name="storeRole" type="hidden" value="store_manager">
  <strong>Mağaza Yetkilisi</strong>
  <small>Omnigo yöneticileri kişisel izinleri Yetkiler bölümünden düzenleyebilir.</small>
 </label>`;
}
