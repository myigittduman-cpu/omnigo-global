import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {randomUUID} from 'node:crypto';
import path from 'node:path';
import {spawnSync} from 'node:child_process';
import {root,unwrapKey} from './recovery-key.mjs';
import {archiveName,atomicJson,fileDigest,local,retryRead,sha,statFile} from './replica.mjs';

export async function webFiles({client,dir}) {
  const response=await retryRead(()=>client.request('/execute/Fileman/list_files',{
    dir,'api.filter_column':'file','api.filter_type':'ends','api.filter_term':'.ogbackup.web',
    'api.paginate':1,'api.paginate_size':1000
  }));
  const rows=response.data;
  assert.ok(+response.status===1&&Array.isArray(rows)&&rows.length===+response.metadata.paginate.total_results,'web-list-incomplete');
  const files=new Map();
  for(const entry of rows){
    const name=entry.file.slice(0,-4);
    assert.ok(archiveName.test(name)&&entry.file===name+'.web'&&entry.type==='file'&&entry.fullpath===dir+'/'+entry.file&&
      !files.has(name)&&Number.isSafeInteger(+entry.size)&&+entry.size>0,'web-entry-invalid');
    files.set(name,+entry.size);
  }
  return files;
}

// The host's text-only API must preserve every byte. Reject any charset substitution.
export async function fetchWeb({client,dir},name,size){
  assert.ok(archiveName.test(name)&&Number.isSafeInteger(size)&&size>0,'invalid-web-target');
  const {content}=await retryRead(()=>client.uapi('Fileman','get_file_content',{
    dir,file:name+'.web',from_charset:'ISO-8859-1',to_charset:'UTF-8',update_html_document_encoding:0
  }));
  const bytes=Buffer.from(content,'latin1');
  assert.ok(bytes.length===size&&bytes.toString('latin1')===content,'web-transfer');
  return bytes;
}

export async function authenticateWeb(file,manifest){
  const key=await unwrapKey(manifest.recovery.envelope);
  try{
    const php=process.env.PHP_BINARY||path.resolve(root,'../work/php-runtime/php.exe');
    const check=spawnSync(php,[path.join(import.meta.dirname,'verify-web.php'),manifest.file,file],
      {input:key.toString('base64'),encoding:'utf8',windowsHide:true,timeout:60000,maxBuffer:4096});
    assert.ok(check.status===0&&check.stdout.trim()==='verified','web-authentication');
  }finally{key.fill(0);}
}

export async function verifyWebCopy(file,web){
  assert.ok(Number.isSafeInteger(web?.bytes)&&web.bytes>0&&/^[a-f0-9]{64}$/.test(web.sha256)&&
    (await statFile(file))?.size===web.bytes&&await fileDigest(file)===web.sha256,'web-copy-differs');
}

export async function ensureWeb(source,item,receipt,size,resuming=false){
  const name=item.name;
  assert.ok(archiveName.test(name)&&receipt.file===name&&receipt.state==='verified','web-receipt');
  const dest=local(name+'.web');
  const present=await statFile(dest);
  if(!size){
    if(resuming&&receipt.web){await verifyWebCopy(dest,receipt.web);return receipt.web;}
    assert.ok(!present&&!receipt.web,'missing-remote-web');
    return null;
  }
  const data=await fetchWeb(source,name,size);
  const web={bytes:size,sha256:sha(data)};
  if(receipt.web)assert.deepEqual(receipt.web,web,'web-source-changed');
  const manifest=JSON.parse(await fs.readFile(local(name+'.transport.json'),'utf8'));
  assert.ok(manifest.file===name&&manifest.sha256===receipt.sha256,'web-manifest');
  if(!present){
    const tmp=dest+'.'+randomUUID()+'.partial';
    await fs.writeFile(tmp,data,{flag:'wx',mode:0o600,flush:true});
    try{
      await authenticateWeb(tmp,manifest);
      await fs.copyFile(tmp,dest,fs.constants.COPYFILE_EXCL);
    }finally{await fs.unlink(tmp);}
  }
  await verifyWebCopy(dest,web);
  if(!receipt.web){
    if(present)await authenticateWeb(dest,manifest);
    await atomicJson(local(name+'.checked.json'),{...receipt,web});
  }
  return web;
}
