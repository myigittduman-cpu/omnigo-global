import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

function validDay(value){
  if(typeof value!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(value))return false;
  const date=new Date(value+'T00:00:00Z');
  return Number.isFinite(date.getTime())&&date.toISOString().slice(0,10)===value;
}

// Only opaque references enter the register. Evidence remains in the approved case system.
const ref=value=>typeof value==='string'&&/^[a-z0-9][a-z0-9_-]{1,63}$/.test(value);

export function evaluateRegister(data,today=new Date().toISOString().slice(0,10)){
  if(!validDay(today)||data?.scope!=='fiesta-amazon'||!Array.isArray(data.findings)||!data.findings.length)
    throw new Error('Fiesta Amazon kapsamı, tarih ve dolu kayıt listesi gerekli.');
  const seen=new Set();
  return data.findings.map((row,index)=>{
    const fail=reason=>{throw new Error('Kayıt '+(index+1)+' — '+reason);};
    if(!ref(row?.id)||seen.has(row.id)||!ref(row.owner)||!ref(row.source))
      fail('Benzersiz kayıt, sorumlu ve kaynak kimliği gerekli.');
    seen.add(row.id);
    const {id,owner,opened,due,status,fix,retest}=row;
    if(!validDay(opened)||!validDay(due)||opened>today||due<opened)fail('Tarih aralığı geçersiz.');
    if(!['open','fixed','closed'].includes(status))fail('Durum geçersiz.');
    if(status!=='open'&&(!ref(fix?.evidence)||!ref(fix.author)||!validDay(fix.day)||fix.day<opened||fix.day>today))
      fail('Düzeltme kanıtı, uygulayan ve geçerli tarih gerekli.');
    if(status==='closed'&&(!ref(retest?.reviewer)||[owner,fix.author].includes(retest.reviewer)
      ||!ref(retest.evidence)||[row.source,fix.evidence].includes(retest.evidence)
      ||retest.fix!==fix.evidence||retest.result!=='pass'||!validDay(retest.day)||retest.day<fix.day||retest.day>today))
      fail('Kapatma için son düzeltmeye bağlı bağımsız başarılı doğrulama kanıtı gerekli.');
    return {id,owner,due,status,late:(status==='closed'?retest.day:today)>due};
  });
}

if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
  try{
    const input=JSON.parse(await readFile(process.argv[2],'utf8'));
    try{
      const rows=evaluateRegister(input);
      console.table(rows);
      if(rows.some(row=>row.status!=='closed'))process.exitCode=2;
    }catch(error){
      console.error(error.message);
      process.exitCode=1;
    }
  }catch{
    console.error('Fiesta kayıt dosyası okunamadı veya geçerli JSON içermiyor.');
    process.exitCode=1;
  }
}
