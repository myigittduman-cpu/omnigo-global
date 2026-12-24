import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {esc} from './ui.js';
import {html,t} from './i18n.js';

if(typeof document!=='undefined'){
 const link=document.createElement('link');
 link.rel='stylesheet';
 link.href=new URL('omnigo-ai.css',import.meta.url).href;
 document.head.append(link);
}

const daily='Günlük özet';
const accessKey=state=>JSON.stringify([state.user?.role,state.data?.workspaceAccess,state.data?.modules]);
export function aiSession(state){
 const token=workspaceToken(state),access=accessKey(state);
 let previousQuestion='';
 const current=()=>sameWorkspace(state,token)&&accessKey(state)===access;
 return {
  company:token.company,current,
  payload(question){
   if(!current())throw new Error(t('Çalışma alanı değişti.'));
   return {company:token.company,question,...(previousQuestion?{previousQuestion}:{})};
  },
  answered(question){
   if(current()&&question.length<=400)previousQuestion=question;
  }
 };
}

export function aiQuestions(suggestions){
 const options=Array.isArray(suggestions)?suggestions.filter(item=>typeof item==='string'&&item.trim()&&item.length<=400):[];
 return [...new Set([daily,...options])].slice(0,12);
}

export function createAiButton(state,signal){
 const button=document.createElement('button');
 button.type='button';
 button.dataset.omnigoAi='';
 button.title='Omnigo AI';
 button.setAttribute('aria-label','Omnigo AI');
 button.innerHTML='<svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor"><path d="M10 3Q11.5 12 20 13Q11.5 14 10 23Q8.5 14 0 13Q8.5 12 10 3M19 0Q20 5 24 5Q20 6 19 10Q18 6 14 5Q18 5 19 0"/></svg><span>Omnigo </span>AI';
 button.addEventListener('click',()=>{
  const app=button.closest('#app');
  if(!app||!state.company||!state.user)return;
  if(app.openWorkspaceTool)app.openWorkspaceTool('omnigo-ai',()=>openAi(state));
  else openAi(state);
 },{signal});
 return button;
}

function openAi(state){
 const session=aiSession(state);
 const company=state.companies.find(item=>Number(item.id)===Number(session.company));
 if(!company)return;
 const dialog=document.createElement('dialog'),controller=new AbortController();
 dialog.className='inventory-dialog omnigo-ai';
 dialog.dataset.workspaceTool='omnigo-ai';
 dialog.setAttribute('aria-labelledby','ai-title');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="ai-title">Omnigo AI</h2><button type="button" class="btn close">Geri</button></div>
 <div class="dialog-body" data-page-scope><section class="ai-panel">
  <header><strong>${esc(company.name)}</strong><small>Yerel Türkçe analiz modeli</small></header>
  <div class="ai-log" role="log" aria-live="polite" aria-label="Yanıtlar"></div>
  <div class="ai-options" role="group" aria-label="Önerilen sorular"></div>
  <form autocomplete="off">
   <input type="text" maxlength="400" required aria-label="Omnigo AI’a sor" placeholder="Mağazanız hakkında bir soru sorun…">
   <button type="submit" class="btn">Sor →</button>
  </form>
  <small>Yanıtlar mevcut yetkilerinize göre hazırlanır. Fiyatlar otomatik değiştirilmez.</small>
 </section></div>`;
 const log=dialog.querySelector('.ai-log'),options=dialog.querySelector('.ai-options');
 const form=dialog.querySelector('form'),input=form.querySelector('input'),send=form.querySelector('button');
 function renderQuestions(suggestions){
  options.replaceChildren(...aiQuestions(suggestions).map(question=>{
   const button=document.createElement('button');
   button.type='button';button.className='btn';button.textContent=question;
   button.onclick=()=>void ask(question);
   return button;
  }));
 }
 async function ask(question,typed=false){
  if(!dialog.open||send.disabled||!session.current()||!question||question.length>400)return;
  send.disabled=true;
  for(const button of options.children)button.disabled=true;
  const entry=document.createElement('article');
  entry.innerHTML='<strong>'+esc(question)+'</strong><div>'+loadingState('Yanıt hazırlanıyor…',{compact:true})+'</div>';
  const reply=entry.lastElementChild;
  log.append(entry);
  log.scrollTop=log.scrollHeight;
  if(typed)input.value='';
  try{
   const result=await api('/omnigo-ai','POST',session.payload(question),{confirmed:true,signal:controller.signal});
   if(!session.current()||!dialog.open)return;
   if(typeof result?.answer!=='string'||!result.answer.trim())throw new Error();
   reply.textContent=result.answer;
   if(!result.status||result.status==='ok')session.answered(question);
   renderQuestions(result.suggestions);
  }catch(error){
   if(!session.current()||!dialog.open)return;
   if([401,403].includes(error?.status)){
    log.replaceChildren(entry);
    options.replaceChildren();
    input.disabled=true;
   }
   reply.innerHTML=contentError(error?.status&&error.status<500?error.message:t('Yanıt alınamadı. Lütfen tekrar deneyin.'));
   if(typed&&!input.value)input.value=question;
   if(!input.disabled)renderQuestions([question]);
  }finally{
   if(!session.current()){dialog.close();log.replaceChildren();}
   send.disabled=input.disabled;
   log.scrollTop=entry.offsetTop-log.offsetTop;
  }
 }
 form.onsubmit=event=>{event.preventDefault();void ask(input.value.trim(),true);};
 dialog.querySelector('.close').onclick=()=>dialog.close();
 dialog.addEventListener('close',()=>{controller.abort();dialog.remove();},{once:true});
 document.body.append(dialog);
 showDesktopDialog(dialog);
 void ask(daily);
}
