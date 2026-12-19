const localHeaderSize=30;
const utf8=new TextDecoder();
const numberBytes=bytes=>new DataView(bytes.buffer,bytes.byteOffset,bytes.byteLength);
const invalid=()=>new Error('Excel çalışma kitabının yapısı okunamadı.');

export async function openPurchasePriceArchive(file){
 const tail=new Uint8Array(await file.slice(Math.max(0,file.size-65557)).arrayBuffer());
 const view=numberBytes(tail);
 let end=tail.length-22;
 for(;end>=0;end--){
  if(view.getUint32(end,true)===0x06054b50&&end+22+view.getUint16(end+20,true)===tail.length)break;
 }
 if(end<0||view.getUint16(end+4,true)!==0||view.getUint16(end+6,true)!==0)throw invalid();
 const count=view.getUint16(end+10,true),size=view.getUint32(end+12,true),start=view.getUint32(end+16,true);
 if(size>8*1024*1024||start+size>file.size-tail.length+end||count===65535)throw invalid();
 const directory=new Uint8Array(await file.slice(start,start+size).arrayBuffer());
 const records=numberBytes(directory),entries=new Map();
 let offset=0;
 for(let index=0;index<count;index++){
  if(offset+46>directory.length||records.getUint32(offset,true)!==0x02014b50)throw invalid();
  const nameEnd=offset+46+records.getUint16(offset+28,true);
  const next=nameEnd+records.getUint16(offset+30,true)+records.getUint16(offset+32,true);
  if(next>directory.length||nameEnd===offset+46)throw invalid();
  const name=utf8.decode(directory.subarray(offset+46,nameEnd));
  const entry={flags:records.getUint16(offset+8,true),method:records.getUint16(offset+10,true),
   compressed:records.getUint32(offset+20,true),size:records.getUint32(offset+24,true),offset:records.getUint32(offset+42,true)};
  if(entries.has(name)||entry.offset>=start)throw invalid();
  entries.set(name,entry);
  offset=next;
 }
 async function read(name){
  const entry=entries.get(name);
  if(!entry||(entry.flags&1)!==0||![0,8].includes(entry.method))throw invalid();
  const local=new DataView(await file.slice(entry.offset,entry.offset+localHeaderSize).arrayBuffer());
  if(local.byteLength!==localHeaderSize||local.getUint32(0,true)!==0x04034b50||local.getUint16(8,true)!==entry.method)throw invalid();
  const dataOffset=entry.offset+localHeaderSize+local.getUint16(26,true)+local.getUint16(28,true);
  if(dataOffset+entry.compressed>start)throw invalid();
  const contents=file.slice(dataOffset,dataOffset+entry.compressed).stream();
  return entry.method===8?contents.pipeThrough(new DecompressionStream('deflate-raw')):contents;
 }
 return {entries,read};
}

