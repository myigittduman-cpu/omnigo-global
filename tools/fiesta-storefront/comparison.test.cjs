'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {readFile, mkdtemp, writeFile} = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const {pathToFileURL} = require('node:url');
const JSZip = require('jszip');
const {base, signature} = require('./comparison.cjs');
const digest = data => require('node:crypto').createHash('sha256').update(data).digest('hex');

test('Public storefront retains the verified admin, checkout, source images and buyer data boundary', {skip:!process.env.FIESTA_COMPARISON_SOURCE && !process.env.FIESTA_COMPARISON_PACKAGE}, async () => {
  const input = await readFile(process.env.FIESTA_COMPARISON_SOURCE);
  assert.equal(digest(input), signature);
  const before = await JSZip.loadAsync(input, {checkCRC32:true});
  const zip = await JSZip.loadAsync(await readFile(process.env.FIESTA_COMPARISON_PACKAGE), {checkCRC32:true});
  const html = await zip.file('index.html').async('string');
  const prefix = html.match(/\/(vitrin-[a-f0-9]{12}\/)fiesta-store\.js/)[1];
  assert.notEqual(prefix, base);
  assert(!html.includes(base));
  const extras = ['fiesta-compare.js','fiesta-compare.css'];
  for (const name of extras) {
    assert(html.includes('/'+prefix+name));
    assert.equal(digest(await zip.file(prefix+name).async('nodebuffer')),digest(await readFile(path.join(__dirname,'public',name))));
  }
  const entries = z => Object.keys(z.files).filter(k => !z.files[k].dir);
  assert.deepEqual(entries(zip).sort(), [...entries(before).map(n => n.replace(base,prefix)), ...extras.map(n => prefix+n)].sort());
  for (const file of entries(before)) {
    const target = file.replace(base, prefix);
    if (['index.html', base+'fiesta-store.js', base+'fiesta-store-view.js'].includes(file)) continue;
    const old = await before.file(file).async('nodebuffer');
    const data = await zip.file(target).async('nodebuffer');
    const expected = file==='_headers'||file===base+'fa261230-images.js' ?
      Buffer.from(old.toString().replaceAll('/'+base,'/'+prefix)) : old;
    assert.equal(digest(data), digest(expected), file);
  }
  const temp = await mkdtemp(path.join(os.tmpdir(), 'fiesta-compare-'));
  await writeFile(path.join(temp,'package.json'), '{"type":"module"}');
  for (const name of entries(zip).filter(n => n.startsWith(prefix) && n.endsWith('.js'))) {
    assert.equal(path.basename(name),name.slice(prefix.length));
    await writeFile(path.join(temp,path.basename(name)),await zip.file(name).async('nodebuffer'));
  }
  const {chooseProduct,comparisonRows} = await import(pathToFileURL(path.join(temp,'fiesta-compare.js')));
  const products = [
    {key:'a',title:'Test A',sku:'S',description:'Düz metin\nGüç: 200 W\nSes: 15 dB',specifications:'Ses: 20 dB\nA: <test>',priceCents:10012},
    {key:'b',title:'Test B',sku:'S',specifications:'GÜÇ: 900 W',priceCents:0},
    {key:'c',title:'Test C',sku:''}
  ];
  const model = {items:new Map(products.map(p => [p.key,p])),shop:{categories:[]},data:{stockFlags:{a:true,b:false}}};
  const state = {compare:new Map()};
  assert(chooseProduct(model,state,'a',true));
  assert(!chooseProduct(model,state,'a'));
  assert(chooseProduct(model,state,'b'));
  assert(!chooseProduct(model,state,'c'));
  state.replacing='a';
  assert(chooseProduct(model,state,'c'));
  assert.deepEqual([...state.compare.keys()],['c','b']);
  assert(!chooseProduct(model,state,'unknown',true));
  assert(chooseProduct(model,state,'b',true));
  assert.deepEqual([...state.compare.keys()],['b']);
  const rows = comparisonRows(model,products.slice(0,2));
  assert.match(rows,/200 W<\/td><td [^>]+>900 W/);
  assert.match(rows,/15 dB.*20 dB/);
  assert.match(rows,/Stokta<\/td><td [^>]+>Stokta yok/);
  assert.match(rows,/Düz metin/);
  assert.match(rows,/&lt;test&gt;/);
  assert.doesNotMatch(rows,/<test>|undefined|NaN/);
  assert.match(comparisonRows(model,products.slice(1)),/Stokta yok<\/td><td [^>]+>Belirtilmemiş/);
});
