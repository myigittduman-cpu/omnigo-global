<?php
declare(strict_types=1);
namespace Omnigo;

/**
 * Certify only in-stock, active Mirakl offers. Unseen closed offers do not
 * create cards, so this must never certify absence, removal or a new listing.
 */
final class MiraklActiveOffers
{
    public static function recordPage(array &$state,array $response,array $batch,int $page,string $shopId):void
    {
        $total=(int)$response['total_count'];
        $offset=$page*DirectMarketplaceReadClient::PAGE_SIZE;
        $draft=$page===0?['total'=>$total,'offers'=>[]]:($state['catalogActiveDraft']??null);
        unset($state['catalogActiveDraft']);
        if(!$batch['next'])unset($state['catalogActiveCoverage']);
        $valid=$draft!==null&&$draft['total']===$total&&count($draft['offers'])===$offset
            &&count($batch['items'])===min(DirectMarketplaceReadClient::PAGE_SIZE,$total-$offset);
        foreach($batch['items'] as $index=>$item){
            $raw=$response['offers'][$index];
            if(isset($raw['shop_id'])&&(string)$raw['shop_id']!==$shopId)throw new SyncFailure(422);
            if(!$valid)continue;
            $key=hash('sha256',$item['id']);
            if(array_key_exists($key,$draft['offers'])||!is_bool($item['saleActive'])){
                $valid=false;
                continue;
            }
            $draft['offers'][$key]=null;
            if(!$item['saleActive'])continue;
            if(!is_int($item['quantity'])){$valid=false;continue;}
            if($item['quantity']===0)continue;
            $sku=trim((string)$item['sku']);
            if($sku===''||!is_int($item['offerPriceCents'])||$item['offerPriceCents']<=0){$valid=false;continue;}
            $draft['offers'][$key]=self::signature($sku,$item['quantity'],$item['offerPriceCents']);
        }
        if(!$valid)return;
        if($batch['next']){
            $state['catalogActiveDraft']=$draft;
        }elseif(count($draft['offers'])===$total){
            $active=array_filter($draft['offers']);
            $state['catalogActiveCoverage']=['startedAt'=>$state['catalogStartedAt'],'total'=>$total,
                'count'=>count($active),'digest'=>self::digest($active)];
        }
    }

    public static function signature(string $sku,int $quantity,int $priceCents):string
    {
        return hash('sha256',json_encode([$sku,$quantity,$priceCents],JSON_THROW_ON_ERROR));
    }

    /** Compare the whole visible set before applying search, pagination or price masking. */
    public static function matches(array $proof,array $offers):bool
    {
        return ($proof['count']??null)===count($offers)&&($proof['digest']??null)===self::digest($offers);
    }

    private static function digest(array $offers):string
    {
        ksort($offers,SORT_STRING);
        return hash('sha256',json_encode($offers,JSON_THROW_ON_ERROR));
    }
}
