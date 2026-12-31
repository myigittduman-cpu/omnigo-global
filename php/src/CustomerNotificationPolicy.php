<?php
declare(strict_types=1);
namespace Omnigo;

/** Presentation/delivery policy only: never suppresses creation of source events or sync jobs. */
final class CustomerNotificationPolicy
{
    public const DETAIL_DEFAULTS=[
        'stockDepleted'=>true,'stockRestocked'=>true,'stockAdjusted'=>true,'stockPurchasePrice'=>true,
        'orderCancellationRequests'=>true,'orderCancelled'=>true,'imports'=>true,
    ];
    private const EVENTS=[
        'stock'=>[
            'stockDepleted'=>['inventory_low'],
            'stockRestocked'=>['inventory_restocked'],
            'stockAdjusted'=>['inventory_adjusted','inventory_review','inventory_restock_delayed',MarketplaceChangeNotice::EVENT],
            'stockPurchasePrice'=>['purchase_price_updated',InventoryPurchaseImport::EVENT],
        ],
        'cancellation'=>['orderCancellationRequests'=>['cancellation_requested'],'orderCancelled'=>['cancelled']],
    ];
    public const DEFAULTS=['stock'=>true,'newOrder'=>true,'cancellation'=>true,'returns'=>true,'documents'=>true,'payments'=>true,'transfer'=>true,'shipment'=>true,'support'=>true,'connections'=>false,'users'=>true,...CustomerOrderNotifications::DEFAULTS,...self::DETAIL_DEFAULTS];
    public const CLIENT_OPT_INS=['stock','newOrder','cancellation','returns','documents','transfer','shipment','users','stockDepleted','stockRestocked','stockAdjusted','stockPurchasePrice','orderCancellationRequests','orderCancelled','imports'];
    private array $access;
    private array $settings;
    private readonly ?int $stockCutoff;
    private ?array $options=null;
    public static function audiences(array $configuration):array
    {
        $legacy=array_replace(self::DEFAULTS,$configuration['notifications']??[]);
        $client=array_replace($legacy,array_fill_keys(self::CLIENT_OPT_INS,false));
        $overrides=(array)($configuration['notificationAudiences']['client']??[]);
        if(($configuration['notificationClientOptIn']??false)!==true)$overrides=array_diff_key($overrides,array_flip(self::CLIENT_OPT_INS));
        return ['admin'=>array_replace($legacy,(array)($configuration['notificationAudiences']['admin']??[])),
            'client'=>array_replace($client,$overrides)];
    }
    public function __construct(private Database $db,private array $user,private int $company)
    {
        $permissions=new CustomerPermissions($db,$company);
        $this->access=$permissions->access($user);
        $this->settings=$this->access['notifications'];
        $this->stockCutoff=FiestaParasutCards::migrationCutoff($db,$company);
    }
    public static function validate(mixed $value): array
    {
        if($value instanceof \stdClass)$value=(array)$value;
        if(!is_array($value)||array_diff(array_keys($value),array_keys(self::DEFAULTS)))Http::fail(400,'Bildirim ayarlarını kontrol edin.');
        foreach(['stock','returns','documents','payments',...array_keys(CustomerOrderNotifications::DEFAULTS),...array_keys(self::DETAIL_DEFAULTS)] as $key)if(!array_key_exists($key,$value))$value[$key]=self::DEFAULTS[$key];
        foreach(self::DEFAULTS as $key=>$default)if(!is_bool($value[$key]??null))Http::fail(400,'Her bildirim için seçim yapın.');
        return $value;
    }
    public function canView(string $page,string $action='view'):bool
    {
        return self::allowed($this->access,$page,$action);
    }
    private static function allowed(array $access,string $page,string $action='view'):bool
    {
        return ($access['pages'][$page]??'hidden')==='shown'&&!empty($access['grants'][$page]['view'])&&!empty($access['grants'][$page][$action]);
    }
    public function options(): array
    {
        return $this->options??=self::optionsFor($this->access,($this->user['role']??'')==='admin');
    }
    public static function optionsFor(array $access,bool $admin):array
    {
        $options=[
            'stock'=>self::allowed($access,'inventory'),'newOrder'=>$admin||self::allowed($access,'orders'),
            'cancellation'=>self::allowed($access,'orders',CustomerTableVisibility::CANCELLATIONS),
            'returns'=>self::allowed($access,'returns',CustomerTableVisibility::RETURNS),
            'documents'=>self::allowed($access,'orders','documents'),'payments'=>self::allowed($access,'payments'),
            'transfer'=>self::allowed($access,'shipments')||self::allowed($access,'deliveries'),'shipment'=>self::allowed($access,'shipments'),
            'support'=>self::allowed($access,'support'),'connections'=>false,'users'=>self::allowed($access,'support'),
            'imports'=>$admin||self::allowed($access,'inventory')
        ];
        foreach(CustomerOrderNotifications::options() as $key=>$page)$options[$key]=!$admin&&self::allowed($access,$page);
        foreach(self::EVENTS as $group=>$events)foreach($events as $key=>$event)$options[$key]=$options[$group];
        if(!$admin)$options['stockPurchasePrice']=self::allowed($access,'inventory','viewPurchasePrice');
        return $options;
    }
    public function enabled(string $key): bool{return $key!=='connections'&&!empty($this->settings[$key])&&!empty($this->options()[$key]);}

