// Keep this presentation policy in sync with MarketplaceVisibility.php (covered by regression).
export const hiddenMarketplaces=['teknosa'];
export const marketplaceVisible=provider=>!hiddenMarketplaces.includes(String(provider??'').trim().toLowerCase().replace(/[ _]/g,''));
// An explicit empty store scope must never fall back to the global catalog.
export function storeMarketplaces(state){
 const data=state?.data??{};
 if(Array.isArray(data.storeMarketplaces))return [...new Set(data.storeMarketplaces)];
 const names=new Set();
 for(const row of [...(data.channels??[]),...(data.directQuestionSources??[])]){
  if(!row?.name||row.hidden||row.historical||row.status==='inactive'||row.selected===false)continue;
  names.add(row.name);
 }
 for(const name of data.inventoryLayout?.marketplaceChannels??[])names.add(name);
 return [...names];
}
