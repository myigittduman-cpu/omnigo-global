'use strict';
{
 const params=new URLSearchParams(location.search);
 const state=params.get('state'),code=params.get('code');
 history.replaceState(null,'',location.pathname);
 if(/^[a-f0-9]{64}$/.test(state)){
  const channel=new BroadcastChannel('og-registration-'+state);
  channel.postMessage({state,code:params.has('error')?null:code});
  channel.close();
  window.close();
 }
}
