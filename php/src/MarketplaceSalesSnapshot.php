<?php
declare(strict_types=1);
namespace Omnigo;

/** Replace reconciled order snapshots under the caller's company lock and transaction. */
final class MarketplaceSalesSnapshot
{
    private const SOURCES=[
        'n11'=>'n11 API · Mağaza fatura tutarı · İptal ve onaylı iadeler düşülür · Komisyon düşülmemiştir',
        'pazarama'=>'Pazarama API · İndirim sonrası ürün tutarı · İptal ve iade durumları düşülür · Komisyon düşülmemiştir',
    ];

    public function __construct(private Database $db) {}

    public function publish(int $company,string $provider,array $orders,string $from,string $through): void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('A snapshot requires an active transaction.');
        $source=self::SOURCES[$provider]??throw new \InvalidArgumentException('Unsupported snapshot provider.');
        $channel=MarketplaceCatalog::IMPORT_LABELS[$provider];
        $months=[];
        foreach(SalesCalendar::months($from,$through) as $month){
            $months[$month]=['channel'=>$channel,'month'=>$month,...SalesCalendar::ZERO,'integration'=>$provider,
                'source'=>$source,
                'dailySales'=>['from'=>$from,'through'=>$through,'days'=>[]]];
        }
        foreach ($orders as $order) {
            if (!isset($months[$order['month']])) throw new SyncFailure(422);
            SalesCalendar::add($months[$order['month']],$order);$day=SalesCalendar::day($order['createdAt']);
            $months[$order['month']]['dailySales']['days'][$day]??=SalesCalendar::ZERO;
            SalesCalendar::add($months[$order['month']]['dailySales']['days'][$day],$order);
        }
        $existing=[];
        foreach ($this->db->all("SELECT id,payload FROM records WHERE company_id=? AND kind='sales'",[$company]) as $row) {
            $sale=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if ($sale['channel']!==$channel||!isset($months[$sale['month']])) continue;
            if (($sale['integration']??null)!==$provider||isset($existing[$sale['month']])) throw new SyncFailure(409);
            $existing[$sale['month']]=$row['id'];
        }
        $kind='order_'.$provider;
        $this->db->run('DELETE FROM records WHERE company_id=? AND kind=?',[$company,$kind]);
        foreach ($orders as $order) $this->save($company,$kind,$order);
        foreach ($months as $month=>$summary) $this->save($company,'sales',$summary,$existing[$month]??null);
    }
    private function save(int $company,string $kind,array $value,?int $id=null): void
    {
        $payload=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if ($id) $this->db->run('UPDATE records SET payload=?,updated=?,version=version+1 WHERE id=? AND company_id=? AND kind=?',[$payload,gmdate('c'),$id,$company,$kind]);
        else $this->db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,$payload,gmdate('c')]);
    }
}
