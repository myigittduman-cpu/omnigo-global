import {api,upload} from './api.js';

export async function websiteSession(company){
 const scope='?'+new URLSearchParams({company});
 const {required,configured,customer,siteOnlyCustomer}=await api('/website-session/status'+scope);
 const session=(action,method,data)=>api('/website-session/'+action+scope,method,data);
 const route=path=>required?path.replace(/^\/websites(?=\/|\?|$)/,'/website-session/manage'):path;
 return {
  required,configured,customer,siteOnlyCustomer,session,
  request:(path,...args)=>api(route(path),...args),
  upload:(path,...args)=>upload(route(path),...args),
  me:()=>required?session('me'):api('/me'),
 };
}
