import fs from 'node:fs/promises';
import path from 'node:path';
import {createHash, randomUUID} from 'node:crypto';
import {createReadStream} from 'node:fs';
import assert from 'node:assert/strict';
import {projectRoot, accessRoot} from '../operations/CpanelClient.mjs';

const config = JSON.parse(await fs.readFile(path.join(accessRoot, 'external-archive.json'), 'utf8'));
const directory = config.remoteRoot + '/storage/backups';
const token = (await fs.readFile(path.join(accessRoot, 'cpanel-token.txt'), 'utf8')).trim();
const archiveName = /^portal-\d{8}-\d{6}-[a-f0-9]+\.ogbackup$/;
const hash = data => createHash('sha256').update(data).digest('hex');
async function request(method, parameters) {
  const url = new URL('/execute/Fileman/' + method, config.origin);
  assert.equal(url.protocol, 'https:');
  url.search = new URLSearchParams(parameters);
  const response = await fetch(url, {redirect:'error', signal:AbortSignal.timeout(60000),
    headers:{Authorization:'cpanel ' + config.user + ':' + token}});
  if (!response.ok) throw Error('cPanel HTTP ' + response.status);
  const result = await response.json();
  if (!result.status) throw Error('cPanel read failed: ' + method);
  return result.data;
}
async function api(method, parameters) {
  for (let attempt=1;;attempt++) {
    try { return await request(method,parameters); }
    catch (error) {
      if (attempt>=4) throw new Error([method,parameters.file,error.message].filter(Boolean).join(' / '));
      await new Promise(resolve=>setTimeout(resolve,attempt*1500));
    }
  }
}
async function fileHash(file) {
  const digest = createHash('sha256');
  for await (const chunk of createReadStream(file)) digest.update(chunk);
  return digest.digest('hex');
}
async function source(file, binary = false) {
  // Historical transport parts can exceed cPanel's text-file read limit.
  const segment=config.segmentSources?.[file];
  if (segment && sizes.get(file)>1024*1024) {
    assert.match(segment.folder,/^[a-zA-Z0-9-]+$/);
    assert.ok(Number.isSafeInteger(segment.index) && segment.index>=0);
    assert.equal(segment.bytes,sizes.get(file));
    const pieces=[];
    for(let offset=0;offset<segment.bytes;offset+=500000){
      const piece=await api('get_file_content',{
        dir:config.remoteRoot+'/storage/releases/'+segment.folder,
        file:segment.index+'-'+Math.floor(offset/500000)+'.txt',
        from_charset:'UTF-8',to_charset:'UTF-8',update_html_document_encoding:0
      });
      pieces.push(Buffer.from(piece.content,'utf8'));
    }
    const raw=Buffer.concat(pieces);
    assert.equal(raw.length,segment.bytes,file);
    assert.equal(hash(raw),segment.sha256,file);
    return raw;
  }
  const data = await api('get_file_content', {dir:directory,file,from_charset:binary?'ISO-8859-1':'UTF-8',to_charset:'UTF-8',update_html_document_encoding:0});
  if (binary) assert.ok(!/[^\u0000-\u00ff]/.test(data.content));
  return Buffer.from(data.content,binary?'latin1':'utf8');
}
const items = await api('list_files',{dir:directory,show_hidden:1});
const sizes = new Map(items.filter(x=>x.type==='file').map(x=>[x.file,Number(x.size)]));
const archives = [...sizes.keys()].filter(name=>archiveName.test(name)).sort().reverse();
assert.ok(archives.length);
if (process.argv[2] === '--inspect') {
  console.log(JSON.stringify({archives:archives.length,protected:archives.slice(0,7).length}));
} else {
  assert.match(process.argv[2] || '', /^[A-Za-z]:\\$/);
  const folder = path.join(process.argv[2], 'Omnigo-Yedekleri');
  await fs.mkdir(folder,{recursive:true});
  async function checkedCopy(name, getBytes) {
    const file = path.join(folder,name);
    const bytes = await getBytes();
    assert.equal(bytes.length,sizes.get(name),name + ' size');
    const expected = hash(bytes);
    try {
      if (await fileHash(file)===expected) return bytes;
      throw Error('Existing file differs: '+name);
    } catch(error) { if(error.code!=='ENOENT') throw error; }
    const temp = file+'.partial';
    await fs.writeFile(temp,bytes);
    assert.equal(await fileHash(temp),expected);
    await fs.rename(temp,file);
    return bytes;
  }
  const verified = [];
  for (const name of archives) {
    const target = path.join(folder,name);
    const manifestName = name+'.transport.json';
    const receiptFile = target+'.verified.json';
    let receipt;
    try {receipt=JSON.parse(await fs.readFile(receiptFile,'utf8'));} catch(e){if(e.code!=='ENOENT') throw e;}
    const members = [name,...[...sizes.keys()].filter(x=>x.startsWith(name+'.'))];
    if (receipt && members.length===Object.keys(receipt.files).length) {
      let reusable=true;
      for(const member of members){
        const stat=await fs.stat(path.join(folder,member)).catch(e=>{if(e.code!=='ENOENT')throw e;});
        const record=receipt.files[member];
        if(!stat||!record||stat.size!==sizes.get(member)||stat.mtimeMs!==record.mtimeMs){reusable=false;break;}
      }
      if(reusable){verified.push(name);continue;}
    }
    if(sizes.has(manifestName)){
      const manifest=JSON.parse(await checkedCopy(manifestName,()=>source(manifestName)));
      assert.equal(manifest.file,name);
      assert.equal(manifest.bytes,sizes.get(name));
      assert.equal(members.length,manifest.parts.length+2);
      const temp=target+'.partial';
      const output=await fs.open(temp,'w');
      try {
        for(let offset=0;offset<manifest.parts.length;offset+=4){
          const batch=manifest.parts.slice(offset,offset+4);
          const results=await Promise.allSettled(batch.map(async(part,index)=>{
            const i=offset+index;
            assert.equal(part.file,name+'.part-'+String(i).padStart(6,'0')+'.json');
            const getPart=async()=>{
              const raw=await source(part.file);
              const bytes=Buffer.from(JSON.parse(raw).data,'base64');
              assert.equal(hash(bytes),part.sha256);
              return raw;
            };
            let raw;
            try {raw=await fs.readFile(path.join(folder,part.file));}catch(e){if(e.code!=='ENOENT')throw e;}
            if(!raw)raw=await checkedCopy(part.file,getPart);
            assert.equal(raw.length,sizes.get(part.file));
            const bytes=Buffer.from(JSON.parse(raw).data,'base64');
            assert.equal(bytes.length,part.bytes,part.file);assert.equal(hash(bytes),part.sha256,part.file);
            return bytes;
          }));
          for(const result of results){
            if(result.status==='rejected')throw result.reason;
            await output.writeFile(result.value);
          }
        }
        await output.sync();
      }finally{await output.close();}
      assert.equal(await fileHash(temp),manifest.sha256);
      try {assert.equal(await fileHash(target),manifest.sha256);await fs.unlink(temp);}
      catch(e){if(e.code!=='ENOENT')throw e;await fs.rename(temp,target);}
    }else{
      assert.equal(members.length,1);
      // Historical small archives have no transport manifest.
      if(sizes.get(name)>2*1024*1024)throw Error('Waiting for transport manifest: '+name);
      await checkedCopy(name,()=>source(name,true));
    }
    const files={};
    for(const member of members){const st=await fs.stat(path.join(folder,member));files[member]={mtimeMs:st.mtimeMs,size:st.size};}
    const tempReceipt=receiptFile+'.partial';
    await fs.writeFile(tempReceipt,JSON.stringify({verifiedAt:new Date(),files}));
    await fs.rename(tempReceipt,receiptFile);
    verified.push(name);
  }
  const report=path.join(projectRoot,'data/recovery/external-archive-report.json');
  const tmp=report+'.'+randomUUID();
  await fs.writeFile(tmp,JSON.stringify({checkedAt:new Date(),verified:verified.length,protected:archives.slice(0,7),requiresApproval:verified.filter(x=>!archives.slice(0,7).includes(x))},null,2));
  await fs.rename(tmp,report);
}
