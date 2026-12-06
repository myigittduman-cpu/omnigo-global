<?php
declare(strict_types=1);
namespace Omnigo;

final class MarketplaceFinanceRead
{
    public const JOBS=['koctas'=>'Koçtaş Finans Okuması','idefix'=>'idefix Sipariş Kazançları'];

    public static function run(Database $db,IntegrationVault $vault,int $deadline): void
    {
        if(!PazaramaCommissionStore::available($db))return;
        $queue=new SyncQueue($db,[
            self::JOBS['koctas']=>new FinanceAdapter($db,$vault,'koctas'),
            self::JOBS['idefix']=>new IdefixFinanceAdapter($db,$vault),
        ]);
        foreach(self::JOBS as $provider=>$job){
            $companies=$db->all('SELECT r.company_id FROM records r LEFT JOIN jobs j ON j.company_id=r.company_id AND j.provider=? WHERE r.kind=? AND j.id IS NULL',[$job,'integration_'.$provider]);
            foreach($companies as $row){
                $company=(int)$row['company_id'];
                if(CustomerSetupSelection::jobEnabled($db,$company,$job)&&!empty($vault->get($company,$provider)['enabled'])){
                    $queue->enqueue($company,$job);
                }
            }
        }
        while(time()+3<$deadline&&$queue->runOne(null,array_values(self::JOBS),$deadline)){}
    }

    public static function latest(Database $db,int $company,string $provider): ?string
    {
        return self::snapshot($db,$company,$provider)['lastSuccessAt']??null;
    }

    private static function snapshot(Database $db,int $company,string $provider): ?array
    {
        if(!PazaramaCommissionStore::available($db))return null;
        $state=(new FinanceStore($db))->state($company,$provider);
        $source=json_decode($state['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $connection=(new UpcomingPayoutStore($db))->connection($company,$provider);
        return $connection!==null&&($source['publishedConnection']??null)===$connection?$source:null;
    }

    public static function report(Database $db,int $company,array $allowed,string $channel,string $from,string $to): array
    {
        $items=[];
        foreach(self::JOBS as $provider=>$unused){
            $name=CustomerMarketplaces::PROVIDERS[$provider];
            if(!in_array($name,$allowed,true)||!in_array($channel,['all',$name],true))continue;
            $published=self::snapshot($db,$company,$provider);
            $verifiedFrom=$published['publishedFrom']??$published['from']??null;
            $verifiedThrough=$published['publishedThrough']??$published['through']??null;
            if(!$verifiedFrom||!$verifiedThrough)continue;
            $column=$provider==='idefix'?'transaction_date':'expected_date';
            foreach($db->all("SELECT $column AS day,state,SUM(net_cents) AS cents FROM finance_entries
                WHERE company_id=? AND provider=? AND transaction_date BETWEEN ? AND ?
                  AND (($column BETWEEN ? AND ?) OR ($column='' AND transaction_date BETWEEN ? AND ?))
                GROUP BY $column,state ORDER BY $column",[$company,$provider,$verifiedFrom,$verifiedThrough,$from,$to,$from,$to]) as $row){
                $items[]=['channel'=>$name,'date'=>$row['day'],'amountCents'=>(int)$row['cents'],
                    'status'=>$provider==='idefix'?'Sipariş satırı kazancı':($row['state']==='sent'?'Pazaryeri ödeme bildirdi':'Pazaryeri ödeme bekliyor')];
            }
        }
        return $items;
    }
}
