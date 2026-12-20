<?php
declare(strict_types=1);
namespace Omnigo;

/** Display-only catalogue coverage. Never links products or changes quantities. */
final class InventoryMarketplaceAvailability
{
 public function __construct(private Database $db){}
 public function forProducts(int $company,array $products,array $snapshots,array $sales,?array $verifiedCoverage=null,?array $verifiedCutoffs=null):array
 {
  if(!$products)return [];
  $catalogs=[];
  if($verifiedCoverage===null){
   $jobs=$this->db->all("SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=? AND provider<>'shopify'",[$company]);
   $now=time();
   $traditional=array_values(array_intersect(array_column($jobs,'provider'),InventoryCatalogPage::SUPPORTED));
   $proof=(new IntegrationImportCatalogSummary($this->db))->sources($company,$traditional,$now);
   foreach($jobs as $row){
    $provider=$row['provider'];
    $complete=isset(MarketplaceStockJob::DIRECT_WRITES[$provider])
     ?MarketplaceStockJob::writeScope($this->db,$company,$provider)&&MarketplaceStockJob::directCatalogRead($this->db,$company,$provider,$now)['complete']
     :(($proof[$provider]['state']??null)==='verified');
    $catalogs[InventoryCatalogPage::LABELS[$provider]??$provider]=[...$row,'complete'=>$complete];
   }
  }else{
   $catalogs=array_column($verifiedCoverage,null,'name');
  }
  $candidateProducts=$products;
  if($verifiedCoverage!==null){
   // Identifier matching can only change a ready cell with no attached source.
   $ready=array_filter($catalogs,static fn(array $catalog):bool=>!empty($catalog['ready']));
   $candidateProducts=array_filter($products,static function(array $product)use($snapshots,$ready):bool{
    $missing=$ready;
    foreach($snapshots[$product['product_key']]??[] as $source){
     if(($source['catalogPresent']??true)!==false)unset($missing[$source['provider']]);
    }
    return $missing!==[];
   });
  }
  $candidates=$candidateProducts?$this->candidates($company,$candidateProducts,$catalogs,$verifiedCoverage!==null,$verifiedCutoffs):[];
  $result=[];foreach($products as $p){$key=$p['product_key'];$groups=[];foreach($snapshots[$key]??[] as $source)if(($source['catalogPresent']??true)!==false)$groups[$source['provider']][]=$source;
   $providers=array_values(array_unique([...array_keys($catalogs),...array_keys($groups),...array_column($sales[$key]??[],'provider')]));
   foreach($providers as $provider){$candidate=isset($candidates[$key][$provider]);
    $result[$key][]=self::state($provider,$groups[$provider]??[],$catalogs[$provider]??[],$candidate,$verifiedCoverage!==null);
   }
  }return $result;
 }
 /** Treat confirmed catalogue identifiers as candidates without assigning the listing. */
 private function candidates(int $company,array $products,array $catalogs,bool $verifiedCoverage,?array $verifiedCutoffs):array
 {
  $skuKeys=[];$barcodeKeys=[];$barcodeVariants=[];
  foreach($products as $product){
   $key=$product['product_key'];$sku=InventoryLiveSkuIdentity::normalize($product['sku']);
   if($sku!=='')$skuKeys[$sku][]=$key;
   $barcode=InventoryProductMatch::barcode(trim((string)($product['barcode']??'')));
   if($barcode==='')continue;
   $barcodeKeys[$barcode][]=$key;
   foreach([8,12,13,14] as $length){
    $variant=substr($barcode,-$length);
    if(InventoryProductMatch::barcode($variant)===$barcode)$barcodeVariants[$variant]=$variant;
   }
  }
  $matches=[];$parameters=[];
  if($skuKeys){
   $slots=implode(',',array_fill(0,count($skuKeys),'?'));
   $matches[]="UPPER(TRIM(l.sku)) IN ($slots)";
   array_push($parameters,...array_keys($skuKeys));
  }
  $barcodeFields=['sourceBarcode','catalogBarcode','metadataBarcode','barcode'];
  if($barcodeVariants){
   $slots=implode(',',array_fill(0,count($barcodeVariants),'?'));
   foreach($barcodeFields as $field){
    $value="JSON_EXTRACT(CASE WHEN JSON_VALID(l.evidence) THEN l.evidence END,'$.$field')";
    if($this->db->mysql())$value="JSON_UNQUOTE($value)";
    $matches[]="TRIM($value) IN ($slots)";
    array_push($parameters,...array_values($barcodeVariants));
   }
  }
  if(!$matches||!$catalogs)return [];
  $now=time();$candidates=[];
  $cutoffs=$verifiedCutoffs===null?InventoryMarketplaceFilter::cutoffs($this->db,$company,array_keys($catalogs))
      :array_intersect_key($verifiedCutoffs,$catalogs);
  [$presence,$seen]=InventoryMarketplaceFilter::presentWhere($cutoffs,'l');
  $conditions=implode(' OR ',$matches);
  $rows=$this->db->all("SELECT l.sku,l.provider,l.evidence,l.observed_at FROM inventory_listings l WHERE l.company_id=?
    AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%' AND l.observed_at>=? AND ($conditions) $presence",
    [$company,gmdate('Y-m-d\TH:i:s',$now-7200),...$parameters,...$seen]);
  foreach($rows as $row){
   $provider=$row['provider'];$catalog=$catalogs[$provider]??[];
   if(!self::freshCandidate($catalog,$row['observed_at'],$now,$verifiedCoverage))continue;
   $evidence=json_decode($row['evidence'],true)?:[];
   if(!empty($evidence['catalogRemoved'])||!empty($evidence['deleted']))continue;
   $keys=$skuKeys[InventoryLiveSkuIdentity::normalize($row['sku'])]??[];
   foreach($barcodeFields as $field){
    $gtin=InventoryProductMatch::barcode(trim((string)($evidence[$field]??'')));
    array_push($keys,...($barcodeKeys[$gtin]??[]));
   }
   foreach($keys as $key)$candidates[$key][$provider]=true;
  }
  // A recent identity conflict is evidence of an offer but cannot refresh its stock snapshot.
  $keys=array_column($products,'product_key');
  $slots=implode(',',array_fill(0,count($keys),'?'));
  $reviews=$this->db->all("SELECT product_key,payload,created FROM inventory_change_events
    WHERE company_id=? AND state='catalog_review' AND product_key IN ($slots) AND created>=?",
    [$company,...$keys,gmdate('c',$now-7200)]);
  foreach($reviews as $review){
   $payload=json_decode($review['payload'],true)?:[];$provider=$payload['provider']??'';
   if(is_string($provider)&&self::freshCandidate($catalogs[$provider]??[],$review['created'],$now,$verifiedCoverage))
    $candidates[$review['product_key']][$provider]=true;
  }
  return $candidates;
 }
 private static function freshCandidate(array $catalog,string $observed,int $now,bool $verifiedCoverage):bool
 {
  $observation=strtotime($observed);
  if($observation===false||$observation>$now+300)return false;
  if($verifiedCoverage){
   $cutoff=strtotime($catalog['since']??'');
   return !empty($catalog['ready'])&&$cutoff!==false&&$observation>=$cutoff;
  }
  return empty($catalog['error'])&&strtotime($catalog['last_success']??'')>=$now-1800&&$observation>=$now-1800;
 }
 public static function state(string $provider,array $sources,array $catalog,bool $candidate=false,bool $verifiedCoverage=false):array
 {
  $checked=$catalog['last_success']??$catalog['checkedAt']??null;
  $fresh=$verifiedCoverage?($catalog['ready']??false):($checked&&strtotime($checked)>=time()-1800&&empty($catalog['error']));
  $status='unknown';$detail='Güncel katalog veya satış durumu henüz doğrulanamadı.';
  if($fresh&&$sources){$current=$verifiedCoverage?$sources:array_values(array_filter($sources,fn($s)=>strtotime($s['observedAt']??'')>=time()-1800&&in_array($s['health']??'', ['current','unknown'],true)));
   if(array_filter($current,fn($s)=>($s['saleActive']??null)===true)){$status='active';$detail='Pazaryeri ürünü satışa açık olarak bildiriyor.';}
   elseif(count($current)===count($sources)&&!array_filter($current,fn($s)=>($s['saleState']??null)!=='depleted')){$status='depleted';$detail='Pazaryeri ürünün stok nedeniyle satışta olmadığını bildiriyor.';}
   elseif(count($current)===count($sources)&&!array_filter($current,fn($s)=>($s['saleActive']??null)!==false)){$status='closed';$detail='Ürün tanımlı; pazaryeri satışa kapalı olarak bildiriyor.';}
   elseif($current)$detail='Ürün tanımlı; kaynak satışa açık/kapalı bilgisini doğrulamıyor.';
  }elseif($fresh&&!$sources&&($candidate||($catalog['complete']??!$verifiedCoverage))){
   $status=$candidate?'unmatched':'not_found';
   $detail=$candidate?'Stok kodu veya barkoduyla eşleşebilecek bir katalog kaydı var; ürün eşleşmesi kontrol edilmeli.':'Son tamamlanan satıcı kataloğunda bu ürünle eşleşen ilan yok.';
  }
  $labels=['active'=>'Satışa açık','closed'=>'Satışa kapalı','depleted'=>'Stoğu Tükenen','unmatched'=>'Eşleşme bekliyor','not_found'=>'Pazaryerinde tanımlı değil','unknown'=>'Kontrol bekliyor'];
  if($provider===DirectMarketplaceTransfers::LABELS['mediamarkt']&&$status==='not_found'){
   $labels['not_found']='Satıcı teklifi bulunamadı';
   $detail='Son MediaMarkt teklif listesinde bu karta bağlı teklif bulunamadı. Ürün MediaMarkt kataloğunda kayıtlı olabilir.';
  }
  return ['provider'=>$provider,'status'=>$status,'label'=>$labels[$status],'detail'=>$detail,'checkedAt'=>$checked];
 }
}
