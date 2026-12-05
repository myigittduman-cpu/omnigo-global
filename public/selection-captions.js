const scope='#app,dialog';
const excluded='.workspace-menu-link,.mobile-nav button';
const pressable=[
 'stock-cards-section','file-center-view','notification-category','health-section-button','payment-list-tab',
 'analysis-period','inbox-status','inbox-provider-filter','attention-type','filter','city','delivery-queue',
 'sales-metric','workspace-focus-tab','custom-page','page-index','permission-directory-scope',
 'shipment-provider','site-editor-width','site-width','date-day','date-choice-month','payment-day'
].map(name=>'[data-'+name+']').join(',');
const controls=`:is(button,a,[role="tab"]):is([aria-current],[aria-selected]),button:is([data-inbox-thread],[data-shipment-month])[aria-current],button:is(${pressable})[aria-pressed]`;
const selected='[aria-current="page"],[aria-current="step"],[aria-selected="true"],button:is([data-inbox-thread],[data-shipment-month])[aria-current="true"],button[aria-pressed="true"]';
const ignored='svg,[aria-hidden="true"],.sr-only,.visually-hidden,[data-selection-caption]';
const watched=new WeakSet();

function controlKey(control){
 const dataName=Object.keys(control.dataset).find(name=>name!=='selectionUnderline');
 return dataName?dataName+':'+control.dataset[dataName]:
  control.getAttribute('aria-controls')||control.getAttribute('href')||control.id||control.textContent.trim();
}

function wrapSelectionText(control,doc){
 const walker=doc.createTreeWalker(control,doc.defaultView.NodeFilter.SHOW_TEXT);
 const texts=[];
 for(let node=walker.nextNode();node;node=walker.nextNode()){
  if(node.nodeValue.trim()&&!node.parentElement.closest(ignored))texts.push(node);
 }
 for(const node of texts){
  const caption=doc.createElement('span');
  caption.dataset.selectionCaption='';
  node.replaceWith(caption);
  caption.append(node);
 }
}

/** Add a paint-only caption while keeping the existing button and its semantics. */
export function bindSelectionCaptions(doc){
 const view=doc?.defaultView;
 if(!view?.MutationObserver||!doc.body||watched.has(doc))return;
 watched.add(doc);
 let activation;
 const updated=new WeakMap();
 const supported=button=>button.matches(controls)&&!button.matches(excluded)&&button.closest(scope);
 const paint=button=>{
  if(!button.isConnected)return;
  const active=supported(button)&&button.matches(selected)&&!button.matches(':disabled');
  button.toggleAttribute('data-selection-underline',Boolean(active));
  if(!active){updated.delete(button);return;}
  if(updated.get(button)!==activation){
   const now=view.performance.now(),matchesActivation=activation?.key===controlKey(button);
   if(matchesActivation)activation.started??=now;
   const elapsed=matchesActivation?now-activation.started:null;
   button.style.setProperty('--selection-caption-delay',elapsed===null?'-280ms':`-${Math.max(0,elapsed)}ms`);
   updated.set(button,activation);
  }
  wrapSelectionText(button,doc);
 };
 const collect=(node,buttons)=>{
  if(node.nodeType!==1)return;
  if(node.matches(controls))buttons.add(node);
  for(const button of node.querySelectorAll(controls))buttons.add(button);
 };
 doc.addEventListener('click',event=>{
  const button=event.target.closest?.(controls);
  if(button&&supported(button)&&!button.matches(selected)&&!button.matches(':disabled'))activation={key:controlKey(button)};
 },true);
 const observer=new view.MutationObserver(records=>{
  const buttons=new Set();
  for(const record of records){
   const button=record.target.closest?.(`[data-selection-underline],${controls}`);
   if(button)buttons.add(button);
   for(const node of record.addedNodes)collect(node,buttons);
  }
  buttons.forEach(paint);
 });
 const buttons=new Set();
 collect(doc.body,buttons);
 buttons.forEach(paint);
 observer.observe(doc.body,{subtree:true,childList:true,attributes:true,attributeFilter:['aria-current','aria-pressed','aria-selected','disabled']});
}
