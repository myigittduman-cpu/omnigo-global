<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,AccountSettingsSchema,UserPreferences,SharedWorkspacePreferences,HttpError};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function denied(callable $action,int $status):void{try{$action();}catch(HttpError $e){check($e->getCode()===$status,'Beklenmeyen hata');return;}throw new RuntimeException('İşlem reddedilmedi');}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Örnek A'),(2,'Örnek B')");
$db->run("INSERT INTO users VALUES(1,'a@example.test','A','test-only','admin',NULL),(2,'b@example.test','B','test-only','client',1),(3,'c@example.test','C','test-only','client',2),(4,'aysun@example.test','Aysun Yurdakul','test-only','admin',NULL)");
$user=[...$db->one('SELECT * FROM users WHERE id=2'),'operatorName'=>'Örnek Kişi'];
$other=[...$db->one('SELECT * FROM users WHERE id=3'),'operatorName'=>'Örnek Kişi'];
$service=new UserPreferences($db);$initial=$service->read($user);
check($initial['preferences']['language']==='tr','Varsayılan Türkçe');
$en=$service->save($user,['preferences'=>[...$initial['preferences'],'language'=>'en'],'version'=>0]);
check($service->read($user)===$en,'İngilizce tercih yeniden okunur');
$legacy=$en['preferences'];unset($legacy['language']);$legacy['theme']='petrol';
$saved=$service->save($user,['preferences'=>$legacy,'version'=>1]);
check($saved['preferences']['language']==='en'&&$saved['preferences']['theme']==='classic-navy','Eski uygulama dil seçimini sıfırlamaz');
denied(fn()=>$service->save($user,['preferences'=>[...$saved['preferences'],'language'=>'fr'],'version'=>2]),400);
denied(fn()=>$service->save($user,['preferences'=>[...$saved['preferences'],'language'=>'de'],'version'=>1]),409);
$de=$service->save($user,['preferences'=>[...$saved['preferences'],'language'=>'de'],'version'=>2]);
check($de['preferences']['language']==='de','Almanca kaydedilir');
$white=$service->save($user,['preferences'=>[...$de['preferences'],'theme'=>'light'],'version'=>3]);
check($white['preferences']['theme']==='light'&&$service->read($user)==$white,'Beyaz tema hesapta kalıcıdır');
check($service->read($other)['preferences']['theme']==='classic-navy','Diğer müşterinin varsayılanı klasik lacivert');
$classic=$service->save($user,['preferences'=>[...$white['preferences'],'theme'=>'classic-navy'],'version'=>4]);
check($service->read($user)==$classic&&$classic['preferences']['theme']==='classic-navy','Klasik laciverte geri dönülebilir');
$current=$classic;
foreach(['burgundy','petrol-smoke','graphite-copper','omnigo-web'] as $theme){
    $current=$service->save($user,['preferences'=>[...$current['preferences'],'theme'=>$theme],'version'=>$current['version']]);
    $reloaded=$service->read($user);
    check($current['preferences']['theme']===$theme&&$reloaded['preferences']['theme']===$theme&&$reloaded['version']===$current['version'],'Tema hesapta kalıcıdır: '.$theme);
}
check($service->read($other)['version']===0,'Diğer müşteri değişmez');
check($service->read([...$user,'operatorName'=>'Başka Kişi'])['version']===0,'Aynı müşteri içindeki diğer işlemci değişmez');
check($service->read($db->one('SELECT * FROM users WHERE id=1'))['version']===0,'Yönetici tercihi değişmez');
check((int)$db->one('SELECT COUNT(*) n FROM companies')['n']===2,'Müşteri kayıtları değişmez');
$aysun=$db->one('SELECT * FROM users WHERE id=4');
check($service->read($aysun)['preferences']['theme']==='classic-navy','Aysun Yurdakul klasik temada kalır');
$parliamentPayload=json_encode([...$initial['preferences'],'theme'=>'parliament'],JSON_THROW_ON_ERROR);
$db->run('UPDATE user_preferences SET payload=? WHERE user_id=?',[$parliamentPayload,1]);
check($service->read($db->one('SELECT * FROM users WHERE id=1'))['preferences']['theme']==='classic-navy','Kayıtlı Parliament tercihi klasik laciverte döner');
$otherLight=$service->save($other,['preferences'=>[...$initial['preferences'],'theme'=>'light'],'version'=>0]);
$admin=$db->one('SELECT * FROM users WHERE id=1');
$adminTheme=$service->save($admin,['preferences'=>[...$initial['preferences'],'theme'=>'burgundy'],'version'=>0]);
check($service->read($other)===$otherLight&&$otherLight['preferences']['theme']==='light','Yönetici seçimi diğer hesabın açık temasını değiştirmez');
check($service->read($admin)===$adminTheme&&$adminTheme['preferences']['theme']==='burgundy','Yönetici teması kendi hesabında kalıcıdır');
foreach(['petrol','graphite'] as $legacyTheme){
    $legacyPayload=json_encode([...$initial['preferences'],'theme'=>$legacyTheme],JSON_THROW_ON_ERROR);
    $db->run('UPDATE user_preferences SET payload=? WHERE user_id=?',[$legacyPayload,$admin['id']]);
    check($service->read($admin)['preferences']['theme']==='classic-navy','Eski kayıt yeni varsayılana güvenle döner: '.$legacyTheme);
    check($db->one('SELECT payload FROM user_preferences WHERE user_id=?',[$admin['id']])['payload']===$legacyPayload,'Tercihi okumak eski kaydı değiştirmez');
}
$db->run("INSERT INTO users VALUES(5,'yigit.duman@omnigoglobal.com','Yiğit Duman','test-only','admin',NULL)");
$owner=$db->one('SELECT * FROM users WHERE id=5');
$shared=new SharedWorkspacePreferences($db);
$shared->account($owner,['version'=>0,'preferences'=>[...$initial['preferences'],'theme'=>'petrol-smoke','menuStyle'=>'gold','shipmentLayouts'=>[1=>'grouped',2=>'invoice']]]);
$before=$service->read($user);
foreach([$admin,$aysun,$user,$other] as $account){
    $result=$shared->account($account);
    check($result['canManageApplication']===($account['role']==='admin'),'Uygulama yönetimi yalnız Omnigo yöneticilerine açıktır.');
    check($result['preferences']['theme']==='petrol-smoke'&&$result['preferences']['menuStyle']==='gold','İki rol aynı görünümü alır.');
    check($result['preferences']['language']===$service->read($account)['preferences']['language'],'Kişisel dil korunur.');
}
check($shared->account($owner)['canManageApplication'],'Sahibin mevcut uygulama yönetimi yetkisi korunur.');
check($shared->sharedAppearance($user)['shipmentLayouts']===[1=>'grouped'],'Müşteri sadece kendi mağazasının düzenini alır.');
check($shared->sharedAppearance($other)['shipmentLayouts']===[2=>'invoice'],'Başka mağazanın düzeni karışmaz.');
check($service->read($user)===$before,'Ortak tasarımı okumak kayıtlı tercihleri değiştirmez.');
$shared->account($user,['version'=>$before['version'],'preferences'=>[...$before['preferences'],'language'=>'en','theme'=>'light','menuStyle'=>'inter','shipmentLayouts'=>[1=>'invoice']]]);
$after=$service->read($user)['preferences'];
check($after===[...$before['preferences'],'language'=>'en'],'Eski istemci yalnız kişisel dilini kaydeder.');
check($shared->sharedAppearance($user)['theme']==='petrol-smoke','Müşteri ortak temayı değiştiremez.');
$db->run("INSERT INTO users VALUES(6,'mertkal.tekkaya@omnigoglobal.com','Mertkal Tekkaya','test-only','admin',NULL)");
$manager=$db->one('SELECT * FROM users WHERE id=6');
$managerSettings=$shared->account($manager);
check($managerSettings['canManageApplication'],'Mertkal uygulama yönetimine erişir.');
check($shared->account($admin)['canManageApplication'],'Omnigo yöneticileri aynı uygulama yönetimi yetkisini alır.');
$changed=$shared->account($manager,['version'=>$managerSettings['version'],
    'preferences'=>[...$managerSettings['preferences'],'theme'=>'light','language'=>'de']]);
