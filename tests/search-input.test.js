import test from 'node:test';
import assert from 'node:assert/strict';
import {bindSearchAction,configureSearchInput} from '../public/search-input.js';

function fixture(){
 const handlers=new Map(),calls=[];let current=true;
 const input={value:'  Ankara  ',attributes:{list:'old',autosave:'history'},matches:selector=>selector==='[data-query]',
  setAttribute(key,value){this.attributes[key]=value;},removeAttribute(key){delete this.attributes[key];}};
 const button={disabled:false};
 const root={querySelectorAll:()=>[input],querySelector:()=>input,addEventListener:(type,handler)=>handlers.set(type,handler),removeEventListener:type=>handlers.delete(type)};
 const dispose=bindSearchAction(root,{inputSelector:'[data-query]',buttonSelector:'[data-search]',current:()=>current,onSearch:value=>calls.push(value)});
 const emit=(type,details={})=>{let prevented=false;handlers.get(type)?.({target:type==='click'?{closest:()=>button}:input,preventDefault:()=>prevented=true,...details});return prevented;};
 return{input,button,calls,emit,dispose,set current(value){current=value;}};
}

test('Yerel arama yalnız Enter veya Ara ile çalışır; dış düzenleme formunu göndermez',()=>{
 const f=fixture();f.emit('input');assert.deepEqual(f.calls,[]);
 assert.equal(f.emit('keydown',{key:'Enter'}),true);assert.deepEqual(f.calls,['Ankara']);
 f.input.value='İzmir';assert.equal(f.emit('click'),true);assert.deepEqual(f.calls,['Ankara','İzmir']);f.dispose();
});
test('IME, başka tuş, kapalı bağlam ve devre dışı düğme arama başlatmaz',()=>{
 const f=fixture();f.emit('keydown',{key:'Enter',isComposing:true});f.emit('keydown',{key:'a'});
 f.button.disabled=true;f.emit('click');f.current=false;f.emit('keydown',{key:'Enter'});
 assert.deepEqual(f.calls,[]);f.dispose();f.current=true;f.emit('click');assert.deepEqual(f.calls,[]);
});
test('Arama geçmişi ve öneri bağlantıları kaldırılır; boş metin yalnız gönderimde uygulanır',()=>{
 const f=fixture();assert.equal(f.input.autocomplete,'off');assert.deepEqual(f.input.attributes,{results:'0'});
 f.input.value='';f.emit('input');assert.deepEqual(f.calls,[]);f.emit('keydown',{key:'Enter'});assert.deepEqual(f.calls,['']);
 configureSearchInput(null);f.dispose();
});
