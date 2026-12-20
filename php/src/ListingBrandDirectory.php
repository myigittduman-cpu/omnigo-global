<?php
declare(strict_types=1);
namespace Omnigo;

/** Search a single target marketplace. Catalog observations can suggest, never auto-confirm, a code. */
final class ListingBrandDirectory
{
    private const LIMIT=100;
    private const UNAVAILABLE=['brands'=>[],'complete'=>false,'source'=>'unavailable'];

    public function __construct(private Database $db,private ?\Closure $connection=null,
        private ?\Closure $transport=null,private ?PazaramaAuthClient $auth=null){}

    public function read(int $company,mixed $provider,mixed $query):array
    {
        if(!in_array($provider,['idefix','pazarama','trendyol'],true))
            throw new \InvalidArgumentException('Bu pazaryerinde marka araması desteklenmiyor.');
        $name=self::name($query);
        if($name===null)throw new \InvalidArgumentException('Geçerli bir marka adı girin.');
        $config=$this->connection?($this->connection)($company,$provider):
            (new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'))->get($company,$provider);
        if(empty($config['enabled']))throw new \DomainException('Pazaryeri bağlantısı etkin değil.');

        $gateway=match($provider){
            'idefix'=>new IdefixListingPublication($this->transport),
            'pazarama'=>new PazaramaListingPublication($this->transport,$this->auth),
            'trendyol'=>new TrendyolListingPublication($this->transport),
        };
        $terms=[$name];
        // Trendyol documents its by-name endpoint as case sensitive.
        if($provider==='trendyol')$terms=array_unique([$name,mb_convert_case($name,MB_CASE_TITLE),mb_strtoupper($name),mb_strtolower($name)]);
        $deadline=time()+12;
        $pairs=[];$complete=true;
        try{
            foreach($terms as $term){
                $rows=$gateway->searchBrands($config,$term,$deadline);
                if(!array_is_list($rows))throw new MarketplaceStockFailure();
                // A full Pazarama page may have a continuation, even without a total count.
                if(count($rows)>=self::LIMIT)$complete=false;
                foreach($rows as $row){
                    if($provider==='idefix'&&($row['bookPublisher']??null)===true)continue;
                    if(!is_array($row)||($provider==='idefix'&&($row['bookPublisher']??null)!==false)){
                        $complete=false;
                        continue;
                    }
                    $pair=self::pair($provider,$row['id']??null,$row[$provider==='idefix'?'title':'name']??null);
                    if(!$pair){$complete=false;continue;}
                    $pairs[]=$pair;
                }
            }
        }catch(MarketplaceStockFailure|SyncFailure|\DomainException|\InvalidArgumentException){
            $complete=false;
        }
        $live=self::results($pairs,$name,$complete,'marketplace');
        if($live['brands']||$live['complete'])return $live;
        // A test account must never fall back to a production catalog.
        if(($config['environment']??'prod')==='stage')return self::UNAVAILABLE;
        return $this->catalog($company,$provider,$name);
    }

    public static function pair(string $provider,mixed $id,mixed $name):?array
    {
        $name=self::name($name);
        if($name===null||(!is_int($id)&&!is_string($id)))return null;
        $id=(string)$id;
        if($provider==='pazarama'){
            if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$id)||trim($id,'0-')==='')return null;
            $id=strtolower($id);
        }elseif(!in_array($provider,['idefix','trendyol'],true)||!preg_match('/^[1-9][0-9]{0,9}$/D',$id))return null;
        return compact('id','name');
    }

    private static function name(mixed $value):?string
    {
        if(!is_string($value)||!preg_match('/^[^\p{C}<>]+$/uD',$value))return null;
        $name=trim($value);
        return $name!==''&&mb_strlen($name)<=180?$name:null;
    }

    private static function fold(string $value):string
    {
        return mb_strtolower(strtr($value,['İ'=>'i','ı'=>'i']));
    }

    private static function results(array $pairs,string $name,bool $complete,string $source):array
    {
        $unique=[];$query=self::fold($name);
        foreach($pairs as $pair){
            $id=$pair['id'];
            if(array_key_exists($id,$unique)&&self::fold($unique[$id]['name']??'')!==self::fold($pair['name'])){
                $unique[$id]=null;$complete=false;
            }else $unique[$id]=$pair;
        }
        $brands=array_values(array_filter($unique,static fn($pair)=>$pair&&str_contains(self::fold($pair['name']),$query)));
        if(count($brands)>self::LIMIT){$complete=false;$brands=array_slice($brands,0,self::LIMIT);}
        return compact('brands','complete','source');
    }

    private function catalog(int $company,string $provider,string $name):array
    {
        $pairs=[];
        try{
            $identity="JSON_EXTRACT(l.evidence,'$.identityVerified')";
            $verified=$this->db->mysql()?"JSON_TYPE($identity)='BOOLEAN' AND JSON_UNQUOTE($identity)='true'":"JSON_TYPE(l.evidence,'$.identityVerified')='true'";
            $rows=$this->db->run("SELECT DISTINCT CASE WHEN JSON_VALID(l.evidence) THEN
                CASE WHEN $verified AND COALESCE(JSON_EXTRACT(l.evidence,'$.deleted'),0)=0
                AND COALESCE(JSON_EXTRACT(l.evidence,'$.catalogRemoved'),0)=0
                THEN JSON_EXTRACT(l.evidence,'$.marketplaceBrand') END END AS observation
                FROM inventory_listings l WHERE l.company_id=? AND l.provider=? AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'
                AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=l.company_id AND r.product_key=l.product_key)",
                [$company,InventoryCatalogPage::LABELS[$provider]]);
            foreach($rows as $row){
                $observation=json_decode($row['observation']??'',true,8);
                $pair=self::pair($provider,$observation['id']??null,$observation['name']??null);
                if($pair)$pairs[]=$pair;
            }
        }catch(\PDOException){return self::UNAVAILABLE;}
        $result=self::results($pairs,$name,false,'catalog');
        return $result['brands']?$result:self::UNAVAILABLE;
    }
}
