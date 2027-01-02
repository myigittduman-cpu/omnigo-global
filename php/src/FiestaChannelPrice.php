<?php
declare(strict_types=1);
namespace Omnigo;

/** The worker owns the lock, operator grant, connection version and durable target. */
final class FiestaChannelPrice
{
    private static function receipt(MarketplaceStockGateway $gateway,array $config,array $target,int $deadline):string
    {
        $id=$target['receipt']??null;
        if(!is_string($id)||trim($id)==='')throw new \DomainException();
        $price=$target['price'];
        return match(true){
            $gateway instanceof N11StockGateway=>$gateway->priceReceipt($config,$id,$target['sku'],$price,$deadline),
            $gateway instanceof TrendyolStockGateway&&time()-($target['sentAt']??time())<14400
                =>$gateway->priceReceipt($config,$id,$target['remote'],$price,$deadline),
            $gateway instanceof MarketplaceAsyncPriceGateway||$gateway instanceof PazaramaStockGateway
                =>$gateway->priceStatus($config,$id,$price,$deadline),
            default=>'done',
        };
    }

    private static function matches(array $target,array $offer):bool
    {
        $provider=$target['provider'];
        if(($offer['merchantSku']??null)!==$target['sku']||
            (($offer['saleActive']??null)!==true&& !($provider==='koctas'&&($offer['writeEligible']??false)===true)))return false;
        if($provider==='hepsiburada'){
            if(!HepsiburadaStockIdentity::matchesRead([
                'listing_key'=>$target['listing'],'remote_id'=>$target['remote'],
            ],$offer))return false;
        }elseif(($offer['remoteIds']??null)!==[$target['remote']])return false;
        $barcode=$target['barcode']??'';
        if($barcode==='')return true;
        if(!is_string($barcode)||trim($barcode)!==$barcode)return false;
        if(in_array($provider,['idefix','pazarama','trendyol'],true)&&$barcode!==$target['remote'])return false;
        foreach(['barcode','sourceBarcode','ean','gtin'] as $field){
            $code=$offer[$field]??'';
            if($code!==''&&$barcode!==$code)return false;
        }
        return true;
    }

    private static function checkPlan(array $target,array $offer):void
    {
        $provider=$target['provider'];
        $price=$target['price'];
        // Never let a sale-price update implicitly raise the list price or replace a schedule.
        if(in_array($provider,['n11','trendyol','pazarama'],true)&&
            (!is_int($offer['listPriceCents']??null)||$price>$offer['listPriceCents']))throw new \DomainException();
        if(in_array($provider,['mediamarkt','teknosa'],true)&&($offer['simplePricing']??null)!==true)throw new \DomainException();
        if($provider==='amazontr'&&(!is_array($offer['priceAttribute']??null)||
            ($offer['configuredPriceCents']??null)!==$target['from']))throw new \DomainException();
        if($provider==='koctas')KoctasOfferPricing::csv($offer,$price);
        if($provider==='pttavm'&&$price<=100)throw new \DomainException();
    }

    /** Persist sending before submit. Both sending and accepted are read-only on recovery. */
    public static function advance(MarketplaceStockGateway $gateway,array $config,array $target,\Closure $checkpoint,int $deadline):array
    {
        $state=$target['state']??null;
        if(!in_array($state,['ready','sending','accepted'],true)||time()>=$deadline)return $target;
        $attempted=$state!=='ready';
        try{
            $provider=$target['provider']??'';
            $price=$target['price']??null;
            if(empty($config['enabled'])||!isset(MarketplaceStockJob::CHANNELS[$provider])||$provider==='shopify'||
                !is_int($price)||$price<1||$price>999999999999||(!$attempted&&isset($target['receipt'])))throw new \DomainException();
            foreach(['sku','remote','listing'] as $field)StockGatewayReceipt::code($target[$field]??null);
            if($provider==='idefix'){
                if(!$attempted&&($config['_idefixWriteApproved']??false)!==true)throw new \DomainException();
                $config['_requireOpenListing']=true;
            }
            if($state==='accepted'||isset($target['receipt'])){
                $status=self::receipt($gateway,$config,$target,$deadline);
                if(in_array($status,['pending','waiting'],true))return $target;
                if($status==='failed')return array_replace($target,['state'=>'blocked']);
                if($status!=='done')throw new \DomainException();
            }
            if(time()>=$deadline)return $target;
            $offer=MarketplaceStockJob::read($gateway,$config,$target['sku'],$target['remote'],$deadline);
            $current=$offer['salePriceCents']??null;
            if(!self::matches($target,$offer)||!is_int($current)||$current<1)throw new \DomainException();
            $quantity=StockGatewayReceipt::quantity($offer['quantity']??null);
            if($attempted){
                // Concurrent orders may have changed quantity. Never write the old stock back.
                $target['quantityAfter']=$quantity;
                $target['quantityChanged']=isset($target['quantityBefore'])?$target['quantityBefore']!==$quantity:null;
            }
            $published=$current===$price;
            $configured=$provider!=='amazontr'||($offer['configuredPriceCents']??null)===$price;
            if($attempted&&$configured&&$gateway instanceof AmazonTurkeyStockGateway){
                $published=$gateway->publishedPrice($config,$target['sku'],$deadline)===$price;
            }
            if($published&&$configured)return array_replace($target,['state'=>'verified']);
            $from=$target['from']??null;
            if($attempted){
                // Allow a completed upload to propagate, but never overwrite a third price.
                $window=match($provider){'amazontr'=>3600,'ciceksepeti'=>16200,'pazarama'=>14400,default=>1800};
                if($state==='accepted'&&($current===$from||($provider==='amazontr'&&$configured))&&
                    time()-($target['sentAt']??time())<$window)return $target;
                throw new \DomainException();
            }
            if($current!==$from||!is_callable([$gateway,'submitPrice']))throw new \DomainException();
            self::checkPlan($target,$offer);
            if(time()>=$deadline)return $target;
            $target['quantityBefore']=$quantity;
            $target['sentAt']=time();
            $target['state']='sending';
            if($checkpoint($target)===false||time()>=$deadline)throw new \DomainException();
            $attempted=true;
            $receipt=$gateway->submitPrice($config,$offer,$price,$deadline);
            if(!is_string($receipt)||trim($receipt)==='')throw new \DomainException();
            $target['receipt']=$receipt;
            $target['state']='accepted';
        }catch(\Throwable $error){
            if($state==='accepted'&&$error instanceof MarketplaceStockFailure&&$error->retryable)return $target;
            $target['state']=$attempted?'uncertain':'blocked';
        }
        return $target;
    }
}
