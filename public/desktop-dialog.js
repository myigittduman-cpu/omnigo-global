const dialogs=new Set();

export function activeDesktopDialog(){
 return [...dialogs].reverse().find(dialog=>dialog.open);
}

export function showDesktopDialog(dialog,parent=null){
 const doc=dialog.ownerDocument;
 if(!doc.documentElement.classList.contains('omnigo-desktop-shell')||
    !doc.getElementById('omnigo-desktop-toolbar')){
  dialog.showModal();
  return;
 }
 if(dialog.open)return;
 const background=parent||doc.getElementById('app');
 const wasInert=background?.inert;
 const prior=doc.activeElement;
 const overlay=doc.createElement('div');
 overlay.className='desktop-dialog-overlay';
 overlay.setAttribute('aria-hidden','true');
 overlay.toggleAttribute('data-nested',Boolean(parent));
 dialog.before(overlay);
 dialog.dataset.desktopDialog=parent?'nested':'page';
 dialogs.add(dialog);
 if(background)background.inert=true;

 const cancel=()=>{
  if(dialog.open&&dialog.dispatchEvent(new Event('cancel',{cancelable:true})))dialog.close();
 };
 const escape=event=>{
  if(event.key!=='Escape'||event.defaultPrevented||activeDesktopDialog()!==dialog||
     doc.querySelector('dialog:modal'))return;
  event.preventDefault();
  cancel();
 };
 overlay.addEventListener('click',cancel);
 doc.addEventListener('keydown',escape);
 function cleanup(){
  if(dialog.open)return;
  dialog.removeEventListener('close',cleanup,true);
  dialogs.delete(dialog);
  doc.removeEventListener('keydown',escape);
  delete dialog.dataset.desktopDialog;
  overlay.remove();
  if(background)background.inert=wasInert;
  if(prior?.isConnected&&doc.activeElement===doc.body)prior.focus({preventScroll:true});
 }
 dialog.addEventListener('close',cleanup,true);
 dialog.show();
}
