import test from 'node:test';
import assert from 'node:assert/strict';
import {startLiveSchedule} from '../public/live-schedule.js';

function setup(t){
 const timers=new Map(),window=new EventTarget(),document=new EventTarget(),navigator={onLine:true};
 document.hidden=false;
 const mocks={window,document,navigator,setTimeout(fn,ms){const handle={fn};timers.set(handle,ms);return handle;},clearTimeout(handle){timers.delete(handle);}};
 for(const [name,value] of Object.entries(mocks)){
  const original=Object.getOwnPropertyDescriptor(globalThis,name);
  Object.defineProperty(globalThis,name,{configurable:true,value});
  t.after(()=>{if(original)Object.defineProperty(globalThis,name,original);else delete globalThis[name];});
 }
 return {
  timers,tick:()=>timers.keys().next().value.fn(),
  online(value){navigator.onLine=value;window.dispatchEvent(new Event(value?'online':'offline'));},
  hidden(value){document.hidden=value;document.dispatchEvent(new Event('visibilitychange'));}
 };
}

test('Çevrimiçi dönüş ve sekmeye dönüş tek bekleyen zamanlayıcı bırakır',async t=>{
 const env=setup(t);
 let calls=0,offline=0;
 const stop=startLiveSchedule({run:()=>{calls++;},delay:()=>1500,onOffline:()=>offline++});
 env.online(false);
 assert.equal(offline,1);
 await env.tick();
 assert.equal(calls,0);
 env.online(true);
 await Promise.resolve();
 assert.equal(calls,1);
 env.hidden(true);
 await env.tick();
 env.online(true);
 assert.equal(calls,1);
 env.hidden(false);
 await Promise.resolve();
 assert.equal(calls,2);
 assert.deepEqual([...env.timers.values()],[1500]);
 stop();
 env.online(false);
 env.online(true);
 env.hidden(false);
 assert.equal(calls,2);
 assert.equal(offline,2);
 assert.equal(env.timers.size,0);
});

test('Yenileme sürerken dönüş olayları çakışmaz, durdurulan iş yeniden kurulmaz',async t=>{
 const env=setup(t);
 let finish,calls=0,signal;
 const stop=startLiveSchedule({delay:()=>30000,run:current=>{
  calls++;signal=current;
  return new Promise(resolve=>{finish=resolve;});
 }});
 const pending=env.tick();
 env.online(true);
 env.hidden(false);
 assert.equal(calls,1);
 stop();
 assert.equal(signal.aborted,true);
 finish();
 await pending;
 assert.equal(env.timers.size,0);
});
