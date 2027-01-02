<?php
declare(strict_types=1);
namespace Omnigo;

/** Invoice-specific absolute quantities. No legacy card or stock queue is reactivated. */
final class FiestaParasutStockSync
{
    public function __construct(private Database $db,private ?\Closure $transport=null,private bool $addressOnly=false){}

    public static function local(Database $db,int $attempt):self
    {
        // An explicit server cutover applies only to invoices authorized after that instant.
        $start=getenv('FIESTA_PARASUT_STOCK_FROM');
        if(!is_string($start)||!preg_match('/^[1-9]\d{9}$/D',$start)||$attempt<(int)$start||$attempt>time())
            return new self($db);
        return self::authorized($db);
    }

    /** Only post-activation changes. Does not opt historical invoices into stock writes. */
    public static function forChange(Database $db,int $created):self
    {
        if(PHP_SAPI!=='cli'||!FiestaChannels::started($db,$created))return new self($db);
        return self::authorized($db);
    }

    private static function authorized(Database $db):self
    {
        $pilot=MarketplaceStockPilot::load();
        $vault=new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
        return new self($db,static function(string $provider)use($db,$vault,$pilot):array{
            if(!MarketplaceStockJob::allowed($db,$pilot,4)||!MarketplaceStockJob::writeScope($db,4,$provider)||
               ($provider==='pazarama'&&!MarketplaceStockJob::pazaramaEnabled($db,$pilot,4))||
               ($provider==='idefix'&&!IdefixStockGrant::parasutApproved($db,4)))throw new \DomainException();
            $cfg=MarketplaceStockJob::configuration($db,$vault,4,$provider);
            if(!$cfg)throw new \DomainException();
            if($provider==='idefix'){
                $cfg['_idefixWriteApproved']=false;
                $cfg['_idefixStockApproved']=true;
            }
            return [MarketplaceStockJob::gateway($provider,$db,4),$cfg];
        },true);
    }

    public function enabled():bool{return $this->transport!==null;}

    private static function channels():array
    {
        return array_intersect_key(MarketplaceStockJob::CHANNELS,array_flip(FiestaParasutOrderFlow::CHANNELS));
    }

    public function targets(array $cards,array $balances,array $otherHolds,string $invoice):array
    {
        $index=array_column($cards,null,'parasutId');$codes=[];
        $identities=FiestaParasutInventory::skuIndex($cards);
        foreach($balances as $id=>$q){
            $card=$index[$id]??null;
            if(!$card||!isset($identities[$card['sku']])||!is_int($q)||$card['quantity']!==$q||
               !is_int($otherHolds[$id]??0)||FiestaParasutInventory::freeUnits($card,$otherHolds[$id]??0)===null||
               trim($card['sku'])===''||isset($codes[$card['sku']])||($otherHolds[$id]??0)>$q)
                throw new CommerceFailure('Ana depo ve rezervasyonlar doğrulanamadı.');
            $codes[$card['sku']]=(string)$id;
        }
        if(!$codes||count($codes)>700)throw new CommerceFailure('Ürün listesi geçersiz.');
        $channels=self::channels();
        $keys=array_intersect_key($identities,$codes);
        $groups=FiestaParasutInventory::offerRows($this->db,$cards,array_values($channels),array_values($keys),stockJobs:true);
        $plans=[];
        foreach($codes as $sku=>$id){
            $card=$index[$id];$sku=(string)$sku;
            $quantity=FiestaParasutInventory::freeUnits($card,$otherHolds[$id]??0);
            foreach($channels as $provider=>$label){
                $row=$groups[$keys[$sku]][$label]??['state'=>'missing'];
                $target=['provider'=>$provider,'product'=>$id,'sku'=>$sku,'quantity'=>$quantity,
                    'state'=>self::eligibility($row,$this->addressOnly)];
                if($target['state']==='ready'){
                    $target+=['listing'=>$row['listing'],'remote'=>$row['remote'],'from'=>$row['quantity'],
                        'barcode'=>$card['barcode']??'','id'=>hash('sha256',CommerceTransport::json([4,$invoice,$id,$provider,$row['listing']]))];
                    if($provider==='hepsiburada'&&$row['catalogSku']!==null)$target['catalogSku']=$row['catalogSku'];
                    if(!$this->addressOnly&&$target['from']===$quantity)$target['state']='equal';
                }
                $plans[]=$target;
            }
        }
        return $plans;
    }

