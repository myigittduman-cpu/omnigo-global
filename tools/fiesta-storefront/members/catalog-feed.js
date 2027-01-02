// Management-only read model. Never append stock-only items to an editor or publication.
const sessions=new WeakMap();
const fiestaKey='911adc486e89d8de30d32593c3d41066';
export const skuCode=row=>String(row.sku??'').trim().toUpperCase();
const invalid=()=>new Error('Mağaza ve katalog bilgileri doğrulanamadı.');

export function catalogView(project,scope){
 const params=new URLSearchParams(scope);
 if(params.getAll('company').length!==1||params.getAll('site').length!==1||
    !Number.isSafeInteger(project?.company)||project.company<1||String(project.company)!==params.get('company')||
    !/^[a-f0-9]{32}$/.test(project.key)||project.key!==params.get('site')||
    !Number.isSafeInteger(project.version)||project.version<0||
    !Array.isArray(project.site?.catalog)||!Array.isArray(project.site.shop?.categories))throw invalid();
 const {catalog}=project.site;
 const keys=new Set(),codes=new Set();
 for(const item of catalog){
  if(!item||typeof item.key!=='string'||!item.key||keys.has(item.key))throw invalid();
  keys.add(item.key);
  codes.add(skuCode(item));
 }
 const fiesta=project.company===4&&project.key===fiestaKey;
 const stock=fiesta?project.mainWarehouse:project.sharedCatalog;
 if(stock!=null&&(!Array.isArray(stock.rows)||typeof stock.current!=='boolean'||
   (stock.current&&!Number.isFinite(Date.parse(stock.checkedAt)))||
   stock.rows.some(row=>!row||typeof row!=='object')))throw invalid();
 const extras=[];
 if(!fiesta&&stock){
  const unique=new Map();
  for(const row of stock.rows){
   const code=skuCode(row);
   if(!code||codes.has(code)||row.archived!==false)continue;
   unique.set(code,unique.has(code)?null:row);
  }
  for(const row of unique.values()){
   if(!row||typeof row.key!=='string'||!row.key)continue;
   const key='stock:'+row.key;
   if(keys.has(key))throw invalid();
   keys.add(key);
   extras.push({key,sku:row.sku,title:row.title,barcode:row.barcode,
    priceCents:stock.current&&!row.review?row.priceCents:null});
  }
 }
 return {project,stock,fiesta,extras,items:catalog.concat(extras),source:fiesta?'Paraşüt Ana Depo':stock?'Omnigo Stok Kartları':''};
}

// Coalesce overlapping reads. A verified save may supersede a pending pre-save read.
export function catalogFeed(session,scope,seed){
 let feeds=sessions.get(session);
 if(!feeds){feeds=new Map();sessions.set(session,feeds);}
 if(feeds.has(scope))return feeds.get(scope);
 let latest=catalogView(seed,scope),pending,sequence=0,closed=false,checked=Date.now();
 const listeners=new Set();
 const read=async(force=false)=>{
  if(closed)throw invalid();
  if(!force&&pending)return pending;
  const id=++sequence;
  pending=(async()=>{
   const project=await session.request('/websites?'+scope);
   if(closed||sequence!==id)throw invalid();
   const next=catalogView(project,scope);
   if(project.version<latest.project.version||
     Date.parse(next.stock?.checkedAt)<Date.parse(latest.stock?.checkedAt))throw invalid();
   latest=next;
   checked=Date.now();
   for(const listener of listeners)listener(next);
   return next;
  })();
  try{return await pending;}
  finally{if(sequence===id)pending=null;}
 };
 const feed={get current(){return latest;},read,
  refreshIfDue(){if(!closed&&Date.now()-checked>=55000)return read();},
  subscribe(listener){listeners.add(listener);return ()=>listeners.delete(listener);}
 };
 feeds.set(scope,feed);
 window.addEventListener('web-signed-out',()=>{
  closed=true;sequence++;listeners.clear();feeds.delete(scope);latest=null;
 },{once:true});
 return feed;
}

export function watchDashboard(home,feed,paint){
 const editable=()=>home.querySelector('dialog[open],[data-desk-dirty]');
 const visible=()=>home.isConnected&&!document.hidden&&!editable();
 const render=view=>{if(visible())paint(view);};
 const unsubscribe=feed.subscribe(render);
 const refresh=async()=>{
  if(!visible())return;
  render(feed.current);
  // The open warehouse already refreshes this same feed.
  if(home.querySelector('[data-main-warehouse][open]'))return;
  try{await feed.refreshIfDue();}
  catch{if(visible())home.querySelector('[data-version]').textContent='Son doğrulanan katalog gösteriliyor. Yenileme bekleniyor.';}
 };
 const timer=setInterval(refresh,55000);
 const close=()=>{
  clearInterval(timer);unsubscribe();
  document.removeEventListener('visibilitychange',refresh);
  window.removeEventListener('pageshow',refresh);
 };
 window.addEventListener('web-signed-out',close,{once:true});
 document.addEventListener('visibilitychange',refresh);
 window.addEventListener('pageshow',refresh);
 void refresh();
 return refresh;
}
