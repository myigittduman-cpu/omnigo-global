'use strict';

// Build from the exact, verified Fiesta Pages archive. Only the storefront is versioned.
const fs = require('node:fs/promises');
const path = require('node:path');
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');
const JSZip = require('jszip');
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const base = 'vitrin-c064034cbf25/';
const signature = '49ea95fa12fdbaeb0667b41b2b30e913cc73f46916724af58f21a12f7260908b';

function replace(text, token, value) {
  assert.equal(text.split(token).length, 2, 'Unexpected storefront marker: ' + token.slice(0, 50));
  return text.replace(token, () => value);
}
function between(text, start, end, value) {
  const left = text.indexOf(start), right = text.indexOf(end, left + 1);
  assert(left >= 0 && right > left, 'Missing storefront section');
  return replace(text, text.slice(left, right), value);
}
function updateView(text) {
  let source = "import {comparison} from './fiesta-compare.js';\n" + text;
  source = replace(source, 'export function selections(m,kind,state){', `export const matchHelpers = {match, photo, titleText, icon, addButton};
export function selections(m,kind,state){
 if(kind==='compare')return breadcrumb('Karşılaştır')+comparison(m,state,matchHelpers);`);
  source = between(source, " if(kind==='compare')return start+", ' const total=list.reduce', '');
  source = replace(source, "compare:'Ürün kartındaki karşılaştırma simgesine dokunarak iki veya üç model seçin.',", '');
  return source.replaceAll("'Karşılaştırmaya ekle'", "'Karşılaştır'");
}

function updateController(text) {
  let source = "import {chooseProduct,suggestions} from './fiesta-compare.js';\n" + text;
  source = replace(source, 'import {storeModel,view,', 'import {matchHelpers,storeModel,view,');
  source = replace(source, 'const state={', "const collections=['favorites','compare','cart'];\nconst state={replacing:null,");
  source = replace(source, 'for(const [kind,rows] of Object.entries(state)){',
    'for(const kind of collections){\n   const rows=state[kind];');
  source = replace(source, 'for(const name of Object.keys(state)){','for(const name of collections){');
  source = replace(source, 'for(const rows of Object.values(state))','for(const rows of collections.map(k=>state[k]))');
  source = replace(source, 'for(const [key,n] of records)if(model.items.has(key)&&Number.isInteger(n)&&n>0&&n<=99)rows.set(key,n);',
    `for(const [key,n] of records){
    if(kind==='compare'&&rows.size===2)break;
    if(model.items.has(key)&&Number.isInteger(n)&&n>0&&n<=99)rows.set(key,kind==='compare'?1:n);
   }`);
  source = replace(source, "if(action!=='favorites'&&action!=='compare')continue;", "if(action!=='favorites')continue;");
  source = replace(source, "action==='favorites'?(selected?'Favorilerimden kaldır':'Favorilerime ekle'):(selected?'Karşılaştırmadan çıkar':'Karşılaştırmaya ekle')",
    "selected?'Favorilerimden kaldır':'Favorilerime ekle'");
  source = replace(source, 'const changed=hash!==activeRoute;', "const changed=hash!==activeRoute;\n if(changed)state.replacing=null;");
  source = between(source, " if(action==='favorites'||action==='compare'){", " }else{\n  const old=state.cart", ` if(action==='compare'){
  if(chooseProduct(model,state,key,true)){save();go('#compare');}
  return;
 }
 if(action==='favorites'){
  const selected=state.favorites.has(key);
  if(!selected&&state.favorites.size>=20){notify('En fazla 20 ürün seçebilirsiniz.');return;}
  if(selected)state.favorites.delete(key);else state.favorites.set(key,1);
`);
  source = replace(source, 'function toggleAction(button){', `function renderOptions(input,limit){
 const box=find('#fa-matches');
 if(!box||!input)return;
 const offset=limit?box.scrollTop:0;
 box.innerHTML=suggestions(model,state,matchHelpers,input.value,limit);
 box.scrollTop=offset;
 if(limit)box.querySelectorAll('[data-match-pick]')[limit-12]?.focus({preventScroll:true});
}
function compareAction(d){
 if(d.matchMore){
  renderOptions(find('#fa-model-query'),Number(d.matchMore));return;
 }
 if(d.replace&&state.compare.has(d.replace))state.replacing=d.replace;
 else if(d.matchCancel!=null)state.replacing=null;
 else if(d.clear&&state.compare.delete(d.clear)){state.replacing=null;save();}
 else if(d.matchPick&&chooseProduct(model,state,d.matchPick))save();
 else return;
 paint();
 const input=find('#fa-model-query');
 if(input){input.value='';renderOptions(input);}
 if(d.replace)input?.focus({preventScroll:true});
 else find('main')?.focus({preventScroll:true});
}
function toggleAction(button){`);
  source = replace(source, 'if(d.action){toggleAction(btn);return;}', `if(btn.closest('.fa-match')&&(d.replace||d.clear||d.matchPick||d.matchMore||d.matchCancel!=null)){compareAction(d);return;}
 if(d.action){toggleAction(btn);return;}`);
  return replace(source, "if(!event.target.matches('.search input')||!model)return;", `if(model&&event.target.matches('#fa-model-query')){renderOptions(event.target);return;}
 if(!event.target.matches('.search input')||!model)return;`);
}

