<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only verification of revision-bound direct marketplace checkpoints. */
final class DirectSetupEvidence
{
    public static function inspect(Database $db,int $company,array $plan,array $jobs,array &$waiting,bool &$issue,?string $keyPath):void
    {
        $store=new DirectMarketplaceStore($db,$keyPath);
        try{
            $markets=(new DirectMarketplaceConnections($db,$store))->listing($company);
            $active=array_filter($markets,static fn(array $market):bool=>$market['selected']&&!$market['hidden']);
        }catch(\Throwable $error){
            error_log('Omnigo direct setup observation: '.get_class($error));
            $waiting[]='Bağlantı bilgileri doğrulanamadı.';
            $issue=true;
            return;
        }
        $selected=array_column($active,'version','provider');
        if(array_keys($selected)!==array_keys($plan['direct'])){
            $waiting[]='Seçili pazaryerleri değişti. Son kontrolden aktarımı yeniden başlatın.';
            $issue=true;
            return;
        }
        foreach($plan['direct']??[] as $provider=>$expected){
            $label=DirectMarketplaceTransfers::LABELS[$provider];
            if(!$expected['version']||$selected[$provider]!==$expected['version']){
                $waiting[]=$label.' · Bağlantı bilgilerini kontrol edin.';
                $issue=true;
                continue;
            }
            foreach(DirectMarketplaceTransfers::allJobs($provider) as $type=>$name){
                $scope=DirectMarketplaceTransfers::scope($type);
                if(!in_array($scope,$plan['live'],true))continue;
                if($type==='stock'&&(!DirectMarketplaceTransfers::readsCatalog($provider)||$plan['mode']==='store'))continue;
                $job=$jobs[$name]??null;
                if(!$job){
                    $waiting[]=$name.' · Okuma görevi bekleniyor.';
                    if($type!=='stock'||time()-$expected['since']>=1800)$issue=true;
                    continue;
                }
                if(in_array($job['state'],['failed','blocked'],true)||!empty($job['error'])){
                    $waiting[]=$name.' · Bağlantı kontrolünü inceleyin.';
                    $issue=true;
                    continue;
                }
                $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
                    [DirectMarketplaceSyncAdapter::stateKey($company,$provider,$type)]);
                $progress=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
                $at=strtotime($progress['lastCompletedAt']??'')?:0;
                $current=($progress['connectionVersion']??null)===$expected['version'];
                if($current&&(!empty($progress['pageRecovery'])||isset($progress['returnReportStatus'])
                    ||($progress['comparison']['state']??null)==='issue')){
                    $waiting[]=$name.' · Tam aktarım doğrulanamadı. Bağlantı kontrolünü inceleyin.';
                    $issue=true;
                    continue;
                }
                if(!$current||$at<$expected['since']||$at>time()||isset($progress['page'])||isset($progress['returnScan'])
                    ||isset($progress['payoutScan'])||($type==='reconciliation'&&!in_array($progress['comparison']['state']??null,['healthy','empty'],true))
                    ||($type==='stock'&&$provider==='amazontr'&&empty($progress['catalogFullCoverage']))){
                    $waiting[]=$name.' · Tam okuma bekleniyor.';
                }
            }
        }
    }
}
