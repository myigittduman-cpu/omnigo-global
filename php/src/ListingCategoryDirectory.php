<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only marketplace taxonomy for the store selected in the product editor. */
final class ListingCategoryDirectory
{
    public function __construct(private Database $db){}

    public function read(int $company,string $provider,string $action,string $category,int $page):array
    {
        $config=(new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'))->get($company,$provider)??[];
        if(empty($config['enabled']))throw new \DomainException('Pazaryeri bağlantısı etkin değil.');
        $deadline=time()+20;
        $http=new StockGatewayHttp();
        $get=static fn(string $url,array $headers)=>$http->request('GET',$url,$headers,null,$deadline);
        if($provider==='pttavm'){
            if($category!==''&&!ctype_digit($category))throw new \InvalidArgumentException('PTT AVM kategori kodu sayısal olmalıdır.');
            if($action==='category-tree'){
                $result=$get('https://integration-api.pttavm.com/api/v1/categories/category-tree?parent_id=0',
                    ['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'Content-Type: application/json','X-Correlation-Id: '.bin2hex(random_bytes(16))]);
                if(($result['success']??false)!==true||!is_array($result['category_tree']??null)||!$result['category_tree'])
                    throw new MarketplaceStockFailure();
                return ['items'=>self::leaves($result['category_tree'],'children')];
            }
            $root=$category==='';
            $result=$get('https://integration-api.pttavm.com/api/v1/categories/'.($root?'main':$category),
                ['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'Content-Type: application/json','X-Correlation-Id: '.bin2hex(random_bytes(16))]);
            if(($result['success']??false)!==true||(!$root&&(string)($result['category']['id']??'')!==$category))throw new MarketplaceStockFailure();
            $rows=$root?$result['main_category']:$result['category']['children'];
            if(!is_array($rows))throw new MarketplaceStockFailure();
            if($action==='category-fields'){
                if($root||$rows)throw new \DomainException('PTT AVM için en alt kategoriyi seçin.');
                return ['fields'=>[],'notice'=>$result['category']['name'].' · En alt kategori doğrulandı. PTT AVM kategori servisi ürün özelliği listesi döndürmüyor. Bu akış varyantsız tekil ürünler içindir.'];
            }
            return ['items'=>array_map(static fn($row)=>['id'=>(string)$row['id'],'label'=>$row['name']],$rows)];
        }
        if($provider==='koctas'){
            $query=empty($config['shopId'])?'':'shop_id='.rawurlencode(StockGatewayReceipt::seller($config['shopId']));
            $headers=['Authorization: '.$config['apiKey']];
            $rows=$get('https://koctas.mirakl.net/api/hierarchies?'.$query,$headers)['hierarchies']??null;
            if(!is_array($rows)||!$rows)throw new MarketplaceStockFailure();
            $nodes=array_column($rows,null,'code');
            $parents=array_fill_keys(array_filter(array_column($rows,'parent_code'),static fn($value)=>$value!==null&&$value!==''),true);
            if($action==='category-fields'){
                if(!isset($nodes[$category])||isset($parents[$category]))throw new \InvalidArgumentException('Koçtaş için en alt kategoriyi seçin.');
                $rules=$get('https://koctas.mirakl.net/api/products/attributes?'.$query.'&hierarchy='.rawurlencode($category),$headers)['attributes']??null;
                if(!is_array($rules)||!$rules)throw new MarketplaceStockFailure();
                $fields=[];
                foreach($rules as $row){
                    if(!is_bool($row['required']??null)||empty($row['code']))throw new MarketplaceStockFailure();
                    $fields[]=['id'=>(string)$row['code'],'label'=>(string)($row['label']??$row['code']),
                        'required'=>$row['required'],'role'=>$row['roles'][0]['type']??'','options'=>[],
                        'custom'=>true,'codeOnly'=>str_contains($row['type']??'','LIST')];
                }
                return ['fields'=>$fields,'catalogOnly'=>true];
            }
            $items=[];
            foreach($nodes as $id=>$row){
                if(isset($parents[$id]))continue;
                $path=[$row['label']];
                while(isset($nodes[$row['parent_code']??''])&&count($path)<30){
                    $row=$nodes[$row['parent_code']];array_unshift($path,$row['label']);
                }
                $items[]=['id'=>(string)$id,'label'=>implode(' › ',$path)];
            }
            return ['items'=>$items];
        }
        if($provider==='hepsiburada'){
            $creds=HepsiburadaCredentials::fromArray($config);
            $host=($config['environment']??'production')==='sandbox'?'mpop-sit.hepsiburada.com':'mpop.hepsiburada.com';
            $result=$get('https://'.$host.'/product/api/categories/get-all-categories?leaf=true&available=true&size=1000&version=1&page='.$page,
                ['Authorization: Basic '.base64_encode($creds->username.':'.$creds->serviceKey),'User-Agent: '.$creds->userAgent]);
            if(($result['success']??false)!==true||!is_array($result['data']??null))throw new MarketplaceStockFailure();
            $items=[];
            foreach($result['data'] as $row)if($row['leaf']&&$row['available'])$items[]=['id'=>(string)$row['categoryId'],'label'=>implode(' › ',$row['paths']?:[$row['name']])];
            return ['items'=>$items,'nextPage'=>$result['last']?null:$page+1];
        }
        if($provider==='pazarama'){
            $creds=PazaramaCredentials::fromArray($config);
            $token=(new PazaramaAuthClient())->authenticate($creds,$deadline);
            $result=$get('https://isortagimapi.pazarama.com/category/getCategoryTree',['Authorization: Bearer '.$token['accessToken']]);
            if(($result['success']??false)!==true||!is_array($result['data']??null))throw new MarketplaceStockFailure();
            $items=[];
            foreach($result['data'] as $row){
                if(!$row['leaf'])continue;
                $path=array_map('trim',$row['parentCategories']??[]);
                if(end($path)!==trim($row['name']))$path[]=trim($row['name']);
                $items[]=['id'=>(string)$row['id'],'label'=>implode(' › ',$path)];
            }
            return ['items'=>$items];
        }
        if($provider==='idefix'){
            $base=match($config['environment']??'prod'){'prod'=>'https://merchantapi.idefix.com/pim','stage'=>'https://ide-pimapi.idefiks.net/api/connector',default=>throw new MarketplaceStockFailure()};
            $rows=$get($base.'/product-category',['X-API-KEY: '.base64_encode($config['apiKey'].':'.$config['apiSecret'])]);
            $children='subs';
        }elseif($provider==='n11'){
            $creds=N11Credentials::fromArray($config);
            $rows=$get('https://api.n11.com/cdn/categories',['appKey: '.$creds->apiKey,'appSecret: '.$creds->apiSecret])['categories']??null;
            $children='subCategories';
        }else throw new \InvalidArgumentException('Pazaryeri kategori listesi desteklenmiyor.');
        if(!is_array($rows)||!array_is_list($rows)||!$rows)throw new MarketplaceStockFailure();
        return ['items'=>self::leaves($rows,$children)];
    }

    private static function leaves(array $rows,string $children,string $prefix=''):array
    {
        $items=[];
        foreach($rows as $row){
            $label=$prefix.$row['name'];
            if(empty($row[$children]))$items[]=['id'=>(string)$row['id'],'label'=>$label];
            else array_push($items,...self::leaves($row[$children],$children,$label.' › '));
        }
        return $items;
    }
}
