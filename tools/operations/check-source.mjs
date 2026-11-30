import {execFileSync} from 'node:child_process';
import path from 'node:path';
const root=path.resolve(import.meta.dirname,'../..');
const git=args=>execFileSync('git',['-c','safe.directory='+root.replaceAll('\\','/'),...args],{cwd:root,maxBuffer:32*1024*1024});
const names=git(['ls-files','-z']).toString('utf8').split('\0').filter(Boolean),findings=[];
const privatePath=/^(data|work|verification|output|tmp|deploy|Yeni klasör)\/|(^|\/)(node_modules|target|\.env(?:\..*)?)\/|^php\/(storage|vendor)\/|^php\/(config|mail\.config)\.php$|\.(?:key|pem|dpapi|pfx|p12|jks|keystore|sqlite\w*|ogbackup|bundle)$/i;
const secrets=[/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/,/\bgh[pousr]_[A-Za-z0-9]{30,}\b/,/\bAKIA[A-Z0-9]{16}\b/];
// Read the staged blob IDs in one process; dirty worktree contents never enter this check.
const index=git(['ls-files','--stage','-z']).toString('utf8').split('\0').filter(Boolean).map(row=>{const match=/^[0-7]+ ([a-f0-9]{40,64}) 0\t([\s\S]+)$/.exec(row);if(!match)throw new Error('Kaynak indeksi çözümlenemedi.');return [match[2],match[1]];});
const objects=new Map(index),ids=[...new Set(names.filter(name=>!privatePath.test(name)&&!/\.(png|jpe?g|ico|woff2?|ttf|otf)$/i.test(name)).map(name=>objects.get(name)))];
if(ids.some(id=>!id))throw new Error('Kaynak blobu bulunamadı.');
const packed=execFileSync('git',['cat-file','--batch'],{cwd:root,input:ids.join('\n')+'\n',maxBuffer:128*1024*1024,windowsHide:true}),blobs=new Map();let cursor=0;
for(const id of ids){const end=packed.indexOf(10,cursor),head=packed.subarray(cursor,end).toString(),match=/^[a-f0-9]+ blob (\d+)$/.exec(head);if(!match)throw new Error('Kaynak blobu okunamadı.');const size=Number(match[1]);if(size>packed.length-end-2)throw new Error('Kaynak blobu eksik.');blobs.set(id,packed.subarray(end+1,end+1+size).toString('utf8'));cursor=end+size+2;}
if(cursor!==packed.length)throw new Error('Kaynak kontrolü tamamlanamadı.');
for(const name of names){
 if(privatePath.test(name)||(/(^|\/)\.env(?:\..*)?$/.test(name)&&!name.endsWith('.env.example'))){findings.push({file:name,reason:'Özel veya üretilmiş dosya'});continue;}
 if(/\.(png|jpe?g|ico|woff2?|ttf|otf)$/i.test(name))continue;
 const content=blobs.get(objects.get(name));
 if(secrets.some(pattern=>pattern.test(content)))findings.push({file:name,reason:'Olası erişim anahtarı'});
}
if(findings.length){console.error(JSON.stringify(findings,null,2));process.exitCode=1;}
else console.log(`${names.length} kaynak dosyası: özel veri yolu ve bilinen anahtar kontrolleri geçti.`);
