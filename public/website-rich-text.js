import {escapeWebsite as esc} from './website-format.js';
export const websiteFonts=['Segoe UI','Arial','Verdana','Tahoma','Trebuchet MS','Georgia','Times New Roman','Courier New'];
const hex=value=>typeof value==='string'&&/^#[0-9a-f]{6}$/i.test(value)?value:null;
export function websiteRunStyle(run){
 const styles=[];
 if(websiteFonts.includes(run.font))styles.push(`font-family:'${run.font}'`);
 if(Number.isInteger(run.size)&&run.size>=10&&run.size<=72)styles.push(`font-size:${run.size}px`);
 if(run.bold)styles.push('font-weight:700');if(run.italic)styles.push('font-style:italic');
 const decoration=[run.underline?'underline':'',run.strike?'line-through':''].filter(Boolean).join(' ');if(decoration)styles.push('text-decoration:'+decoration);
 if(hex(run.color))styles.push('color:'+run.color);if(hex(run.background))styles.push('background-color:'+run.background);
 if(['sub','super'].includes(run.script))styles.push('vertical-align:'+run.script,'font-size:.75em');
 return styles.join(';');
}
export const websiteRichPlain=document=>document.map(b=>b.runs.map(r=>r.text).join('')).join('\n');
export function websiteRichMarkup(document,editor=false){
 let number=0;return document.map(block=>{
  const align=['left','center','right','justify'].includes(block.align)?block.align:'left',indent=Number.isInteger(block.indent)?Math.max(0,Math.min(4,block.indent)):0;
  const text=block.runs.map(run=>`<span style="${esc(websiteRunStyle(run))}">${esc(run.text).replaceAll('\n','<br>')}</span>`).join('')||'<br>';
  const style=`text-align:${align};margin-inline-start:${indent*1.5}em`;
  if(editor){const p=`<div style="${style}">${text}</div>`;return block.list==='bullet'?`<ul><li style="${style}">${text}</li></ul>`:block.list==='number'?`<ol start="${++number}"><li style="${style}">${text}</li></ol>`:p;}
  const marker=block.list==='bullet'?'• ':block.list==='number'?`${++number}. `:'';if(block.list!=='number')number=0;
  return `<span class="web-rich-block" style="${style}">${marker}${text}</span>`;
 }).join('');
}
export function websiteText(site,path,fallback){
 const document=site.richText?.[path];return Array.isArray(document)&&websiteRichPlain(document).trim()===String(fallback??'').trim()?`<span class="web-rich-text">${websiteRichMarkup(document)}</span>`:esc(fallback);
}
/** Satırlar taşındığında biçimler satırın kendi metniyle birlikte taşınır. */
export function replaceWebsiteRows(site,path,next){
 const parts=path.split('.'),last=parts.pop(),owner=parts.reduce((o,k)=>o[k],site),before=owner[last];
 const rich={};for(const [key,value] of Object.entries(site.richText||{})){
  if(!key.startsWith(path+'.')){rich[key]=value;continue;}
  const rest=key.slice(path.length+1),dot=rest.indexOf('.'),index=Number(rest.slice(0,dot)),target=next.indexOf(before[index]);
  if(target>=0)rich[`${path}.${target}${rest.slice(dot)}`]=value;
 }
 site.richText=rich;owner[last]=next;
}
