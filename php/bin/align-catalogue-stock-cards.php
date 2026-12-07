<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,InventoryCatalogueAlignment,InventoryCatalogPage,InventoryRead};

$flags=getopt('',['company:','apply','expect:']);
$root=dirname(__DIR__);
$company=filter_var($flags['company']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$company)throw new InvalidArgumentException('Mağaza numarasını --company ile belirtin.');
$config=require (getenv('OMNIGO_CONFIG')?:$root.'/config.php');
$db=new Database($config['database']);
$batch=gmdate('Ymd-His').'-'.bin2hex(random_bytes(8));
$backup=null;
if(array_key_exists('apply',$flags)){
    $expected=$flags['expect']??'';
    if(!is_string($expected)||!preg_match('/^[a-f0-9]{64}$/D',$expected))throw new InvalidArgumentException('Önizleme plan kimliğini --expect ile belirtin.');
    $backup=static function(array $snapshot)use($root,$batch,$company,$expected):void{
        if(!hash_equals($expected,$snapshot['planHash']))throw new DomainException('Katalog eşleştirme planı değişti. Önizlemeyi yenileyin.');
        $path=$root.'/storage/catalogue-alignment-'.$company.'-'.$batch.'.enc';
        $sealed=(new DeliveryCipher($root.'/storage/backup.key'))->seal($company,'catalogue-alignment:'.$batch,$snapshot);
        if(file_put_contents($path,$sealed,LOCK_EX)!==strlen($sealed)||!hash_equals($sealed,(string)file_get_contents($path)))
            throw new RuntimeException('Stok kartı yedeği doğrulanamadı.');
    };
}
$result=(new InventoryCatalogueAlignment($db))->run((int)$company,$backup);
$read=new InventoryRead($db);
$providers=[];
foreach($db->all('SELECT provider FROM inventory_catalog_jobs WHERE company_id=? ORDER BY provider',[$company]) as $row){
    $provider=$row['provider'];
    if($provider==='pttavm'||!isset(InventoryCatalogPage::LABELS[$provider]))continue;
    $page=$read->productPage((int)$company,filter:'all',provider:$provider);
    $providers[InventoryCatalogPage::LABELS[$provider]]=['cards'=>$page['total'],'listings'=>$page['providerListings']];
}
echo json_encode(['mode'=>$backup?'uygulama':'önizleme','backupBatch'=>$backup&&$result['mergedCards']?$batch:null,
    'providers'=>$providers,...$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
