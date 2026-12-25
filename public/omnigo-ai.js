import {api} from './api.js';
import {adminWorkspaceMenuAvailable} from './admin-hidden-menus.js';
import {contentError,loadingState} from './content-state.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {esc,money} from './ui.js';
import {html,t} from './i18n.js';

if(typeof document!=='undefined'){
 const link=document.createElement('link');
 link.rel='stylesheet';
 link.href=new URL('omnigo-ai.css',import.meta.url).href;
 document.head.append(link);
}

const daily='Günlük özet';
const spark='<svg width="22" height="22" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3Q11.3 11 19.5 12.5Q11.3 14 10 22Q8.7 14 .5 12.5Q8.7 11 10 3ZM19 1v7m-3.5-3.5h7M20 17v4m-2-2h4"/></svg>';
const captions=new Map([
 ['Bugün öncelikle hangi sorunlarla ilgilenmeliyim?','Öncelikler'],
 ['Bugün hangi pazaryerinde ne kadar satış yaptık?','Günlük satış'],
 ['Mağazaları karşılaştır','Mağazalar'],
 ['Hangi ürünlerin stoğu tükenmek üzere?','Kritik stok'],
 ['Bu hafta ne kadar hakediş bekliyoruz?','Hakedişler'],
 ['Rakip fiyatlarına göre hangi ürünleri incelemeliyim?','Rakipler'],
 ['Kârlılığımız nasıl?','Kârlılık'],
 ['Hangi bağlantılarda aktarım sorunu var?','Aktarımlar'],
 ['Olağandışı bir durum var mı?','Olağandışı'],
 ['Fiyat sapmaları','Sapmalar']
]);
const titles={listing_coverage:'Pazaryeri ilanları',sales:'Satış özeti',summary:'Günlük özet',priorities:'Öncelikler',health:'Bağlantılar',stock:'Stok durumu',price:'Fiyat önerisi',competitors:'Rakip analizi',price_anomaly:'Fiyat sapmaları',anomaly:'Satış analizi',compare:'Mağaza karşılaştırması',payouts:'Hakedişler',profit:'Kârlılık'};
function renderReport(container,result){
 const add=(parent,tag,value)=>{
  const element=document.createElement(tag);
  element.textContent=value;
  parent.append(element);
  return element;
 };
 if(result.status==='ok'&&Object.hasOwn(titles,result.intent))add(container,'h3',t(titles[result.intent]));
 const lines=result.answer.replace(/\. +(?=\d{2}\/\d{2}\/\d{4} |\d{4}-\d{2}-\d{2} |Kesinleşen |Kısmi kapsam|Karşılaştırma için|Sipariş sayısı |Ciro )/g,'.\n').split(/\r?\n/);
 for(const line of lines){
  if(!line.trim())continue;
  if(line==='Seçilen dönemde pazaryeri performansı'||line==='Beklenen ödeme tarihleri'){
   add(container,'h3',line);
   continue;
  }
  const parts=line.split(' · ');
  if(parts.length>1&&parts.length<=3&&/^(?:\d+ sipariş|Toplam Ciro |[\d.,]+ TL)/.test(parts[1])){
   const row=add(container,'div','');
   row.className='ai-metric';
   const label=parts.shift();
   const payout=/^(.+), (\d{2}\/\d{2}\/\d{4})$/.exec(label);
   if(payout){
    row.classList.add('ai-payout');
    row.classList.toggle('ai-day-total',payout[1]==='Gün toplamı');
    const name=add(row,'span',payout[1]+', ');
    add(name,'span',payout[2]).className='ai-period';
   }else add(row,'span',label).classList.toggle('ai-period',/^(?:\d{2}\/\d{2}\/\d{4}|\d{4}-\d{2}-\d{2})/.test(label));
   add(row,'b',parts.join(' · '));
  }else add(container,'p',line);
 }
}
function revealAnswer(reply){
 if(document.hidden||reply.closest('[hidden]')||document.documentElement.dataset.reducedMotion==='true'||
    matchMedia('(prefers-reduced-motion: reduce)').matches||!reply.animate)return;
 const steps=[],wrapped=[];
 for(const block of reply.querySelector('.ai-text').children){
  if(block.matches('p,h3')&&steps.length<110){
   const words=block.textContent.match(/\s*\S+(?:[ \u00a0]TL\b)?\s*/gu)??[];
   if(words.length>1&&words.length+steps.length<=130){
    const spans=words.map(word=>{
     const span=document.createElement('span');
     span.textContent=word;
     return span;
    });
    wrapped.push([block,block.textContent]);
    block.replaceChildren(...spans);
    steps.push(...spans);
    continue;
   }
  }
  if(block.matches('.ai-metric'))steps.push(...block.children);
  else steps.push(block);
 }
 const chart=reply.querySelector('.ai-bars');
 if(chart)steps.push(chart);
 const interval=Math.min(46,1650/Math.max(steps.length,1));
 const animations=steps.map((element,index)=>element.animate([{opacity:0},{opacity:1}],{
  delay:index*interval,duration:95,fill:'backwards',easing:'ease-out'
 }));
 Promise.allSettled(animations.map(animation=>animation.finished)).then(()=>{
  for(const [block,text] of wrapped)block.textContent=text;
 });
}
function renderAnswer(reply,result){
 reply.innerHTML='<div class="ai-speaker">'+spark+'Omnigo AI</div><div class="ai-text"></div>';
 renderReport(reply.lastElementChild,result);
 if(!Array.isArray(result.bars))return;
 const bars=result.bars.filter(b=>typeof b?.label==='string'&&Number.isSafeInteger(b.cents)&&b.cents>0).slice(0,5);
 if(!bars.length)return;
 const max=Math.max(...bars.map(b=>b.cents));
 const chart=document.createElement('div');
 chart.className='ai-bars';
 for(const {label,cents} of bars){
  const line=document.createElement('div');
  line.className='ai-bar';
  line.innerHTML='<span></span><i aria-hidden="true"><b></b></i><strong></strong>';
  line.firstElementChild.textContent=label;
  line.querySelector('b').style.width=(100*cents/max)+'%';
  line.lastElementChild.textContent=money(cents);
  chart.append(line);
 }
 reply.append(chart);
}
const panels=new WeakMap();
let histories=new WeakMap();
if(typeof window!=='undefined')window.addEventListener('omnigo-session-ended',()=>{histories=new WeakMap();});
const fold=value=>value.toLocaleLowerCase('tr-TR').replaceAll('ı','i').normalize('NFD').replace(/\p{M}/gu,'');
export function resolveAiCompany(question,companies){
 const tokens=[...question.matchAll(/[\p{L}\p{N}]+/gu)];
 const hits=[];
 for(const company of companies){
  const words=fold(company.name).match(/[\p{L}\p{N}]+/gu)??[];
  if(!words.length)continue;
  for(let index=0;index<tokens.length;index++){
   if(fold(tokens[index][0])!==words[0])continue;
   const full=words.every((word,i)=>tokens[index+i]&&fold(tokens[index+i][0])===word);
   if(!full&&words[0].length<4)continue;
   const end=tokens[index+(full?words.length:1)-1];
   hits.push({company,start:tokens[index].index,end:end.index+end[0].length,full});
  }
 }
 const matches=hits.filter(h=>!hits.some(x=>x.full&&x.start<=h.start&&x.end>=h.end&&(!h.full||x.end-x.start>h.end-h.start)));
 if(!matches.length)return {question};
 if(new Set(matches.map(h=>h.company.id)).size!==1)return {ambiguous:true,question};
 const {company,start,end}=matches[0];
 const text=(question.slice(0,start)+' '+question.slice(end).replace(/^(?:['’](?:da|de|ta|te|nın|nin|nun|nün|ın|in|un|ün))?(?:\s+için)?/iu,'')).trim().replace(/^peki\s+/iu,'').replace(/\s+/g,' ');
 return {company,question:text||daily};
}
const accessKey=state=>JSON.stringify([state.user?.role,state.data?.workspaceAccess,state.data?.modules]);
export function aiSession(state){
 const token=workspaceToken(state),access=accessKey(state);
 let previousQuestion='',target=token.company;
 const current=()=>sameWorkspace(state,token)&&accessKey(state)===access;
 return {
  get company(){return target;},current,
  get previous(){return previousQuestion;},
  select(id){
   if(!current()||state.user.role!=='admin'||!state.companies.some(item=>Number(item.id)===id))throw new Error(t('Müşteri bulunamadı.'));
   if(target!==id)previousQuestion='';
   target=id;
  },
  payload(question){
   if(!current())throw new Error(t('Çalışma alanı değişti.'));
   return {company:target,question,...(previousQuestion?{previousQuestion}:{})};
  },
  answered(question){
   if(current()&&question.length<=400)previousQuestion=question;
  }
 };
}

export function aiMarketplaceTarget(state,session,result){
 if(result?.intent!=='listing_coverage'||result.status!=='ok'||result.openMarketplaceAnalysis!==true)return null;
 const company=Number(session.company);
 const current=()=>session.current()&&state.user?.role==='admin'&&Number(session.company)===company&&
  Number(state.company)===company&&Number(state.data?.company?.id)===company&&
  state.data.workspaceAccess?.grants?.inventory?.viewMarketplaceStocks!==false&&adminWorkspaceMenuAvailable(state,'stockCards');
 if(!Number.isSafeInteger(company)||company<1||!current())return null;
 const endpoint=path=>'/inventory'+path+(path.includes('?')?'&':'?')+new URLSearchParams({company});
 return {company,current,endpoint};
}

export function aiQuestions(suggestions){
 const options=Array.isArray(suggestions)?suggestions.filter(item=>typeof item==='string'&&item.trim()&&item.length<=400):[];
 return [...new Set([daily,...options])].slice(0,12);
}

export function createAiButton(state,signal){
 const existing=panels.get(state);
 if(existing&&!existing.current())existing.dispose();
 const button=document.createElement('button');
 button.type='button';
 button.dataset.omnigoAi='';
 button.title='Omnigo AI';
 button.setAttribute('aria-label','Omnigo AI');
 button.setAttribute('aria-haspopup','dialog');
 button.setAttribute('aria-expanded',String(panels.get(state)?.visible()??false));
 button.innerHTML='<svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor"><path d="M10 3Q11.5 12 20 13Q11.5 14 10 23Q8.5 14 0 13Q8.5 12 10 3M19 0Q20 5 24 5Q20 6 19 10Q18 6 14 5Q18 5 19 0"/></svg><span>Omnigo </span>AI';
 button.addEventListener('click',()=>{
  const app=button.closest('#app');
  if(!app||!state.company||!state.user)return;
  const panel=panels.get(state);
  if(panel&&!panel.current())panel.dispose();
  if(panels.has(state))panels.get(state).toggle();
  else openAi(state,app);
 },{signal});
 return button;
}

function openAi(state,app){
 const session=aiSession(state);
 const company=state.companies.find(item=>Number(item.id)===Number(session.company));
 if(!company)return;
 const dialog=document.createElement('aside'),controller=new AbortController();
 const {signal}=controller;
 dialog.className='omnigo-ai';
 dialog.setAttribute('role','dialog');
 dialog.hidden=true;
 dialog.setAttribute('aria-labelledby','ai-title');
 dialog.innerHTML=html`<section class="ai-panel">
  <header><span class="ai-badge">${spark}</span><div><h2 id="ai-title">Omnigo AI</h2><strong>${esc(company.name)}</strong></div>
   <button type="button" class="btn" data-ai-minimize aria-label="Omnigo AI’ı küçült">−</button>
   <button type="button" class="btn" data-ai-close aria-label="Omnigo AI’ı kapat">×</button>
  </header>
  <div class="ai-log" role="log" aria-live="polite" aria-label="Yanıtlar"></div>
  <div class="ai-options" role="group" aria-label="Önerilen sorular"></div>
  <form autocomplete="off">
   <input type="text" maxlength="400" required aria-label="Omnigo AI’a sor" placeholder="Omnigo AI’a sorun…">
   <button type="submit" class="btn" aria-label="Gönder"><svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20V4m-7 7 7-7 7 7"/></svg></button>
  </form>
  <small>Yerel Türkçe analiz modeli · Fiyatlar otomatik değiştirilmez.</small>
 </section>`;
 const log=dialog.querySelector('.ai-log'),options=dialog.querySelector('.ai-options');
 const form=dialog.querySelector('form'),input=form.querySelector('input'),send=form.querySelector('button');
 const admin=state.user.role==='admin';
 const owner=state.user;
 const historyKey=JSON.stringify([owner.id,admin?'admin':session.company,accessKey(state),state.companies.map(c=>Number(c.id)).sort()]);
 if(!histories.has(owner))histories.set(owner,new Map());
 const historiesByScope=histories.get(owner);
 const label=dialog.querySelector('header strong');
 const picker=document.createElement('section');
 picker.className='ai-companies';
 picker.hidden=true;
 log.before(picker);
 const switcher=document.createElement('button');
 switcher.type='button';
 switcher.className='ai-switch';
 switcher.textContent=t('Firma değiştir');
 switcher.insertAdjacentHTML('beforeend','<svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>');
 switcher.onclick=()=>chooseCompany();
 if(admin)label.after(switcher);
 function chooseCompany(ambiguous=false){
  if(send.disabled||!admin)return;
  const previous=log.childElementCount&&state.companies.find(item=>Number(item.id)===session.company);
  const scrollTop=log.scrollTop;
  picker.hidden=false;
  dialog.classList.add('ai-choosing');
  label.textContent=t('Firma seçimi');
  const title=document.createElement('h3');
  title.textContent=t('Hangi firma hakkında konuşalım?');
  const hint=document.createElement('p');
  hint.textContent=ambiguous?t('Birden fazla firma eşleşti. Devam etmek için birini seçin.'):t('Seçiminiz yalnızca bu sohbet için geçerlidir.');
  picker.replaceChildren(title,hint);
  if(previous){
   const back=document.createElement('button');
   back.type='button';
   back.className='ai-company-back';
   back.innerHTML=html`<svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12H4m7-7-7 7 7 7"/></svg>Geri`;
   back.onclick=()=>{
    if(!session.current())return dispose();
    picker.hidden=true;
    dialog.classList.remove('ai-choosing');
    label.textContent=previous.name;
    log.scrollTop=scrollTop;
    (ambiguous?input:switcher).focus({preventScroll:true});
   };
   picker.prepend(back);
   picker.scrollTop=0;
   back.focus({preventScroll:true});
  }
  for(const item of state.companies){
   const button=document.createElement('button');
   button.type='button';
   button.textContent=item.name;
   button.dataset.aiCompany=String(item.id);
   button.onclick=()=>{
    if(!session.current())return dispose();
    const same=session.company===Number(item.id)&&log.childElementCount>0;
    selectCompany(item);
    if(!same)void ask(daily);
   };
   picker.append(button);
  }
 }
 function selectCompany(item){
  session.select(Number(item.id));
  label.textContent=item.name;
  picker.hidden=true;
  dialog.classList.remove('ai-choosing');
 }
 const restoreButton=document.createElement('button');
 restoreButton.className='ai-restore';
 restoreButton.type='button';
 restoreButton.hidden=true;
 restoreButton.innerHTML=spark+'Omnigo AI';
 restoreButton.onclick=()=>display(true);
 let pendingScroll=null;
 let navigationRevision=0,redirectHint=null;
 function cancelRedirect(){
  navigationRevision++;
  redirectHint?.remove();
  redirectHint=null;
 }
 signal.addEventListener('abort',cancelRedirect,{once:true});
 document.addEventListener('visibilitychange',cancelRedirect,{signal});
 document.addEventListener('pointerdown',cancelRedirect,{capture:true,signal});
 document.addEventListener('keydown',cancelRedirect,{capture:true,signal});
 input.addEventListener('input',cancelRedirect,{signal});
 async function showAnalysis(target,revision,view){
  const ready=()=>!signal.aborted&&revision===navigationRevision&&!document.hidden&&!dialog.hidden&&
   picker.hidden&&state.view===view&&target.current()&&!document.querySelector('dialog[open]');
  try{
   if(!ready())return;
   const {openMarketplaceStatus}=await import('./marketplace-status.js');
   if(!ready())return;
   const existing=Array.from(app.querySelectorAll('[data-tab-select^="dialog:"]'))
    .find(button=>button.textContent===t('Pazaryeri Analizi'));
   if(existing)existing.click();
   else openMarketplaceStatus({...target,compareListings:true});
   display(false,false,true);
  }catch{
   if(ready()&&redirectHint){
    redirectHint.textContent=t('Tablo açılamadı. Stok Yönetimi üzerinden Pazaryeri Analizi’ni açabilirsiniz.');
    redirectHint=null;
   }
  }finally{
   if(revision===navigationRevision)cancelRedirect();
  }
 }
 function scrollToReply(){
  if(dialog.hidden||!pendingScroll)return;
  log.scrollTop=pendingScroll.offsetTop-log.offsetTop-12;
  pendingScroll=null;
 }
 function dispose(){
  if(signal.aborted)return;
  if(log.querySelector('.ai-text')){
   const entries=Array.from(log.children).filter(entry=>entry.querySelector('.ai-text'));
   historiesByScope.set(historyKey,{entries,company:session.company,draft:input.value,questions,previous:session.previous});
  }
  controller.abort();
  observer.disconnect();
  panels.delete(state);
  dialog.remove();
  restoreButton.remove();
  app.querySelector('[data-omnigo-ai]')?.setAttribute('aria-expanded','false');
 }
 function display(visible,restore=false,minimized=false){
  if(!visible)cancelRedirect();
  if(!visible)for(const block of log.querySelectorAll('.ai-text,.ai-bars')){
   for(const effect of block.getAnimations({subtree:true}))if(Number.isFinite(effect.effect?.getComputedTiming().endTime))effect.finish();
  }
  if(!session.current())return dispose();
  if(visible)document.querySelector('.portal-chat[data-open=true] [data-chat-close]')?.click();
  dialog.hidden=!visible;
  restoreButton.hidden=!minimized;
  const button=app.querySelector('[data-omnigo-ai]');
  button?.setAttribute('aria-expanded',String(visible));
  if(visible){
   scrollToReply();
   if(!picker.hidden)picker.querySelector('button')?.focus({preventScroll:true});
   else if(matchMedia('(pointer:fine)').matches)input.focus({preventScroll:true});
  }else if(restore)button?.focus({preventScroll:true});
 }
 const observer=new MutationObserver(()=>{
  if(!session.current())return dispose();
  if(!dialog.hidden&&document.querySelector('.portal-chat[data-open=true]'))display(false,false,true);
 });
 observer.observe(document.body,{subtree:true,attributes:true,attributeFilter:['data-open']});
 panels.set(state,{current:session.current,visible:()=>!dialog.hidden,toggle:()=>display(dialog.hidden,false,!dialog.hidden),dispose});
 app.addEventListener('omnigo-workspace-reset',dispose,{signal});
 window.addEventListener('omnigo-session-ended',dispose,{signal});
 window.addEventListener('pagehide',dispose,{signal});
 const compact=matchMedia('(max-width:650px)');
 const narrow=matchMedia('(max-width:480px)');
 let questions=[],page=0;
 function renderQuestions(suggestions){
  if(suggestions!==undefined){questions=aiQuestions(suggestions);page=0;}
  if(!questions.length)questions=[daily];
  const limit=narrow.matches?4:compact.matches?6:12;
  const pages=Math.ceil(questions.length/limit);
  page%=pages;
  const visible=questions.slice(page*limit,(page+1)*limit);
  const grid=document.createElement('div');
  grid.className='ai-question-grid';
  grid.style.setProperty('--columns',String(Math.ceil(visible.length/2)));
  options.replaceChildren(grid);
  grid.append(...visible.map(question=>{
   const button=document.createElement('button');
   button.type='button';button.className='btn';button.textContent=t(captions.get(question)??question);
   button.title=question;
   button.setAttribute('aria-label',question);
   button.disabled=send.disabled;
   button.onclick=()=>void ask(question);
   return button;
  }));
  if(pages>1){
   const next=document.createElement('button');
   next.type='button';next.className='btn ai-next';
   next.textContent=(page+1)+'/'+pages+' ›';
   next.setAttribute('aria-label',t('Sonraki öneriler')+' '+(page+1)+'/'+pages);
   next.disabled=send.disabled;
   next.onclick=()=>{page++;renderQuestions();options.querySelector('.ai-next')?.focus({preventScroll:true});};
   options.append(next);
  }
 }
 for(const query of [compact,narrow])query.addEventListener('change',()=>{if(questions.length)renderQuestions();},{signal});
 async function ask(question,typed=false){
  if(!session.current())return dispose();
  if(dialog.hidden||send.disabled||!question||question.length>400)return;
  const original=question;
  if(admin&&typed){
   const match=resolveAiCompany(question,state.companies);
   if(match.ambiguous&&!/karşılaştır|kıyasla|daha fazla/iu.test(question))return chooseCompany(true);
   if(match.company){
    selectCompany(match.company);
    question=match.question;
   }
  }
  cancelRedirect();
  const revision=navigationRevision,view=state.view;
  switcher.disabled=true;
  send.disabled=true;
  for(const button of options.querySelectorAll('button'))button.disabled=true;
  const entry=document.createElement('article');
  entry.innerHTML='<strong>'+esc(original)+'</strong><div class="ai-reply">'+loadingState('',{compact:true})+'</div>';
  const reply=entry.lastElementChild;
  const pending=reply.firstElementChild;
  pending.className='ai-thinking';
  pending.setAttribute('aria-label',t('Yanıt hazırlanıyor'));
  pending.innerHTML=spark+'<i></i><i></i><i></i>';
  log.append(entry);
  log.scrollTop=log.scrollHeight;
  if(typed)input.value='';
  try{
   const result=await api('/omnigo-ai','POST',session.payload(question),{confirmed:true,signal:controller.signal});
   if(!session.current()||signal.aborted)return;
   if(typeof result?.answer!=='string'||!result.answer.trim())throw new Error();
   renderAnswer(reply,result);
   const target=aiMarketplaceTarget(state,session,result);
   if(target&&revision===navigationRevision&&view===state.view&&!dialog.hidden&&!document.hidden&&!document.querySelector('dialog[open]')){
    redirectHint=document.createElement('small');
    redirectHint.textContent=t('Ayrıntılar için Pazaryeri Analizi açılıyor…');
    reply.append(redirectHint);
    setTimeout(()=>void showAnalysis(target,revision,view),2700);
   }else if(admin&&result.intent==='listing_coverage'&&result.status==='ok'&&result.openMarketplaceAnalysis===true&&Number(session.company)!==Number(state.company)){
    const hint=document.createElement('p');
    hint.textContent=t('Tabloyu görmek için önce portalda da bu mağazayı seçin.');
    reply.querySelector('.ai-text').append(hint);
   }
   if(admin)reply.querySelector('.ai-speaker').append(' · '+label.textContent);
   revealAnswer(reply);
   if(!result.status||result.status==='ok')session.answered(question);
   renderQuestions(result.suggestions??[]);
  }catch(error){
   if(!session.current()||signal.aborted)return;
   if([401,403].includes(error?.status))return dispose();
   reply.innerHTML=contentError(error?.status&&error.status<500?error.message:t('Yanıt alınamadı. Lütfen tekrar deneyin.'));
   if(typed&&!input.value)input.value=original;
   if(!input.disabled)renderQuestions([question]);
  }finally{
   if(!session.current())dispose();
   if(!signal.aborted){
    send.disabled=false;
    switcher.disabled=false;
    for(const button of options.querySelectorAll('button'))button.disabled=false;
    pendingScroll=entry;
    scrollToReply();
   }
  }
 }
 form.onsubmit=event=>{event.preventDefault();void ask(input.value.trim(),true);};
 dialog.querySelector('[data-ai-close]').onclick=()=>display(false,true);
 dialog.querySelector('[data-ai-minimize]').onclick=()=>display(false,true,true);
 document.addEventListener('click',event=>{
  if(dialog.hidden||event.defaultPrevented||!(event.target instanceof Element))return;
  if(event.target.closest('aside.omnigo-ai,.ai-restore,button,a,input,select,textarea,label,summary,[contenteditable],[role="button"],[role="tab"],[data-tab-select],[data-omnigo-ai]'))return;
  display(false,false,true);
 },{capture:true,signal});
 dialog.addEventListener('keydown',event=>{
  if(event.key==='Escape'){event.preventDefault();event.stopPropagation();display(false,true,true);}
 });
 document.body.append(dialog,restoreButton);
 const saved=historiesByScope.get(historyKey);
 if(saved){
  historiesByScope.delete(historyKey);
  if(admin)selectCompany(state.companies.find(c=>Number(c.id)===saved.company));
  log.append(...saved.entries);
  input.value=saved.draft;
  session.answered(saved.previous);
  renderQuestions(saved.questions);
  pendingScroll=log.lastElementChild;
 }else if(admin)chooseCompany();
 display(true);
 if(!admin&&!saved)void ask(daily);
}
