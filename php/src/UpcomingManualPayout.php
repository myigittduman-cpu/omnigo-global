<?php
declare(strict_types=1);
namespace Omnigo;

final class UpcomingManualPayout
{
    public const SOURCE = 'Manuel hakediş tahmini';

    public static function channels(Database $db, int $company, ?array $rows=null): array
    {
        $rows??=(new Repository($db))->records($company,'channels',['role'=>'admin']);
        $names=[];
        foreach($rows as $row){
            if(in_array($row['name'],CustomerMarketplaces::PROVIDERS,true)
                &&$row['status']==='active'&&empty($row['historical'])&&CustomerMarketplaces::shown($row)
                &&($row['selected']??true))$names[]=$row['name'];
        }
        // Direct stores have their own selection, independent of legacy channel placeholders.
        $names=[...$names,...array_column(CustomerMarketplaces::directPayoutChannels($db,$company),'name')];
        return array_values(array_filter(array_unique($names),static fn(string $name):bool=>MarketplaceVisibility::visible($name)));
    }

    /** Only a verified forecast feed on the current connection replaces new manual estimates. */
    public static function forecastChannels(Database $db,int $company,array $channels):array
    {
        $requested=array_intersect(MarketplaceCatalog::LABELS,$channels);
        unset($requested['trendyol'],$requested['amazontr'],$requested['shopify']);
        if(!$requested||!PazaramaCommissionStore::available($db))return array_values($channels);
        $automatic=[];
        $health=new MarketplaceServiceHealth($db);
        foreach(['pttavm','idefix'] as $provider){
            if(isset($requested[$provider])&&$health->hasPublishedPanelForecast($company,$provider)){
                $automatic[]=$requested[$provider];
            }
        }
        if(isset($requested['koctas'])&&MarketplaceFinanceRead::latest($db,$company,'koctas')){
            $automatic[]=$requested['koctas'];
        }
        // A scheduled job alone (including a MER-2 response) is not a completed publication.
        $feeds=array_intersect_key(UpcomingPayoutAdapter::JOBS,$requested);
        if(isset($requested['koctas'])&&!in_array($requested['koctas'],$automatic,true)
            &&isset(UpcomingPayoutSource::panels($db,$company)['koctas']))$feeds['koctas']=true;
        if($feeds){
            $keys=[];
            foreach(array_keys($feeds) as $provider)$keys[UpcomingPayoutAdapter::stateKey($provider)]=$provider;
            $slots=implode(',',array_fill(0,count($keys),'?'));
            $rows=$db->all("SELECT provider,payload FROM finance_sync WHERE company_id=? AND provider IN ($slots)",[$company,...array_keys($keys)]);
            $store=new UpcomingPayoutStore($db);
            foreach($rows as $row){
                $provider=$keys[$row['provider']];
                $published=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR)['published']??[];
                $at=$published['checkedAt']??null;
                if(!is_int($at)||$at<=0||$at>time()||!is_array($published['days']??null))continue;
                $connection=$store->connection($company,$provider);
                if($connection!==null&&($published['connection']??null)===$connection)$automatic[]=$requested[$provider];
            }
        }
        if(isset($requested['ciceksepeti'])&&isset(CicekPayoutPanel::health($db,$company)['lastSuccessAt'])){
            $automatic[]=$requested['ciceksepeti'];
        }
        foreach(['mediamarkt','teknosa'] as $provider){
            if(!isset($requested[$provider]))continue;
            foreach(DirectMarketplaceFinance::billingItems($db,$company,$provider) as $item){
                if(($item['state']??null)==='pending'&&!empty($item['expectedDate'])){
                    $automatic[]=$requested[$provider];
                    break;
                }
            }
        }
        return array_values(array_diff($channels,$automatic));
    }

    /** Called under the company write lock used by all payment records. */
    public static function existing(Database $db, Repository $repo, array $actor, int $company, array $entry): ?array
    {
        if (!in_array($entry['channel'],self::channels($db,$company),true)) {
            Http::fail(403,'Bu mağaza ve pazaryeri için manuel hakediş girişi kullanılamıyor.');
        }
        if ($entry['status'] !== 'pending' || $entry['verification'] !== 'estimated' || $entry['expectedCents'] <= 0) {
            Http::fail(400,'Sıfırdan büyük bir tahmini net tutar girin.');
        }
        $matches = array_values(array_filter($repo->records($company,'payments',$actor),static fn(array $record): bool =>
            $record['channel'] === $entry['channel'] && $record['expectedDate'] === $entry['expectedDate']));
        if (!$matches) return null;
        $record = $matches[0];
        if (count($matches) > 1 || $record['status'] !== 'pending'
            || ($record['verification'] ?? '') === 'confirmed' || !empty($record['paymentStateUnknown'])) {
            Http::fail(409,'Bu pazaryeri ve tarihte başka bir hakediş var. Takvim kayıtlarından kontrol edin.');
        }
        return $record;
    }
}
