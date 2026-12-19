const unsupported='Bu ortamda yerleşik çeviri kullanılamıyor. Güncel Chrome veya Edge’de tekrar deneyin.';
const targetLanguage='tr';
export const mailSourceLanguages=[
 ['en','İngilizce'],['de','Almanca'],['ar','Arapça'],['az','Azerbaycanca'],['bg','Bulgarca'],
 ['zh','Çince'],['ru','Rusça'],['fr','Fransızca'],['nl','Felemenkçe'],['es','İspanyolca'],
 ['it','İtalyanca'],['pt','Portekizce'],['fa','Farsça'],['el','Yunanca'],['he','İbranice'],
 ['ja','Japonca'],['ko','Korece'],['uk','Ukraynaca'],['ro','Rumence'],['pl','Lehçe'],['hi','Hintçe'],
 ['id','Endonezce'],['sv','İsveççe'],['da','Danca'],['fi','Fince'],['tr','Türkçe']
];

async function identifyLanguage(text,{signal,onDownload}){
 const detectorApi=globalThis.LanguageDetector;
 if(!detectorApi||await detectorApi.availability()==='unavailable')return null;
 const detector=await detectorApi.create({signal,monitor:monitor=>monitor.addEventListener('downloadprogress',event=>onDownload(event.loaded))});
 try{
  const [result]=await detector.detect(text.slice(0,1800),{signal});
  return result&&result.detectedLanguage!=='und'?result.detectedLanguage:null;
 }finally{detector.destroy();}
}

async function translateText(translator,text,signal){
 const parts=[];
 let remaining=text;
 while(remaining.length>1600){
  const sample=remaining.slice(0,1601);
  const boundary=Math.max(sample.lastIndexOf('\n'),sample.lastIndexOf(' '));
  const end=boundary>800?boundary:1600;
  parts.push(await translator.translate(remaining.slice(0,end),{signal}));
  if(boundary>800){parts.push(remaining[end]);remaining=remaining.slice(end+1);}
  else remaining=remaining.slice(end);
 }
 if(remaining)parts.push(await translator.translate(remaining,{signal}));
 return parts.join('');
}

/** The browser supplies the language models. Message text stays on the device. */
export async function translateMailToTurkish(message,{signal,source,onLanguage=()=>{},onDownload=()=>{}}={}){
 const translatorApi=globalThis.Translator;
 if(!translatorApi)throw new Error(unsupported);
 const sourceLanguage=source||await identifyLanguage(message.body||message.subject,{signal,onDownload}).catch(error=>{
  if(error.name==='AbortError')throw error;
  if(error.name==='NotAllowedError'||error.name==='NotSupportedError')return null;
  throw error;
 });
 if(!sourceLanguage)return {sourceRequired:true};
 if(sourceLanguage.toLowerCase().split('-')[0]===targetLanguage)return {alreadyTurkish:true};
 onLanguage(sourceLanguage);
 const languages={sourceLanguage,targetLanguage};
 const availability=await translatorApi.availability(languages);
 if(availability==='unavailable')throw new Error('Bu dil için Türkçe çeviri modeli bu cihazda kullanılamıyor.');
 if(availability!=='available'&&navigator.userActivation?.isActive===false)
  throw new Error('Dil algılandı. Çeviri modelini açmak için Türkçeye çevir düğmesine tekrar basın.');
 const translator=await translatorApi.create({...languages,signal,monitor:monitor=>
  monitor.addEventListener('downloadprogress',event=>onDownload(event.loaded))});
 try{
  const subject=await translateText(translator,message.subject||'',signal);
  const body=await translateText(translator,message.body||'',signal);
  return {subject,body};
 }finally{translator.destroy();}
}
