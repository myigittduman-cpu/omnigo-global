// The public preview shares an origin with the client. Keep preferences and drafts
// private to this document, even if a real portal tab is open at the same time.
function transientStorage(){
 const records=new Map();
 return {
  get length(){return records.size;},
  key(index){return Array.from(records.keys())[index]??null;},
  getItem(key){return records.get(String(key))??null;},
  setItem(key,value){records.set(String(key),String(value));},
  removeItem(key){records.delete(String(key));},
  clear(){records.clear();}
 };
}
for(const name of ['localStorage','sessionStorage']){
 Object.defineProperty(window,name,{value:transientStorage(),configurable:true});
}
