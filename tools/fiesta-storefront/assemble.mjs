import fs from 'node:fs/promises';
import assert from 'node:assert/strict';
import {resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';

const store=fileURLToPath(new URL('.',import.meta.url));
export async function assemble(input,output){
 const source=resolve(input),dest=resolve(output);
 assert.notEqual(source,dest,'Use a separate staging directory');
 const files=['website-entry.js','fiesta-shell.js','fiesta-store.js','fiesta-store-view.js','fiesta-checkout.js','fiesta-checkout.css','website-preview.js','website.html'];
 const data=new Map();
 for(const name of files){
  const text=await fs.readFile(join(store,'public',name),'utf8');
  for(const [,dep] of text.matchAll(/(?:from |import\()'\.\/([a-z0-9-]+\.js)'/g)){
   if(!files.includes(dep))await fs.access(join(source,'public',dep));
  }
  data.set(name,text);
 }
 await fs.access(join(source,'public','fa261230-store.css'));
 const orders=await fs.readFile(join(source,'src/WebsiteOrders.php'),'utf8');
 const line="        unset($quote['lines'],$quote['campaign'],$quote['source']);";
 const fragment=(await fs.readFile(join(store,'stock.inc'),'utf8')).trimEnd().replaceAll('\r\n','\n').replaceAll('\n',orders.includes('\r\n')?'\r\n':'\n');
 assert(orders.includes('class FiestaPaytr')&&orders.includes('function quote(')&&orders.split(line).length===2,'Requires the Fiesta Direct API backend');
 assert(!orders.includes("['stockReady']")||orders.includes(fragment),'Different availability code present');
 const php=orders.includes(fragment)?orders:orders.replace(line,()=>fragment+(orders.includes('\r\n')?'\r\n':'\n')+line);
 await fs.mkdir(dest);
 await fs.mkdir(join(dest,'public'));
 await fs.mkdir(join(dest,'src'));
 for(const [name,text] of data)await fs.writeFile(join(dest,'public',name),text,{flag:'wx'});
 await fs.writeFile(join(dest,'src/WebsiteOrders.php'),php,{flag:'wx'});
}
if(process.argv[1]&&resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 try{
  if(process.argv.length!==4)throw Error('Usage: node assemble.mjs <portal snapshot> <new directory>');
  await assemble(process.argv[2],process.argv[3]);
 }catch(error){console.error(error.message);process.exitCode=1;}
}

