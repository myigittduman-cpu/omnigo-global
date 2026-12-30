<?php
declare(strict_types=1);
namespace Omnigo;

/** Tenant and user access policy. It never creates, stops or edits integration jobs. */
final class CustomerPermissions
{
    private array $profile;
    private int $version;
    private bool $vizyona;
    private string $companyName;
    private const OVERVIEW_STORES=[2=>'TERZİOĞLU SHOP',4=>'FIESTA ANKASTRE'];
    private const OVERVIEW_PAGES=['overview','overviewSales','overviewTop','fileCenter','orders','inbox',
        'returns','inventory','shipments','financeProfitability','analytics','payments','support','connections'];
    public function __construct(private Database $db,private int $company)
    {
        $row=$db->one('SELECT c.name,p.payload,p.version FROM companies c LEFT JOIN company_profiles p ON p.company_id=c.id WHERE c.id=?',[$company]);
        $this->profile=json_decode($row['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        $this->companyName=(string)($row['name']??'');
        $this->vizyona=self::isVizyonaName($this->companyName);
        $this->version=(int)($row['version']??0);
    }

    public static function storeOverview(Database $db,array $user,int $company):bool
    {
        if(!self::ownStore($user,$company))return false;
        $row=$db->one('SELECT name FROM companies WHERE id=?',[$company]);
        return self::overviewStore($db,$company,(string)($row['name']??''));
    }

    public static function storeOperator(Database $db,array $user,int $company):bool
    {
        if(!self::ownStore($user,$company)||(int)($user['id']??0)<1)return false;
        $policy=new self($db,$company);
        return !empty($policy->access($user)['storeOperator']);
    }

    private static function ownStore(array $user,int $company):bool
    {
        return isset(self::OVERVIEW_STORES[$company])&&($user['role']??null)==='client'&&(int)($user['company_id']??0)===$company;
    }

    private static function overviewStore(Database $db,int $company,string $name):bool
    {
        return (self::OVERVIEW_STORES[$company]??null)===$name
            &&!self::usesEntegra($db,$company,$name);
    }

    /** The installation pins the inbound-only tenant independently of its display name.
     * Legacy stores without the registration retain their existing name guard. */
    public static function usesEntegra(Database $db,int $company,string $name): bool
    {
        if(self::isVizyonaName($name))return true;
        try{
            $row=$db->one("SELECT preference_value FROM application_preferences WHERE preference_key=?",['stock_owner:entegra:'.$company]);
            return $row!==null;
        }catch(\PDOException $error){
            if(($db->mysql()&&(int)($error->errorInfo[1]??0)===1146)
                ||(!$db->mysql()&&str_contains($error->getMessage(),'no such table')))return false;
            throw $error;
        }
    }

    public static function isVizyonaName(string $name): bool
    {
        $name=str_replace('İ','i',trim($name));
        return in_array(mb_strtolower($name,'UTF-8'),
            ['vizyona','vizyona beyaz eşya','vizyon beyaz eşya','vizyon beyaz eşya mobilya oto. ve kiralama paz. tic. ltd. şti.'],true);
    }
    public function configuration(bool $includeNewRoleDefaults=true): array
    {
        $policy=$this->profile['workspacePolicy']??[];
        $roles=CustomerAccountRoles::roles($this->profile);
        $policy['defaults']['inventory']=CustomerPermissionCatalog::legacyInventoryActions((array)($policy['defaults']['inventory']??[]));
        foreach((array)($policy['users']??[]) as $id=>$grants)$policy['users'][$id]['inventory']=CustomerPermissionCatalog::legacyInventoryActions((array)($grants['inventory']??[]));
        $policy['defaults']['shipments']=CustomerPermissionCatalog::legacyShipmentActions((array)($policy['defaults']['shipments']??[]));
        foreach((array)($policy['users']??[]) as $id=>$grants)$policy['users'][$id]['shipments']=CustomerPermissionCatalog::legacyShipmentActions((array)($grants['shipments']??[]));
        $defaultGrants=array_replace_recursive(CustomerPermissionCatalog::defaults(),$policy['defaults']??[]);
        $defaultGrants=CustomerPermissionCatalog::completePages($defaultGrants,$policy['defaults']??[]);
        if(!isset($policy['defaults']['deliveries']['selectDocuments']))$defaultGrants['deliveries']['selectDocuments']=$defaultGrants['deliveries']['export'];
        $userGrants=[];
        foreach((array)($policy['users']??[]) as $id=>$grants){
            $merged=array_replace_recursive(CustomerPermissionCatalog::defaults(),$grants);
            $userGrants[$id]=CustomerPermissionCatalog::completePages($merged,$grants,$roles[$id]??null);
        }
        foreach((array)($policy['users']??[]) as $id=>$grants)if(!isset($grants['deliveries']['selectDocuments']))$userGrants[$id]['deliveries']['selectDocuments']=$userGrants[$id]['deliveries']['export'];
        $pages=array_fill_keys(array_keys(CustomerPermissionCatalog::pages()),'shown');
        $pages['inventory']='hidden';
        $pages['fileCenter']=$pages['financeProfitability']='admin';
        foreach(CustomerModules::DEFAULTS as $page=>$default)if(($this->profile['modules'][$page]??$default)===false)$pages[$page]='removed';
        $pages=array_replace($pages,array_intersect_key($policy['pages']??[],$pages));
        foreach(CustomerPermissionCatalog::PAGE_PARENTS as $page=>$parent){
            if(!isset($policy['pages'][$page]))$pages[$page]=$pages[$parent];
        }
        $cityAvailable=($this->profile['servicePreferences']['fulfillment']??null)==='own'||$this->vizyona;
        if(!$cityAvailable)$pages['cityProducts']='removed';
        $selection=CustomerSetupSelection::stored($this->profile);
        $restrictLegacyExport=static function(array &$grants,array $explicit,?string $role)use($pages,$selection): void{
            if(array_key_exists('export',(array)($explicit['cityProducts']??[])))return;
            foreach(['deliveries','cityProducts'] as $page){
                if(!CustomerSectionAudience::allows($page,$pages[$page],'client',$role)
                    || ($selection!==null&&!CustomerSetupSelection::pageEnabled($selection,$page))){
                    $grants['cityProducts']['export']=false;
                }
            }
        };
        $restrictLegacyExport($defaultGrants,$policy['defaults']??[],null);
        foreach($userGrants as $id=>&$grants){
            if(!CustomerWorkspaceStandard::enabled($this->profile)&&($roles[$id]??null)===CustomerAccountRoles::LOGISTICS)$grants=CustomerAccountRoles::limitLogistics($grants,$pages);
            $restrictLegacyExport($grants,$policy['users'][$id],$roles[$id]??null);
        }
        unset($grants);
        return ['version'=>$this->version,'inventory'=>InventorySettings::validate($policy['inventory']??[]),'inventoryManagement'=>(new MarketplaceStockPolicy($this->db))->option($this->company),'notifications'=>array_replace(CustomerNotificationPolicy::DEFAULTS,$policy['notifications']??[]),'cities'=>CustomerCities::fromProfile($this->profile),'pages'=>$pages,'defaults'=>$defaultGrants,'users'=>(object)$userGrants,'roles'=>(object)$roles,'navigationLayouts'=>(object)CustomerNavigationLayout::stored($policy),'roleDefaults'=>CustomerWorkspaceStandard::enabled($this->profile)?array_fill_keys(array_keys(CustomerAccountRoles::LABELS),$defaultGrants):[CustomerAccountRoles::LOGISTICS=>CustomerAccountRoles::logisticsDefaults()],
            ...($includeNewRoleDefaults?$this->newRoleConfiguration($defaultGrants):[]),
            'usesStoreDefaultsForNewAccounts'=>!empty($policy['useStoreDefaultsForNewAccounts']),
            'setupOptions'=>$selection,'cityProductsAvailable'=>$cityAvailable,
            'notificationAudiences'=>CustomerNotificationPolicy::audiences($policy),
            'notificationClientOptIn'=>true,
            'notificationRecipients'=>CustomerNotificationRecipients::stored($this->db,$this->company,$policy)];
    }

    private function newRoleConfiguration(array $defaults): array
    {
        if(CustomerWorkspaceStandard::enabled($this->profile))return [
            'newRoleDefaults'=>array_fill_keys(array_keys(CustomerAccountRoles::LABELS),$defaults),
            'newRoleDefaultVersions'=>array_fill_keys(array_keys(CustomerAccountRoles::LABELS),$this->version),
        ];
        $roles=(new CustomerRoleDefaults($this->db))->roles();
        return ['newRoleDefaults'=>array_map(static fn(array $role):array=>$role['grants'],$roles),
            'newRoleDefaultVersions'=>array_map(static fn(array $role):int=>$role['version'],$roles)];
    }
    public static function userDefaults(array $config,int $id):array
    {
        return $config['roleDefaults'][((array)$config['roles'])[$id]??'']??$config['defaults'];
    }
    public function access(array $user,?string $through=null): array
    {
        if(($user['role']??'')!=='admin'&&(int)($user['company_id']??0)!==$this->company)Http::fail(403,'Bu müşteriye erişemezsiniz.');
        $overview=self::ownStore($user,$this->company)&&self::overviewStore($this->db,$this->company,$this->companyName);
        return $this->resolveAccess($user,$through,$this->configuration(false),$overview);
    }

    /** Evaluate a pending profile without changing the stored or current access policy. */
    public function notificationSnapshot(array $profile,array $users):array
    {
        $snapshot=clone $this;
        $snapshot->profile=$profile;
        $snapshot->profile['workspacePolicy']['users']=(array)($profile['workspacePolicy']['users']??[]);
        $configuration=$snapshot->configuration(false);
        $overview=self::overviewStore($this->db,$this->company,$this->companyName);
        $result=[];
        foreach($users as $user){
            $admin=$user['role']==='admin';
            if(!$admin&&($user['role']!=='client'||(int)$user['company_id']!==$this->company))continue;
            $access=$snapshot->resolveAccess($user,null,$configuration,$overview&&self::ownStore($user,$this->company));
            $result[$user['id']]=array_intersect_key(array_filter($access['notifications']),array_filter(CustomerNotificationPolicy::optionsFor($access,$admin)));
        }
        return $result;
    }

    private function resolveAccess(array $user,?string $through,array $config,bool $storeOverview):array
    {
        $overrides=(array)$config['users'];$id=(int)($user['id']??0);
        $storeRole=($user['role']??'')==='client'?(((array)$config['roles'])[$id]??null):null;
        $standard=CustomerWorkspaceStandard::enabled($this->profile);
        $logistics=$storeRole===CustomerAccountRoles::LOGISTICS&&!$standard;
        $grants=$overrides[$id]??self::userDefaults($config,$id);
        if(($user['role']??'')!=='admin')$grants=InventoryModelPermissions::apply($grants,$config['inventory']['mode']);
        if(($user['role']??'')==='admin')foreach(CustomerPermissionCatalog::pages() as $page=>$definition)$grants[$page]=array_fill_keys($definition['actions'],true);
        $pages=$config['pages'];
        foreach($pages as $page=>$audience){
            $pages[$page]=CustomerSectionAudience::allows($page,$audience,$user['role']??'client',$standard?null:$storeRole)?'shown':'hidden';
        }
        foreach($grants as $page=>&$actions)if(($pages[$page]??'hidden')!=='shown')$actions=array_fill_keys(array_keys($actions),false);
        unset($actions);
        // Role boundaries override legacy defaults and per-user grants without rewriting profiles.
        if(($user['role']??'')!=='admin')foreach(CustomerPermissionCatalog::pages() as $page=>$definition){
            if(empty($definition['adminOnly']))continue;
            $pages[$page]='hidden';$grants[$page]=array_fill_keys($definition['actions'],false);
        }
        if($config['setupOptions']!==null)CustomerSetupSelection::restrict($config['setupOptions'],$pages,$grants);
        if($logistics)$grants['inventory']['viewMarketplaceStocks']=false;
        if($this->inventoryViewOnly($user)&&!$this->isVizyona()){
            $pages['inventory']='shown';
            $grants['inventory']=array_fill_keys(CustomerPermissionCatalog::pages()['inventory']['actions'],false);
            $grants['inventory']['view']=true;
        }
        if(($user['role']??'')!=='admin'){
            if($this->protectsLifecycle($user,$through)){
                foreach($grants as $page=>&$actions){
                    // Leave historical operational document permissions independent of financial reports.
                    if(!$this->protectsDocuments($user,$through)&&in_array($page,['orders','inventory','deliveries','shipments','shipmentInvoices','cityProducts'],true))continue;
                    // A row marker is independent of permission to see cancellation figures.
                    foreach([CustomerTableVisibility::CANCELLATIONS,CustomerTableVisibility::RETURNS,CustomerTableVisibility::TURNOVER] as $action){
                        if(array_key_exists($action,$actions))$actions[$action]=false;
                    }
                }
                unset($actions);
                foreach(['inbox','returns','financeProfitability'] as $blocked){
                    $pages[$blocked]='hidden';
                    if(isset($grants[$blocked]))$grants[$blocked]=array_fill_keys(array_keys($grants[$blocked]),false);
                }
                $pages['inventory']='shown';
                $inventory=&$grants['inventory'];
                if(empty($inventory['view'])||($this->profile['inventoryViewOnly']??false)===true){
                    $inventory=array_fill_keys(array_keys($inventory),false);
                }
                $inventory['view']=true;
                foreach(['editPurchasePrice','editStock','recordStoreSale'] as $action)$inventory[$action]=false;
                unset($inventory);
            }
            $returns=CustomerTableVisibility::fromAccess(compact('pages','grants'),'returns');
            if(!$returns['cancellations']&&!$returns['returns']){
                $pages['returns']='hidden';
                $grants['returns']=array_fill_keys(array_keys($grants['returns']),false);
            }
        }
        if($storeOverview){
            $catalog=CustomerPermissionCatalog::pages();
            foreach(self::OVERVIEW_PAGES as $page){
                // Once the store template is installed, personal changes take precedence.
                if(($this->profile['storeAccessTemplate']??false)===true&&isset($catalog[$page]))continue;
                $actions=$grants[$page]??[];
                // A dormant grant must not become effective when the page becomes visible.
                if(($pages[$page]??null)!=='shown'||empty($actions['view']))$actions=array_fill_keys(array_keys($actions),false);
                $actions['view']=true;
                foreach(CustomerTableVisibility::actions($page) as $action)$actions[$action]=true;
                if($page==='inventory')foreach(['viewPurchasePrice','viewMovements','viewSales','viewMarketplaceStocks'] as $action)$actions[$action]=true;
                $pages[$page]='shown';
                $grants[$page]=$actions;
            }
        }
        if($storeOverview&&($this->profile['storeAccessTemplate']??false)===true&&!$this->inventoryViewOnly($user)){
            $storeOperator=(int)($user['id']??0)>0;
            foreach($catalog['inventory']['actions'] as $action){
                if(empty($grants['inventory'][$action]))$storeOperator=false;
            }
        }
        return [...(!empty($storeOperator)?['storeOperator'=>true]:[]),'version'=>$this->version,'pages'=>$pages,'grants'=>$grants,'notifications'=>CustomerNotificationRecipients::effective($config,$user),
            'cityProductsAvailable'=>$config['cityProductsAvailable'],
            ...($config['setupOptions']===null?[]:['setupOptions'=>$config['setupOptions']]),
            ...($user['role']==='client'?[
                ...($this->isVizyona()?['vizyonaClient'=>true]:[]),
                'navigationLayout'=>CustomerNavigationLayout::effective($config['navigationLayouts']->{$id}??null,$storeRole),
                'overviewLayout'=>$storeOverview||($this->profile['overviewLayout']??null)==='tabs'?'tabs':'separate',
                ...($storeOverview?['storeOverview'=>true]:[]),
                ...($standard?['interfacePreset'=>CustomerWorkspaceStandard::PRESET]:[]),
            ]:[]),
            ...($storeRole!==null?['storeRole'=>$storeRole]:[]),
            ...($logistics&&!$storeOverview?['overviewSections'=>array_keys(array_filter([
                'summary'=>$grants['overview']['view'],'sales'=>$grants['overviewSales']['view'],
                'top'=>$grants['overviewTop']['view'],'work'=>$grants['overviewWork']['view'],
            ]))]:[])];
    }
    public function isVizyona():bool
    {
        return $this->vizyona;
    }

    public function protectsLifecycle(array $user,?string $through=null):bool
    {
        return ($user['role']??null)==='client'&&$this->isVizyona();
    }

    private function protectsDocuments(array $user,?string $through):bool
    {
        return $this->protectsLifecycle($user)&&($through===null||$through>='2026-12-01');
    }

    public function archivedDeliveryFlags(array $user,?string $through=null): array
    {
        ShipmentAccess::company($user,$this->company);
        $flags=ArchivedShipmentDelivery::flags($this->profile,$user);
        if($flags===null)Http::fail(403,'Bu belgeyi görüntüleme yetkiniz bulunmuyor.');
        return $this->protectsDocuments($user,$through)?CustomerTableVisibility::NONE:$flags;
    }
    public function inventoryViewOnly(array $user):bool
    {
        return ($user['role']??'')==='client'&&($this->isVizyona()||($this->profile['inventoryViewOnly']??false)===true);
    }
    public function allows(array $user,string $page,string $action='view'): bool
    {
        if($page==='shipmentDeliveryDocuments')return false;
        if(($user['role']??'')==='admin'&&$page!=='cityProducts')return true;
        $access=$this->access($user);
        return !empty($access['grants'][$page]['view'])&&!empty($access['grants'][$page][$action]);
    }
    public function require(array $user,string $page,string $action='view'): void
    {
        if(!$this->allows($user,$page,$action))Http::fail(403,'Bu bölüm veya işlem için yetkiniz bulunmuyor. Yöneticinizle görüşün.');
    }
    private function requireCustomerAccount(int|string $id):void
    {
        if(!ctype_digit((string)$id)||!$this->db->one("SELECT id FROM users WHERE id=? AND company_id=? AND role='client'",[(int)$id,$this->company])){
            Http::fail(403,'Kullanıcı seçili müşteriye ait değil.');
        }
    }
    public function save(array $actor,array $data): array
    {
        Security::admin($actor);
        $previous=$this->configuration(false);
        $selection=isset($data['setupOptions'])?CustomerSetupSelection::validate($data['setupOptions'],$previous['setupOptions']):null;
        $pages=(array)($data['pages']??$previous['pages']);
        unset($pages['shipmentDeliveryDocuments']);
        $pages['cityProducts']??=$previous['pages']['cityProducts'];
        $pages+=array_intersect_key($previous['pages'],array_flip(['fileCenter','financeProfitability']));
        if(!array_key_exists('visibility',$pages))$pages['visibility']='shown';
        if(!array_key_exists('inventory',$pages))$pages['inventory']=$previous['pages']['inventory'];
        $pages+=array_intersect_key($previous['pages'],CustomerPermissionCatalog::PAGE_PARENTS);
        CustomerSectionAudience::validatePages($pages);
        $cities=CustomerCities::validate($data['cities']??CustomerCities::fromProfile($this->profile));
        $rawDefaults=$data['defaults']??$previous['defaults'];
        if(is_array($rawDefaults)||$rawDefaults instanceof \stdClass){
            $rawDefaults=(array)$rawDefaults+array_intersect_key($previous['defaults'],CustomerPermissionCatalog::PAGE_PARENTS);
            $rawDefaults=CustomerTableVisibility::preserveOmitted($rawDefaults,$previous['defaults']);
        }
        $defaults=CustomerPermissionCatalog::validateGrants($rawDefaults);
        $currentRoles=CustomerAccountRoles::roles($this->profile);
        $requestedRoles=$data['roleChanges']??[];
        if(!is_array($requestedRoles)&&!($requestedRoles instanceof \stdClass))Http::fail(400,'Kullanıcı rollerini kontrol edin.');
        $roleChanges=[];
        foreach((array)$requestedRoles as $id=>$value){
            $this->requireCustomerAccount($id);
            $role=CustomerAccountRoles::validate($value);
            if(($currentRoles[$id]??null)!==$role)$roleChanges[$id]=$role;
        }
        $roles=array_replace($currentRoles,$roleChanges);
        $navigationLayouts=$this->navigationLayoutChanges($data);
        $roleResets=$this->roleResetIds($data['roleResets']??[]);
        $users=[];
        if(!is_array($data['userChanges']??null)&&!(($data['userChanges']??null) instanceof \stdClass))Http::fail(400,'Kullanıcı yetkilerini kontrol edin.');
        foreach((array)$data['userChanges'] as $id=>$grants){
            $this->requireCustomerAccount($id);
            if(!isset($roleChanges[$id])&&(is_array($grants)||$grants instanceof \stdClass)){
                $known=((array)$previous['users'])[$id]??self::userDefaults($previous,(int)$id);
                $grants=(array)$grants+array_intersect_key($known,CustomerPermissionCatalog::PAGE_PARENTS);
                $grants=CustomerTableVisibility::preserveOmitted($grants,$known);
            }
            $users[$id]=$grants===null?null:CustomerPermissionCatalog::validateGrants($grants,$roles[$id]??null);
            if(!CustomerWorkspaceStandard::enabled($this->profile)&&$users[$id]!==null&&($roles[$id]??null)===CustomerAccountRoles::LOGISTICS){
                $users[$id]=CustomerAccountRoles::limitLogistics($users[$id],$pages);
            }
        }
        $useStoreDefaults=$data['applyDefaultsToNewAccounts']??($previous['usesStoreDefaultsForNewAccounts']||$defaults!=$previous['defaults']);
        if(!is_bool($useStoreDefaults))Http::fail(400,'Yeni hesapların varsayılan yetki seçimini kontrol edin.');
        $newRoleDefaults=CustomerWorkspaceStandard::enabled($this->profile)?array_fill_keys(array_keys(CustomerAccountRoles::LABELS),$defaults):CustomerAccountRoles::newDefaults($defaults,false);
        foreach($roleChanges as $id=>$role){
            if(!array_key_exists($id,$users))$users[$id]=$newRoleDefaults[$role];
        }
        $previousNotifications=$previous['notifications'];
        $requestedNotifications=$data['notifications']??$previousNotifications;
        if(is_array($requestedNotifications)||$requestedNotifications instanceof \stdClass){
            $requestedNotifications=(array)$requestedNotifications+array_intersect_key($previousNotifications,
                CustomerOrderNotifications::DEFAULTS+CustomerNotificationPolicy::DETAIL_DEFAULTS);
        }
        $notifications=CustomerNotificationPolicy::validate($requestedNotifications);
        $policy=['inventory'=>InventorySettings::validate($data['inventory']??$previous['inventory']),'notifications'=>$notifications,'pages'=>$pages,'defaults'=>$defaults,'users'=>(object)$users];
        $audiences=$data['notificationAudiences']??$previous['notificationAudiences']??null;
        if($audiences!==null){
            $audiences=(array)$audiences;
            if(array_diff(array_keys($audiences),['admin','client'])||count($audiences)!==2)Http::fail(400,'İki bildirim grubunu da kontrol edin.');
            if(is_array($audiences['client'])||$audiences['client'] instanceof \stdClass){
                $audiences['client']=(array)$audiences['client']+array_intersect_key($previous['notificationAudiences']['client'],array_flip(CustomerNotificationPolicy::CLIENT_OPT_INS));
            }
            $policy['notificationAudiences']=array_map(CustomerNotificationPolicy::validate(...),$audiences);
            // Legacy callers still send one shared map. Carry over only changed values
            // that have no independent audience override; never erase a later role choice.
            foreach($notifications as $key=>$value)if($value!==$previousNotifications[$key])foreach(['admin','client'] as $audience){
                if($audience==='client'&&in_array($key,CustomerNotificationPolicy::CLIENT_OPT_INS,true))continue;
                $old=$previous['notificationAudiences'][$audience][$key];
                if($old===$previousNotifications[$key]&&$policy['notificationAudiences'][$audience][$key]===$old)$policy['notificationAudiences'][$audience][$key]=$value;
            }
        }
        if(array_key_exists('notificationRecipients',$data)){
            $policy['notificationRecipients']=CustomerNotificationRecipients::validate($this->db,$this->company,$data['notificationRecipients'],$previous['notificationRecipients']);
        }elseif((array)$previous['notificationRecipients'])$policy['notificationRecipients']=$previous['notificationRecipients'];
        // An older editor may echo formerly hidden defaults. It cannot opt anyone in.
        $policy['notificationClientOptIn']=true;
        if(($data['notificationClientOptIn']??false)!==true){
            $keys=array_flip(CustomerNotificationPolicy::CLIENT_OPT_INS);
            $policy['notificationAudiences']['client']=array_replace($policy['notificationAudiences']['client'],array_intersect_key($previous['notificationAudiences']['client'],$keys));
            $personal=(array)($policy['notificationRecipients']??[]);
            if($personal||(array)$previous['notificationRecipients']){
                foreach($this->db->all("SELECT id FROM users WHERE company_id=? AND role='client'",[$this->company]) as $client){
                    $id=$client['id'];
                    $values=array_diff_key((array)($personal[$id]??[]),$keys)+array_intersect_key((array)($previous['notificationRecipients']->{$id}??[]),$keys);
                    if($values)$personal[$id]=$values;else unset($personal[$id]);
                }
                $policy['notificationRecipients']=(object)$personal;
            }
        }
        if($useStoreDefaults)$policy['useStoreDefaultsForNewAccounts']=true;
        (new MarketplaceStockPolicy($this->db))->validate($this->company,$policy['inventory']);
        $policy['defaults']=InventoryModelPermissions::apply($policy['defaults'],$policy['inventory']['mode']);
        foreach($users as $id=>$grants)if($grants!==null)$users[$id]=InventoryModelPermissions::apply($grants,$policy['inventory']['mode']);
        $policy['users']=(object)$users;
        $write=function()use($actor,$data,$policy,$cities,$roles,$previous,$navigationLayouts,$selection,$roleResets){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$this->company]);
            $row=$this->db->one('SELECT payload,version FROM company_profiles WHERE company_id=?',[$this->company]);
            if(($data['version']??null)!==(int)($row['version']??0))Http::fail(409,'Müşteri ayarları değişti. Pencereyi yeniden açıp kontrol edin.');
            $profile=$row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):[];
            $before=$profile['workspacePolicy']??null;
            if(($before['inventory']['mode']??'marketplace')!==$policy['inventory']['mode']&&$this->db->one("SELECT request_id FROM inventory_commands WHERE company_id=? AND state='pending'",[$this->company]))Http::fail(409,'Bekleyen stok işlemleri tamamlandıktan sonra stok modelini değiştirin.');
            $merged=(array)($before['users']??[]);
            foreach((array)$policy['users'] as $id=>$grants){if($grants===null)unset($merged[$id]);else $merged[$id]=$grants;}
            if($roleResets){
                $presets=(new CustomerRoleDefaults($this->db))->roles();
                foreach($roleResets as $id){
                    $this->requireCustomerAccount($id);
                    $role=$roles[$id]??CustomerAccountRoles::MANAGER;
                    $grants=CustomerWorkspaceStandard::enabled($profile)?$policy['defaults']:$presets[$role]['grants'];
                    if(!CustomerWorkspaceStandard::enabled($profile)&&$role===CustomerAccountRoles::LOGISTICS)$grants=CustomerAccountRoles::limitLogistics($grants,$policy['pages']);
                    $merged[$id]=InventoryModelPermissions::apply($grants,$policy['inventory']['mode']);
                }
            }
            $policy['users']=(object)$merged;
            if($roles||isset($before['roles']))$policy['roles']=(object)$roles;
            if($navigationLayouts||isset($before['navigationLayouts'])){
                $savedLayouts=CustomerNavigationLayout::stored($before??[]);
                foreach($navigationLayouts as $id=>$layout){
                    $this->requireCustomerAccount($id);
                    if($layout===CustomerNavigationLayout::STANDARD){
                        unset($savedLayouts[$id]);
                        continue;
                    }
                    // Older settings callers can send the complete map, including dormant choices.
                    if(($savedLayouts[$id]??null)===$layout)continue;
                    if($layout!==CustomerNavigationLayout::forRole($roles[$id]??null)){
                        Http::fail(400,'Bu üst menü düzeni kullanıcının mağaza rolüne uygun değil.');
                    }
                    $savedLayouts[$id]=$layout;
                }
                $policy['navigationLayouts']=(object)$savedLayouts;
            }
            $beforeProfile=$profile;
            if($cities!==$previous['cities'])$profile=CustomerCities::update($profile,$cities);
            ArchivedShipmentDelivery::snapshot($this->db,$this->company,$profile);
            $profile['workspacePolicy']=$policy;
            if($selection!==null&&$selection!==$previous['setupOptions']){
                $profile['setupOptions']=$selection;
                $profile['cityProductsConfigured']=true;
                $profile['modules']=CustomerSetupSelection::operationalModules($selection);
            }
            // Enabling a section is explicit. Hiding/removing its menu never stops existing imports.
            foreach([...array_keys(CustomerModules::DEFAULTS),...array_values(CustomerPermissionCatalog::DOCUMENT_PAGES)] as $page){
                if($selection!==null||isset($profile['setupOptions']))break;
                if($previous['pages'][$page]===$policy['pages'][$page]||!CustomerSectionAudience::enabled($policy['pages'][$page]))continue;
                $module=CustomerPermissionCatalog::PAGE_PARENTS[$page]??$page;
                $profile['modules'][$module]=true;
            }
            $profile['notificationResume']=NotificationResumePolicy::update($this->db,$this->company,$beforeProfile,$profile);
            $payload=json_encode($profile,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if($row)$this->db->run('UPDATE company_profiles SET payload=?,version=version+1 WHERE company_id=?',[$payload,$this->company]);
            else $this->db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$this->company,$payload]);
            if($previous['inventory']!==$policy['inventory']||$previous['pages']['inventory']!==$policy['pages']['inventory']
                ||($selection!==null&&$selection!==$previous['setupOptions'])){
                (new InventorySettings($this->db))->configure($this->company,$policy);
            }
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,before_value,after_value,created) VALUES(?,?,?,?,?,?,?)',[$actor['id'],$this->company,'Müşteri bölümleri ve kullanıcı yetkileri güncellendi',$this->company,json_encode($before,JSON_UNESCAPED_UNICODE),json_encode($policy,JSON_UNESCAPED_UNICODE),gmdate('c')]);
        };
        if($this->db->pdo->inTransaction())$write();else TransactionRetry::run($this->db,$write);
        return (new self($this->db,$this->company))->configuration();
    }

    private function roleResetIds(mixed $values): array
    {
        if(!is_array($values)||!array_is_list($values))Http::fail(400,'Varsayılan yetkisine dönecek kullanıcıları kontrol edin.');
        $ids=[];
        foreach($values as $value){
            if((!is_int($value)&&!is_string($value))||(int)$value<1||(string)(int)$value!==(string)$value){
                Http::fail(400,'Varsayılan yetkisine dönecek kullanıcıları kontrol edin.');
            }
            $ids[(int)$value]=(int)$value;
        }
        return $ids;
    }

    private function navigationLayoutChanges(array $data):array
    {
        if(!array_key_exists('navigationLayouts',$data))return [];
        $changes=$data['navigationLayouts'];
        if(!is_array($changes)&&!($changes instanceof \stdClass))Http::fail(400,'Kullanıcı menü düzenlerini kontrol edin.');
        $layouts=[];
        foreach((array)$changes as $id=>$layout){
            if((int)$id<1||(string)(int)$id!==(string)$id)Http::fail(400,'Kullanıcı menü düzenlerini kontrol edin.');
            $layouts[$id]=CustomerNavigationLayout::validate($layout);
        }
        return $layouts;
    }
}
