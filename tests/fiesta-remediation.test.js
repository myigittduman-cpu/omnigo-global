import test from 'node:test';
import assert from 'node:assert/strict';
import {evaluateRegister} from '../tools/audit/fiesta-remediation.mjs';

const row={id:'case-1',owner:'op-1',source:'src-1',opened:'2026-01-01',due:'2026-01-04',status:'closed',
  fix:{author:'dev-2',day:'2026-01-02',evidence:'fix-1'},
  retest:{reviewer:'qa-3',day:'2026-01-03',result:'pass',fix:'fix-1',evidence:'test-1'}};
const run=(findings,scope='fiesta-amazon')=>evaluateRegister({scope,findings},'2026-01-05');

test('Fiesta kayıtları kapsam, kimlik ve tarih tutarlılığı gerektirir',()=>{
  assert.throws(()=>run([row],'other'));
  for(const invalid of [[],[row,row],[null],[{...row,due:'2026-02-30'}],[{...row,owner:''}],[{...row,status:'passed'}]])
    assert.throws(()=>run(invalid));
});
test('Bağımsız, geçerli ve düzeltmeyle eşleşen kanıt olmadan kayıt kapanamaz',()=>{
  assert.throws(()=>run([{...row,fix:null}]));
  assert.throws(()=>run([{...row,retest:null}]));
  for(const invalid of [{reviewer:row.owner},{reviewer:row.fix.author},{day:row.opened},{day:'2026-01-06'},
    {evidence:row.fix.evidence},{evidence:''},{fix:'old'},{result:'failed'}])
    assert.throws(()=>run([{...row,retest:{...row.retest,...invalid}}]));
});
test('Açık, doğrulama bekleyen ve kapalı kayıtların gecikmeleri ayrı hesaplanır',()=>{
  assert.equal(run([row])[0].late,false);
  assert.equal(run([{...row,due:row.opened}])[0].late,true);
  for(const status of ['open','fixed'])assert.equal(run([{...row,status,retest:null}])[0].late,true);
});
