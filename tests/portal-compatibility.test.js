import {fileURLToPath} from 'node:url';
import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {buildVariant} from '../tools/audit/portal-compatibility.mjs';

const rules=JSON.parse(readFileSync(new URL('../tools/audit/portal-compatibility.json',import.meta.url),'utf8'));
for(const [file,rule] of Object.entries(rules)){
 test('Portal uyumluluğu '+file,()=>{
  const source=readFileSync(new URL('../public/'+file,import.meta.url),'utf8');
  const result=buildVariant(file,source,rule);
  const tool=new URL('../tools/audit/portal-compatibility.mjs',import.meta.url);
  assert.equal(execFileSync(process.execPath,[fileURLToPath(tool),'--emit',file],{encoding:'utf8',maxBuffer:2000000}),result);
  execFileSync(process.execPath,['--input-type=module','--check'],{input:result});
  assert.throws(()=>buildVariant(file,source+' ',rule),/kaynak/);
  assert.throws(()=>buildVariant(file,source,{...rule,changes:[]}),/çıktı/);
  assert.doesNotMatch(result,/selectHealthSection|commerceHealthCards/);
  if(file==='connection-health.js')assert.match(result,/commerceHealthCard\(report.commerce\)/);
 });
}
