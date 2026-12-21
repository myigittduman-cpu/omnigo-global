import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {resolve} from 'node:path';

const files=['connection-health.js','reporting.js','locales/catalog.js','locales/management-clarity.js'];
const cardDigest='5572f4ba3b21f961acd3e5dd58ba273e8f085eb08a6ad93c8033a87ed4411c4e';
const digest=value=>createHash('sha256').update(value).digest('hex');

export function buildVariant(file,source,rule){
 if(digest(source)!==rule.source)throw new Error(file+' kaynak sürümü değişti. Fark yeniden incelenmeli.');
 const lines=source.split('\n');
 for(const {line,remove,insert} of [...rule.changes].reverse())lines.splice(line-1,remove,...insert);
 const result=lines.join('\n');
 if(digest(result)!==rule.expected)throw new Error(file+' çıktı doğrulaması başarısız.');
 return result;
}

async function verify(host,file,expected){
 const url='https://'+host+'.omnigoglobal.com/'+file;
 const response=await fetch(url,{redirect:'error',credentials:'omit',signal:AbortSignal.timeout(15000),cache:'no-store'});
 if(!response.ok||!response.headers.get('content-type')?.includes('javascript'))throw new Error(url+' geçersiz yanıt '+response.status);
 if(digest(Buffer.from(await response.arrayBuffer()))!==expected)throw new Error(url+' canlı sürüm değişti.');
 console.log(host,file,'OK');
}

async function main(args){
 const emit=args.length===2&&args[0]==='--emit'&&files.includes(args[1]);
 const live=args.length===1&&args[0]==='--live';
 if(args.length&&!emit&&!live)throw new Error('portal-compatibility.mjs [--live | --emit <dosya>]');
 const rules=JSON.parse(await readFile(new URL('./portal-compatibility.json',import.meta.url),'utf8'));
 const variants=new Map();
 for(const file of files){
  const source=await readFile(new URL('../../public/'+file,import.meta.url),'utf8');
  variants.set(file,buildVariant(file,source,rules[file]));
 }
 if(emit){process.stdout.write(variants.get(args[1]));return;}
 for(const [file,value] of variants)console.log(file,digest(value));
 if(live)for(const host of ['portal','yonetim']){
  await verify(host,'commerce-health-card.js',cardDigest);
  for(const [file,value] of variants)await verify(host,file,digest(value));
 }
}

if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 main(process.argv.slice(2)).catch(error=>{console.error(error.message,error.cause?.message??'');process.exitCode=1;});
}
