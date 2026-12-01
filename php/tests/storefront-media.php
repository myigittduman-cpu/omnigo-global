<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,StorefrontSchema,StorefrontMedia,StorefrontSite,StorefrontDesign,HttpError};
function check(bool $value,string $label):void{if(!$value)throw new RuntimeException($label);}
function reject(callable $run,int $status):void{try{$run();}catch(HttpError $e){check($e->getCode()===$status,$e->getMessage());return;}throw new RuntimeException('İşlem reddedilmeliydi.');}
function png(int $color,int $width=4):string{$image=imagecreatetruecolor($width,4);imagefill($image,0,0,$color);ob_start();imagepng($image);$bytes=ob_get_clean();imagedestroy($image);return $bytes;}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));StorefrontSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE')");$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL)");
$actor=['id'=>1,'role'=>'admin'];$media=new StorefrontMedia($db);$bytes=png(0xff0000);$input=['bytes'=>base64_encode($bytes.'<?php echo "unsafe";')];
$first=$media->upload($actor,2,$input);$same=$media->upload($actor,2,$input);
check($first===$same,'Aynı dosya yinelenmez');check(count($db->all('SELECT * FROM storefront_media'))===1,'Tek dosya kaydı');
$file=json_decode($db->one('SELECT payload FROM storefront_media')['payload'],true);$safe=base64_decode($file['bytes'],true);
check(getimagesizefromstring($safe)['mime']==='image/webp'&&!str_contains($safe,'<?php'),'Sunucuda yeniden kodlanır');
$site=StorefrontDesign::defaults('Terzioğlu Shop');$site['images']=['banner'=>$first['key'],'logo'=>$first['key'],'gallery'=>[$first['key']]];
$service=new StorefrontSite($db);$saved=$service->save($actor,2,['version'=>0,'site'=>$site]);check($saved['media'][$first['key']]===$first['url'],'Özel görsel adresi');
check($service->read($actor,2)['site']['images']===$site['images'],'Yeniden açılışta görseller korunur');
foreach([1,4] as $company)reject(fn()=>$media->upload($actor,$company,$input),404);
reject(fn()=>$media->upload(['id'=>2,'role'=>'client','company_id'=>2],2,$input),403);
reject(fn()=>$media->upload($actor,2,['bytes'=>'not base64']),400);
reject(fn()=>StorefrontMedia::prepare('<svg xmlns="http://www.w3.org/2000/svg"/>'),415);
reject(fn()=>StorefrontMedia::prepare(str_repeat('a',5242881)),413);
reject(fn()=>StorefrontMedia::prepare(png(0,5000)),415);
$foreign=str_repeat('f',64);$db->run('INSERT INTO storefront_media VALUES(?,?,?,?)',[1,$foreign,json_encode($file),gmdate('c')]);
$bad=$site;$bad['images']['banner']=$foreign;reject(fn()=>$service->save($actor,2,['version'=>1,'site'=>$bad]),400);
$bad=$site;$bad['images']['banner']='https://other.test/image.svg';reject(fn()=>StorefrontDesign::validate($bad),400);
$bad=$site;$bad['images']['gallery']=array_fill(0,7,$first['key']);reject(fn()=>StorefrontDesign::validate($bad),400);
$db->run('INSERT INTO storefront_media VALUES(?,?,?,?)',[2,str_repeat('b',64),str_repeat('a',8388608),gmdate('c')]);
reject(fn()=>$media->upload($actor,2,['bytes'=>base64_encode(png(0x0000ff))]),413);
check(count($db->all('SELECT * FROM storefront_media WHERE company_id=2'))===2,'Kota hatasında kısmi dosya bırakılmaz');
echo "Site görselleri: yeniden kodlama, kalıcılık, tekrar koruması, mağaza/rol yalıtımı, boyut, biçim ve kota sınırları geçti.\n";
