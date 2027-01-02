import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {resolve} from 'node:path';
import {upcomingPaymentModel,upcomingPaymentDocumentModel} from '../public/upcoming-payment-model.js';

const require=createRequire(import.meta.url);
let chromium;
try{({chromium}=require('playwright'));}
catch(error){
 if(!process.env.USERPROFILE)throw error;
 ({chromium}=require(resolve(process.env.USERPROFILE,'.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright')));
}
const base=resolve(import.meta.dirname,'../public');
const period='2027-01-04',dateLabel='04.01.2027',amount='41.337,78';
const reported={id:'reported:fixture',channel:'Pazarama',date:period,amountCents:4133778,source:'reported'};
const overview={today:'2027-01-02',periodItems:[{id:'fixture-n11',channel:'n11',date:period,amountCents:999999,source:'marketplace',verification:'confirmed'}],
 reportedItems:[reported]};
const fixture='<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/base.css"><link rel="stylesheet" href="/portal.css"><link rel="stylesheet" href="/payment-calendar.css"><button id="share">WhatsApp ile paylaş</button><button id="print">Yazdır</button><dialog id="dialog" aria-labelledby="dialogTitle"></dialog>';
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROME_PATH||(process.platform==='win32'?'C:/Program Files/Google/Chrome/Application/chrome.exe':undefined)});
try{
 for(const scenario of [
  {host:'yonetim.invalid',role:'admin',viewport:{width:1366,height:768},platform:'Windows'},
  {host:'portal.invalid',role:'client',viewport:{width:1366,height:768},platform:'Windows'},
  {host:'portal.invalid',role:'client',viewport:{width:390,height:844},platform:'Android'},
  {host:'portal.invalid',role:'client',viewport:{width:844,height:390},platform:'Android'}
 ]){
  const model=upcomingPaymentModel(overview,'all',[],'',new Set(['n11']));
  assert.deepEqual(upcomingPaymentDocumentModel(model).rows.map(row=>[row.name,...row.payments.get(period)]),[['Pazarama',reported]]);
  const context=await browser.newContext({viewport:scenario.viewport,locale:'tr-TR',acceptDownloads:true});
  try{
   await context.route('**/*',route=>{
    const url=new URL(route.request().url());
    if(url.origin==='https://web.whatsapp.com')return route.fulfill({body:'Local WhatsApp navigation fixture'});
    if(url.hostname!==scenario.host)return route.abort();
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:fixture});
    if(!/^\/(?:[\w-]+\/)*[\w.-]+\.(?:js|css|png|webp|woff2|ttf|bcmap)$/.test(url.pathname))return route.abort();
    return route.fulfill({path:resolve(base,url.pathname.slice(1))});
   });
   const page=await context.newPage();
   const errors=[];
   page.on('pageerror',error=>errors.push(error.message));
   await page.goto('https://'+scenario.host+'/');
   await page.evaluate(async({platform,overview})=>{
    Object.defineProperty(navigator,'userAgentData',{configurable:true,value:{platform}});
    window.shareCalls=0;
    navigator.canShare=()=>true;
    navigator.share=()=>{
     window.shareCalls++;
     return platform==='Windows'?new Promise(()=>{}):Promise.resolve();
    };
    const [{openUpcomingPaymentShare},{upcomingPaymentModel},{createUpcomingPaymentFile},{openDocumentPrint},pdfjs]=await Promise.all([
     import('/upcoming-payment-share.js'),import('/upcoming-payment-model.js'),import('/upcoming-payment-export.js'),
     import('/document-print.js'),import('/vendor/document-pdf-6.4.299.js')
    ]);
    const model=upcomingPaymentModel(overview,'all',[],'',new Set(['n11']));
    const company={id:1,name:'VİZYONA',hasLogo:false};
    async function readPdf(blob){
     pdfjs.GlobalWorkerOptions.workerSrc='/vendor/document-pdf-worker-6.4.299.js';
     const task=pdfjs.getDocument({data:new Uint8Array(await blob.arrayBuffer()),disableFontFace:true});
     try{
      const doc=await task.promise;
      const first=await doc.getPage(1);
      return {pages:doc.numPages,text:(await first.getTextContent()).items.map(item=>item.str).join(' ')};
     }finally{await task.destroy();}
    }
    document.getElementById('share').onclick=()=>openUpcomingPaymentShare({
     model,company,current:()=>true,onFileReady:({blob})=>{ window.sharePdf=readPdf(blob); }
    });
    window.print=()=>{window.printCanvas=document.querySelectorAll('.document-print-pages canvas').length;};
    document.getElementById('print').onclick=()=>openDocumentPrint({current:()=>true,createFile:async()=>{
     const file=await createUpcomingPaymentFile(model,company,{printLayout:true});
     window.printPdf=readPdf(file.blob);return file;
    }});
   },{platform:scenario.platform,overview});
   await page.getByRole('button',{name:'WhatsApp ile paylaş',exact:true}).click();
   const dialog=page.getByRole('dialog',{name:'Hakediş paylaşımı'});
   await dialog.waitFor();
   if(scenario.platform==='Windows'){
    const button=dialog.getByRole('button',{name:'PDF indir',exact:true});
    await button.waitFor();
    const [download]=await Promise.all([page.waitForEvent('download'),button.click()]);
    assert.match(download.suggestedFilename(),/Ödeme Tablosu\.pdf$/);
    assert.ok((await readFile(await download.path())).subarray(0,5).equals(Buffer.from('%PDF-')));
    const whatsapp=dialog.getByRole('link',{name:'WhatsApp Web',exact:true});
    const [tab]=await Promise.all([page.waitForEvent('popup'),whatsapp.click()]);
    await tab.waitForURL('https://web.whatsapp.com/');
    await tab.close();
    assert.equal(await page.evaluate(()=>window.shareCalls),0);
   }else{
    const deviceShare=dialog.getByRole('button',{name:'WhatsApp ile paylaş',exact:true});
    await deviceShare.click();
    await dialog.getByText('Dosya paylaşım ekranına aktarıldı. Alıcıyı seçip gönderebilirsiniz.').waitFor();
    assert.equal(await page.evaluate(()=>window.shareCalls),1);
   }
   const bounds=await dialog.boundingBox();
   assert.ok(bounds&&bounds.x>=0&&bounds.y>=0&&bounds.x+bounds.width<=scenario.viewport.width+1
    &&bounds.y+bounds.height<=scenario.viewport.height+1,'Share dialog fits the viewport');
   const sharePdf=await page.evaluate(()=>window.sharePdf);
   await dialog.getByRole('button',{name:'Kapat',exact:true}).click();
   await page.getByRole('button',{name:'Yazdır',exact:true}).click();
   await page.waitForFunction(()=>window.printCanvas===1);
   const printPdf=await page.evaluate(()=>window.printPdf);
   for(const pdf of [sharePdf,printPdf]){
    assert.equal(pdf.pages,1);
    assert.match(pdf.text,/Pazarama/i);
    assert.ok(pdf.text.includes(dateLabel));
    assert.ok(pdf.text.includes(amount));
    assert.doesNotMatch(pdf.text,/n11|9\.999,99/i);
   }
   assert.deepEqual(errors,[]);
   console.log(scenario.role,scenario.platform,scenario.viewport.width+'x'+scenario.viewport.height,'verified');
  }finally{await context.close();}
 }
}finally{await browser.close();}
