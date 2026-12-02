import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs/promises';
test('Çerçeve izni yalnız özgün önizleme yolunda kalır; sorgu, önek ve sahte yönlendirme ile genişlemez',async()=>{
 const rules=(await fs.readFile(new URL('../php/public/.htaccess',import.meta.url),'utf8')).split(/\r?\n/).filter(line=>line.startsWith('Header always set Content-Security-Policy'));
 assert.equal(rules.length,2);assert.match(rules[0],/frame-ancestors 'none'/);assert.match(rules[1],/frame-ancestors 'self'/);
 const expression=new RegExp(rules[1].match(/m#(.+)#"$/)[1]);
 for(const line of ['GET /api/storefront/frame?company=2 HTTP/1.1','GET /api/storefront/frame HTTP/2','HEAD /api/storefront/frame?company=2 HTTP/1.1'])assert.equal(expression.test(line),true,line);
 for(const line of ['GET / HTTP/1.1','GET /api/status?next=/api/storefront/frame HTTP/1.1','GET /api/storefront/frame-extra HTTP/1.1','GET /api/storefront/frame/extra HTTP/1.1','GET /api/storefront/media?company=2 HTTP/1.1'])assert.equal(expression.test(line),false,line);
});
