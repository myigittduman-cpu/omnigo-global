<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);

final class RegistrationFixture
{
    public int $charges=0;
    public int $checks=0;
    public string $mode='pending';
    public string $token;
    public string $secret;
    private string $contact;
    private string $expected='';
    public function __construct(){
        $this->secret=bin2hex(random_bytes(20));
        $this->token=bin2hex(random_bytes(36));
        $this->contact=bin2hex(random_bytes(14));
    }
    public function __invoke(string $url,string $body,array $headers):array
    {
        if(str_ends_with($url,'/connect/register')){
            $client=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            must($client['redirect_uris']===['https://admin.example.test/spaceship-return.html'],'fixed redirect');
            return [201,json_encode(['client_id'=>'sample-registration']),null];
        }
        if(str_ends_with($url,'/connect/token')){
            parse_str($body,$values);
            must(isset($values['code_verifier'])||isset($values['refresh_token']),'PKCE');
            return [200,json_encode(['access_token'=>$this->secret,'refresh_token'=>strrev($this->secret),'expires_in'=>3600]),null];
        }
        must($url==='https://mcp.spaceship.com/mcp'&&in_array('Authorization: Bearer '.$this->secret,$headers,true),'fixed registrar');
        $rpc=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        if($rpc['method']==='notifications/initialized')return [202,'',null];
        if($rpc['method']==='initialize')$value=['protocolVersion'=>'2025-06-18'];
        else{
            $args=$rpc['params']['arguments'];
            $domain=$args['domain']??$args['domains'][0]??'';
            $price=['currency'=>'USD','amount'=>7.49,'pricedYears'=>1,'isPremium'=>false];
            switch($rpc['params']['name']){
                case 'contacts_list':
                    $result=['items'=>[['organization'=>'Omnigo Global','contactId'=>$this->contact,'email'=>'sample@omnigoglobal.com']],'total'=>1];break;
                case 'domains_check_availability':
                    $result=['results'=>[['domain'=>$domain,'result'=>$this->mode==='taken'?'taken':'available','minRegisterPeriodInYears'=>1,
                        'maxRegisterPeriodInYears'=>10,'price'=>['isPremium'=>$this->mode==='premium']+$price]]];break;
                case 'domain_register':
                    must($args['autoRenew']===false&&$args['years']===1&&$args['privacy']===['level'=>'high','userConsent'=>true]&&
                        array_unique(array_values($args['contacts']))===[$this->contact],'one year, corporate, private');
                    if(isset($args['confirmationResponse'])){
                        must($args['confirmationResponse']==='accept'&&$args['confirmationToken']===$this->token&&$domain===$this->expected,'bound approval');
                        $this->charges++;
                        if($this->mode==='lost')return [503,'',null];
                        $result=['status'=>$this->mode==='changed'?'confirmation_required':'pending','domain'=>$domain,'operationId'=>'abc123','price'=>$price,'years'=>1];
                    }else{
                        $this->expected=$domain;
                        $result=['domain'=>$domain,'price'=>$this->mode==='unpriced'?[]:$price,'years'=>1,'status'=>'confirmation_required','paymentSource'=>'Account funds',
                            'confirmationToken'=>$this->token,'disclosure'=>['seller'=>['summary'=>'Spaceship'],'terms'=>['a','b'],'refundsAndCancellation'=>'Non-refundable']];
                    }
                    break;
                case 'async_operation_get':
                    $this->checks++;
                    $result=['operationId'=>'abc123','status'=>$this->mode==='pending'?'pending':'success'];break;
                case 'domains_list':
                    $result=['items'=>[['name'=>$domain,'isPremium'=>false,'autoRenew'=>$this->mode==='renew','lifecycleStatus'=>'registered',
                        'contacts'=>['registrant'=>$this->contact],'privacyProtection'=>['level'=>'high'],'nameservers'=>['provider'=>'basic']]]];break;
                default:throw new \LogicException('Unexpected RPC');
            }
            $value=['structuredContent'=>$result,'content'=>[['type'=>'text','text'=>'Registration terms and price']]];
        }
        return [200,"event: message\ndata: ".json_encode(['id'=>$rpc['id'],'result'=>$value],JSON_THROW_ON_ERROR)."\n\n",'test-session'];
    }
}