async function build(input, output) {
  assert(input && output && path.resolve(input)!==path.resolve(output), 'Expected input ZIP and separate output ZIP');
  const bytes = await fs.readFile(input);
  assert.equal(digest(bytes), signature, 'Reconcile site changes before packaging');
  const archive = await JSZip.loadAsync(bytes, {checkCRC32:true});
  const files = new Map();
  const entry = name => archive.file(name).async('string');
  for (const [name, file] of Object.entries(archive.files)) {
    if (file.dir) continue;
    assert.equal(file.unsafeOriginalName, name);
    if (name.startsWith(base)) files.set(name.slice(base.length), await file.async('nodebuffer'));
  }
  for (const name of ['fiesta-compare.js','fiesta-compare.css']) {
    assert(!files.has(name));
    files.set(name, await fs.readFile(path.join(__dirname, 'public', name)));
  }
  files.set('fiesta-store.js', Buffer.from(updateController(await entry(base+'fiesta-store.js'))));
  files.set('fiesta-store-view.js', Buffer.from(updateView(await entry(base+'fiesta-store-view.js'))));
  const next = 'vitrin-' + digest(Buffer.concat([...files.values()])).slice(0,12) + '/';
  assert.notEqual(next, base);
  const switchPath = text => text.replaceAll('/'+base, '/'+next);
  const write = (name, data) => archive.file(name, data, {date:new Date('2027-01-02T00:00:00Z'),createFolders:false});
  const css = '<link rel="stylesheet" href="/'+base+'fiesta-checkout.css">';
  const html = replace(await entry('index.html'), css, css +
    '\n<link rel="stylesheet" href="/'+base+'fiesta-compare.css">'+
    '\n<link rel="modulepreload" href="/'+base+'fiesta-compare.js">');
  write('index.html', switchPath(html));
  write('_headers', switchPath(await entry('_headers')));
  archive.remove(base);
  for (const [name,data] of files) {
    write(next+name, /\.(js|css)$/.test(name) ? switchPath(data.toString('utf8')) : data);
  }
  const result = await archive.generateAsync({type:'nodebuffer',compression:'DEFLATE',compressionOptions:{level:6}});
  await fs.writeFile(output, result, {flag:'wx'});
  console.log(next, digest(result));
}
if (require.main === module) build(...process.argv.slice(2)).catch(error => {
  console.error(error.message);process.exitCode=1;
});
module.exports = {build, base, signature};
