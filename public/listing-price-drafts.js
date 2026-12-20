import {sameWorkspace,workspaceToken} from './workspace-context.js';

// Keep unsent channel prices in memory for this signed-in store only.
const contexts=new WeakMap();
export function bindListingPriceDrafts(app,state){
 const previous=contexts.get(app);
 if(previous?.state===state&&sameWorkspace(state,previous.token))return;
 contexts.set(app,{state,token:workspaceToken(state),drafts:new Map()});
}

export function listingPriceDraft(app,company,card){
 const context=contexts.get(app);
 const current=()=>context&&contexts.get(app)===context&&Number(context.token.company)===Number(company)&&
  sameWorkspace(context.state,context.token);
 return {
  save(fields){
   if(!current())return false;
   const values=new Map();
   for(const field of fields)if(field.value!==field.defaultValue){
    values.set(field.name,{original:field.defaultValue,value:field.value});
   }
   if(values.size)context.drafts.set(card,values);else context.drafts.delete(card);
   return true;
  },
  restore(fields){
   if(!current())return false;
   const values=context.drafts.get(card);
   if(!values)return false;
   let restored=false;
   for(const field of fields){
    const entry=values.get(field.name);
    if(!entry||field.disabled||field.value!==field.defaultValue)continue;
    // A more recent marketplace reading always takes precedence over an old draft.
    if(entry.original!==field.defaultValue){values.delete(field.name);continue;}
    field.value=entry.value;restored=true;
   }
   return restored;
  },
  forget(names){
   if(!current())return;
   const values=context.drafts.get(card);
   if(!values)return;
   for(const name of names)values.delete(name);
   if(!values.size)context.drafts.delete(card);
  }
 };
}
