<?php
declare(strict_types=1);
namespace Omnigo;

/** Restricted import of Fiesta seller-panel payout dates, separate from order reconciliation. */
final class CicekPayoutPanel
{
    private const COMPANY = 4;
    private const PROVIDER = 'ciceksepeti';
    private const CHANNEL = MarketplaceCatalog::DIRECT_LABELS[self::PROVIDER];
    private const SOURCE = 'cicek_panel';
    private const FRESH_SECONDS = 7200;

    private static function readPolicy(): array
    {
        $path=dirname(__DIR__).'/storage/cicek-panel-worker.json';
        try {
            if (!is_file($path) || is_link($path)) return [];
            $raw=file_get_contents($path,false,null,0,4097);
            if (!is_string($raw) || strlen($raw)>4096) return [];
            $policy=json_decode($raw,true,4,JSON_THROW_ON_ERROR);
            return is_array($policy)?$policy:[];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function scope(array $server,array $policy): ?array
    {
        $token=$server['HTTP_X_OMNIGO_CICEK']??null;
        $ip=$server['REMOTE_ADDR']??null;
        if (($server['HTTPS']??null)!=='on' || !is_string($ip) || !filter_var($ip,FILTER_VALIDATE_IP)
            || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || count($policy)!==4 || ($policy['companyId']??null)!==self::COMPANY || ($policy['address']??null)!==$ip
            || !is_string($policy['connection']??null) || !preg_match('/^direct:[1-9][0-9]{0,18}$/D',$policy['connection'])
            || !is_string($policy['digest']??null) || !hash_equals($policy['digest'],hash('sha256',$token))) return null;
        return ['companyId'=>self::COMPANY,'connection'=>$policy['connection']];
    }

    public static function handle(Database $db): never
    {
        if (($_SERVER['REQUEST_METHOD']??null)!=='POST') Http::fail(405,'İstek yöntemi geçersiz.');
        $scope=self::scope($_SERVER,self::readPolicy());
        if (!$scope) Http::fail(403,'Erişim reddedildi.');
        Http::json(self::dispatch($db,new DirectMarketplaceStore($db),$scope,Http::body(24000)));
    }

    private static function config(Database $db,DirectMarketplaceStore $store): ?array
    {
        if ((new UpcomingPayoutStore($db))->fiesta()!==self::COMPANY || !MarketplaceVisibility::visible(self::CHANNEL)) return null;
        $record=$store->read(self::COMPANY,self::PROVIDER);
        $fields=$record['fields']??[];
        $seller=$fields['sellerId']??null;
        if (($record['version']??0)<1 || !empty($fields['removed']) || !empty($fields['hidden'])
            || ($fields['enabled']??true)!==true || ($fields['environment']??null)!=='production'
            || !is_string($seller) || !preg_match('/^[1-9][0-9]{0,31}$/D',$seller)
            || !is_string($fields['apiKey']??null) || trim($fields['apiKey'])==='') return null;

        // Direct stores normally have no separate channel row. Respect explicit restrictions if present.
        $channels=(new Repository($db))->records(self::COMPANY,'channels',['role'=>'system']);
        $found=false;
        foreach ($channels as $channel) {
            if (($channel['name']??null)!==self::CHANNEL) continue;
            if ($found || !CustomerMarketplaces::shown($channel) || ($channel['selected']??true)!==true
                || ($channel['status']??null)!=='active') return null;
            $found=true;
        }
        return ['store'=>'fiesta','identity'=>$seller,'connection'=>'direct:'.$record['version']];
    }

    public static function dispatch(Database $db,DirectMarketplaceStore $store,array $scope,array $input): array
    {
        if (($scope['companyId']??null)!==self::COMPANY) Http::fail(403,'Mağaza doğrulanamadı.');
        if (!PazaramaCommissionStore::available($db)) Http::fail(503,'Hakediş aktarımı kullanılamıyor.');
        return TransactionRetry::run($db,static function() use ($db,$store,$scope,$input): array {
            $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[self::COMPANY]);
            $config=self::config($db,$store);
            if (!$config || ($scope['connection']??null)!==$config['connection']) Http::fail(403,'Çiçeksepeti bağlantısı doğrulanamadı.');
            if ($input===['mode'=>'config']) return $config;
            $at=$input['observedAt']??null;
            $rows=$input['rows']??null;
            if (count($input)!==5 || ($input['store']??null)!==$config['store'] || ($input['identity']??null)!==$config['identity']
                || ($input['connection']??null)!==$config['connection'] || !is_int($at)
                || !is_array($rows) || !array_is_list($rows) || count($rows)>181) Http::fail(400,'Hakediş bildirimi geçersiz.');
            $now=time();
            if ($at>$now || $at<$now-360) Http::fail(409,'Ödeme ekranını tekrar kontrol edin.');
            $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
            $from=$today->format('Y-m-d');
            $through=$today->modify('+180 days')->format('Y-m-d');
            $days=[];
            foreach ($rows as $row) {
                if (!$row instanceof \stdClass || count((array)$row)!==2) Http::fail(400,'Hakediş satırı geçersiz.');
                $date=Validation::date($row->date??null);
                $amount=Validation::integer($row->amountCents??null);
                if (!$amount || $date<$from || $date>$through || isset($days[$date])) Http::fail(422,'Hakediş tutarını ve tarihini kontrol edin.');
                $days[$date]=$amount;
            }
            ksort($days);
            $finance=new FinanceStore($db);
            $before=$finance->state(self::COMPANY,self::SOURCE);
            $previous=json_decode($before['payload']??'{}',true,12,JSON_THROW_ON_ERROR);
            if (($previous['connection']??null)!==$config['connection']) $previous=[];
            if (($previous['checkedAt']??0)>=$at) Http::fail(409,'Daha güncel bir hakediş gözlemi mevcut.');
            // An empty observation must not delete or renew an earlier positive snapshot.
            $published=$days?['observedAt'=>$at,'days'=>$days]:($previous['published']??[]);
            $state=['connection'=>$config['connection'],'checkedAt'=>$at,'count'=>count($days),'published'=>$published];
            $finance->writeState(self::COMPANY,self::SOURCE,$state,$before);
            return ['accepted'=>true,'count'=>count($days)];
        });
    }

    private static function snapshot(Database $db,int $company,?DirectMarketplaceStore $store): ?array
    {
        if ($company!==self::COMPANY || !PazaramaCommissionStore::available($db)) return null;
        $row=(new FinanceStore($db))->state($company,self::SOURCE);
        if (!$row) return null;
        $state=json_decode($row['payload'],true,12,JSON_THROW_ON_ERROR);
        $config=self::config($db,$store??new DirectMarketplaceStore($db));
        return $config && ($state['connection']??null)===$config['connection']?$state:null;
    }

    public static function upcoming(Database $db,int $company,array $channels,string $today,?DirectMarketplaceStore $store=null): array
    {
        if (!in_array(self::CHANNEL,$channels,true)) return [];
        $state=self::snapshot($db,$company,$store);
        $published=$state['published']??[];
        $at=$published['observedAt']??0;
        if ($at<time()-self::FRESH_SECONDS) return [];
        $rows=[];
        foreach ($published['days'] as $day=>$amount) {
            if ($day<$today) continue;
            $rows[]=['id'=>self::PROVIDER.':'.$day,'channel'=>self::CHANNEL,'date'=>$day,'amountCents'=>$amount,
                'verification'=>'estimated','source'=>'marketplace','observedAt'=>$at,'sourceConnection'=>$state['connection']];
        }
        return $rows;
    }

    public static function health(Database $db,int $company,?DirectMarketplaceStore $store=null): ?array
    {
        $state=self::snapshot($db,$company,$store);
        if (!$state) return null;
        $fresh=$state['checkedAt']>=time()-self::FRESH_SECONDS;
        $status=$fresh?($state['count']?'ready':'no_records'):'probe';
        return ['status'=>$status,'lastSuccessAt'=>gmdate(DATE_ATOM,$state['checkedAt']),'count'=>$state['count'],
            'message'=>match($status){
                'ready'=>'Çiçeksepeti satıcı panelinden yaklaşan ödemeler okundu.',
                'no_records'=>'Son kontrolde yaklaşan ödeme bulunmadı.',
                default=>'Çiçeksepeti ödeme bilgileri yeniden doğrulanmalı.',
            }];
    }
}
