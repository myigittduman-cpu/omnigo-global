<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsitePagesAssets
{
    private const DIGEST='4496d9d48129ae45e6c5d3593ad6627bdde3ec0b09b19a4ac19c6ba88e3fe287';
    private const TYPES=['js'=>'text/javascript; charset=utf-8','css'=>'text/css; charset=utf-8','png'=>'image/png'];

    /** A fixed template manifest avoids needing Node or a hashing extension on the portal host. */
    public static function read(string $storage,string $path):array
    {
        $file=$storage.'/website-pages-assets.json';
        if(!is_file($file)||is_link($file)||($data=file_get_contents($file))===false||!hash_equals(self::DIGEST,hash('sha256',$data)))
            throw new \RuntimeException('Asset manifest unavailable');
        $map=json_decode($data,true,8,JSON_THROW_ON_ERROR);
        $zip=new \ZipArchive();
        if($zip->open($path,\ZipArchive::RDONLY)!==true)throw new \RuntimeException('Package unavailable');
        try{
            $manifest=$assets=[];
            foreach($map as $name=>[$digest,$key]){
                $bytes=$zip->getFromName($name);
                if($bytes===false||!hash_equals($digest,hash('sha256',$bytes)))throw new \RuntimeException('Unexpected asset');
                $manifest['/'.$name]=$key;
                $assets[$key]=['key'=>$key,'value'=>base64_encode($bytes),'metadata'=>['contentType'=>self::TYPES[pathinfo($name,PATHINFO_EXTENSION)]],'base64'=>true];
            }
            $worker=$zip->getFromName('_worker.js');
            $routes=$zip->getFromName('_routes.json');
            $index=$zip->getFromName('index.html');
            $nav=$zip->locateName('panel-navigation.js',\ZipArchive::FL_NODIR);
            if(!$worker||!$routes||!$index||$nav===false||!($script=$zip->getFromIndex($nav))||count($map)+4!==$zip->numFiles)
                throw new \RuntimeException('Unexpected deployment layout');
            // Keep the two per-site files in the module, behind the same host and login checks as other assets.
            $dynamic=['/'=>[$index,'text/html'],'/'.$zip->getNameIndex($nav)=>[$script,'text/javascript']];
            $worker=str_replace('export default {','const omnigoEdge={',$worker,$hits);
            if($hits!==1)throw new \RuntimeException('Unexpected module entry');
            $worker.="\nconst siteFiles=".json_encode($dynamic,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).";\n";
            $worker.=<<<'JS'
// The Pages alias can only point to this package's HTTPS login. Never proxy a session.
async function pagesLogin(){
 const origin='https://'+loginSite.host;
 try{
  const proof=await fetch(origin+'/.well-known/omnigo-site',{
   method:'GET',redirect:'error',credentials:'omit',headers:{'Cache-Control':'no-cache'},signal:AbortSignal.timeout(5000)
  });
  if(proof.status===200&&proof.headers.get('content-type')?.startsWith('text/plain')&&
     Number(proof.headers.get('content-length')||0)<=128&&await proof.text()===shopConfig.proof)
   return new Response(null,{status:303,headers:{...privateHeaders,Location:origin+'/admin/login'}});
 }catch{}
 return new Response('Mağaza bağlantısı henüz doğrulanamadı. Lütfen daha sonra tekrar deneyin.',{
  status:503,headers:{...privateHeaders,'Retry-After':'60','Content-Type':'text/plain; charset=utf-8'}
 });
}
export default {
 fetch(request,env,ctx){
  const u=new URL(request.url);
  if(u.protocol==='https:'&&u.host===loginSite.pagesHost&&u.host!==loginSite.host&&
     (request.method==='GET'||request.method==='HEAD')&&['/admin','/admin/','/admin/login','/admin/login/'].includes(u.pathname))
   return pagesLogin();
  const ASSETS={async fetch(input){
   const path=new URL(input.url).pathname;
   const asset=siteFiles[path==='/index.html'?'/':path];
   if(!asset)return env.ASSETS.fetch(input);
   return new Response(input.method==='HEAD'?null:asset[0],{headers:{'Content-Type':asset[1]+'; charset=utf-8','Cache-Control':'no-cache','X-Content-Type-Options':'nosniff'}});
  }};
  return omnigoEdge.fetch(request,{ASSETS},ctx);
 }
};
JS;
            return compact('manifest','assets','worker','routes');
        }finally{$zip->close();}
    }
}
