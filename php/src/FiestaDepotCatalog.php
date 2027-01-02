<?php
declare(strict_types=1);
namespace Omnigo;

/** Private inventory mirror for Fiesta. The signed Paraşüt feed owns the master fields. */
final class FiestaDepotCatalog
{
    private static function pages(array $items):array
    {
        $chunks=array_chunk($items,25);
        $pages=[];
        foreach($chunks as $i=>$rows)$pages[]=['pages'=>count($chunks),'page'=>$i+1,'total'=>count($items),'rows'=>$rows];
        return $pages;
    }

    public static function digest(array $keys):string
    {
        sort($keys,SORT_STRING);
        return hash('sha256',implode("\n",$keys));
    }

    public static function cutover(array $snapshot,array $active):bool
    {
        return ($snapshot['multi']??false)===true&&count($active)===644&&count($snapshot['rows'])===479
            &&self::digest(array_keys($active))===($snapshot['mapping']['from']??null)
            &&self::digest(array_keys($snapshot['rows']))===($snapshot['mapping']['to']??null);
    }

    private static function collection(FiestaParasutBridge $bridge,string $action,?string $warehouse=null,bool $nonzero=false):array
    {
        $last=1;$total=null;$list=[];
        for($i=1;$i<=$last;$i++){
            for($attempt=0;;$attempt++){
                usleep(1450000);
                try{
                    $page=$bridge->depotPage($action,$i,$warehouse,$nonzero);
                    break;
                }catch(CommerceFailure $e){
                    if(!$e->retry||$attempt>=2)throw $e;
                    sleep($e->status===429?35:6);
                }
            }
            if($i===1){$last=max(1,$page['pages']);$total=$page['total'];}
            if($last!==max(1,$page['pages'])||$total!==$page['total']||$page['page']!==$i||$last!==max(1,(int)ceil($total/25)))
                throw new CommerceFailure('Paraşüt sayfaları değişti.');
            foreach($page['rows'] as $row){
                $id=FiestaParasutCatalogPlan::id($warehouse===null?$row['id']:$row['product']);
                if(array_key_exists($id,$list)||($warehouse!==null&&($warehouse!==$row['warehouse']||!is_int($row['quantity']))))
                    throw new CommerceFailure('Depo satırı okunamadı.');
                $list[$id]=$warehouse===null?$row:$row['quantity'];
            }
        }
        if(count($list)!==$total)throw new CommerceFailure('Depo listesi eksik.');
        return $list;
    }

    public static function fetch(FiestaParasutBridge $client,array $depots,array $prior):array
    {
        $warehouses=FiestaParasutCatalogPlan::complete($depots);
        $products=self::collection($client,'catalogProducts');
        $main=FiestaParasutCatalogPlan::mainWarehouse($warehouses);
        $levels=[];
        foreach($warehouses as $wh)if(!$wh['archived'])
            $levels[$wh['id']]=self::collection($client,'depotLevels',$wh['id'],$wh['id']!==$main);
        return self::compose(array_values($products),$warehouses,$levels,$prior['mapping'],time());
    }

