<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require dirname(__DIR__).'/bootstrap.php';$root=dirname(__DIR__);$configuration=require $root.'/config.php';
$lock=fopen($root.'/storage/marketplace-stock-worker.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
try{
    $db=new Omnigo\Database($configuration['database']);$policy=new Omnigo\MarketplaceStockPolicy($db);$vault=new Omnigo\IntegrationVault($db,$root.'/storage/backup.key');
    $worker=new Omnigo\MarketplaceStockWorker($db,$policy,new Omnigo\HepsiburadaStockGateway(),
        static fn(int $company,string $provider)=>Omnigo\MarketplaceStockJob::configuration($db,$vault,$company,$provider),
        Omnigo\MarketplaceStockPilot::load());$deadline=time()+45;
    $prices=new Omnigo\MarketplacePriceWorker($db,Omnigo\MarketplaceStockPilot::load(),static fn(int $c,string $p)=>Omnigo\MarketplaceStockJob::configuration($db,$vault,$c,$p));
    $transfers=new Omnigo\MarketplaceListingTransferWorker($db,Omnigo\MarketplaceStockPilot::load());
    $commonStock=new Omnigo\InventoryCommonStockDispatch($db,$vault);
    // New listings use their own queue and cannot depend on the stock/price transfer tables.
    try{(new Omnigo\MarketplacePublicationQueue($db))->tick(min($deadline,time()+25));}
    catch(Throwable $error){error_log('Omnigo yeni ilan kuyruğu: '.get_class($error));}
    while(time()+5<$deadline){
        $stock=$worker->tick($deadline);
        $price=time()+7<$deadline&&$prices->tick($deadline);
        $transfer=false;
        if(time()+5<$deadline){
            try{$transfer=$transfers->tick();}
            catch(Throwable $error){error_log('Omnigo stok kartı aktarım kuyruğu: '.get_class($error));}
        }
        $shared=false;
        if(time()+6<$deadline){
            try{$shared=$commonStock->tick();}
            catch(Throwable $error){error_log('Omnigo ortak stok kuyruğu: '.get_class($error));}
        }
        if(!$transfer&&!$stock&&!$price&&!$shared&&time()+7<$deadline){
            try{if(Omnigo\FiestaChannels::tick($db,min($deadline,time()+15)))continue;}
            catch(Throwable $error){error_log('Fiesta channel unavailable: '.get_class($error));}
        }
        if(!$transfer&&!$stock&&!$price&&!$shared){
            $wait=$worker->pazaramaWait($deadline);
            if($wait===null){
                try{
                    $fiesta=(new Omnigo\UpcomingPayoutStore($db))->fiesta();
                    if($fiesta && time()+5<$deadline)
                        (new Omnigo\MarketplacePublicationQueue($db))->refreshPending($fiesta,min($deadline,time()+15));
                }catch(Throwable $error){error_log('Omnigo ilan onay takibi '.get_class($error));}
                break;
            }
            sleep($wait);
        }
    }
}catch(Throwable $error){error_log('Omnigo pazaryeri stok kuyruğu: '.get_class($error));}
finally{flock($lock,LOCK_UN);fclose($lock);}