const xmlEntity=/&(#x[0-9a-f]+|#[0-9]+|amp|lt|gt|quot|apos);/gi;
const xmlNames={amp:'&',lt:'<',gt:'>',quot:'"',apos:"'"};
const decodeXml=value=>value.replace(xmlEntity,(_,entity)=>{
 if(entity[0]!=='#')return xmlNames[entity];
 const code=entity[1]==='x'?Number.parseInt(entity.slice(2),16):Number(entity.slice(1));
 return code>0&&code<=0x10ffff?String.fromCodePoint(code):'';
});
const textRuns=markup=>Array.from(markup.matchAll(/<t(?:\s[^>]*)?>([^<]*)<\/t>/g),part=>decodeXml(part[1])).join('');

async function metadata(archive,name){
 const bytes=archive.entries.get(name)?.size;
 if(bytes===undefined||bytes>64*1024*1024)throw invalid();
 const xml=await new Response(await archive.read(name)).text();
 if(/<!DOCTYPE|<!ENTITY/i.test(xml))throw invalid();
 const document=new DOMParser().parseFromString(xml,'application/xml');
 if(document.querySelector('parsererror'))throw invalid();
 return document;
}

async function* sheetRows(archive,path){
 const stream=(await archive.read(path)).pipeThrough(new TextDecoderStream());
 const reader=stream.getReader();
 let pending='';
 try{
  const rowStart=/<row\b[^>]*>/g;
  while(true){
   const {value,done}=await reader.read();
   if(done)break;
   pending+=value;
   let cursor=0;
   while(cursor<pending.length){
    rowStart.lastIndex=cursor;
    const row=rowStart.exec(pending);
    if(!row)break;
    cursor=row.index;
    const open=rowStart.lastIndex;
    if(row[0].endsWith('/>')){cursor=open;continue;}
    const close=pending.indexOf('</row>',open);
    if(close<0)break;
    cursor=close+6;
    const markup=pending.slice(open,close);
    if(!/<(?:v|is|f)(?:[\s/>])/.test(markup))continue;
    const index=Number(/\br="([0-9]+)"/.exec(row[0])?.[1]);
    if(Number.isSafeInteger(index)&&index>0)yield [index,markup];
   }
   if(!/<row\b/.test(pending.slice(cursor)))cursor=Math.max(cursor,pending.length-12);
   pending=pending.slice(cursor);
   if(pending.length>4*1024*1024)throw invalid();
  }
 }finally{await reader.cancel().catch(()=>{});reader.releaseLock();}
}

function dateStyles(document){
 const custom=new Set(Array.from(document?.getElementsByTagNameNS('*','numFmt')??[])
  .filter(item=>/[ymdhs]/i.test((item.getAttribute('formatCode')??'').replace(/"[^"]*"|\\.|\[[^\]]+\]/g,'')))
  .map(item=>Number(item.getAttribute('numFmtId'))));
 const formats=document?.getElementsByTagNameNS('*','cellXfs')[0]?.children??[];
 return new Set(Array.from(formats,(format,index)=>{
  const id=Number(format.getAttribute('numFmtId'));
  return custom.has(id)||id>=14&&id<=22||id>=27&&id<=36||id>=45&&id<=47||id>=50&&id<=58?index:-1;
 }).filter(index=>index>=0));
}

function cells(markup,shared,dates){
 const values=new Map();
 for(const match of markup.matchAll(/<c\b([^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/g)){
  const [,,body]=match;
  if(!body)continue;
  const reference=/\br="([A-Z]+)[0-9]+"/.exec(match[1]);
  if(!reference)continue;
  const column=[...reference[1]].reduce((sum,letter)=>sum*26+letter.charCodeAt(0)-64,0);
  const type=/\bt="([A-Za-z]+)"/.exec(match[1])?.[1]??'n';
  const date=type==='n'&&dates.has(Number(/\bs="([0-9]+)"/.exec(match[1])?.[1]??0));
  const raw=/<v>([^<]*)<\/v>/.exec(body)?.[1];
  const formula=/<f(?:[\s/>])/.test(body);
  let value=null;
  if(type==='s'&&raw!==undefined)value=shared[Number(raw)]??null;
  else if(type==='inlineStr')value=textRuns(body);
  else if(type==='str'&&raw!==undefined)value=decodeXml(raw);
  else if(type==='n'&&!date&&raw!==undefined&&raw.trim()!=='')value=Number(raw);
  const invalidIdentity=formula||date||['d','e','b'].includes(type);
  if(value!==null||invalidIdentity)values.set(column,{value,text:String(value??''),invalidIdentity});
 }
 return values;
}

export async function readOversizedPurchasePriceSheets(archive,readRow){
 const [workbook,relations,strings,styles]=await Promise.all([metadata(archive,'xl/workbook.xml'),metadata(archive,'xl/_rels/workbook.xml.rels'),
  archive.entries.has('xl/sharedStrings.xml')?metadata(archive,'xl/sharedStrings.xml'):null,
  archive.entries.has('xl/styles.xml')?metadata(archive,'xl/styles.xml'):null]);
 const dates=dateStyles(styles);
 const shared=Array.from(strings?.getElementsByTagNameNS('*','si')??[],item=>Array.from(item.getElementsByTagNameNS('*','t'),text=>text.textContent).join(''));
 const targets=new Map(Array.from(relations.getElementsByTagNameNS('*','Relationship'),item=>[item.getAttribute('Id'),item]));
 for(const sheet of workbook.getElementsByTagNameNS('*','sheet')){
  if(!['','visible'].includes(sheet.getAttribute('state')??''))continue;
  const relation=targets.get(sheet.getAttribute('r:id'));
  if(!relation||!relation.getAttribute('Type')?.endsWith('/worksheet')||relation.getAttribute('TargetMode')==='External')continue;
  const target=relation.getAttribute('Target')??'';
  const path=target.startsWith('/')?target.slice(1):'xl/'+target;
  if(!/^xl\/worksheets\/[^/]+\.xml$/i.test(path))throw invalid();
  const consume=readRow(sheet.getAttribute('name')??'');
  for await(const [index,markup] of sheetRows(archive,path))if(consume(index,cells(markup,shared,dates))===false)break;
 }
}
