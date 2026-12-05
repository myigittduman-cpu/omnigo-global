<?php
declare(strict_types=1);
namespace Omnigo;

final class DirectMarketplaceHealth
{
    private readonly DirectMarketplaceConnections $connections;
    private readonly DirectMarketplaceTransfers $queue;

    public function __construct(Database $db,?DirectMarketplaceStore $store=null)
    {
        $store??=new DirectMarketplaceStore($db);
        $this->connections=new DirectMarketplaceConnections($db,$store);
        $this->queue=new DirectMarketplaceTransfers($db,$store);
    }

    public function transfers(int $company): array
    {
        $items=[];
        foreach($this->connections->listing($company) as $connection){
            if(!$connection['selected'])continue;
            $stages=$this->queue->status($company,$connection['provider']);
            $items[]=[
                'provider'=>$connection['provider'],'name'=>$connection['name'],'storeName'=>$connection['storeName'],
                'hidden'=>$connection['hidden'],'configured'=>$connection['configured'],
                'orders'=>self::stage($stages['orders'],$connection['configured']),
                'stock'=>self::stage($stages['stock'],$connection['configured']),
            ];
        }
        return $items;
    }

    private static function stage(array $stage,bool $configured): array
    {
        $status=match(true){
            !$configured=>'not_configured',
            in_array($stage['state'],['failed','blocked'],true)=>'error',
            $stage['error']!==null=>'retry',
            $stage['state']==='running'||$stage['partial']=>'running',
            $stage['lastSuccessAt']!==null=>'ready',
            $stage['state']==='idle'=>'idle',
            default=>'waiting',
        };
        return ['status'=>$status,'error'=>$stage['error'],'lastSuccessAt'=>$stage['lastSuccessAt']];
    }

    public function cards(int $company,string $name): array
    {
        $cards=[];
        foreach($this->transfers($company) as $transfer){
            if($transfer['hidden'])continue;
            $orders=$transfer['orders'];
            $cards[]=[
                'companyId'=>$company,'companyName'=>$name,'channel'=>$transfer['name'],
                'storeName'=>$transfer['storeName'],'active'=>true,'direct'=>true,
                'status'=>$orders['status'],'lastSuccessAt'=>$orders['lastSuccessAt'],
                'message'=>$orders['error']??match($orders['status']){
                    'not_configured'=>'API bilgileri bekleniyor.',
                    'idle'=>'Sipariş aktarımı henüz başlatılmadı.',
                    'ready'=>'Son sipariş okuması tamamlandı.',
                    'running'=>'Sipariş aktarımı sürüyor.',
                    default=>'Sipariş aktarımı sırada.',
                },
                'updatesEnabled'=>false,'services'=>['catalog'=>$transfer['stock']],
            ];
        }
        return $cards;
    }
}