function checkRegistration(Database $db,string $root,array $owner,array $manager,array $client):void
{
    InventorySchema::install($db);
    $dns=new SpaceshipFixture();
    $service=new WebsiteOwnerDomain($db,$root,$dns(...));
    $connect=['action'=>'spaceshipConnect','probe'=>'new-shop.example.org','connection'=>$service->overview($owner,7)['pages']['revision'],
        'key'=>bin2hex(random_bytes(18)),'secret'=>bin2hex(random_bytes(32))];
    $service->configure($owner,7,$connect);
    $fixture=new RegistrationFixture();
    $call=fn(array $input)=>(new WebsiteDomainPurchase($db,$root,$fixture(...)))->action($owner,$input);
    foreach([$manager,$client] as $other)foreach(['connect','quote','purchase','disconnect','status'] as $action)
        reject(fn()=>(new WebsiteDomainPurchase($db,$root,$fixture(...)))->action($other,['action'=>$action]),403);
    $setup=$call(['action'=>'connect']);
    $callback=['action'=>'callback','state'=>$setup['state'],'code'=>bin2hex(random_bytes(15))];
    reject(fn()=>$call(['state'=>'wrong']+$callback),409);
    must($call($callback)['connected'],'connected');
    reject(fn()=>$call($callback),409);
    $name='only-this-shop.shop';
    $preview=['action'=>'quote','hostname'=>'www.'.$name];
    reject(fn()=>$call(['hostname'=>'www.omnigoglobal.com']+$preview),400);
    foreach(['premium','taken','unpriced'] as $mode){
        $fixture->mode=$mode;
        reject(fn()=>$call($preview),409);
    }
    $fixture->mode='pending';
    $price=$call($preview);
    $store=['name'=>'Registration A','marketplaces'=>[],'profile'=>['contactName'=>'Fixture'],
        'setupOptions'=>['live'=>['orders','shipments'],'manual'=>[]],
        'initialPolicy'=>CustomerInitialPolicy::template($db),
        'modules'=>['shipments'=>true,'deliveries'=>false],'servicePreferences'=>['price'=>'omnigo','shipping'=>'carrier',
            'invoice'=>'manual','fulfillment'=>'carrier'],'stockSourceModel'=>'manual'];
    $form=['action'=>'purchase','quote'=>$price['quote'],'hostname'=>$name,'cents'=>749,'store'=>$store,'confirm'=>true];
    foreach([['cents'=>1],['hostname'=>'other.shop'],['quote'=>'fake'],['confirm'=>false]] as $bad)reject(fn()=>$call($bad+$form),409);
    must(!$fixture->charges,'preview never pays');
    $purchase=$call($form);
    $id=$purchase['id'];
    must($purchase['state']==='pending'&&isset($purchase['login'])&&$fixture->charges===1,'single new store');
    reject(fn()=>$call($form),409);
    reject(fn()=>$call($preview),409);
    $service=new WebsiteOwnerDomain($db,$root,$fixture(...));
    $job=fn()=>$service->overview($owner,$id)['pages']['job'];
    $service->work();
    must($job()['phase']==='registration'&&$fixture->checks===1,'no provisioning while pending');
    $fixture->mode='renew';
    $retry=fn()=>$service->advance($owner,$id,['action'=>'pagesRetry','revision'=>$service->overview($owner,$id)['domain']['revision']]);
    $retry();
    must($job()['phase']==='registration'&&$job()['error']!=='','wrong renewal blocks DNS');
    $fixture->mode='success';
    $retry();
    must($job()['phase']==='delegation'&&$fixture->charges===1,'release only after verification');
    $service=new WebsiteOwnerDomain($db,$root,$dns(...));
    $checkDns=fn()=>$service->advance($owner,$id,['action'=>'pagesRetry','revision'=>$service->overview($owner,$id)['domain']['revision']]);
    $dns->delegated=false;
    $checkDns();
    must($job()['phase']==='delegation'&&!$dns->writes,'no fall-through during DNS propagation');
    $dns->delegated=true;
    $checkDns();
    must($job()['phase']==='zone'&&$fixture->charges===1,'resume with the same order');
    foreach(['changed','lost'] as $mode){
        $fixture->mode=$mode;
        $domain=$mode.'-registration.shop';
        $offer=$call(['hostname'=>$domain]+$preview);
        $fields=['hostname'=>$domain,'quote'=>$offer['quote'],'store'=>['name'=>'Registration '.$mode]]+$form;
        $attempt=$call($fields);
        must($attempt['state']===($mode==='lost'?'unknown':'changed'),'safe interruption');
        reject(fn()=>$call($fields),409);
        if($mode==='changed'){
            $company=$attempt['id'];
            $new=$call(['company'=>$company,'hostname'=>$domain]+$preview);
            $fixture->mode='pending';
            $resumed=$call(['company'=>$company,'quote'=>$new['quote']]+$fields);
            must($resumed['id']===$company&&$resumed['state']==='pending','reconfirm in the same store');
        }else reject(fn()=>$call(['hostname'=>$domain]+$preview),409);
    }
    $public=json_encode([$db->all('SELECT * FROM website_registration'),$price,$db->all('SELECT * FROM audit')],JSON_THROW_ON_ERROR);
    must(!str_contains($public,$fixture->secret)&&!str_contains($public,$fixture->token),'tokens protected');
    must(!$call(['action'=>'disconnect'])['connected']&&$fixture->charges===4,'disconnect');
    echo "PASS registration, private OAuth, owner only, locked price, reapproval, single-use, unknown outcomes and DNS gate\n";
}
