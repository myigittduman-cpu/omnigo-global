export function normalizeCategorySearch(value){
 return String(value??'').toLocaleLowerCase('tr').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i').trim();
}

function categoryOption(host,row){
 const option=host.createElement('button');
 option.type='button';option.className='btn';
 const path=String(row.label??row.path??'').split(/\s*›\s*|\s+>\s+/).filter(Boolean);
 const name=host.createElement('strong'),code=host.createElement('small');
 name.textContent=path.pop()||String(row.id);
 code.textContent=String(row.id);
 code.className='category-code';
 const description=host.createElement('span');
 description.append(name);
 if(path.length){
  const parent=host.createElement('small');
  parent.textContent=path.join(' › ');
  description.append(parent);
 }
 option.append(description,code);
 return option;
}

export function bindListingCategoryDialog(button,{name,load,select,signal,remote=false}){
 const host=button.ownerDocument;
 let dialog=null,cached=null;
 signal?.addEventListener('abort',()=>dialog?.close(),{once:true});
 button.onclick=()=>{
  if(dialog)return;
  const popup=host.createElement('dialog');
  popup.className='product-category-dialog';
  popup.setAttribute('aria-label',name+' kategorileri');
  popup.innerHTML='<header><h3></h3><button type="button" class="btn" data-close>Kapat</button></header>'+
   '<div class="category-search"><label for="listing-category-query">Kategori ara</label><p role="status"></p>'+
   '<input id="listing-category-query" type="search" autocomplete="off" placeholder="Kategori adı veya kodu"></div>'+
   '<div class="product-category-scroll"><ul></ul></div>'+
   '<footer><button type="button" class="btn" data-retry hidden>Yeniden dene</button>'+
   '<button type="button" class="btn" data-more hidden>Daha fazla göster</button>'+
   '<button type="button" class="btn primary" data-choose disabled>Kategoriyi seç</button></footer>';
  popup.querySelector('h3').textContent=name+' kategorileri';
  const query=popup.querySelector('input'),output=popup.querySelector('ul'),status=popup.querySelector('[role=status]');
  const more=popup.querySelector('[data-more]'),retry=popup.querySelector('[data-retry]'),choose=popup.querySelector('[data-choose]');
  const controller=new AbortController();
  let rows=cached??[],limit=100,selected=null,timer,revision=0,loading=false,failed=false;
  function apply(row){
   if(!row)return;
   select(row);
   popup.close();
  }
  const visibleCategory=(row,keyword)=>keyword.split(/\s+/).every(word=>
   normalizeCategorySearch(row.label??row.path).includes(word)||String(row.id).includes(word));
  function paint(){
   const keyword=normalizeCategorySearch(query.value);
   const matches=remote||!keyword?rows:rows.filter(row=>visibleCategory(row,keyword));
   const fragment=host.createDocumentFragment();
   for(const row of matches.slice(0,limit)){
    const li=host.createElement('li'),option=categoryOption(host,row);
    option.setAttribute('aria-pressed',String(selected?.id===row.id));
    option.onclick=()=>{
     for(const prior of output.querySelectorAll('[aria-pressed=true]'))prior.setAttribute('aria-pressed','false');
     selected=row;option.setAttribute('aria-pressed','true');choose.disabled=false;
    };
    option.ondblclick=()=>apply(row);
    option.onkeydown=event=>{if(event.key==='Enter'){event.preventDefault();apply(row);}};
    li.append(option);fragment.append(li);
   }
   output.replaceChildren(fragment);
   more.hidden=matches.length<=limit;
   if(!loading&&!failed)status.textContent=matches.length?matches.length+' kategori':remote&&query.value.trim().length<2?
    'Aramak için en az iki karakter girin.':'Eşleşen kategori bulunamadı.';
  }
  async function refresh(){
   const request=++revision,keyword=query.value.trim();
   failed=false;retry.hidden=true;
   if(remote&&keyword.length<2){rows=[];loading=false;paint();return;}
   loading=true;status.textContent='Pazaryeri kategorileri yükleniyor…';
   try{
    const result=await load(keyword,controller.signal);
    if(request!==revision||controller.signal.aborted)return;
    rows=result;
    if(!remote)cached=result;
   }catch(error){
    if(request!==revision||controller.signal.aborted)return;
    failed=true;retry.hidden=false;status.textContent=error.message;
   }finally{
    if(request===revision&&!controller.signal.aborted){loading=false;paint();}
   }
  }
  query.oninput=()=>{
   selected=null;choose.disabled=true;limit=100;
   output.parentElement.scrollTop=0;
   if(!remote){paint();return;}
   clearTimeout(timer);++revision;loading=true;rows=[];status.textContent='Pazaryeri kategorileri aranıyor…';paint();
   timer=setTimeout(refresh,300);
  };
  popup.querySelector('[data-close]').onclick=()=>popup.close();
  more.onclick=()=>{limit+=100;paint();};
  retry.onclick=()=>void refresh();
  choose.onclick=()=>apply(selected);
  popup.addEventListener('close',()=>{
   clearTimeout(timer);controller.abort();popup.remove();dialog=null;
   if(button.isConnected)button.focus({preventScroll:true});
  },{once:true});
  dialog=popup;host.body.append(popup);popup.showModal();query.focus();
  if(cached)paint();else void refresh();
 };
}
