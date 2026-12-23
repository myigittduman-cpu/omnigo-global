<?php
declare(strict_types=1);

use Omnigo\{CompetitorOfferCache,Database,InboxIntentSummary,MarketplaceOfferAudit,TransferSnapshot};

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
umask(0077);
ini_set('display_errors','0');
$root=dirname(__DIR__);
$dir=$root.'/storage/marketplace-audit';
$exit=0;
try {
    if (is_link($dir) || (!is_dir($dir) && !mkdir($dir,0700) && !is_dir($dir))) throw new RuntimeException();
    $lock=fopen($dir.'/worker.lock','c');
    if (!$lock) throw new RuntimeException();
    if (!flock($lock,LOCK_EX|LOCK_NB,$busy)) exit($busy?0:1);
    $now=time();
    if (is_file($dir.'/latest.json') && filemtime($dir.'/latest.json')>$now-280) exit;
    require $root.'/bootstrap.php';
    $config=require (getenv('OMNIGO_CONFIG') ?: $root.'/config.php');
    $db=new Database($config['database']);
    if ($db->mysql()) $db->run('START TRANSACTION READ ONLY');
    else $db->run('PRAGMA query_only=ON');
    try {
        $snapshot=TransferSnapshot::collect($db);
        $snapshot['autoPricingAllowed']=false;
        try {
            $snapshot['questionIntents']=InboxIntentSummary::collect($db);
        } catch (Throwable) {
            $snapshot['questionIntents']=null;
            $snapshot['complete']=false;
        }
        $audit=new MarketplaceOfferAudit($db,new CompetitorOfferCache($db),$root.'/storage/marketplace-feeds');
        foreach ($snapshot['stores'] as $id=>$store) {
            foreach (array_intersect(CompetitorOfferCache::FEED_CHANNELS,array_keys($store['channels'])) as $provider) {
                try {
                    if (time()>$now+90) throw new RuntimeException();
                    $result=$audit->scan((int)$id,$provider);
                    if ($result['truncated'] || $result['source']==='invalid_feed') $snapshot['complete']=false;
                } catch (Throwable) {
                    $snapshot['complete']=false;
                    $result=['source'=>'error'];
                }
                $snapshot['stores'][$id]['marketplaceAudit'][$provider]=$result;
            }
        }
    } finally {
        if ($db->mysql()) $db->run('ROLLBACK');
    }
    $json=json_encode($snapshot,JSON_THROW_ON_ERROR);
    if (strlen($json)>2097152) throw new RuntimeException();
    foreach (['slot-'.(intdiv($now,300)%2016),'latest'] as $name) {
        $temp=$dir.'/'.$name.'.tmp';
        if (file_put_contents($temp,$json,LOCK_EX)!==strlen($json) || !rename($temp,$dir.'/'.$name.'.json')) throw new RuntimeException();
    }
    if (!$snapshot['complete']) $exit=1;
} catch (Throwable) {
    $exit=1;
} finally {
    if (isset($temp) && is_file($temp)) unlink($temp);
    if (isset($lock) && is_resource($lock)) fclose($lock);
}
exit($exit);