    private static function eligibility(array $row,bool $addressOnly):string
    {
        if($row['state']!=='matched')return $row['state'];
        if($row['busy'])return 'busy';
        $at=strtotime((string)$row['observed']);
        // After import retirement only the destination survives. advance() always reads it before a write.
        if(!$at||$at>time()+60||(!$addressOnly&&$at<time()-86400))return 'stale';
        if($row['quantity']===null)return 'identity';
        if(!in_array($row['sale'],[true,1],true)||!in_array($row['eligible'],[true,1],true))return 'inactive';
        return 'ready';
    }

    /** The caller persists the sending state before submit. An uncertain receipt is never posted again. */
    public function advance(array $target,\Closure $checkpoint,int $deadline):array
    {
        if(!$this->transport||!isset(self::channels()[$target['provider']])||
            !in_array($target['state'],['ready','sending','accepted'],true)||time()>=$deadline)return $target;
        try{
            [$gateway,$config]=($this->transport)($target['provider']);
            if(!$gateway instanceof MarketplaceStockGateway||!is_array($config)||empty($config['enabled']))throw new \DomainException();
            if($target['state']==='accepted'){
                $status=$gateway->status($config,$target['receipt'],$deadline);
                if($status==='pending'||$status==='waiting')return $target;
                if($status!=='done')throw new \DomainException();
            }
            // A zero update can deactivate the listing. Only pre-submit reads require an open listing.
            if($target['provider']==='idefix')$config['_requireOpenListing']=$target['state']==='ready';
            $listing=MarketplaceStockJob::read($gateway,$config,$target['sku'],$target['remote'],$deadline);
            if(($listing['merchantSku']??null)!==$target['sku']||!in_array($target['remote'],$listing['remoteIds']??[],true))throw new \DomainException();
            if(isset($target['binding'])||isset($target['product'])){
                if($target['provider']==='hepsiburada'){
                    // Change jobs address the catalogue SKU, invoice jobs address the exact listing ID.
                    if(isset($target['binding'])||isset($target['catalogSku'])){
                        if(!HepsiburadaStockIdentity::matchesRead([
                            'listing_key'=>$target['listing'],'remote_id'=>$target['catalogSku']??$target['remote']],$listing))throw new \DomainException();
                    }elseif($gateway instanceof HepsiburadaStockGateway||isset($listing['listingId'])){
                        if(($listing['listingId']??null)!==$target['remote']||
                            hash('sha256',$target['remote'])!==$target['listing'])throw new \DomainException();
                    }
                }
                if(in_array($target['provider'],['idefix','pazarama','trendyol'],true)&&!empty($target['barcode'])
                    &&$target['remote']!==$target['barcode'])throw new \DomainException();
                if($target['provider']==='amazontr'&&$target['state']==='ready'
                    &&($listing['configuredQuantity']??null)!==($listing['quantity']??null))throw new \DomainException();
                $identity=$listing;
                if($target['provider']==='pttavm'&&($identity['stockBarcode']??null)===$target['sku'])unset($identity['stockBarcode']);
                if(!FiestaParasutInventory::consistentBarcodes($target['barcode']??'',$identity))throw new \DomainException();
            }
            if(($listing['quantity']??null)===$target['quantity']&&($target['provider']!=='amazontr'||($listing['configuredQuantity']??null)===$target['quantity'])){
                $target['state']='verified';
                return $target;
            }
            if($target['state']!=='ready'||($listing['saleActive']??null)!==true||($listing['quantity']??null)!==$target['from'])
                throw new \DomainException();
            $target['state']='sending';
            $checkpoint($target);
            $receipt=$gateway->submit($config,$listing,$target['quantity'],$deadline);
            if($receipt==='')throw new \DomainException();
            $target['state']='accepted';$target['receipt']=$receipt;
        }catch(\Throwable){
            $target['state']=$target['state']==='ready'?'blocked':'uncertain';
        }
        return $target;
    }
}
