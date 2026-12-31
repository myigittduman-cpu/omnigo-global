<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only, tenant-bound projections. The local ledger is not Paraşüt's historical document list. */
final class FiestaParasutHistory
{
    public const RESOURCES=['sales','purchases','offers','movements'];
    private const PAGE_SIZE=25;

    public function __construct(private Database $db){}

    public function listing(int $company,array $query):array
    {
        if($company!==4||!FiestaPaytrPayouts::matches($this->db,$company))Http::fail(404,'Mağaza bulunamadı.');
        $resource=$query['resource']??null;
        $page=filter_var($query['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
        $archived=$query['archived']??'0';
        if($page===false||!in_array($resource,[...self::RESOURCES,'local'],true)||
            !in_array($archived,['0','1'],true)||($archived==='1'&&in_array($resource,['movements','local','purchases'],true)))
            Http::fail(400,'Geçmiş filtresini kontrol edin.');
        try{
            if($resource==='local')return $this->ledger($company,$page);
            $bridge=FiestaParasutBridge::connect($this->db,$company,new CommerceTransport());
            $result=$bridge->history($resource,$page,$archived==='1');
            return self::project($resource,$page,$archived==='1',$result);
        }catch(CommerceFailure $failure){
            Http::fail(in_array($failure->status,[409,429],true)?$failure->status:503,match($failure->status){
                401,403=>'Fiesta Paraşüt okuma yetkisini kontrol edin.',
                409=>'Başka bir Paraşüt okuması sürüyor. Biraz sonra tekrar deneyin.',
                429=>'Paraşüt istek sınırına ulaşıldı. Biraz sonra tekrar deneyin.',
                400,404=>'Fiesta bağlantısında bu geçmiş listesi henüz kullanılamıyor.',
                default=>'Geçmiş kayıtları doğrulanamadı. Biraz sonra tekrar deneyin.',
            });
        }catch(\Throwable $failure){
            error_log('Fiesta history read: '.get_class($failure));
            Http::fail(503,'Geçmiş kayıtları okunamadı.');
        }
    }

    private function ledger(int $company,int $page):array
    {
        $params=[$company,'parasut_snapshot'];
        $count=$this->db->one('SELECT COUNT(*) AS n FROM inventory_ledger WHERE company_id=? AND kind=?',$params);
        $total=(int)$count['n'];
        $limit=self::PAGE_SIZE;
        $offset=($page-1)*$limit;
        $rows=$this->db->all("SELECT l.created,p.sku,l.delta,l.quantity_after FROM inventory_ledger l
            LEFT JOIN inventory_products p ON l.company_id=p.company_id AND p.product_key=l.product_key
            WHERE l.company_id=? AND l.kind=? ORDER BY l.created DESC,l.event_key DESC LIMIT $limit OFFSET $offset",$params);
        return ['resource'=>'local','page'=>$page,'pages'=>(int)ceil($total/$limit),'total'=>$total,
            'rows'=>array_map(static fn($row)=>['date'=>$row['created'],'sku'=>$row['sku'],
                'quantity'=>(int)$row['delta'],'after'=>(int)$row['quantity_after']],$rows)];
    }

    private static function fields(array $row,array $keys):array
    {
        $selected=array_intersect_key($row,array_flip($keys));
        foreach($selected as $value)if(!is_scalar($value)&&$value!==null)throw new CommerceFailure('Satır okunamadı.');
        return $selected;
    }

    public static function project(string $resource,int $page,bool $archived,array $data):array
    {
        $pages=$data['pages']??null;$total=$data['total']??null;$rows=$data['rows']??null;
        if(!in_array($resource,self::RESOURCES,true)||($data['resource']??null)!==$resource||($data['page']??null)!==$page
            ||!is_int($pages)||$pages<0||$page>max(1,$pages)||!is_int($total)||$total<0||!is_array($rows)
            ||!array_is_list($rows)||count($rows)>min(self::PAGE_SIZE,$total)||($total>0&&(!$pages||!$rows)))
            throw new CommerceFailure('Geçmiş sayfası doğrulanamadı.');
        $result=[];
        foreach($rows as $row){
            if($resource==='movements'){
                $result[]=self::fields($row,['date','quantity','sku','mainWarehouse','type','direction']);
                continue;
            }
            if($archived&&($row['archived']??null)!==true)throw new CommerceFailure('Arşiv filtresi doğrulanamadı.');
            $invoice=self::fields($row,['date','dueDate','number','kind','status','currency','totalCents','remainingCents','archived']);
            $name=$row['companyName']??null;
            $party=$row['partyStatus']??null;
            $allowed=$party===null||$party==='company'||($resource==='purchases'&&in_array($party,['issuer','supplierAccount'],true));
            $invoice['companyName']=$allowed&&is_string($name)&&strlen($name)<=800
                &&preg_match("~^[\p{L}\p{M}\p{N} .,'’&()+/-]{1,200}$~uD",$name)===1
                &&preg_match('~\p{L}~u',$name)===1
                &&preg_match('~www\.|\.(?:com|net|org|tr)\b~iu',$name)===0
                &&preg_match('~[0-9]{7}|[0-9a-f]{24}~i',str_replace([' ','+','(',')','.','/','-'],'',$name))===0
                ?trim($name):null;
            if($party==='person')$invoice['individual']=true;
            $payments=$row['payments']??null;
            if($payments!==null&&(!is_array($payments)||!array_is_list($payments)||count($payments)>25))
                throw new CommerceFailure('Ödeme bilgileri doğrulanamadı.');
            $invoice['payments']=$payments===null?null:array_map(static fn($p)=>self::fields($p,['date','currency','amountCents']),$payments);
            $result[]=$invoice;
        }
        return ['resource'=>$resource,'page'=>$page,'pages'=>$pages,'total'=>$total,'rows'=>$result];
    }
}
