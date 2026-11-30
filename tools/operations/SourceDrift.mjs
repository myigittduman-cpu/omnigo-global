import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
export const generatedSources=new Set(['public/updates/admin/latest.json','public/updates/client/latest.json']);
export const sourceHash=value=>createHash('sha256').update(value.toString().replaceAll('\r\n','\n')).digest('hex');
export function remoteSource(name){
 if(name==='php/bootstrap.php')return 'bootstrap.php';
 if(name==='php/public/api.php')return 'public/api.php';
 if(name==='php/public/.htaccess')return 'public/.htaccess';
 if(/^(?:php\/(?:src|bin)|public)\//.test(name)&&/\.(?:php|js|css|html|json|webmanifest)$/.test(name))return name.startsWith('php/')?name.slice(4):name;
 return null;
}
export function compareSources(expected,actual){
 const missing=[],different=[],unmanaged=[];
 for(const [file,hash]of Object.entries(expected))if(!Object.hasOwn(actual,file))missing.push(file);else if(actual[file]!==hash)different.push(file);
 for(const file of Object.keys(actual))if(!Object.hasOwn(expected,file)&&!generatedSources.has(file))unmanaged.push(file);
 return {missing:missing.sort(),different:different.sort(),unmanaged:unmanaged.sort(),clean:!missing.length&&!different.length&&!unmanaged.length};
}
export function commitSources(repo,commit='HEAD'){
 if(!/^(?:HEAD|[a-f0-9]{40})$/.test(commit))throw new Error('Geçerli bir commit seçin.');
 const run=(args,extra={})=>execFileSync('git',args,{cwd:repo,windowsHide:true,maxBuffer:128*1024*1024,...extra});
 const names=run(['ls-tree','-r','--name-only','-z',commit]).toString().split('\0').filter(n=>remoteSource(n));
 const input=names.map(n=>commit+':'+n+'\n').join('');const output=run(['cat-file','--batch'],{input});let at=0;const expected={};
 for(const name of names){const end=output.indexOf(10,at);const header=output.subarray(at,end).toString();const match=/^[a-f0-9]+ blob (\d+)$/.exec(header);if(!match)throw new Error('Kaynak blobu okunamadı: '+name);const length=Number(match[1]);const body=output.subarray(end+1,end+1+length);expected[remoteSource(name)]=sourceHash(body);at=end+length+2;}
 if(at!==output.length)throw new Error('Kaynak çıktısı tamamlanamadı.');return expected;
}
