<?php
declare(strict_types=1);
namespace Omnigo;

/** Separate credentials and audience for the read-only Idefix seller panel. */
final class IdefixPanelWorker
{
    private const STORES = [
        'fiesta'=>'FIESTA ANKASTRE',
        'terzioglu'=>'TERZİOĞLU SHOP',
        'vizyona'=>'VİZYONA',
    ];

    private static function readPolicy(): array
    {
        $path=dirname(__DIR__).'/storage/idefix-panel-worker.json';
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

    /** @return array{store:string,companyId:int,connection:string}|null */
    public static function scope(array $server,array $policy): ?array
    {
        $token=$server['HTTP_X_OMNIGO_IDEFIX']??null;
        $ip=$server['REMOTE_ADDR']??null;
        if (($server['HTTPS']??null)!=='on' || !is_string($ip) || !filter_var($ip,FILTER_VALIDATE_IP)
            || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || count($policy)!==1 || !is_array($policy['stores']??null)) return null;

        $digest=hash('sha256',$token);
        $digests=$companies=$records=[];
        $scope=null;
        foreach ($policy['stores'] as $store=>$entry) {
            if (!isset(self::STORES[$store]) || !is_array($entry) || count($entry)!==4
                || !is_string($entry['digest']??null) || !preg_match('/^[a-f0-9]{64}$/D',$entry['digest'])
                || !is_string($entry['address']??null) || !filter_var($entry['address'],FILTER_VALIDATE_IP)
                || !is_int($entry['companyId']??null) || $entry['companyId']<1
                || !is_string($entry['connection']??null) || !preg_match('/^([1-9][0-9]{0,18}):[1-9][0-9]{0,18}$/D',$entry['connection'],$parts)
                || isset($digests[$entry['digest']]) || isset($companies[$entry['companyId']]) || isset($records[$parts[1]])) return null;
            $digests[$entry['digest']]=$companies[$entry['companyId']]=$records[$parts[1]]=true;
            if (hash_equals($entry['digest'],$digest) && $ip===$entry['address']) {
                $scope=['store'=>$store,'companyId'=>$entry['companyId'],'connection'=>$entry['connection']];
            }
        }
        return $scope;
    }

    public static function handle(Database $db): never
    {
        if (($_SERVER['REQUEST_METHOD']??null)!=='POST') Http::fail(405,'İstek yöntemi geçersiz.');
        $scope=self::scope($_SERVER,self::readPolicy());
        if (!$scope) Http::fail(403,'Erişim reddedildi.');
        $vault=new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
        Http::json(self::dispatch($db,$vault,$scope,Http::body(24000)));
    }

    public static function dispatch(Database $db,IntegrationVault $vault,array $scope,array $input): array
    {
        $store=$scope['store']??'';
        $name=self::STORES[$store]??null;
        $company=$scope['companyId']??null;
        if (!$name || !is_int($company) || $company<1) Http::fail(403,'Mağaza doğrulanamadı.');
        $companies=$db->all('SELECT id,name FROM companies WHERE name=? LIMIT 2',[$name]);
        if (count($companies)!==1 || $companies[0]['name']!==$name || (int)$companies[0]['id']!==$company) {
            Http::fail(403,'Mağaza doğrulanamadı.');
        }
        if (!PazaramaCommissionStore::available($db)) Http::fail(503,'Hakediş aktarımı kullanılamıyor.');
        $links=$db->all("SELECT id,version FROM records WHERE company_id=? AND kind='integration_idefix' LIMIT 2",[$company]);
        $channels=(new Repository($db))->records($company,'channels',['role'=>'system']);
        $matches=array_values(array_filter($channels,static fn(array $row):bool=>($row['name']??null)==='idefix'));
        if (count($links)!==1 || ($scope['connection']??null)!==$links[0]['id'].':'.$links[0]['version']
            || count($matches)!==1 || !CustomerMarketplaces::shown($matches[0]) || ($matches[0]['selected']??true)!==true
            || ($matches[0]['status']??null)!=='active') Http::fail(403,'İdefix bağlantısı doğrulanamadı.');
        $source=new UpcomingPayoutSource($db,$vault);
        $expected=$source->configured($company)['idefix']??null;
        if (!$expected || $expected['connection']!==$scope['connection'] || trim($expected['identity'])==='') {
            Http::fail(403,'İdefix bağlantısı doğrulanamadı.');
        }
        if ($input===['mode'=>'config']) return ['store'=>$store,...$expected];

        if (($input['mode']??null)===$store.'-renewal') {
            return (new FiestaRenewalWatch(dirname(__DIR__).'/storage',$store))->receive($db,$scope,$input,time());
        }
        $rows=$input['rows']??null;
        $at=$input['observedAt']??null;
        if (count($input)!==5 || ($input['store']??null)!==$store || ($input['identity']??null)!==$expected['identity']
            || ($input['connection']??null)!==$scope['connection'] || !is_int($at)
            || !is_array($rows) || !$rows || !array_is_list($rows) || count($rows)>120) {
            Http::fail(400,'İdefix hakediş bildirimi geçersiz.');
        }
        if ($at>time() || $at<time()-360) Http::fail(409,'Ödeme ekranını tekrar kontrol edin.');
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass || count((array)$row)!==2 || !is_string($row->date??null)
                || !is_int($row->amountCents??null) || $row->amountCents<=0) Http::fail(400,'Hakediş satırı geçersiz.');
        }
        $result=$source->receive($company,'idefix',$expected['identity'],$expected['connection'],$rows,$at);
        if (!$result['accepted']) Http::fail(409,'Daha güncel bir hakediş gözlemi mevcut.');
        return $result;
    }
}
