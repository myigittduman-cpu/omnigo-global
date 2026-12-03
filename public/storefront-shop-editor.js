import {shopEditorView,shopDefaults,shopProductDefaults} from './storefront-shop-editor-view.js';
import {uploadStorefrontFile} from './storefront-media.js';
import {parseMoneyAmount} from './money-value.js';
const parts=path=>path.split('.').filter(p=>p!==''&&!['__proto__','constructor','prototype'].includes(p));
const at=(state,path)=>parts(path).reduce((value,key)=>value?.[key],state);
const parent=(state,path)=>{const keys=parts(path),key=keys.pop();return {object:keys.reduce((value,k)=>value?.[k],state),key};};
const id=()=> 's'+Array.from(crypto.getRandomValues(new Uint8Array(5)),n=>n.toString(16).padStart(2,'0')).join('');
const editorState=value=>{
 const defaults=shopDefaults(),saved=structuredClone(value||{});
 return {...defaults,...saved,paymentMethods:{...defaults.paymentMethods,...saved.paymentMethods}};
};
export function bindStorefrontShopEditor(host,{data,company,urls,getProducts,current,signal,onChange,onError,onLayoutChange}){
 let state=editorState(data.site.shop),pending=0;
 const sync=()=>{
  const products=getProducts();state.products=products.map(p=>state.products.find(r=>r.key===p.key)||shopProductDefaults(p.key));
  const categoryIds=new Set(state.categories.map(c=>c.id)),brandIds=new Set(state.brands.map(b=>b.id)),pageIds=new Set(state.pages.map(p=>p.id)),productKeys=new Set(products.map(p=>p.key));
  state.categories.forEach(c=>{if(c.parentId&&(!categoryIds.has(c.parentId)||state.categories.find(p=>p.id===c.parentId)?.parentId))c.parentId=null;});
  state.products.forEach(p=>{if(!categoryIds.has(p.categoryId))p.categoryId=null;if(!brandIds.has(p.brandId))p.brandId=null;});
  state.looks.forEach(l=>l.points=l.points.filter(p=>!p.productKey||productKeys.has(p.productKey)));
  state.campaigns.forEach(c=>{const valid={category:categoryIds,brand:brandIds,page:pageIds,product:productKeys}[c.targetKind];if(valid&&!valid.has(c.targetId))c.targetId=null;});
 };
 const paint=()=>{
  sync();const open=new Set([...host.querySelectorAll('details[open]')].map(el=>el.dataset.shopGroup||el.dataset.shopRow));
  host.innerHTML=shopEditorView(state,{urls,products:getProducts()});host.querySelectorAll('details').forEach(el=>el.open=open.has(el.dataset.shopGroup||el.dataset.shopRow));
 };
 const notify=()=>{sync();onChange();};
 host.addEventListener('input',event=>{
  if(!current()||pending)return;const field=event.target,path=field.dataset.shopField;if(!path)return;const ref=parent(state,path);if(!ref.object||!(ref.key in ref.object))return;
  let value=field.type==='checkbox'?field.checked:field.type==='number'?Number(field.value):field.value;
  if(path.endsWith('compareAtCents')){try{value=parseMoneyAmount(value,{optional:true});}catch{/* Kaydetme doğrulaması eksik tutarı açıklayacak. */}}
  if(/(?:parentId|categoryId|brandId|targetId)$/.test(path)&&value==='')value=null;
  ref.object[ref.key]=value;
  if(['label','name','title'].includes(ref.key)){const summary=field.closest('.shop-item')?.querySelector(':scope > summary');if(summary)summary.textContent=String(value||'Yeni kayıt');}
  if(path==='layout')onLayoutChange?.(value);
  if(path.endsWith('targetKind')){ref.object.targetId=null;paint();}
  notify();
 },{signal});
 host.addEventListener('click',event=>{
  const button=event.target.closest('button');if(!button||button.disabled||!current()||pending)return;
  const group=button.dataset.shopAdd||button.dataset.shopRemove||button.dataset.shopShift;
  if(group){const rows=at(state,group);if(!Array.isArray(rows))return;const index=Number(button.dataset.index);
   if(button.dataset.shopAdd){const kind=group.endsWith('.points')?'points':group;const limits={advantages:4,categories:40,brands:20,campaigns:4,looks:6,pages:16,'footer.links':12,points:10};if(rows.length>=(limits[kind]||0)){onError('Bu alandaki en fazla kayıt sayısına ulaşıldı.');return;}
    const fresh={advantages:()=>({title:'Yeni bilgi',text:''}),categories:()=>({id:id(),label:'Yeni kategori',parentId:null,imageKey:null}),brands:()=>({id:id(),name:'Yeni marka',description:'',logoKey:null,imageKey:null}),campaigns:()=>({id:id(),title:'Yeni kampanya',text:'',button:'Ürünleri keşfet',imageKey:null,targetKind:'all',targetId:null}),looks:()=>({id:id(),title:'Görselden alışveriş',caption:'',imageKey:null,points:[]}),pages:()=>({id:id(),title:'Yeni sayfa',kind:'custom',body:'',imageKey:null,galleryKeys:[]}),points:()=>({productKey:getProducts()[0]?.key||null,x:50,y:50}),'footer.links':()=>({id:id(),label:'Yeni bağlantı',url:''})};rows.push(fresh[kind]());
   }else if(button.dataset.shopRemove&&Number.isInteger(index))rows.splice(index,1);
   else if(button.dataset.shopShift){const next=index+Number(button.dataset.direction);if(next>=0&&next<rows.length)[rows[index],rows[next]]=[rows[next],rows[index]];}
   paint();notify();return;
  }
  const path=button.dataset.shopClear;if(path){const ref=parent(state,path);if(!ref.object)return;if(Array.isArray(ref.object[ref.key]))ref.object[ref.key]=ref.object[ref.key].filter(key=>key!==button.dataset.shopAsset);else ref.object[ref.key]=null;paint();notify();}
 },{signal});
 host.addEventListener('change',async event=>{
  const input=event.target,path=input.dataset.shopFile,file=input.files?.[0];if(!path||!file||!current())return;
  if(pending){input.value='';return;}const ref=parent(state,path);if(!ref.object)return;
  if(Array.isArray(ref.object[ref.key])&&ref.object[ref.key].length>=6){onError('En fazla 6 görsel ekleyebilirsiniz.');input.value='';return;}
  const controls=[...host.querySelectorAll('input,select,textarea,button')].map(el=>[el,el.disabled]);
  pending++;controls.forEach(([el])=>el.disabled=true);onError('Dosya yükleniyor…');
  try{const result=await uploadStorefrontFile(file,company,{video:input.hasAttribute('data-shop-video')});if(!current()||parent(state,path).object!==ref.object)return;urls[result.key]=result.url;
   if(Array.isArray(ref.object[ref.key])){if(!ref.object[ref.key].includes(result.key))ref.object[ref.key].push(result.key);}else ref.object[ref.key]=result.key;
   paint();notify();onError('Dosya önizlemeye eklendi. Taslağı kaydetmeyi unutmayın.');
  }catch(error){if(current())onError(error.message);}finally{pending--;controls.forEach(([el,disabled])=>{if(el.isConnected)el.disabled=disabled;});if(input.isConnected)input.value='';}
 },{signal});
 paint();return {read:()=>{sync();return structuredClone(state);},restore:value=>{state=editorState(value);paint();},refresh:paint,isBusy:()=>pending>0};
}
