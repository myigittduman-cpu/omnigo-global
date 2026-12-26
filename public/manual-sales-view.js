// Keep existing portal imports compatible. Reports now use the server response for every period.
export const manualSalesAvailable=()=>false;
export const manualSalesTotals=()=>null;
export const manualSalesReport=()=>null;
export const manualSalesView=()=>'';
export const salesWithManualDetail=(_state,_range,live)=>live;
export function bindManualSales(){}
