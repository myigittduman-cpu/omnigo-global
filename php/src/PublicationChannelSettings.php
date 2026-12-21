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

    /** Software support is independent of the store grant and of any individual offer. */
    private static function rules(string $provider):array
    {
        $priceRule=match($provider){
            'hepsiburada'=>'Satıcı kodu ile Hepsiburada kodu eşleşmeli.',
            'pazarama'=>'Satış fiyatı, doğrulanan liste fiyatını aşamaz.',
            'n11','trendyol'=>'Satış fiyatı liste fiyatını aşarsa liste fiyatı da yükselir.',
            'pttavm'=>'KDV dahil fiyat ve varsa net fiyat 1 TL üzeri olmalı.',
            'idefix'=>'Bağlantıya özel yazma onayı ve pozitif fiyat gerekli.',
            'koctas'=>'Tek fiyat planı gerekli. Kademeli fiyat desteklenmez.',
            'amazontr'=>'Satıcı gönderimli, tek TL fiyatı olan bir teklif gerekli.',
            'mediamarkt','teknosa'=>'Promosyonsuz, tek temel fiyat gerekli.',
            'ciceksepeti'=>'Tek aktif kayıt ve pozitif satış fiyatı gerekli.',
        };
        $media=match($provider){
            'hepsiburada'=>'Yeni üründe 1–8 görsel',
            'n11'=>'1–10 görsel veya katalog görselleri',
            'koctas'=>'Eşleşen ürünün katalog görselleri',
            'amazontr'=>'Ürün tipine göre 1 ana ve en çok 8 ek görsel',
            'mediamarkt','teknosa'=>'Kategoriye göre 1–12 görsel',
            'ciceksepeti'=>'İlk '.DirectListingPublication::CICEK_IMAGE_LIMIT.' görsel',
            'trendyol','pazarama','pttavm','idefix'=>'1–8 görsel',
        };
        $toggle=in_array($provider,['hepsiburada','pttavm','n11','pazarama','amazontr'],true);
        return compact('priceRule','media','toggle');
    }

    /** File acceptance and sale approval are separate outcomes. */
    private static function hepsiburadaStatus(?string $check):array
    {
        return match($check){
            null,'verified'=>[true,''],
            'accepted'=>[true,'Ürün dosyası kabul edildi. Satış onayı ayrıca izlenir.'],
            'unverified'=>[null,'İlk onaylı gönderimle izin kontrol edilecek.'],
            'denied'=>[false,'Yeni ürün izni reddedildi.'],
            'pending'=>[false,'Yeni ürün sonucu bekleniyor.'],
            default=>[false,'İlk onaylı gönderimle izin kontrol edilecek.'],
        };
    }

    public static function missingAccess(string $provider):string
    {
        return match($provider){
            'idefix'=>'İlan için bağlantı testi, stok ve fiyat için ayrıca İdefix eş zamanlı bağlantı onayı gerekiyor.',
            'amazontr'=>'Yeni ürün için bağlantı testi gerekiyor. Mevcut ASIN için satış onayı ayrıca değerlendirilir.',
            'mediamarkt','teknosa'=>'Ürün ve teklif gönderimi için bu mağazanın bağlantı testi onayı eksik.',
            'koctas'=>'Katalogdaki ürünü satışa açmak için EAN eşleşmesi ve bu bağlantının gönderim onayı gerekiyor.',
            default=>'Bu mağaza bağlantısının ilan gönderim onayı eksik.',
        };
    }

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
        $evidence=PublicationOperationEvidence::read($this->db,$company);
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
                        [$listing,$issue]=self::hepsiburadaStatus($verification['import']??null);
                    }
                }
                $states=$history[$provider][$version]??[];
                if($provider==='koctas'&&$listing&&($evidence[$provider]['offer']??null)==='unverified'&&
                    (MarketplacePublicationAccess::read($this->db,$company,$provider)['basis']??null)===KoctasOfferGrant::BASIS){
                    $evidence[$provider]['offer']='verified';
                }
                if(!$listing&&$issue==='')$issue=$ready?'Yeni ürün onayı doğrulanmadı.':'Gönderim kuyruğu hazır değil.';
            }catch(\Throwable $error){
                $issue='Bağlantı ayarları doğrulanamadı.';
                $stock=$listing=false;
                error_log('Publication settings '.$provider.' '.get_class($error));
            }
            if(!$listing&&$listing!==null&&($issue==='Yeni ürün onayı doğrulanmadı.'||str_contains($issue,'omnigo_dev için'))){
                $issue=self::missingAccess($provider);
            }
            $result[]=['evidence'=>$evidence[$provider]??(object)[],'provider'=>$provider,'label'=>$label,'mode'=>self::MODES[$provider],'identity'=>$identity,
                'stock'=>$stock,'listing'=>$listing,'states'=>(object)$states,'issue'=>$issue,...self::rules($provider)];
        }
        return ['channels'=>$result];
    }
}
