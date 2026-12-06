<?php
declare(strict_types=1);
namespace Omnigo;

final class DirectMarketplaceFinance
{
    public static function page(string $provider,array $raw,array $config): array
    {
        [$rows,$next]=match($provider){
            'amazontr'=>[$raw['payload']['transactions']??null,$raw['payload']['nextToken']??null],
            'mediamarkt'=>[$raw['data']??null,$raw['next_page_token']??null],
            default=>throw new SyncFailure(422),
        };
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>250
            ||($next!==null&&(!is_string($next)||trim($next)===''||strlen($next)>4096)))throw new SyncFailure(422);
        $items=[];
        foreach($rows as $row){
            if(!is_array($row))throw new SyncFailure(422);
            if($provider==='mediamarkt'&&isset($row['shop_id'])&&(string)$row['shop_id']!==(string)$config['shopId'])throw new SyncFailure(403);
            $item=$provider==='amazontr'?FinanceMapper::amazonTransaction($row):FinanceMapper::koctas($row);
            if(isset($items[$item['key']]))throw new SyncFailure(422);
            $items[$item['key']]=$item;
        }
        return ['items'=>array_values($items),'next'=>$next,'pageKeys'=>array_keys($items)];
    }

    public static function report(Database $db,int $company,array $allowed,string $channel,string $from,string $to):array
    {
        $result=[];$store=new DirectMarketplaceStore($db);
        foreach(['amazontr','mediamarkt'] as $provider){
            $name=DirectMarketplaceTransfers::LABELS[$provider];
            if(!in_array($name,$allowed,true)||!in_array($channel,['all',$name],true))continue;
            $record=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
                DirectMarketplaceSyncAdapter::stateKey($company,$provider,'finance'),
            ]);
            $state=json_decode($record['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            $version=$store->version($company,$provider);
            if($version===null||($state['connectionVersion']??null)!==$version)continue;
            $totals=[];
            foreach($state['finance']['items']??[] as $item){
                $date=$item['expectedDate']?:$item['transactionDate'];
                if($date<$from||$date>$to)continue;
                $status=match($item['state']){
                    'sent'=>'Pazaryeri ödeme bildirdi',
                    'pending'=>'Pazaryeri ödeme bekliyor',
                    'released'=>'Amazon finans hareketi · Serbest bırakıldı',
                    'deferred'=>'Amazon finans hareketi · Bekletiliyor',
                    default=>'Amazon finans hareketi',
                };
                $group=$date.'|'.$status;
                $totals[$group]??=['channel'=>$name,'date'=>$date,'status'=>$status,'amountCents'=>0];
                $totals[$group]['amountCents']+=$item['netCents'];
            }
            array_push($result,...array_values($totals));
        }
        return $result;
    }
}
