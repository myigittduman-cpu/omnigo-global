<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only per-connection capabilities. Never infer a grant from a previous job or a successful read. */
final class PublicationChannelSettings
{
    private const MODES=[
        'hepsiburada'=>'Katalog kodu veya kategoriyle ürün oluşturma',
        'trendyol'=>'Barkod ve kategori ile ilan',
        'pazarama'=>'Kategori, marka ve özelliklerle ilan',
        'n11'=>'Satıcı kodu ve kategori ile ilan',
        'pttavm'=>'Barkod, kategori ve paket desisi',
        'idefix'=>'Katalog eşleşmesi ve stok onayı',
        'koctas'=>'Katalogda EAN ile arama',
        'amazontr'=>'Mevcut ASIN için ayrı onay gerekir',
        'mediamarkt'=>'Katalog ve mağaza eşleşmesi',
        'teknosa'=>'Katalog ve mağaza eşleşmesi',
        'ciceksepeti'=>'Kategori ve en çok 5 görsel',
    ];

    public function __construct(private Database $db,private MarketplacePublicationQueue $queue){}

    public function read(int $company,string $key):array
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company||!InventoryWorkflow::enabled($this->db,$company))
            return ['channels'=>[]];
        $key=InventoryStockCard::primaryKey($this->db,$company,$key);
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $market=(new InventoryMarketplaceStatus($this->db))->card($company,$key,true)['markets']??[];
        $pilot=MarketplaceStockPilot::load();
        $enabled=MarketplaceStockJob::allowed($this->db,$pilot,$company);
        $ready=$this->queue->ready();
        $history=[];
        if($ready){
            $rows=$this->db->all('SELECT provider,connection_version,state,COUNT(*) total FROM marketplace_publications
                WHERE company_id=? GROUP BY provider,connection_version,state',[$company]);
            foreach($rows as $row)$history[$row['provider']][(int)$row['connection_version']][$row['state']]=(int)$row['total'];
        }
        $vault=new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
        $result=[];
        foreach((new InventoryChannelTemplates($this->db))->channels($company) as $channel){
            $provider=$channel['id'];
            if(!isset(self::MODES[$provider])||!MarketplaceStockJob::writeScope($this->db,$company,$provider))continue;
            $label=$channel['label'];
            $status=$market[$label]['status']??null;
            $identity=match($status){
                'active'=>'Satışa açık','closed'=>'Satışa kapalı','out_of_stock'=>'Stok yok',
                'not_found'=>'Kayıt bulunamadı',default=>'Kontrol gerekiyor',
            };
            $listing=false;$stock=false;$issue='';$states=[];
            try{
                if(in_array($provider,DirectListingPublication::PROVIDERS,true)){
                    [$config,$version]=DirectListingRoutes::connection($this->db,$company,$provider);
                    $stock=$enabled&&MarketplaceStockJob::directWriteEnabled($provider,$config);
                    $listing=$ready&&DirectListingRoutes::approved($this->db,$company,$provider,$version);
                }else{
                    $version=MarketplaceStockJob::connectionVersion($this->db,$company,$provider);
                    $config=$vault->get($company,$provider);
                    $stock=$enabled&&$version&&!empty($config['enabled'])&&match($provider){
                        'pazarama'=>MarketplaceStockJob::pazaramaEnabled($this->db,$pilot,$company),
                        'idefix'=>MarketplaceProviderWrites::idefixApproved($this->db,$company),
                        default=>true,
                    };
                    $issue=$this->queue->connectionStatus($company,$provider)??'';
                    $listing=$ready&&$issue==='';
                    if($listing&&$provider==='hepsiburada'){
                        $verification=$this->queue->hepsiburadaVerification($company);
                        $check=$verification['import']??null;
                        if($check!==null&&$check!=='verified'){
                            $issue=match($check){
                                'denied'=>'Yeni ürün izni reddedildi.',
                                'pending'=>'Yeni ürün sonucu bekleniyor.',
                                default=>'İlk onaylı gönderimle izin kontrol edilecek.',
                            };
                            $listing=$check==='unverified';
                        }
                    }
                }
                $states=$history[$provider][$version]??[];
                if(!$listing&&$issue==='')$issue=$ready?'Yeni ürün onayı doğrulanmadı.':'Gönderim kuyruğu hazır değil.';
            }catch(\Throwable $error){
                $issue='Bağlantı ayarları doğrulanamadı.';
                $stock=$listing=false;
                error_log('Publication settings '.$provider.' '.get_class($error));
            }
            $result[]=['provider'=>$provider,'label'=>$label,'mode'=>self::MODES[$provider],'identity'=>$identity,
                'stock'=>$stock,'listing'=>$listing,'states'=>(object)$states,'issue'=>$issue];
        }
        return ['channels'=>$result];
    }
}
