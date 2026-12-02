import {escapeWebsite as esc} from './website-format.js';
import {websiteFonts,websiteRichMarkup,websiteRichPlain} from './website-rich-text.js';

const button=(command,label,text)=>`<button type="button" data-rich-command="${command}" title="${label}" aria-label="${label}">${text}</button>`;
export function websiteRichField(path,label,value,document,multiline=false){
 const name=esc(label),content=document&&websiteRichPlain(document).trim()===String(value).trim()?websiteRichMarkup(document,true):esc(value).replaceAll('\n','<br>');
 return `<section class="web-rich-field" data-rich-field="${path}"><div class="web-rich-label">${name}</div><div class="web-rich-toolbar" role="toolbar" aria-label="${name} biçimlendirme">`
 +`<select data-rich-option="fontName" aria-label="Yazı tipi · ${name}"><option value="">Yazı tipi</option>${websiteFonts.map(font=>`<option>${font}</option>`).join('')}</select>`
 +`<select data-rich-option="fontSize" aria-label="Yazı boyutu · ${name}"><option value="">Boyut</option>${[10,11,12,13,14,16,18,20,24,28,32,36,48,60,72].map(size=>`<option>${size}</option>`).join('')}</select>`
 +button('bold','Kalın','<b>K</b>')+button('italic','İtalik','<i>İ</i>')+button('underline','Altı çizili','<u>A</u>')+button('strikeThrough','Üstü çizili','<s>ab</s>')
 +button('subscript','Alt simge','x₂')+button('superscript','Üst simge','x²')
 +`<label class="web-rich-color" title="Metin rengi">A<input type="color" data-rich-option="foreColor" aria-label="Metin rengi · ${name}" value="#172f4f"></label><label class="web-rich-color" title="Vurgu rengi">▰<input type="color" data-rich-option="hiliteColor" aria-label="Vurgu rengi · ${name}" value="#f2d89c"></label>`
 +button('justifyLeft','Sola hizala','☰')+button('justifyCenter','Ortala','≡')+button('justifyRight','Sağa hizala','☰')+button('justifyFull','İki yana yasla','▤')
 +button('insertUnorderedList','Madde işaretleri','• Liste')+button('insertOrderedList','Numaralı liste','1. Liste')+button('outdent','Girintiyi azalt','←')+button('indent','Girintiyi artır','→')
 +button('removeFormat','Biçimi temizle','A×')+`</div><div class="web-rich-input ${multiline?'is-multiline':''}" contenteditable="true" role="textbox" aria-label="${name}" aria-multiline="${multiline}" spellcheck="true" data-rich-input>${content}</div></section>`;
}
const color=value=>{
 if(/^#[0-9a-f]{6}$/i.test(value))return value.toLowerCase();
 const parts=String(value).match(/^rgba?\(\s*(\d+)[, ]+\s*(\d+)[, ]+\s*(\d+)(?:\s*[,/]\s*1)?\s*\)$/i);
 return parts?'#'+parts.slice(1).map(v=>Math.min(255,Number(v)).toString(16).padStart(2,'0')).join(''):null;
};
function marksFor(node,inherited){
 const style=node.style,tag=node.tagName,m={...inherited};
 const flags={B:'bold',STRONG:'bold',I:'italic',EM:'italic',U:'underline',S:'strike',STRIKE:'strike'};if(flags[tag])m[flags[tag]]=true;
 if(style.fontWeight)m.bold=['bold','bolder','600','700','800','900'].includes(style.fontWeight);
 if(style.fontStyle)m.italic=style.fontStyle==='italic';
 const decoration=style.textDecorationLine||style.textDecoration;
 if(decoration){m.underline=decoration.includes('underline');m.strike=decoration.includes('line-through');}
 const font=(style.fontFamily||node.getAttribute('face')||'').replace(/["']/g,'').split(',')[0].trim();if(websiteFonts.includes(font))m.font=font;
 const size=parseInt(style.fontSize);if(style.fontSize.endsWith('px')&&size>=10&&size<=72)m.size=size;
 if(color(style.color||node.getAttribute('color')))m.color=color(style.color||node.getAttribute('color'));
 if(color(style.backgroundColor))m.background=color(style.backgroundColor);
 if(tag==='SUB'||style.verticalAlign==='sub')m.script='sub';if(tag==='SUP'||style.verticalAlign==='super')m.script='super';
 if(['baseline','normal'].includes(style.verticalAlign))m.script='normal';
 return m;
}
export function readWebsiteRich(editor){
 const blocks=[];let current=null;
 const start=context=>current??={align:context.align||'left',list:context.list||'none',indent:context.indent||0,runs:[]};
 const flush=()=>{if(current){blocks.push(current);current=null;}};
 const walk=(node,marks={},context={})=>{
  if(node.nodeType===3){const text=node.textContent.replaceAll('\u200b','');if(text)start(context).runs.push({...marks,text});return;}
  if(node.nodeType!==1||['SCRIPT','STYLE','IFRAME','OBJECT','SVG','IMG'].includes(node.tagName))return;
  if(node.tagName==='BR'){if(node.parentElement.childNodes.length>1)start(context).runs.push({...marks,text:'\n'});return;}
  const list=node.tagName==='UL'?'bullet':node.tagName==='OL'?'number':context.list;
  const next={...context,list,align:node.style.textAlign||node.getAttribute('align')||context.align,indent:Math.min(4,(context.indent||0)+(node.tagName==='BLOCKQUOTE'?1:0))};
  if(node.style.marginLeft)next.indent=Math.min(4,Math.round(parseFloat(node.style.marginLeft)/40));
  const block=/^(DIV|P|LI|H[1-6]|BLOCKQUOTE)$/.test(node.tagName);
  if(block)flush();for(const child of node.childNodes)walk(child,marksFor(node,marks),next);if(block){start(next);flush();}
 };
 for(const node of editor.childNodes)walk(node);flush();return blocks;
}
export function bindWebsiteRichEditors(root,change){
 let range=null,active=null;
 const remember=()=>{const s=window.getSelection();if(!s.rangeCount)return;const r=s.getRangeAt(0),e=(r.commonAncestorContainer.nodeType===1?r.commonAncestorContainer:r.commonAncestorContainer.parentElement)?.closest('[data-rich-input]');if(e&&root.contains(e)){range=r.cloneRange();active=e;}};
 const emit=editor=>{const document=readWebsiteRich(editor);change(editor.closest('[data-rich-field]').dataset.richField,websiteRichPlain(document),document);};
 const restore=editor=>{editor.focus();const s=window.getSelection();s.removeAllRanges();if(range&&editor.contains(range.commonAncestorContainer))s.addRange(range);else{const r=document.createRange();r.selectNodeContents(editor);s.addRange(r);}};
 root.addEventListener('input',e=>{const editor=e.target.closest('[data-rich-input]');if(editor){e.stopPropagation();remember();emit(editor);}});
 root.addEventListener('keyup',remember);root.addEventListener('mouseup',remember);
 root.addEventListener('pointerdown',e=>{if(e.target.closest('[data-rich-command]'))e.preventDefault();});
 const apply=(control,command,value)=>{
  const editor=control.closest('[data-rich-field]').querySelector('[data-rich-input]');if(active!==editor)range=null;restore(editor);
  // Tarayıcı yalnız düzenleme yüzeyinde çalışır; kayıt ve yayın için DOM değil güvenli JSON çıkarılır.
  document.execCommand('styleWithCSS',false,true);
  if(command==='fontSize'){
   document.execCommand('fontSize',false,'7');editor.querySelectorAll('font[size="7"]').forEach(el=>{el.removeAttribute('size');el.style.fontSize=value+'px';});
   editor.querySelectorAll('[style*="xxx-large"]').forEach(el=>el.style.fontSize=value+'px');
  }else document.execCommand(command,false,value??null);
  remember();emit(editor);
 };
 root.addEventListener('click',e=>{const control=e.target.closest('[data-rich-command]');if(control)apply(control,control.dataset.richCommand);});
 root.addEventListener('change',e=>{const control=e.target.closest('[data-rich-option]');if(control&&control.value)apply(control,control.dataset.richOption,control.value);});
 root.addEventListener('paste',e=>{const editor=e.target.closest('[data-rich-input]');if(!editor)return;e.preventDefault();editor.focus();document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));remember();emit(editor);});
 root.addEventListener('drop',e=>{if(e.target.closest('[data-rich-input]'))e.preventDefault();});
}
