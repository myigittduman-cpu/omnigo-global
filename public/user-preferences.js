import {api} from './api.js';
import {applyMenuAppearance} from './menu-appearance.js';
import {currentLanguage,setLanguage} from './i18n.js';
export const themeLabels=Object.freeze({
 'classic-navy':'Omnigo Klasik Lacivert (varsayılan)',
 'omnigo-web':'Omnigo Web',
 light:'Fildişi (açık)',
 burgundy:'Bordo ve Porselen',
 'petrol-smoke':'Petrol ve Duman',
 'graphite-copper':'Grafit ve Bakır'
});
export const preferenceDefaults=()=>({theme:'classic-navy',fontSize:'standard',fontFamily:'system',density:'comfortable',reducedMotion:false,language:'tr',shipmentLayouts:{},menuStyle:'modern'});
export const themeFor=value=>Object.hasOwn(themeLabels,value)?value:preferenceDefaults().theme;
// Standalone setup windows have no portal shell. Keep their native fallback on failure.
export async function loadSetupTheme(doc=document,request=api){
 try{
  const {preferences}=await request('/account/preferences');
  if(themeFor(preferences?.theme)!=='omnigo-web')return;
  const sheet=doc.createElement('link');
  sheet.rel='stylesheet';
  sheet.href='/omnigo-web.css';
  sheet.onload=()=>{doc.documentElement.dataset.theme='omnigo-web';};
  doc.head.append(sheet);
 }catch{
  // Preferences must never block authorization or provider setup.
 }
}
export function applyPreferences(values={...preferenceDefaults(),language:currentLanguage()},root=document.documentElement){
 const defaults=preferenceDefaults();
 root.dataset.theme=themeFor(values.theme);
 applyMenuAppearance(values.menuStyle,root);
 for(const key of ['fontSize','fontFamily','density'])root.dataset[key]=defaults[key];
 root.dataset.reducedMotion=String(values.reducedMotion===true);
 if(values.language!==undefined){root.lang=setLanguage(values.language);}
}
export async function loadPreferences(user){
 const result=await api('/account/preferences');user.preferences=result;applyPreferences(result.preferences);return result;
}
export function applySharedAppearance(user,appearance){
 const previous=user.preferences?.preferences;
 if(!previous)return false;
 const {theme,menuStyle,shipmentLayouts}=appearance;
 const layouts=shipmentLayouts??{};
 const layoutsChanged=JSON.stringify(previous.shipmentLayouts??{})!==JSON.stringify(layouts);
 if(previous.theme===theme&&previous.menuStyle===menuStyle&&!layoutsChanged)return false;
 const values={...previous,theme,menuStyle,shipmentLayouts:layouts};
 user.preferences={...user.preferences,preferences:values};
 applyPreferences(values);
 return layoutsChanged;
}