    public static function compose(array $products,array $warehouses,array $levels,array $mapping,int $stamp):array
    {
        $main=FiestaParasutCatalogPlan::mainWarehouse($warehouses);
        if(count($mapping['exclude']??[])!==16||count($mapping['keys']??[])!==479)throw new CommerceFailure('Fiesta kapsamı eksik.');
        $items=$physical=$mainRows=[];$ware=[];$calls=2+(int)ceil(count($products)/25);
        $skip=array_fill_keys($mapping['exclude'],true);
        foreach($products as $p){
            $id=FiestaParasutCatalogPlan::id($p['id']);
            if(isset($skip[$id])||$p['archived'])continue;
            if(isset($items[$id])||!is_numeric($p['sale'])||($p['purchase']!==null&&!is_numeric($p['purchase']))||!is_string($p['changed']))
                throw new CommerceFailure('Paraşüt kart bilgileri eksik.');
            $items[$id]=$p;
        }
        foreach($warehouses as $warehouse){
            if($warehouse['archived'])continue;
            $wid=FiestaParasutCatalogPlan::id($warehouse['id']);
            if(isset($ware[$wid])||!isset($levels[$wid])||!is_array($levels[$wid]))throw new CommerceFailure('Eksik depo.');
            $ware[$wid]=$warehouse['name'];
            $calls+=max(1,(int)ceil(count($levels[$wid])/25));
            foreach($levels[$wid] as $id=>$quantity){
                if(!isset($items[$id]))continue;
                if(!is_int($quantity))throw new CommerceFailure('Stok adedi geçersiz.');
                if($quantity!==0||isset($mapping['links'][$wid][$id])){
                    $physical[$id][$wid]=$quantity;
                    $mapping['links'][$wid][$id]=true;
                }
                if($wid===$main)$mainRows[]=['id'=>(string)$id,'product'=>(string)$id,'warehouse'=>$wid,'quantity'=>$quantity];
            }
        }
        foreach($mapping['links'] as $wid=>$links){
            if(!isset($ware[$wid]))continue;
            foreach($links as $id=>$flag){
                if(!isset($items[$id])||isset($physical[$id][$wid]))continue;
                if((string)$wid===$main)continue;
                $physical[$id][$wid]=0;
            }
        }
        $snapshot=FiestaParasutInventory::build(self::pages($items),self::pages($mainRows),self::pages($warehouses),$stamp);
        $snapshot+=['multi'=>true,'mapping'=>$mapping,'warehouses'=>$ware,'sourceCount'=>count($products),'requests'=>$calls];
        $net=0;$count=0;
        foreach($snapshot['rows'] as $key=>$card){
            $id=$card['parasutId'];$p=$items[$id];$qs=$physical[$id]??[];
            if(!$qs&&isset($levels[$main][$id])&&!isset($mapping['blank'][$id]))$qs=[$main=>$levels[$main][$id]];
            $fields=array_intersect_key($p,array_flip(['purchase','purchaseUnit','sale','saleUnit','changed','groupId','group']));
            $snapshot['rows'][$key]+=['webKey'=>$mapping['keys'][$id]??$key,'master'=>$fields,'levels'=>$qs,'depotTotal'=>$qs?array_sum($qs):null];
            $net+=array_sum($qs);$count+=count($qs);
        }
        $snapshot['stats']+=['depotCount'=>count($ware),'depotLevels'=>$count,'depotTotal'=>$net];
        return $snapshot;
    }

    private static function editor(array $user):bool
    {
        return ($user['websitePanel']??false)===true&&($user['role']??null)==='client'&&(int)($user['company_id']??0)===4
            &&($user['websiteSessionCompany']??null)===4&&($user['websiteLevel']??'manager')==='manager'&&!isset($user['websiteMemberId']);
    }

    public static function revision(array $card):string
    {
        return hash('sha256',json_encode([$card['parasutId'],$card['master'],$card['levels']],JSON_THROW_ON_ERROR));
    }

    public static function view(array $snap,array $user,array $prices=[]):array
    {
        $current=FiestaParasutInventory::current($snap,time());
        $edit=self::editor($user);$rows=[];
        foreach($snap['rows'] as $card){
            $info=$card['master'];
            $web=$prices[$card['key']]??[];
            $info+=['webPriceCents'=>$web['priceCents']??null,'webOverride'=>!empty($web['override'])];unset($info['changed']);
            if(!$edit&&($user['role']??null)!=='admin')unset($info['purchase'],$info['purchaseUnit'],$info['groupId']);
            $info+=['name'=>$card['title'],'ref'=>$card['parasutId'],'barcode'=>$card['barcode'],'sku'=>$card['sku'],
                'unit'=>$card['unit'],'vat'=>$card['vat'],'revision'=>self::revision($card),'editable'=>$edit&&$current,'archived'=>false];
            $levels=[$snap['warehouse']=>$card['quantity']];
            foreach($levels as $id=>$qty){
                $rows[]=$info+['depot'=>'ANA DEPO','depotId'=>(string)$id===$snap['warehouse']&&is_int($qty)?(string)$id:null,
                    'quantity'=>$current?$qty:null,'review'=>!$current||$qty===null||$qty<0||!empty($card['reasons'])];
            }
        }
        return ['multi'=>true,'current'=>$current,'checkedAt'=>gmdate('c',$snap['time']),'rows'=>$rows];
    }

    public static function edit(Database $db,array $user,array $input):array
    {
        return self::write($db,$user,$input,false);
    }

