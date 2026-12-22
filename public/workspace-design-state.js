import {applyPalette} from './workspace-palette.js';
const modes=new Set(['balanced','classic']);
let activeScope=null;
let shared={mode:'balanced',version:0};
let current=shared;
export const workspaceDesign=()=>({...current});
export function applyWorkspaceDesign(value){
 if(!value||!modes.has(value.mode)||!Number.isSafeInteger(value.version)||value.version<0)return false;
 if(value.version<shared.version)return false;
 shared=value;
 if(activeScope!==null)return false;
 return renderDesign(value);
}
export function resetWorkspaceProfile(){
 activeScope=null;
 renderDesign(shared);
}
export function applyWorkspaceProfile(state,value){
 const company=Number(state.company),audience=state.user?.role;
 if(!value||state.demo||!Number.isSafeInteger(company)||company<1||value.company!==company||
    !['client','admin'].includes(audience)||value.audience!==audience||
    (audience==='client'&&Number(state.user.companyId)!==company)||
    !modes.has(value.mode)||!Number.isSafeInteger(value.version)||value.version<0)return false;
 const scope=company+'/'+audience;
 if(scope===activeScope&&value.version<=current.version)return false;
 activeScope=scope;
 return renderDesign(value);
}
function renderDesign(value){
 const changed=current.mode!==value.mode;current={mode:value.mode,version:value.version,...(value.palette?{palette:value.palette}:{})};
 if(typeof document!=='undefined'){document.documentElement.dataset.workspaceDesign=current.mode;applyPalette(current.palette);}
 if(changed&&typeof window!=='undefined')window.dispatchEvent(new Event('omnigo-workspace-design-changed'));
 return true;
}
if(typeof document!=='undefined'){
 const style=document.createElement('link');style.rel='stylesheet';style.href='/balanced-design.css?v=0.9.221';style.dataset.workspaceDesignStyles='';document.head.append(style);
 applyWorkspaceDesign(current);
}
