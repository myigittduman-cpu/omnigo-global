<?php
declare(strict_types=1);
namespace Omnigo;

/** Paid payment orders are provider records. They do not approve a bank receipt. */
final class TrendyolPaymentOrderSync implements ScheduledReadAdapter
{
    public const JOB = 'Trendyol Ödeme Emirleri';
    private const STATE = 'trendyol_paid_orders';
    private int $delay = 60;

    public function __construct(private Database $db,private IntegrationVault $vault,private ?TrendyolPayoutReadClient $client=null) {}

    public function nextDelay(): int { return $this->delay; }

    public static function run(Database $db,IntegrationVault $vault,int $deadline): void
    {
        if(!PazaramaCommissionStore::available($db))return;
        $queue=new SyncQueue($db,[self::JOB=>new self($db,$vault)]);
        $companies=$db->all("SELECT r.company_id FROM records r LEFT JOIN jobs j ON j.company_id=r.company_id AND j.provider=?
            WHERE r.kind='integration_trendyol' AND j.id IS NULL",[self::JOB]);
        foreach($companies as $row){
            $company=(int)$row['company_id'];
            if(CustomerSetupSelection::jobEnabled($db,$company,self::JOB)&&!empty($vault->get($company,'trendyol')['enabled'])){
                $queue->enqueue($company,self::JOB);
            }
        }
        while(time()+3<$deadline&&$queue->runOne(null,[self::JOB],$deadline)){}
    }

    public function syncReadOnly(int $company,int $deadline): void
    {
        $this->delay=60;
        $connection=(new UpcomingPayoutStore($this->db))->connection($company,'trendyol');
        $settings=$this->vault->get($company,'trendyol')??[];
        if($connection===null||empty($settings['enabled']))throw new SyncFailure(403);
        $store=new FinanceStore($this->db);
        $snapshot=$store->state($company,self::STATE);
        $state=json_decode($snapshot['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $draft=$state['draft']??[];
        if(($draft['connection']??null)!==$connection||time()-(int)($draft['startedAt']??0)>3600){
            $draft=['connection'=>$connection,'startedAt'=>time(),'page'=>0,'items'=>[]];
        }
        $page=($this->client??new TrendyolPayoutReadClient())->page($settings,$draft['page'],$deadline);
        $items=array_column($page['entries'],null,'key');
        $consistent=($draft['total']??$page['count'])===$page['count']
            && !array_intersect_key($draft['items'],$items);
        $draft['items']+=$items;
        if(!$consistent||($page['cursor']===null&&count($draft['items'])!==$page['count'])){
            unset($state['draft']);
            $this->write($company,$connection,$snapshot,$state);
            throw new SyncFailure(503,60);
        }
        if($page['cursor']!==null){
            $state['draft']=[...$draft,'page'=>$page['cursor'],'total'=>$page['count']];
        }else{
            unset($state['draft']);
            $state['published']=['connection'=>$connection,'checkedAt'=>gmdate('c'),'items'=>array_values($draft['items'])];
            $this->delay=3600;
        }
        $this->write($company,$connection,$snapshot,$state);
    }

    private function write(int $company,string $connection,?array $before,array $state): void
    {
        TransactionRetry::run($this->db,function()use($company,$connection,$before,$state){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $store=new FinanceStore($this->db);
            if((new UpcomingPayoutStore($this->db))->connection($company,'trendyol')!==$connection
                ||($store->state($company,self::STATE)['version']??null)!==($before['version']??null))throw new SyncFailure(409);
            if(!CustomerSetupSelection::jobEnabled($this->db,$company,self::JOB))throw new SyncFailure(403);
            $store->writeState($company,self::STATE,$state,$before);
        });
    }

    public static function latest(Database $db,int $company): ?array
    {
        if(!PazaramaCommissionStore::available($db))return null;
        $connection=(new UpcomingPayoutStore($db))->connection($company,'trendyol');
        $row=(new FinanceStore($db))->state($company,self::STATE);
        $state=json_decode($row['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $published=$state['published']??null;
        return $connection!==null&&($published['connection']??null)===$connection?$published:null;
    }
}
