import {observePageHeights} from './table-page-height.js';

const ordinaryTable='table:not([data-print-only],[data-table-fit])';

/** Give ordinary data tables one local scroll surface. Fitted tables manage their own width. */
export function enhanceTables(root=document){
 for(const table of root.querySelectorAll(ordinaryTable))enhanceTable(table);
}

function enhanceTable(table){
  if(table.closest('[data-print-only],.print-document'))return;
  table.classList.add('corporate-table');
  const columns=Math.max(1,...[table.rows[0],table.rows[1]].filter(Boolean).map(row=>[...row.cells].reduce((n,cell)=>n+cell.colSpan,0)));
  const width=Math.max(560,Math.min(2400,columns*145))+'px';
  if(table.style.getPropertyValue('--table-mobile-width')!==width)table.style.setProperty('--table-mobile-width',width);
  let viewport=table.parentElement;
  if(!viewport.matches('.corporate-table-viewport,.inventory-stock-details-wrap,[class*="scroll"],[class*="table-wrap"],[class*="table-container"]')){
   viewport=table.ownerDocument.createElement('div');table.before(viewport);viewport.append(table);
  }
  viewport.classList.add('corporate-table-viewport');
  if(!viewport.hasAttribute('tabindex'))viewport.tabIndex=0;
  if(!viewport.hasAttribute('role'))viewport.setAttribute('role','region');
  if(!viewport.hasAttribute('aria-label'))viewport.setAttribute('aria-label','Tablo · Diğer sütunlar için sağa veya sola kaydırın');
}
export function observeTables(root=document.body){
 enhanceTables(root);
 const pageHeights=observePageHeights(root);
 const observer=new MutationObserver(records=>{
  const tables=new Set();
  let layoutChanged=false;
  for(const {target,addedNodes,removedNodes} of records){
   const added=Array.from(addedNodes).filter(node=>node.nodeType===1&&node.isConnected);
   if(!added.length&&!Array.from(removedNodes).some(node=>node.nodeType===1))continue;
   layoutChanged=true;
   const parent=target.closest?.(ordinaryTable);
   if(parent)tables.add(parent);
   for(const node of added){
    if(node.matches(ordinaryTable))tables.add(node);
    for(const table of node.querySelectorAll(ordinaryTable))tables.add(table);
   }
  }
  for(const table of tables)if(table.isConnected)enhanceTable(table);
  if(layoutChanged)pageHeights.sync();
 });
 observer.observe(root,{childList:true,subtree:true});
 return ()=>{observer.disconnect();pageHeights.disconnect();};
}