    public static function write(Database $db,array $user,array $input,bool $admin):array
    {
        if($admin?(($user['role']??null)!=='admin'||!empty($user['websitePanel'])||isset($user['websiteSessionCompany'])):!self::editor($user))throw new CommerceFailure('Ana mağaza hesabı gerekiyor.');
        $file=dirname(__DIR__).'/storage/fiesta-parasut-inventory-v2.enc.lock';
        $handle=fopen($file,'c');
        if(!$handle)throw new CommerceFailure('Depo kilidi alınamadı.');
        try{
            if(!flock($handle,LOCK_EX|LOCK_NB))throw new CommerceFailure('Depo güncelleniyor. Daha sonra deneyin.');
            $snap=FiestaParasutInventory::local()->snapshot();
            if($admin){
                $key=$input['key']??'';
                if(!is_string($key)||!isset($snap['rows'][$key]))throw new CommerceFailure('Kart bulunamadı.');
                $input['ref']=$snap['rows'][$key]['parasutId'];
                $input['depot']=($input['field']??'')==='quantity'?$snap['warehouse']:null;
            }
            $id=FiestaParasutCatalogPlan::id($input['ref']??null);
            $card=$snap['rows'][hash('sha256','fiesta:parasut:'.$id)]??null;
            if(!$card||empty($snap['multi'])||!FiestaParasutInventory::current($snap,time())||self::revision($card)!==($input['revision']??null))
                throw new CommerceFailure('Kart değişti. Listeyi yenileyin.');
            $field=$input['field']??'';$value=$input['value']??null;$depot=$input['depot']??null;
            if(!in_array($field,['sku','name','barcode','purchase','purchaseUnit','sale','saleUnit','vat','unit','quantity','groupId'],true)
                ||(!is_string($value)&&!is_float($value)&&!is_int($value)))throw new CommerceFailure('Alan geçersiz.');
            if($admin){
                $flags=FiestaCardEditor::flags($snap,$card);
                if(!in_array($field,['sale','purchase','quantity'],true)||empty($flags[$field==='quantity'?'stock':$field]))
                    throw new CommerceFailure('Bu kartta seçilen alan değiştirilemez.');
                if($field!=='quantity'&&(!(is_float($value)||is_int($value))||$value<=0||$value>9999999||round($value,2)!=$value))
                    throw new CommerceFailure('Geçerli bir TL tutarı girin.');
            }
            if($depot!==null&&(!is_string($depot)||$snap['warehouse']!==$depot||!is_int($card['quantity'])))throw new CommerceFailure('Depo doğrulanamadı.');
            if($field==='quantity'&&(!$depot||!is_int($value)||$value<0||$value>9999999))throw new CommerceFailure('Miktarı kontrol edin.');
            if($field==='groupId'&&!in_array($value,array_column(array_column($snap['rows'],'master'),'groupId'),true))
                throw new CommerceFailure('Grup doğrulanamadı.');
            $before=match($field){'name'=>$card['title'],'quantity'=>$card['quantity'],default=>$card[$field]??$card['master'][$field]??null};
            $reply=FiestaParasutBridge::connect($db,4,new CommerceTransport())->editCatalogField([
                'id'=>$id,'changed'=>$card['master']['changed'],'depot'=>$depot,'field'=>$field,'before'=>$before,'value'=>$value]);
            if(($reply['verified']??null)!==true||($reply['id']??null)!==$id)throw new CommerceFailure('Paraşüt değişikliği doğrulanamadı.');
            if(in_array($field,['quantity','sale','purchase'],true)&&$before!==$value){
                try{
                    $next=FiestaCardEditor::confirmed($snap,$card['key'],$field,$value);
                    FiestaParasutInventory::local()->storeVerified($next,$handle);
                    (new FiestaParasutCards($db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key')))->synchronize($next);
                }catch(\Throwable){
                    throw new CommerceFailure('Paraşüt kaydı doğrulandı. Omnigo eşitlemesi bekleniyor. Yeniden göndermeyin.');
                }
            }
            return ['verified'=>true];
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }

    private static function category(string $text):string
    {
        $name=strtr(mb_strtoupper($text),['İ'=>'I','Ş'=>'S','Ğ'=>'G','Ü'=>'U','Ö'=>'O','Ç'=>'C']);
        foreach([5=>'BATARYA|MUSLUK',4=>'EVYE|EVIYE',2=>'BUZDOLAB|DONDURUCU|SOGUTUCU DOLAP|MINIFRIDGE',3=>'CAMASIR|KURUTMA MAKIN',6=>'CAY MAKIN|VANTILATOR|HAVA SOGUTUCU|KETTLE|TOST MAKIN',1=>'FIRIN|OCAK|DAVLUMBAZ|ANKASTRE|ASPIRATOR|BULASIK|MIKRODALGA',7=>'MUTFAK|SABUNLUK|SIFON|FILTRE|TAVA|TENCERE'] as $no=>$pattern)
            if(preg_match('/'.$pattern.'/u',$name))return 'kategori-'.$no;
        return '';
    }

    public static function web(array $site,array $snapshot,array $overrides=[]):array
    {
        if(!isset($snapshot['multi'])||empty($snapshot['rows']))throw new CommerceFailure('Ürün listesi bulunamadı.');
        $old=array_column($site['catalog'],null,'key');
        $automatic=FiestaWebPrice::automatic($snapshot);
        $active=[];$next=[];
        foreach($snapshot['rows'] as $r){
            $key=$r['webKey'];$item=$old[$key]??null;
            if(isset($active[$key]))throw new CommerceFailure('Web kartı tekil değil.');
            $active[$key]=true;
            $fields=$r['master'];
            $sale=in_array($fields['saleUnit'],['TRL','TRY'],true)?(int)round((float)$fields['sale']*100):0;
            // A missing cost must not erase a published price or expose a placeholder.
            if(array_key_exists('purchase',$fields))$sale=$automatic[$key]??$item['priceCents']??0;
            $sale=$overrides[$key]??$sale;
            if($sale<0||$sale>999999999)throw new CommerceFailure('Fiyat sınırı aşıldı.');
            $category=$item['categoryId']??self::category($r['title']);
            if(!in_array($category,array_column($site['shop']['categories'],'id'),true))$category='';
            $next[$key]=['key'=>$key,'title'=>trim($r['title']),'sku'=>trim($r['sku']),'priceCents'=>$sale,
                'imageKey'=>$item['imageKey']??null,'description'=>$item['description']??'','specifications'=>$item['specifications']??'','categoryId'=>$category];
        }
        $catalog=[];
        foreach($old as $key=>$item)if(isset($next[$key])){$catalog[]=$next[$key];unset($next[$key]);}
        $site['catalog']=[...$catalog,...array_values($next)];
        $site['shop']['products']=array_values(array_filter($site['shop']['products'],static fn($v)=>isset($active[$v['key']])));
        foreach($site['shop']['looks'] as $look)foreach($look['points']??[] as $point)
            if(!isset($active[$point['productKey']]))throw new CommerceFailure('Ürün görsel bağlantısı kontrol edilmeli.');
        if(!empty((array)$site['richText'])&&array_column($site['catalog'],'key')!==array_keys($old)){
            $rich=[];
            foreach($site['richText'] as $field=>$value){
                if(preg_match('/^catalog\.(\d+)\.(.+)$/D',$field,$m)){
                    $k=array_keys($old)[(int)$m[1]]??null;
                    if(!isset($active[$k]))continue;
                    $field='catalog.'.array_search($k,array_column($site['catalog'],'key'),true).'.'.$m[2];
                }
                $rich[$field]=$value;
            }
            $site['richText']=(object)$rich;
        }
        $checked=WebsiteModel::validate($site,true);
        WebsiteModel::publishable($checked,FiestaWebOrders::PROJECT);
        foreach($site as $k=>$v)if(!in_array($k,['catalog','products','shop','richText'],true)&&($checked[$k]??null)!=$v)
            throw new CommerceFailure('Diğer site ayarları değişti.');
        if($checked['shop']!=$site['shop']||count($checked['catalog'])!==count($snapshot['rows']))throw new CommerceFailure('Site doğrulanamadı.');
        return $checked;
    }


    public static function mirror(Database $db,array $snapshot):int
    {
        $key=FiestaWebOrders::PROJECT;
        $project=$db->one('SELECT version,published_version,payload,published_payload FROM website_projects WHERE company_id=4 AND project_key=?'.$db->lock(),[$key]);
        if(!$project)throw new CommerceFailure('Fiesta web kaydı bulunamadı.');
        $v=(int)$project['version'];$published=$project['published_version'];
        $draft=json_decode($project['payload'],true,32,JSON_THROW_ON_ERROR);
        $overrides=FiestaWebPrice::overrides($db,true);
        $new=self::web($draft,$snapshot,$overrides);
        $same=$project['payload']===$project['published_payload'];
        $public=$same?$draft:($published===null?null:json_decode($project['published_payload'],true,32,JSON_THROW_ON_ERROR));
        $next=$same?$new:($public===null?null:self::web($public,$snapshot,$overrides));
        $changed=static fn($before,$after)=>$before!==null&&($before['catalog']!=$after['catalog']||$before['products']!=$after['products']||$before['shop']['products']!=$after['shop']['products']);
        if(!$changed($draft,$new)&&!$changed($public,$next))return $v;
        $media=new WebsiteMedia($db);
        $media->urls($key,$new,false,true);
        if(!$same&&$next!==null)$media->urls($key,$next,false,true);
        $flags=JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE;
        $payload=json_encode($new,$flags);
        $live=$same?$payload:($next!==null?json_encode($next,$flags):null);
        $liveVersion=$published===null?null:($same?$v+1:$v);
        if($db->run('UPDATE website_projects SET payload=?,published_payload=?,version=version+1,published_version=?,updated=? WHERE company_id=4 AND project_key=? AND version=?',[$payload,$live,$liveVersion,gmdate('c'),$key,$v])->rowCount()!==1)
            throw new CommerceFailure('Site sürümü değişti.');
        $check=$db->one('SELECT version,payload,published_payload FROM website_projects WHERE company_id=4 AND project_key=?',[$key]);
        if(!$check||(int)$check['version']!==$v+1||$check['payload']!==$payload||$check['published_payload']!==$live)
            throw new CommerceFailure('Web kaydı doğrulanamadı.');
        return $v+1;
    }
}
