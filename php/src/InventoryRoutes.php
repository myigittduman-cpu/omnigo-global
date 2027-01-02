<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function handle(string $path,string $method,array $user):void
    {
        if($path==='/api/smart-prices')SmartPriceSimulation::create($this->db)->handle($this->security,$user,$method);
        if(!preg_match('#^/api/inventory(?:/(website-price|commands|history|product|products|matching|start|visibility|image|purchase-price|purchase-price-import|price-preview|local-price|product-stock|marketplace-products|marketplace-status|marketplace-changes|categories|category-assignment|'.implode('|',InventoryContentRoutes::ROUTES).'))?$#D',$path,$match))return;
        $maintenance=dirname(__DIR__).'/storage/inventory-engine-maintenance.flag';
        if($method!=='GET'&&is_file($maintenance)&&filemtime($maintenance)>time()-300)Http::fail(503,'Stok altyapısı kısa süreli bakımda. Girdiğiniz bilgileri koruyup birazdan yeniden deneyin.');
        $company=$this->security->company($user,$_GET['company']??null);
        $policy=new CustomerPermissions($this->db,$company);$policy->require($user,'inventory');
        if($method!=='GET'&&$policy->inventoryViewOnly($user))Http::fail(403,'Bu mağazada Stok Kartları yalnızca görüntülenebilir.');
        if($method!=='GET'&&in_array($match[1]??'',['products','commands','product-stock','visibility','matching','start'],true)
            &&FiestaParasutCards::protectedStock($this->db,$company))Http::fail(409,'Fiesta stok kartları Paraşüt ana deposundan yönetiliyor.');
        $operator=($user['role']??'')==='admin'||CustomerPermissions::storeOperator($this->db,$user,$company);
        try{
            if(($match[1]??'')==='website-price'){
                if($method!=='POST')Http::fail(405,'Geçersiz işlem.');
                Security::admin($user);
                if($company!==4||!FiestaParasutCards::trial(4)||!FiestaPaytrPayouts::matches($this->db,4)
                    ||!empty($user['websitePanel'])||isset($user['websiteSessionCompany']))Http::fail(403,'Fiesta yönetici yetkisi gerekiyor.');
                try{
                    $input=Http::body();
                    if(isset($input['provider']))Http::json(FiestaChannels::request($this->db,$user,$input));
                    if(isset($input['field']))Http::json(FiestaDepotCatalog::write($this->db,$user,$input,true));
                    Http::json(FiestaWebPrice::save($this->db,$user,['company'=>4,'productKey'=>$input['key']??null]+$input));
                }catch(CommerceFailure $e){Http::fail(409,$e->getMessage());}
                catch(\Throwable){Http::fail(503,'İşlem doğrulanamadı. Yeniden göndermeden önce kartı kontrol edin.');}
            }
            if(($match[1]??'')==='marketplace-products'){
                $catalogOnly=$policy->protectsLifecycle($user);
                if(!$catalogOnly)$policy->require($user,'inventory','viewMarketplaceStocks');
                if($method!=='GET')Http::fail(405,'Pazaryeri ürünleri yalnızca görüntülenebilir.');
                $prices=!$catalogOnly&&$policy->allows($user,'inventory','viewSales');
                $page=(new InventoryMarketplaceStatus($this->db))->products($company,$_GET,$prices);
                if($prices)$page=(new CompetitorOfferCache($this->db))->decorate($company,$page);
                Http::json($page);
            }
            if(in_array($match[1]??'',['marketplace-status','marketplace-changes'],true)){
                if($method!=='GET'||!CustomerPermissions::storeOverview($this->db,$user,$company))Security::admin($user);
                $policy->require($user,'inventory','viewMarketplaceStocks');
                if($method!=='GET')Http::fail(405,'Pazaryeri durumları yalnızca görüntülenebilir.');
                if($match[1]==='marketplace-changes'){
                    $changes=new InventoryMarketplaceChanges($this->db);
                    Http::json($changes->listing($company,$_GET,$policy->allows($user,'inventory','viewSales')));
                }
                Http::json((new InventoryMarketplaceStatus($this->db))->listing($company,$_GET));
            }
            if(in_array($match[1]??'',InventoryContentRoutes::ROUTES,true))(new InventoryContentRoutes($this->db))->handle($match[1],$company,$method,$user);
            if(in_array($match[1]??'',['categories','category-assignment'],true)){
                if(!$operator&&$method==='GET'&&$match[1]==='categories'&&($policy->protectsLifecycle($user)||CustomerPermissions::storeOverview($this->db,$user,$company))){
                    $policy->require($user,'inventory');
                    Http::json(['items'=>(new InventoryCategories($this->db))->list($company),'channels'=>[]]);
                }
                if(!$operator)Security::admin($user);
                $categories=new InventoryCategories($this->db);
                if($match[1]==='categories'){
                    if($method==='GET'){
                        $channels=($company===1||InventoryWorkflow::enabled($this->db,$company))?(new InventoryChannelTemplates($this->db))->visibleChannels($company):[];
                        Http::json(['items'=>$categories->list($company,$channels),'channels'=>$channels]);
                    }
                    if($method==='PUT')Http::json($categories->save($company,Http::body()));
                }else{
                    if($method==='GET')Http::json(['items'=>$categories->list($company),'assignment'=>$categories->assignment($company,$_GET['productKey']??null)]);
                    if($method==='PUT')Http::json($categories->assign($company,Http::body()));
                }
                Http::fail(405,'Bu kategori işlemi desteklenmiyor.');
            }
            if(($match[1]??'')==='product-stock'){
                if($method==='GET'&&FiestaParasutCards::protectedStock($this->db,$company))
                    Http::fail(404,'Ürün kartı stok kaydı bulunamadı.');
                $stock=new InventoryProductStock($this->db);
                if($method==='POST')Http::json($stock->save($company,Http::body(),$user));
                if($method==='GET')Http::json($stock->status($company,$_GET['requestId']??null,$user));
                Http::fail(405,'Bu stok işlemi desteklenmiyor.');
            }
            if(($match[1]??'')==='local-price'){
                Security::admin($user);
                if($method==='POST')Http::fail(409,'Satış fiyatını güncel ürün kartından pazaryerine göndererek kaydedin.');
                Http::fail(405,'Bu fiyat işlemi desteklenmiyor.');
            }
            if(($match[1]??'')==='product'&&$method==='GET'){
                if(!is_string($_GET['productKey']??null))throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
                if(FiestaParasutCards::protectedStock($this->db,$company)){
                    if(!$operator)Http::fail(403,'Bu mağazada ürün yönetimi yetkiniz yok.');
                    $key=$_GET['productKey'];
                    if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
                    try{$detail=$this->warehouseProduct($key,$user,$policy);}
                    catch(HttpError $e){throw $e;}
                    catch(\Throwable){Http::fail(503,'Paraşüt ana depo kartı doğrulanamadı.');}
                    Http::json($detail);
                }
                Http::json((new InventoryProductWorkspace($this->db))->read($company,$_GET['productKey'],$user));
            }
            if(($match[1]??'')==='price-preview'){
                $policy->require($user,'inventory','viewPurchasePrice');
                $policy->require($user,'inventory','editPurchasePrice');
                $workspace=new InventoryPricePreviewWorkspace($this->db);
                if($method==='GET')Http::json($workspace->get($company,$_GET['productKey']??null));
                if($method==='POST')Http::json($workspace->save($company,Http::body()));
            }
            if(($match[1]??'')==='purchase-price'&&$method==='POST'){$policy->require($user,'inventory','editPurchasePrice');Http::json((new InventoryPurchasePrices($this->db))->save($company,Http::body(),$user));}
            if(($match[1]??'')==='purchase-price-import'){
                if(!$operator)Security::admin($user);
                $import=new InventoryPurchaseImport($this->db);
                $id=$_GET['importId']??null;
                if($method==='GET'&&isset($_GET['query']))Http::json($import->search($company,$id,$_GET['query'],$user));
                if($method==='GET')Http::json($import->read($company,$id,$user));
                if($method==='POST'&&$id===null)Http::json($import->preview($company,Http::body(4194304,associative:true),$user),201);
                if($method==='POST')Http::json($import->apply($company,$id,Http::body(associative:true),$user));
                Http::fail(405,'Bu alış fiyatı aktarımı işlemi desteklenmiyor.');
            }
            if(($match[1]??'')==='image'){
                (new InventoryImageRoutes($this->db))->handle($company,$method,$user);
            }
            if(($match[1]??'')==='start'&&$method==='POST'){
                Security::admin($user);$input=Http::body();
                if(!is_int($input['profileVersion']??null))throw new \InvalidArgumentException('Müşteri ayarlarını yenileyin.');
                Http::json((new InventoryActivation($this->db,new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key')))->start($company,(int)$user['id'],$input['profileVersion']),202);
            }
            if($method==='GET'&&!isset($match[1])){
                $parasutReady=$company===4&&FiestaParasutBridge::installed($company)&&FiestaPaytrPayouts::matches($this->db,$company);
                if(!$parasutReady&&FiestaParasutCards::protectedStock($this->db,$company))
                    Http::fail(503,'Paraşüt bağlantısı doğrulanamadı. Stok kartları geçici olarak kullanılamıyor.');
                if(($_GET['detail']??'')==='profit-estimate'){
                    Security::admin($user);
                    Http::json((new InventoryProfitEstimate($this->db))->listing($company,$_GET));
                }
                if(($_GET['detail']??'')==='sku-conflicts'){
                    Http::json(['items'=>[]]);
                }
                $filter=(string)($_GET['filter']??'stocked');
                if(!$operator&&$filter==='removed')Security::admin($user);
                $flags=CustomerSensitiveVisibility::flags($this->db,$user,$company,'inventory');
                if($parasutReady){
                    $source=FiestaParasutInventory::local();
                    $request=$_GET;
                    // The common controller starts with "stocked". Open the entire ERP catalog first.
                    $request['filter']=match($filter){'positive'=>'stocked','review','depleted','warehouse','archived','missing','negative'=>$filter,default=>'all'};
                    if(!$source->enabled($company))Http::fail(503,'Paraşüt ana depo okuması henüz hazır değil.');
                    $caps=InventoryPermissionPolicy::capabilities($policy,$user);
                    try{$data=$source->listing($company,$request,!empty($caps['viewPurchasePrice']));}
                    catch(CommerceFailure $e){Http::fail(503,$e->getMessage());}
                    foreach(['editPurchasePrice','recordStoreSale','editStock'] as $action)$caps[$action]=false;
                    $data=CustomerSensitiveVisibility::redact(InventoryPermissionPolicy::listing($data,$caps),$flags);
                    $data['sensitiveVisibility']=$flags;
                    $data['newProductWorkflow']=$data['marketplaceManagement']=$data['channelPricePreview']=false;
                    $data['connectionImports']=[];
                    if(($user['role']??'')==='admin'&&empty($user['websitePanel'])&&!isset($user['websiteSessionCompany'])){
                        try{FiestaCardEditor::attach($this->db,$source->snapshot(),$data);}
                        catch(\Throwable){error_log('Fiesta edit options unavailable.');}
                    }
                    Http::json($data);
                }


                $categoryIds=[];
                if(isset($_GET['stockCategory'])){
                    if(!$operator&&!$policy->protectsLifecycle($user))Security::admin($user);
                    $categoryIds=(new InventoryCategories($this->db))->subtree($company,$_GET['stockCategory']);
                }
                $data=(new InventoryRead($this->db))->listing($company,(string)($_GET['query']??''),(int)($_GET['page']??0),$filter,(string)($_GET['provider']??''),(int)($_GET['pageSize']??10),(string)($_GET['category']??''),(string)($_GET['sort']??'stable'),$flags,$categoryIds);
                $data['activation']=(new InventoryActivation($this->db,new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key')))->state($company);
                $data['connectionImports']=($user['role']??'')==='admin'?(new IntegrationImportRuns($this->db))->listing($company):[];
                $data=CustomerSensitiveVisibility::redact(InventoryPermissionPolicy::listing($data,InventoryPermissionPolicy::capabilities($policy,$user)),$flags);
                $data['channelPricePreview']=$data['capabilities']['editPurchasePrice']
                    && (new InventoryPricePreviewWorkspace($this->db))->enabled($company);
                $data['sensitiveVisibility']=$flags;
                $data['newProductWorkflow']=$operator&&InventoryWorkflow::enabled($this->db,$company);
                $stockPolicy=new MarketplaceStockPolicy($this->db);
                $data['marketplaceManagement']=$operator&&$stockPolicy->enabled($company);
                $targets=$data['marketplaceManagement']&&empty($data['settings']['marketplaceStockReadOnly'])
                    ?(new MarketplaceStockQueue($this->db,$stockPolicy))->targets($company,array_column($data['items'],'key')):[];
                foreach($data['items'] as &$item){$item['sensitiveVisibility']=$data['sensitiveVisibility'];if($data['marketplaceManagement'])$item['marketplaceStockTargets']=$targets[$item['key']]??[];}unset($item);
                Http::json($data);
            }
            if(($match[1]??'')==='products'&&$method==='POST'){
                if(!$operator)Security::admin($user);
                Http::json((new InventoryManual($this->db))->create($company,Http::body(associative:true),(int)$user['id']),201);
            }
            if(($match[1]??'')==='visibility'&&$method==='POST'){
                if(!$operator)Security::admin($user);
                Http::json((new InventoryVisibility($this->db))->change($company,Http::body(),(int)$user['id']));
            }
            if(($match[1]??'')==='matching'&&$method==='POST'){
                if(!$operator)Security::admin($user);$input=Http::body();
                if(!is_string($input['productKey']??null)||!is_array($input['providers']??null))throw new \InvalidArgumentException('Ürün ve pazaryerlerini kontrol edin.');
                Http::json((new InventoryMatching($this->db))->request($company,$input['productKey'],$input['providers']),202);
            }
            if(($match[1]??'')==='commands'){
                if($method==='POST'){
                    $input=Http::body();InventoryProductStock::requireSaleCommand($input,$user);$policy->require($user,'inventory',InventoryPermissionPolicy::commandAction($input));
                    if(($input['mode']??'')==='store_return')$policy->require($user,'visibility','viewReturns');
                    $result=(new InventoryCommands($this->db))->submit($company,$input,(int)$user['id']);
                    if($result['state']==='pending')$result=(new InventoryCommandCompletion($this->db))->finish($company,$result['requestId']);
                    Http::json($result,$result['state']==='pending'?202:200);
                }
                if($method==='GET'){
                    if(FiestaParasutCards::protectedStock($this->db,$company))Http::fail(404,'Stok kaydı bulunamadı.');
                    $row=$this->db->one('SELECT state,result,mode,actor_id FROM inventory_commands WHERE company_id=? AND request_id=?',[$company,(string)($_GET['requestId']??'')]);
                    if(!$row)Http::fail(404,'Stok kaydı bulunamadı.');
                    $policy->require($user,'inventory',InventoryPermissionPolicy::commandAction($row));
                    if(($user['role']??'')!=='admin'&&(int)$row['actor_id']!==(int)$user['id'])Http::fail(403,'Bu stok işlemi başka bir kullanıcıya ait.');
                    Http::json(['state'=>$row['state'],'result'=>$row['result']?json_decode($row['result'],true,32,JSON_THROW_ON_ERROR):null]);
                }
            }
            if(($match[1]??'')==='history'&&$method==='GET'){
                $policy->require($user,'inventory','viewMovements');
                $stockPolicy=new MarketplaceStockPolicy($this->db);$marketplace=$operator&&$stockPolicy->option($company)!==null;
                $through=($_GET['to']??'')!==''?Validation::date($_GET['to']):null;
                $flags=CustomerSensitiveVisibility::flags($this->db,$user,$company,'inventory',$through);
                $history=(new InventoryHistory($this->db))->listing($company,(string)($_GET['productKey']??''),(string)($_GET['from']??''),(string)($_GET['to']??''),(string)($_GET['before']??''),$flags,$marketplace,isset($_GET['page'])?(int)$_GET['page']:null,(int)($_GET['pageSize']??50));
                Http::json([...$history,'marketplaceManagement'=>$marketplace&&!FiestaParasutCards::protectedStock($this->db,$company)&&$stockPolicy->enabled($company)]);
            }
            Http::fail(405,'Bu stok işlemi desteklenmiyor.');
        }catch(\InvalidArgumentException $e){Http::fail(400,$e->getMessage());}
        catch(\OutOfBoundsException $e){Http::fail(404,$e->getMessage());}
        catch(\DomainException $e){Http::fail(409,$e->getMessage());}
    }

    /** A saved URL must not resolve through a legacy alias or a barcode-only offer. */
    private function warehouseProduct(string $key,array $user,CustomerPermissions $policy):array
    {
        if(!FiestaParasutCards::trial(4)||!FiestaPaytrPayouts::matches($this->db,4))
            Http::fail(503,'Paraşüt bağlantısı doğrulanamadı.');
        $snapshot=FiestaParasutInventory::local()->snapshot();
        if(!FiestaParasutInventory::current($snapshot,time())||empty($snapshot['warehouse']))
            Http::fail(503,'Paraşüt ana depo kaydı güncel değil.');
        $card=$snapshot['rows'][$key]??null;
        if(!$card||($card['key']??null)!==$key||($card['archived']??null)!==false||
            $key!==hash('sha256','fiesta:parasut:'.FiestaParasutCatalogPlan::id($card['parasutId']??null))||
            (FiestaParasutInventory::skuIndex($snapshot['rows'])[$card['sku']]??null)!==$key||
            (new InventoryVisibility($this->db))->removed(4,$key))
            Http::fail(404,'Stok kartı bulunamadı.');
        $flags=CustomerSensitiveVisibility::flags($this->db,$user,4,'inventory');
        $caps=InventoryPermissionPolicy::capabilities($policy,$user);
        foreach(['editPurchasePrice','recordStoreSale','editStock'] as $action)$caps[$action]=false;
        $quantity=($card['inWarehouse']??null)===true&&is_int($card['quantity']??null)?$card['quantity']:null;
        $item=['key'=>$key,'title'=>$card['title'],'sku'=>$card['sku'],'barcode'=>$card['barcode'],
            'quantity'=>$quantity,'storeQuantity'=>$quantity,'stockQuantity'=>$quantity,'totalQuantity'=>$quantity,
            'marketplaceQuantity'=>null,'updated'=>gmdate('c',$snapshot['time']),'imageUrl'=>'','version'=>0,
            'pending'=>false,'removed'=>false,'sensitiveVisibility'=>$flags,'localPrices'=>[],'listedOn'=>[],
            'marketplaceStocks'=>[],'marketplaceIdentifiers'=>[],'markets'=>[],
            'purchasePriceCents'=>$snapshot['prices'][$key]['purchaseCents']??null];
        if(!empty($caps['viewMarketplaceStocks'])){
            $providers=(new InventoryStatusCoverage($this->db))->homeConnected(4);
            $links=FiestaParasutInventory::links($this->db,$snapshot,array_values($providers),[$key]);
            foreach($links[$key]??[] as $name=>$link){
                $item['listedOn'][]=$name;
                $item['marketplaceStocks'][]=['provider'=>$name,'sku'=>$link['sku'],'quantity'=>null,
                    'observedAt'=>null,'health'=>'unknown','saleActive'=>null];
                $item['marketplaceIdentifiers'][]=['provider'=>$name,'sku'=>$link['sku'],'barcode'=>null,
                    'ean'=>null,'gtin'=>null,'catalogId'=>null];
            }
        }
        $data=CustomerSensitiveVisibility::redact(InventoryPermissionPolicy::listing(['items'=>[$item]],$caps),$flags);
        return ['item'=>$data['items'][0],'settings'=>['mode'=>'parasut','marketplaceStockReadOnly'=>true],
            'capabilities'=>$caps,'marketplaceResults'=>false,'marketplaceEditing'=>false];
    }
}
