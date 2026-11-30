import fs from 'node:fs/promises';import path from 'node:path';import {commitSources,compareSources} from './SourceDrift.mjs';
const [audit,commit='HEAD']=process.argv.slice(2);if(!audit)throw new Error('Kullanım: node tools/operations/check-live-source.mjs denetim.json [commit]');
const snapshot=JSON.parse(await fs.readFile(audit,'utf8'));if(snapshot.state!=='checked'||!snapshot.sourceHashes)throw new Error('Tamamlanmış kaynak denetimi gerekli.');
const result=compareSources(commitSources(path.resolve(import.meta.dirname,'../..'),commit),snapshot.sourceHashes);console.log(JSON.stringify(result,null,2));if(!result.clean)process.exitCode=1;
