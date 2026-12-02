import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs/promises';
test('Çerçeve izni yalnız özgün önizleme yolunda kalır; sorgu, önek ve sahte yönlendirme ile genişlemez',async()=>{
 const rules=(await fs.readFile(new URL('../php/public/.htaccess',import.meta.url),'utf8')).split(/\r?\n/).filter(line=>line.startsWith('Header always set Content-Security-Policy'));
 assert.equal(rules.length,4);assert.match(rules[0],/frame-ancestors 'none'/);assert.match(rules[1],/frame-ancestors 'self'/);
 const expression=new RegExp(rules[1].match(/m#(.+)#"$/)[1]);
 for(const line of ['GET /api/storefront/frame?company=2 HTTP/1.1','GET /api/storefront/frame HTTP/2','HEAD /api/storefront/frame?company=2 HTTP/1.1'])assert.equal(expression.test(line),true,line);
 for(const line of ['GET / HTTP/1.1','GET /api/status?next=/api/storefront/frame HTTP/1.1','GET /api/storefront/frame-extra HTTP/1.1','GET /api/storefront/frame/extra HTTP/1.1','GET /api/storefront/media?company=2 HTTP/1.1'])assert.equal(expression.test(line),false,line);
 assert.match(rules[2],/frame-ancestors 'self'/);
 const website=new RegExp(rules[2].match(/m#(.+)#"$/)[1]);
 for(const line of ['GET /website-frame.html HTTP/1.1','GET /website-frame.html?x=1 HTTP/2'])assert.equal(website.test(line),true,line);
 for(const line of ['GET /website.html HTTP/1.1','GET /website-builder.html HTTP/1.1','GET /?next=/website-frame.html HTTP/1.1','GET /website-frame.html-extra HTTP/1.1','GET /website-frame.html/more HTTP/1.1'])assert.equal(website.test(line),false,line);
 assert.match(rules[3],/style-src-attr 'unsafe-inline'/);assert.match(rules[3],/script-src 'self'/);assert.match(rules[3],/frame-ancestors 'none'/);
 const textStyles=new RegExp(rules[3].match(/m#(.+)#"$/)[1]);
 for(const line of ['GET /website.html HTTP/1.1','GET /website-builder.html?site=abc HTTP/1.1'])assert.equal(textStyles.test(line),true,line);
 for(const line of ['GET / HTTP/1.1','GET /?next=/website.html HTTP/1.1','GET /website-builder.html/extra HTTP/1.1','GET /api/websites HTTP/1.1'])assert.equal(textStyles.test(line),false,line);
});