    private function marketplaceChangesEnabled():bool
    {
        return ($this->user['role']??'')==='admin'&&!empty($this->access['grants']['inventory']['viewMarketplaceStocks'])
            &&$this->enabled('stock')&&$this->enabled('stockAdjusted');
    }

    private function enabledEvents(string $group):array
    {
        return array_intersect_key(self::EVENTS[$group],
            array_filter($this->settings,static fn(mixed $enabled):bool=>$enabled===true));
    }
    public static function eventGroup(string $key):string
    {
        foreach(self::EVENTS as $group=>$events)if(isset($events[$key]))return $group;
        return $key;
    }
    private function detailCondition(string $group,string $payload,string $id,array $floors):string
    {
        $conditions=[];
        foreach($this->enabledEvents($group) as $key=>$events){
            $floor=max((int)($floors[$key]['order']??-1),(int)($floors[$group]['order']??-1));
            foreach($events as $event){
                $name=str_replace('_','!_',$event);
                $conditions[]="($id>$floor AND $payload LIKE '%\"$name\"%' ESCAPE '!')";
            }
        }
        return $conditions?'('.implode(' OR ',$conditions).')':'1=0';
    }
    public function allowsActivity(string $group,array $events,?int $id=null,string $source='order'):bool
    {
        if(!$this->enabled($group))return false;
        $floors=$id===null?[]:NotificationResumePolicy::forUser($this->db,$this->company,(int)$this->user['id']);
        if($id!==null&&$id<=(int)($floors[$group][$source]??-1))return false;
        if(!isset(self::EVENTS[$group]))return true;
        foreach($this->enabledEvents($group) as $key=>$allowed){
            if(array_intersect($allowed,$events)&&($id===null||$id>(int)($floors[$key][$source]??-1)))return true;
        }
        return false;
    }
    public function predicate(string $type,string $payload,string $id='id'): string
    {
        foreach([$type,$payload,$id] as $column)if(!preg_match('/^[a-z_]+(?:\.[a-z_]+)?$/D',$column))throw new \LogicException('Geçersiz bildirim alanı.');
        $current=StockNotificationScope::currentInbox($this->db,$this->company,$this->stockCutoff,$type,$payload);
        return '('.$current.' AND '.$this->accessPredicate($type,$payload,$id).')';
    }
    private function accessPredicate(string $type,string $payload,string $id):string
    {
        $admin=($this->user['role']??'')==='admin';
        $clientAudience="COALESCE($payload,'{}') LIKE '%\"audience\":\"client\"%'";
        $imports="($type='operation' AND ($payload LIKE '%\"marketplace_import_started\"%' OR $payload LIKE '%\"marketplace_import_completed\"%' OR $payload LIKE '%\"marketplace_import_failed\"%'))";
        $eventName=str_replace('_','!_',UpcomingPayoutNotice::EVENT);
        $payoutReview="($type='operation' AND $payload LIKE '%\"$eventName\"%' ESCAPE '!')";
        $matchEvent=str_replace('_','!_',InventoryOrderCatalogueMatch::EVENT);
        $matched="($type='operation' AND $payload LIKE '%\"$matchEvent\"%' ESCAPE '!')";
        $internal="($imports OR $payoutReview OR $matched)";
        $floors=NotificationResumePolicy::forUser($this->db,$this->company,(int)$this->user['id']);
        $parts=[];if($admin){$enabledImports=$this->enabled('imports')?$imports:'1=0';$parts[]="(($enabledImports OR $payoutReview OR $matched) AND $payload LIKE '%\"audience\":\"admin\"%')";}
        $setup=NotificationCategory::setupCondition($type,$payload);
        $setupAudience=$admin?'admin':'client';
        $legacySetup="($payload NOT LIKE '%\"recipientId\"%' AND $payload LIKE '%\"events\":[\"store!_setup!_completed\"]%' ESCAPE '!')";
        $setupRecipient=$admin?"JSON_EXTRACT($payload,'$.recipientId')=".(int)$this->user['id']:'1=0';
        $parts[]="($setup AND $payload LIKE '%\"audience\":\"$setupAudience\"%' AND ($legacySetup OR $setupRecipient))";
        if(!$admin){
            if($this->enabled('support'))$parts[]="$type='resolved'";
            if($this->enabled('payments'))$parts[]="($type='operation' AND $clientAudience AND $payload LIKE '%\"payment_updated\"%')";
            foreach(CustomerOrderNotifications::options() as $key=>$page)if($this->enabled($key)){
                $floor=(int)($floors[$key]['order']??0);
                $parts[]="($type='operation' AND $id>$floor AND ".CustomerOrderNotifications::condition($payload,$key).')';
            }
            $parts[]=ClientNotice::predicate($this,$type,$payload,$id,$floors,$this->company);
            return '(('.implode(' OR ',$parts).") AND COALESCE($payload,'{}') NOT LIKE '%\"duplicateOf\"%')";
        }
        $cancel="($payload LIKE '%\"cancelled\"%' OR $payload LIKE '%\"cancellation_requested\"%')";
        $special=['stock'=>NotificationCategory::predicate($type,'stocks',$payload),'returns'=>"$payload LIKE '%\"return_updated\"%'",'documents'=>"(($payload LIKE '%\"document_uploaded\"%' OR $payload LIKE '%\"document_deleted\"%') AND $payload LIKE '%\"orders\"%')",'shipment'=>"($payload LIKE '%\"dispatched\"%' OR (($payload LIKE '%\"document_uploaded\"%' OR $payload LIKE '%\"document_deleted\"%') AND $payload NOT LIKE '%\"orders\"%'))",'payments'=>"$payload LIKE '%\"payment_updated\"%'"];
        foreach(['newOrder'=>'order','shipment'=>'shipment','connections'=>'integration'] as $key=>$event)if($this->enabled($key))$parts[]="$type='$event'";
        $supportChange="($payload LIKE '%\"operation\":\"created\"%' OR $payload LIKE '%\"operation\":\"closed\"%')";
        if($admin&&$this->enabled('support'))$parts[]="($type='user' AND $supportChange)";
        if($this->enabled('users'))$parts[]="($type='user' AND NOT $supportChange)";
        if($this->enabled('support'))$parts[]="$type='".(($this->user['role']??'')==='client'?'resolved':'support')."'";
        if($this->enabled('cancellation'))$parts[]="($type='operation' AND ".$this->detailCondition('cancellation',$payload,$id,$floors).')';
        foreach($special as $key=>$condition)if($this->enabled($key)){
            if(isset(self::EVENTS[$key]))$condition=$this->detailCondition($key,$payload,$id,$floors);
            $parts[]="($type='operation' AND $condition)";
        }
        if($this->enabled('transfer'))$parts[]="($type='operation' AND NOT $internal AND NOT $setup AND NOT $cancel AND NOT (".implode(' OR ',$special)."))";
        $audience=$admin?"($type<>'operation' OR NOT ($clientAudience)) AND (NOT $internal OR $payload LIKE '%\"audience\":\"admin\"%')":"NOT $internal AND ($type<>'operation' OR COALESCE($payload,'{}') NOT LIKE '%\"audience\":\"admin\"%')";
        $changed=str_replace('_','!_',MarketplaceChangeNotice::EVENT);
        $floor=max((int)($floors['stock']['order']??-1),(int)($floors['stockAdjusted']['order']??-1));
        $allowed=$this->marketplaceChangesEnabled()?"($id>$floor AND $payload LIKE '%\"audience\":\"admin\"%' AND JSON_EXTRACT($payload,'$.marketplaceChange.companyId')=$this->company)":'1=0';
        $audience.=" AND ($type<>'operation' OR $payload NOT LIKE '%\"$changed\"%' ESCAPE '!' OR $allowed)";
        return $parts?'(('.implode(' OR ',$parts).") AND ($audience) AND COALESCE($payload,'{}') NOT LIKE '%\"duplicateOf\"%')":'1=0';
    }
    public function permits(array $event): bool
    {
        if((int)($event['company_id']??0)!==$this->company)return false;
        $detail=json_decode($event['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        if(isset($detail['duplicateOf']))return false;
        if(!StockNotificationScope::currentNotice($this->db,$this->company,$this->stockCutoff,$event,$detail))return false;
        if(($this->user['role']??'')==='client'){
            $code=ClientNotice::code($event['event_type']??'',$detail);
            if($code!==null){
                if(!MarketplaceVisibility::visible((string)($event['provider']??'')))return false;
                if($code===MarketplaceChangeNotice::EVENT&&($detail['marketplaceChange']['companyId']??null)!==$this->company)return false;
                return ClientNotice::permits($this,$code,(int)($event['id']??0),NotificationResumePolicy::forUser($this->db,$this->company,(int)$this->user['id']));
            }
            if(($detail['audience']??'')!=='client')return false;
            if(($event['event_type']??'')!=='resolved'&&!StoreSetupRun::isNotice($detail)&&CustomerOrderNotifications::event($detail)===null&&!in_array('payment_updated',$detail['events']??[],true))return false;
        }
        // Liste, ayrıntı, okunma ve cihaz bildirimi aynı alıcı grubunu kullanır.
        // Alıcı grubu olmayan eski kayıtların mevcut yetki kuralları korunur.
        if(in_array($detail['audience']??null,['admin','client'],true)&&$detail['audience']!==($this->user['role']??''))return false;
        if(in_array(MarketplaceChangeNotice::EVENT,$detail['events']??[],true))
            return $this->marketplaceChangesEnabled()&&($event['event_type']??'')==='operation'&&($detail['audience']??'')==='admin'
                &&($detail['marketplaceChange']['companyId']??null)===$this->company
                &&MarketplaceVisibility::visible((string)($event['provider']??''))
                &&$this->allowsActivity('stock',[MarketplaceChangeNotice::EVENT],isset($event['id'])?(int)$event['id']:null);
        if(StoreSetupRun::isNotice($detail))return ($event['event_type']??'')==='operation'&&StoreSetupRun::permits($detail,$this->user,$this->company);
        if(IntegrationImportPresentation::isEvent($detail))return $this->enabled('imports')&&($this->user['role']??'')==='admin'&&($event['event_type']??'')==='operation'&&($detail['audience']??'')==='admin';
        if(in_array(InventoryOrderCatalogueMatch::EVENT,$detail['events']??[],true))
            return ($this->user['role']??'')==='admin'&&($event['event_type']??'')==='operation'&&($detail['audience']??'')==='admin';
        if(UpcomingPayoutNotice::isEvent($detail))return ($this->user['role']??'')==='admin'&&($event['event_type']??'')==='operation'&&($detail['audience']??'')==='admin';
        $clientEvent=CustomerOrderNotifications::event($detail);
        if(($event['event_type']??'')==='operation'&&($detail['audience']??'')==='client'&&($this->user['role']??'')!=='client')return false;
        if(($event['event_type']??'')==='operation'&&($detail['audience']??'')==='admin'&&($this->user['role']??'')!=='admin')return false;
        if($clientEvent!==null&&!MarketplaceVisibility::visible((string)($event['provider']??'')))return false;
        $key=match($event['event_type']??''){
            'order'=>'newOrder','operation'=>$clientEvent!==null?CustomerOrderNotifications::setting($clientEvent):(in_array('payment_updated',$detail['events']??[],true)?'payments':ActivityNotification::key($detail)),
            'shipment'=>'shipment','support','resolved'=>'support','integration'=>'connections','user'=>in_array($detail['operation']??'',['created','closed'],true)?'support':'users',default=>''};
        if(!$this->allowsActivity($key,$detail['events']??[],isset($event['id'])?(int)$event['id']:null))return false;
        if(($event['event_type']??'')==='resolved')return (int)($detail['recipientId']??0)===(int)$this->user['id'];
        return true;
    }
    public static function recipient(Database $db,array $user,?array $event): bool
    {
        if(!$event)return true;
        if(($user['role']??'')!=='admin'&&(int)($user['company_id']??0)!==(int)$event['company_id'])return false;
        if(StockNotificationScope::skipDelivery($db,$event))return false;
        return (new self($db,$user,(int)$event['company_id']))->permits($event);
    }
}
