'use strict';
const fs = require('node:fs/promises');
const path = require('node:path');
function replaceOnce(value,oldText,newText) {
  if(value.split(oldText).length!==2) throw Error('Portal kaynak sürümü değişti.');
  return value.replace(oldText,()=>newText);
}
function portal(text) {
  const flags="        $data['stockFlags']=$flags;";
  text=replaceOnce(text,flags,flags+String.raw`
        if (!isset($data['site']['shop'])) return $data;
        try {
            require_once __DIR__.'/WebsiteShoppers.php';
            $photoRows=WebsiteShoppers::open(4,$key)->options('mediaRules')['rows'];
            if ($photoRows) $data['mediaRules']=array_column($photoRows,'value','photoKey');
        } catch (\Throwable) {
            error_log('Store photo preferences unavailable');
        }`);
  const visitor="            $window=in_array($input['kind']??null,WebsiteAudience::FORMS,true)?900:10;";
  const desk="            if($_GET['desk']==='paytrSetup'){";
  text=replaceOnce(text,visitor,String.raw`            if(($input['channel']??null)==='shop-account'){
                require_once __DIR__.'/WebsiteShoppers.php';
                $accounts=WebsiteShoppers::open((int)$row['company_id'],$key);
                if(($input['action']??null)==='options')Http::json(['geo'=>$accounts->options('geo')['rows'],'words'=>$accounts->options('words')['rows']]);
                $session=(string)($_SERVER['HTTP_X_SHOP_SESSION']??'');
                $origin=(string)($_SERVER['REMOTE_ADDR']??'unknown');
                Http::json($accounts->visitor($input,$session,$origin,[WebsiteShoppers::class,'sendCode']));
            }
`+visitor);
  return replaceOnce(text,desk,String.raw`            if(in_array($_GET['desk'],['shoppers','shopMetrics','localPrices','customs','geo','words','mediaRules','memberLog'],true)){
                require_once __DIR__.'/WebsiteShoppers.php';
                $accounts=WebsiteShoppers::open($company,$key);
                if($_GET['desk']==='memberLog'&&$method==='GET'){
                    $records=$this->db->all("SELECT created,action FROM audit WHERE company_id=? AND after_value=?
                        AND (action LIKE 'Site üyeliği · %' OR action LIKE 'Bölge ve dil ayarları · %' OR action='Ürün fotoğrafları güncellendi')
                        ORDER BY created DESC LIMIT 50",[$company,json_encode(['site'=>$key])]);
                    Http::json(['items'=>$records]);
                }
                if(in_array($_GET['desk'],['localPrices','customs','geo','words','mediaRules'],true)&&in_array($method,['GET','PATCH'],true)){
                    $result=$accounts->options($_GET['desk'],$method==='GET'?null:Http::body(40000,true));
                    if($method==='PATCH')$projects->audit($company,$user,$_GET['desk']==='mediaRules'?'Ürün fotoğrafları güncellendi':'Bölge ve dil ayarları · '.$_GET['desk'],$key);
                    Http::json($result);
                }
                if($_GET['desk']==='shopMetrics'&&$method==='GET')Http::json($accounts->metrics($this->db));
                if($_GET['desk']==='shoppers'){
                    if(($user['websiteLevel']??'manager')!=='manager')Http::fail(403,'Mağaza yöneticisi yetkisi gerekli.');
                    if($method==='GET'&&($_GET['buyers']??null)==='1')Http::json($accounts->buyers($this->db));
                    if($method==='GET')Http::json($accounts->customers(max(0,(int)($_GET['offset']??0))));
                    if($method==='PATCH'){
                        $body=Http::body(4096);
                        $result=$accounts->manage($body);
                        $projects->audit($company,$user,'Site üyeliği · '.$body['action'].' · #'.$result['id'],$key);
                        Http::json($result);
                    }
                }
                Http::fail(405,'İşlem desteklenmiyor.');
            }
`+desk);
}
async function build(input,output){
  const contents=await fs.readFile(input,'utf8');
  await fs.mkdir(output,{recursive:true});
  await fs.writeFile(path.join(output,'WebsiteRoutes.php'),portal(contents));
  await fs.copyFile(path.join(__dirname,'WebsiteShoppers.php'),path.join(output,'WebsiteShoppers.php'));
}
if(require.main===module)build(...process.argv.slice(2)).catch(err=>{console.error(err.message);process.exitCode=1;});
module.exports={portal};
