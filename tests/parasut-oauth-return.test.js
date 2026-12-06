import test from 'node:test';
import assert from 'node:assert/strict';
import {completeParasutResponse,readParasutResponse} from '../public/parasut-oauth-return.js';

const state='a'.repeat(64),code='test-code';
test('Paraşüt dönüşü yalnız tek bir geçerli kod ve state kabul eder',()=>{
 const parse=value=>readParasutResponse(new URLSearchParams(value));
 assert.equal(parse('').kind,'direct');
 assert.equal(parse('error=access_denied').kind,'cancelled');
 assert.equal(parse('code=x&state=wrong').kind,'invalid');
 assert.equal(parse('code=x&code=y&state='+state).kind,'invalid');
 assert.deepEqual(parse('code='+code+'&state='+state),{kind:'callback',code,state});
});

test('Paraşüt kodu yalnız oturum ve ortam eşleşen mağazaya gönderilir',async()=>{
 const calls=[];
 const api=async(...args)=>{
  calls.push(args);
  if(args[0]==='/me')return {user:{role:'admin'},csrf:'sample'};
  if(args[0]==='/commerce/oauth/context')return {company:14,mode:'test'};
  return {key:'job'};
 };
 const setCsrf=value=>assert.equal(value,'sample');
 await assert.rejects(completeParasutResponse(api,setCsrf,'live',{code,state}));
 assert.equal(calls.length,2);
 assert.deepEqual(calls[1],['/commerce/oauth/context','POST',{state,mode:'live'}]);
 assert.deepEqual(await completeParasutResponse(api,setCsrf,'test',{code,state}),{key:'job'});
 assert.deepEqual(calls.at(-1),['/commerce/oauth/complete?company=14','POST',{code,state,mode:'test'}]);
});
