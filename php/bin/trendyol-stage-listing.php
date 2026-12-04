<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{MarketplaceStockFailure,TrendyolStageListing};

try{
    $operation=$argv[1]??'';
    if(!in_array($operation,['create','update','status'],true))
        throw new InvalidArgumentException('Kullanım: create test.json | update test.json oluşturma-partisi | status create|update parti');
    $stage=new TrendyolStageListing([
        'seller'=>getenv('OMNIGO_TRENDYOL_STAGE_SELLER'),'key'=>getenv('OMNIGO_TRENDYOL_STAGE_KEY'),'secret'=>getenv('OMNIGO_TRENDYOL_STAGE_SECRET'),
    ]);
    $deadline=time()+25;
    if($operation==='status')$result=$stage->batch($argv[3]??'',$argv[2]??'',$deadline);
    else{
        $file=$argv[2]??'';
        if(!is_file($file)||filesize($file)>500000)throw new InvalidArgumentException('Stage ürün dosyasını kontrol edin.');
        $data=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
        if(!is_array($data['items']??null))throw new InvalidArgumentException('Stage ürün dosyası bir items dizisi içermelidir.');
        $receipt=$operation==='create'?$stage->create($data['items'],$deadline):$stage->update($data['items'],$argv[3]??'',$deadline);
        $result=['batchRequestId'=>$receipt];
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(MarketplaceStockFailure $failure){
    fwrite(STDERR,"Trendyol Stage isteği sonuçlanmadı. Önce mevcut işlem sonucunu kontrol edin.\n");exit(1);
}catch(Throwable $failure){
    fwrite(STDERR,$failure->getMessage().PHP_EOL);exit(1);
}
