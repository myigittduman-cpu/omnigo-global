// Kept as a navigation compatibility guard for saved links from older versions.
export const marketplaceStockPage='marketplaceStocks';
export function canUseMarketplaceStockPilot(){return false;}
export function marketplaceStockGroupPages(group){return group.pages.filter(page=>page!==marketplaceStockPage);}
