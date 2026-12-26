<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryContentRoutes
{
    public const ROUTES=['product-content','product-configuration','product-publication','listing-brands','gallery-image','channel-templates','channel-preview','supplier-xml-preview','warehouse-reference','product-source','publication-exchange-rate'];
    public function __construct(private Database $db){}

    public function handle(string $route,int $company,string $method,array $user):never
    {
        if(($user['role']??'')!=='admin'){
            // Warehouse administration and channel template settings stay administrator-only.
            if($route==='warehouse-reference'||($route==='channel-templates'&&$method!=='GET')
                ||!CustomerPermissions::storeOperator($this->db,$user,$company))Security::admin($user);
        }
        if($route==='listing-brands'){
            if($method!=='GET')Http::fail(405,'Marka dizini yalnızca görüntülenebilir.');
            (new CustomerPermissions($this->db,$company))->require($user,'inventory','viewMarketplaceStocks');
            Http::json((new ListingBrandDirectory($this->db))->read($company,$_GET['provider']??null,$_GET['query']??null));
        }
        if($route==='publication-exchange-rate'&&$method==='GET'){
            if(!InventoryWorkflow::enabled($this->db,$company))Http::fail(404,'Bu mağazada dövizli ürün formu etkin değil.');
            $currency=$_GET['currency']??null;
            if(!is_string($currency)||!preg_match('/^[A-Z]{3}$/D',$currency))throw new \InvalidArgumentException('Para birimini seçin.');
            Http::json((new InventoryExchangeRate())->read($currency));
        }
        if($route==='warehouse-reference'&&$method==='GET'){
            $path=dirname(__DIR__).'/storage/warehouse-reference/'.$company.'.json';
            if(!is_file($path))Http::json(['reference'=>null]);
            $json=file_get_contents($path);
            if($json===false)Http::fail(503,'Depo doğrulama kaydı okunamadı.');
            try{$reference=json_decode($json,true,16,JSON_THROW_ON_ERROR);}
            catch(\JsonException){Http::fail(503,'Depo doğrulama kaydı geçersiz.');}
            Http::json(['reference'=>$reference]);
        }
        if($route==='supplier-xml-preview'&&$method==='POST')
            Http::json(['items'=>(new InventorySupplierXmlPreview($this->db))->compare($company,Http::body()['items']??null)]);
        $templates=new InventoryChannelTemplates($this->db);
        if($route==='channel-templates'){
            if($method==='GET')Http::json(['items'=>$templates->list($company,$_GET['categoryId']??null)]);
            if($method==='PUT')Http::json($templates->save($company,Http::body()));
        }
        $content=new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
        $key=$_GET['productKey']??null;
        if($route==='product-source'){
            if($method!=='POST')Http::fail(405,'Ürün bağlantısı işlemi desteklenmiyor.');
            if(!InventoryWorkflow::enabled($this->db,$company))Http::fail(404,'Bu mağazada hızlı ürün ekleme etkin değil.');
            $input=Http::body(12000,true);
            $source=new InventoryProductSource();
            if(($input['action']??null)==='preview')Http::json($source->read($input['url']??null));
            if(($input['action']??null)==='image'&&is_int($input['version']??null)&&is_string($input['uploadId']??null)){
                $card=InventoryProductContent::product($this->db,$company,$key);
                (new InventoryVisibility($this->db))->requireVisible($company,$card['product_key']);
                Http::json($content->update($company,$key,$input['version'],null,[],$source->image($input['url']??null),$input['uploadId']));
            }
            Http::fail(422,'Ürün bağlantısı işlemini kontrol edin.');
        }
        if($route==='product-publication'){
            $queue=new MarketplacePublicationQueue($this->db);
            $input=$method==='POST'?Http::body(350000,true):$_GET;
            $action=$input['action']??null;
            if($method==='GET'&&$action==='channel-settings'){
                if((new UpcomingPayoutStore($this->db))->fiesta()!==$company)Http::json(['channels'=>[]]);
                (new CustomerPermissions($this->db,$company))->require($user,'inventory','viewMarketplaceStocks');
                $card=InventoryProductContent::product($this->db,$company,$key);
                Http::json((new PublicationChannelSettings($this->db,$queue))->read($company,$card['product_key']));
            }
            if($method==='GET'&&$action==='batch-status'){
                $card=InventoryProductContent::product($this->db,$company,$key);
                Http::json((new MarketplacePublicationBatch($this->db,$queue,$content))->status($company,$card));
            }
            if($method==='POST'&&in_array($action,['batch-preview','batch-submit'],true)){
                $card=InventoryProductContent::product($this->db,$company,$key);
                Http::json((new MarketplacePublicationBatch($this->db,$queue,$content))->run($company,$card,(int)$user['id'],$input,$action==='batch-submit'));
            }
            $directProvider=$input['provider']??null;
            if(is_string($directProvider)&&in_array($directProvider,DirectListingPublication::PROVIDERS,true))
                (new DirectListingRoutes($this->db))->handle($company,InventoryProductContent::product($this->db,$company,$key),$directProvider,$method,$input,(int)$user['id']);
            $product=InventoryProductContent::product($this->db,$company,$key)['product_key'];
            if($method==='GET'){
                $provider=$_GET['provider']??'trendyol';
                if(!in_array($provider,MarketplacePublicationQueue::PROVIDERS,true))
                    throw new \InvalidArgumentException('İlan gönderim pazaryeri geçersiz.');
                if(($_GET['action']??null)==='review-match')Http::json($queue->matchDetails($company,$product,$provider));
                $action=$_GET['action']??'';
                if($provider==='hepsiburada'&&$action==='catalog-matches'){
                    (new CustomerPermissions($this->db,$company))->require($user,'inventory','viewMarketplaceStocks');
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $vault=new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
                    $config=$vault->get($company,'hepsiburada')??[];
                    Http::json((new HepsiburadaBarcodeDirectory($this->db))->forProduct($company,$config,$product));
                }
                if($provider==='n11'&&$action==='catalog-matches'){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $card=InventoryProductContent::product($this->db,$company,$product);
                    Http::json(['items'=>$queue->n11CatalogMatches($company,$card['barcode'])]);
                }
                if($action==='delivery-options'){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    Http::json((new InventoryListingDelivery($this->db))->read($company,$provider));
                }
                if($provider==='koctas'&&$action==='seller-options'){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $vault=new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
                    try{
                        $config=MarketplaceStockJob::configuration($this->db,$vault,$company,$provider);
                        if(empty($config['enabled']))throw new \DomainException('Koçtaş bağlantısı etkin değil.');
                        $shop=new KoctasListingPublication(null,MarketplaceProviderWrites::gate($this->db,$company,$provider));
                        Http::json($shop->sellerOptions($config,time()+20));
                    }catch(MarketplaceStockFailure|SyncFailure $e){
                        Http::fail(502,'Koçtaş mağaza ayarları şu anda okunamadı.');
                    }
                }
                if($provider==='trendyol'&&$action==='category-values'){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $category=$_GET['category']??null;
                    $attribute=$_GET['attribute']??null;
                    $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000]]);
                    if(!is_string($category)||!is_string($attribute)||$page===false)
                        throw new \InvalidArgumentException('Kategori özellik değeri isteği geçersiz.');
                    Http::json($queue->trendyolCategoryValues($company,$category,$attribute,$page));
                }
                if(in_array($action,['category-directory','category-tree'],true)||($action==='category-fields'&&in_array($provider,['pttavm','koctas'],true))){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $category=$_GET['category']??'';
                    $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100]]);
                    if(!is_string($provider)||!in_array($provider,['pttavm','koctas','pazarama','idefix','hepsiburada','n11'],true)||!is_string($category)||strlen($category)>120||$page===false)
                        throw new \InvalidArgumentException('Kategori isteği geçersiz.');
                    if($action==='category-tree'&&$provider!=='pttavm')throw new \InvalidArgumentException('Kategori ağacı isteği geçersiz.');
                    Http::json((new ListingCategoryDirectory($this->db))->read($company,$provider,$action,$category,$page));
                }
                if(($_GET['action']??null)==='category-fields'){
                    (new InventoryVisibility($this->db))->requireVisible($company,$product);
                    $category=$_GET['category']??null;
                    if(!is_string($category))throw new \InvalidArgumentException('Kategori kodu geçersiz.');
                    Http::json(['fields'=>$queue->categoryFields($company,$provider,$category)]);
                }
                if($provider==='trendyol'&&($_GET['action']??null)==='categories')Http::json(['items'=>$queue->trendyolCategories($company)]);
                $problem=$queue->connectionStatus($company,$provider);
                $verification=$provider==='hepsiburada'&&$problem===null?$queue->hepsiburadaVerification($company):[];
                $message=$problem;
                if($verification){
                    $message=match($verification['import']){
                        'denied'=>'Hepsiburada yeni ürün gönderimini reddetti. Mağaza bağlantısını kontrol edin.',
                        'pending'=>'İlk yeni ürün gönderimi için Hepsiburada yanıtı bekleniyor.',
                        'accepted'=>'Hepsiburada yeni ürün dosyasını kabul etti. Satış durumu ayrıca doğrulanır.',
                        'unverified'=>match($verification['fastlisting']){
                            'verified'=>'Katalog ilanı doğrulandı. Yeni ürün oluşturma izni ilk onaylı gönderimde kontrol edilir.',
                            'received'=>'Hepsiburada hızlı ilan isteğini işledi. Satışa açılış ve yeni katalog ürünü oluşturma yetkisi henüz doğrulanmadı.',
                            'denied'=>'Hepsiburada hızlı ilan isteğini reddetti. Mağaza bağlantısını kontrol edin.',
                            'pending'=>'Hepsiburada hızlı ilan sonucu bekleniyor. Yeni ürün oluşturma izni ayrıca kontrol edilir.',
                            default=>'Yeni ürün oluşturma izni ilk onaylı gönderimde kontrol edilir.',
                        },
                        default=>null,
                    };
                }
                Http::json(['ready'=>$queue->ready(),'connected'=>$problem===null&&($verification['import']??null)!=='denied',
                    'connectionMessage'=>$message,'publicationVerification'=>$verification,
                    'barcodeDirectoryAvailable'=>(bool)$verification&&
                        (new CustomerPermissions($this->db,$company))->allows($user,'inventory','viewMarketplaceStocks')&&
                        (new HepsiburadaBarcodeDirectory($this->db))->available($company),
                    'job'=>$queue->status($company,$product,$provider)]);
            }
            if($method==='POST'){
                if(($input['action']??null)==='approve-match'&&is_string($input['provider']??null))
                    Http::json($queue->approveMatch($company,$product,(int)$user['id'],$input['provider'],$input),202);
                Http::json($queue->enqueue($company,$product,(int)$user['id'],$input),202);
            }
        }
        if($route==='product-configuration'){
            if($method==='GET'){
                $configuration=$content->configuration($company,$key);
                $configuration['channels']=$templates->visibleChannels($company,$configuration['channels']);
                if(isset($_GET['sourceProvider'])||isset($_GET['targetProvider'])){
                    $policy=new CustomerPermissions($this->db,$company);
                    $policy->require($user,'inventory','viewMarketplaceStocks');
                    $policy->require($user,'inventory','viewSales');
                    $configuration['listingPrefill']=(new InventoryListingPrefill($this->db))->read(
                        $company,$key,$configuration,$_GET['sourceProvider']??null,$_GET['targetProvider']??null
                    );
                }
                Http::json($configuration);
            }
            if($method==='PUT')Http::json($content->configure($company,$key,Http::body(350000,true)));
        }
        if($route==='channel-preview'&&$method==='GET'){
            $preview=$templates->preview($company,$key,$content->read($company,$key)['descriptions']);
            Http::json(['items'=>$templates->visibleChannels($company,$preview)]);
        }
        if($route==='gallery-image'&&$method==='GET'){
            $bytes=$content->image($company,$key,$_GET['image']??null);
            header('Content-Type: image/png');header('Cache-Control: private, no-store');
            echo $bytes;exit;
        }
        if($route==='product-content'){
            if($method==='GET')Http::json($content->read($company,$key));
            if($method==='PUT'){
                $input=Http::body(350000);
                if(!is_int($input['version']??null)||!is_array($input['images']??null))throw new \InvalidArgumentException('Ürün içeriği sürümünü kontrol edin.');
                Http::json($content->update($company,$key,$input['version'],InventoryProductContent::descriptions($input['descriptions']??null),$input['images']));
            }
            if($method==='POST'){
                $file=$_FILES['image']??null;
                $version=filter_var($_POST['version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
                if($version===false||!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])||($file['size']??0)>5242880)
                    throw new \InvalidArgumentException('Yüklemek için en fazla 5 MB boyutunda bir görsel seçin.');
                $bytes=file_get_contents($file['tmp_name']);
                if(!is_string($bytes))throw new \RuntimeException('Görsel okunamadı.');
                Http::json($content->update($company,$key,$version,null,[],$bytes,$_POST['uploadId']??null));
            }
        }
        Http::fail(405,'Bu içerik işlemi desteklenmiyor.');
    }
}