check($shared->account($owner)['preferences']['theme']==='light','Mertkal ortak temayı düzenleyebilir.');
check($shared->account($owner)['preferences']['language']==='tr'&&$changed['preferences']['language']==='de','Kişisel dil hesaplar arasında karışmaz.');
$ownerSettings=$shared->account($owner);
$shared->account($owner,['version'=>$ownerSettings['version'],'preferences'=>[...$ownerSettings['preferences'],'theme'=>'burgundy']]);
denied(fn()=>$shared->account($manager,['version'=>$changed['version'],'preferences'=>$changed['preferences']]),409);
check($shared->account($manager)['preferences']['theme']==='burgundy','Eski yönetici oturumu yeni ortak ayarın üzerine yazamaz.');
$previous=$shared->account($owner);
$web=$shared->account($owner,['version'=>$previous['version'],'preferences'=>[...$previous['preferences'],'theme'=>'omnigo-web']]);
foreach([$manager,$admin,$user,$other] as $account){
    check($shared->sharedAppearance($account)['theme']==='omnigo-web','Omnigo Web iki rolde ve tüm mağazalarda ortak olmalıdır.');
}
check($shared->sharedAppearance($user)['shipmentLayouts']===[1=>'grouped'],'Tema değişikliği mağaza kapsamını korur.');
$current=$service->read($user);
$personal=$service->save($user,['version'=>$current['version'],'preferences'=>[...$current['preferences'],'theme'=>'omnigo-web-light']]);
check($shared->account($user)['preferences']['theme']==='omnigo-web-light','Açık palet kişisel olmalıdır.');
check($shared->sharedAppearance($user)['theme']==='omnigo-web-light','Otomatik görünüm yenilemesi kişisel paleti korur.');
check($shared->sharedAppearance($other)['theme']==='omnigo-web'&&$shared->sharedAppearance($manager)['theme']==='omnigo-web','Başka kullanıcıların ortak paleti korunur.');
$shared->account($user,['version'=>$personal['version'],'preferences'=>[...$personal['preferences'],'theme'=>'light','language'=>'tr']]);
check($shared->sharedAppearance($user)['theme']==='omnigo-web-light','Kişisel dil güncellemesi atanan rengi değiştirmez.');
$shared->account($owner,['version'=>$web['version'],'preferences'=>$previous['preferences']]);
check($shared->sharedAppearance($user)['theme']==='burgundy','Önceki ortak temaya geri dönülebilir.');
echo "Dil, kişisel tercih izolasyonu ve ortak görünümün yönetici/müşteri kapsamı geçti.\n";
