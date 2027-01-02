'use strict';
const fs = require('node:fs/promises');
const path = require('node:path');
function replaceOnce(value,oldText,newText) {
  if(value.split(oldText).length!==2) throw Error('Portal kaynak sürümü değişti.');
  return value.replace(oldText,()=>newText);
}
const commerce=require('./commerce.cjs');
function portal(text) {
  const activate="                $raw=$cipher->seal($company,$purpose,$state);";
  const validate="            if(in_array($tool,['cardOffer','openCampaign','iyzCampaign'],true)&&$values[5]<$values[4])Http::fail(400,'Bitiş tarihi başlangıçtan önce olamaz.');";
  text=replaceOnce(text,validate,validate+String.raw`
            if ($tool==='cardOffer'&&!empty($body['enabled'])&&(!FiestaWebOrders::matches($company,$key)||
                strtolower($values[0])!=='paytr'||(float)$values[3]<=0||(float)$values[2]>=100)) {
                Http::fail(422,'Etkin kampanya için PayTR, %100 altı indirim ve pozitif indirim üst sınırı gerekir.');
            }
            if (($body['validateOnly']??false)===true) {
                $message='Alanlar geçerli. Sağlayıcı bağlantısı kurulmadı. Dışarıya veri gönderilmedi.';
                if(FiestaWebOrders::matches($company,$key)) {
                    if(in_array($tool,['mailAccount','mailingDraft'],true)){
                        require_once __DIR__.'/MailTransport.php';
                        $mail=PortalConfiguration::load(dirname(__DIR__).'/config.php')['mail']??[];
                        $ready=($mail['enabled']??false)===true&&filter_var($mail['from']??'',FILTER_VALIDATE_EMAIL)&&(new MailTransport($mail))->ready();
                        $message=$ready?'Omnigo işlem postası ayarlı. Girilen SMTP hesabına bağlanılmadı ve gönderim yapılmadı.':'İşlem postası bağlantısı hazır değil.';
                    }elseif(in_array($tool,['cardLink','cardOffer'],true)){
                        $status=$this->paytrSetup($company,$key,'GET');
                        $message=$status['verified']?($status['live']?'PayTR doğrulanmış, canlı bağlantı açık.':'PayTR doğrulanmış. Canlı bağlantı kapalı.'):'PayTR doğrulaması bekleniyor.';
                    }elseif(in_array($tool,['studioDraft','aiRules'],true)){
                        $message='Katalog ve içerik alanları doğrulandı. Üretimi stüdyo bölümünden başlatabilirsiniz.';
                    }
                }
                return ['validation'=>$message];
            }`);
  text=replaceOnce(text,activate,`                if($tool==='cardOffer')$state[$tool]=$record=$record+['enabled'=>($body['enabled']??false)===true];
`+activate);
  text=replaceOnce(text,"                $result=$this->serviceDraft(","                if($method==='PATCH'&&($_GET['desk']==='servicecardOffer')&&($user['websiteLevel']??'manager')!=='manager')Http::fail(403,'Yönetici yetkisi gerekli.');\n                $result=$this->serviceDraft(");
  text=replaceOnce(text,"if($method==='PATCH')$projects->audit($company,$user,'Web hizmet taslağı",
    "if($method==='PATCH'&&!isset($result['validation']))$projects->audit($company,$user,'Web hizmet taslağı");
  text=replaceOnce(text, "string $tool,string $method,array $project):array","string $tool,string $method,array $project,bool $canClear=false):array");
  text=replaceOnce(text, "substr($_GET['desk'],7),$method,$projectRow);","substr($_GET['desk'],7),$method,$projectRow,$user['role']==='admin'||($panel&&($user['websiteLevel']??'manager')==='manager'));");
  text=replaceOnce(text, "        if($write){\n            $body=Http::body(24000);", `        $body=$write?Http::body(24000):[];
        $clear=($body['clearDraft']??false)===true;
        if($clear&&!$canClear)Http::fail(403,'Yönetici yetkisi gerekli.');
        if($clear&&(!is_int($body['revision']??null)||array_diff_key($body,['revision'=>true,'clearDraft'=>true])))Http::fail(400,'Geçersiz taslak isteği.');
        if($write&&!$clear){`);
  text=replaceOnce(text,"                $state[$tool]=$record=['revision'=>$record['revision']+1,'values'=>$values,'updated'=>gmdate('c')];",`                if($clear&&($record['enabled']??false))Http::fail(409,'Önce etkin kampanyayı kapatın.');
                $state[$tool]=$record=['revision'=>$record['revision']+1,'values'=>$clear?[]:$values,'updated'=>$clear?null:gmdate('c')];`);
  text=replaceOnce(text,"'Web hizmet taslağı kaydedildi · '.$result['spec'][0]", "($result['draft']['updated']===null?'Web hizmet taslağı temizlendi · ':'Web hizmet taslağı kaydedildi · ').$result['spec'][0]");
  const publicRead="if(!is_string($key))Http::fail(404,'Site bulunamadı.');$data=(new WebsiteProjects($this->db))->publicData($key);";
  text=replaceOnce(text,publicRead,`if(!is_string($key))Http::fail(404,'Site bulunamadı.');
        if($path==='/api/website-public'&&$key===FiestaWebOrders::PROJECT&&($_GET['presentation']??null)==='1'){
            $row=$this->db->one('SELECT published_payload FROM website_projects WHERE project_key=? AND company_id=?',[$key,4]);
            if(empty($row['published_payload']))Http::fail(404,'Mağaza bulunamadı.');
            $modules=json_decode($row['published_payload'],true,32,JSON_THROW_ON_ERROR)['modules']??[];
            Http::json(['robots'=>$modules['robots'][0]['body']??'','llms'=>$modules['llms'][0]['body']??'','redirects'=>$modules['redirects']??[]]);
        }
        $data=(new WebsiteProjects($this->db))->publicData($key);`);
  const flags="        $data['stockFlags']=$flags;";
  text=replaceOnce(text,flags,flags+String.raw`
        if (!isset($data['site']['shop'])) return $data;
        try {
            require_once __DIR__.'/WebsiteShoppers.php';
            $store=WebsiteShoppers::open(4,$key);
            $photoRows=$store->options('mediaRules')['rows'];
            $epoch=$store->options('mediaEpoch')['version'];
            if ($epoch>0) $data['mediaEpoch']=$epoch;
            $data['storeTheme']=$store->options('storeTheme')['rows'][0]['scheme']??'classic';
            $data['storeWords']=$store->options('words')['rows'];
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
  return replaceOnce(text,desk,String.raw`            if(in_array($_GET['desk'],['shoppers','shopMetrics','localPrices','customs','geo','words','mediaRules','mediaEpoch','storeTheme','memberLog'],true)){
                require_once __DIR__.'/WebsiteShoppers.php';
                $accounts=WebsiteShoppers::open($company,$key);
                if($_GET['desk']==='memberLog'&&$method==='GET'){
                    $records=$this->db->all("SELECT created,action FROM audit WHERE company_id=? AND after_value=?
                        AND (action LIKE 'Site üyeliği · %' OR action LIKE 'Bölge ve dil ayarları · %' OR action IN ('Ürün fotoğrafları güncellendi','Mağaza teması güncellendi','Görseller yenilendi'))
                        ORDER BY created DESC LIMIT 50",[$company,json_encode(['site'=>$key])]);
                    Http::json(['items'=>$records]);
                }
                if(in_array($_GET['desk'],['localPrices','customs','geo','words','mediaRules','mediaEpoch','storeTheme'],true)&&in_array($method,['GET','PATCH'],true)){
                    if($method==='PATCH'&&($user['websiteLevel']??'manager')!=='manager')Http::fail(403,'Yönetici yetkisi gerekli.');
                    $published=$_GET['desk']==='localPrices'&&$method==='PATCH'?json_decode($projectRow['published_payload']??'{}',true,32,JSON_THROW_ON_ERROR):null;
                    $result=$accounts->options($_GET['desk'],$method==='GET'?null:Http::body(40000,true),$published);
                    if($method==='PATCH')$projects->audit($company,$user,$_GET['desk']==='mediaRules'?'Ürün fotoğrafları güncellendi':match($_GET['desk']){
                        'storeTheme'=>'Mağaza teması güncellendi','mediaEpoch'=>'Görseller yenilendi',
                        default=>'Bölge ve dil ayarları · '.$_GET['desk']
                    },$key);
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
  const originalCheckout=await fs.readFile(path.join(path.dirname(input),'fiesta-checkout.js'),'utf8');
  const provinces=(await fs.readFile(path.join(__dirname,'WebsiteShoppers.php'),'utf8')).match(/const PROVINCES='([^']+)'/)[1].split(',');
  const labels=(await fs.readFile(path.join(__dirname,'terms.js'),'utf8')).replaceAll('export ','');
  const portalCheckout=commerce.checkout(originalCheckout,replaceOnce,provinces);
  await fs.writeFile(path.join(output,'fiesta-checkout.js'),replaceOnce(portalCheckout,'  if(!form)return;',`  if(!form)return;
  if(!preview&&store.data.storeWords?.length&&!watchingTerms){
   watchingTerms=true;
   applyTerms(store.data.storeWords);
  }`)+ '\nlet watchingTerms=false;\n'+labels);
  for(const [file,patch] of [['WebsiteOrders.php',commerce.orders],['WebsiteDesk.php',commerce.reports]]){
    const original=await fs.readFile(path.join(path.dirname(input),file),'utf8');
    await fs.writeFile(path.join(output,file),patch(original,replaceOnce));
  }
  await fs.writeFile(path.join(output,'WebsiteRoutes.php'),portal(contents));
  await fs.copyFile(path.join(__dirname,'WebsiteShoppers.php'),path.join(output,'WebsiteShoppers.php'));
}
if(require.main===module)build(...process.argv.slice(2)).catch(err=>{console.error(err.message);process.exitCode=1;});
module.exports={portal};
