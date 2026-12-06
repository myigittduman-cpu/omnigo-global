<?php
declare(strict_types=1);
namespace Omnigo;

final class CommerceOAuth
{
    public function __construct(private Database $db,private DeliveryCipher $cipher,private CommerceQueue $queue,private string $redirect,private string $origin=''){}
    public function start(int $company,array $user):array
    {
        Security::admin($user);$c=(new CommerceConnections($this->db,$this->cipher))->read($company,'parasut');if(!$c)Http::fail(409,'Önce Paraşüt test istemcisini kaydedin.');
        $p=parse_url($this->redirect);
        $local=preg_match('~^http://localhost:[0-9]{1,5}$~D',$this->origin)===1
            &&$this->redirect===$this->origin.'/commerce-setup.html';
        if(!$p||(($p['scheme']??'')!=='https'&&!$local)||isset($p['user'])||isset($p['pass'])||isset($p['fragment']))
            Http::fail(503,'Paraşüt geri dönüş adresi hazırlanmalı.');
        $session=$user['token']??'';if(!is_string($session)||strlen($session)!==64)Http::fail(401,'Giriş oturumunu doğrulayın.');
        $state=bin2hex(random_bytes(32));$verifier=bin2hex(random_bytes(32));$stateHash=hash('sha256',$state);
        $payload=['verifier'=>$verifier,'redirect'=>$this->redirect,'version'=>$c['version']];
        $this->db->run('INSERT INTO commerce_oauth(state_hash,company_id,user_id,session_hash,payload,expires) VALUES(?,?,?,?,?,?)',[$stateHash,$company,$user['id'],hash('sha256',$session),$this->cipher->seal($company,'commerce-oauth:'.$stateHash,$payload),time()+600]);
        return ['url'=>ParasutGateway::authorization($c['configuration'],$this->redirect,$state,$verifier),'expiresIn'=>600];
    }
    public function finish(int $company,array $user,array $input):array
    {
        if(($input['mode']??'test')!=='test')Http::fail(409,'Paraşüt canlı yetkilendirmesi henüz etkin değil.');
        Security::admin($user);$state=$input['state']??'';$code=$input['code']??'';
        if(!is_string($state)||!preg_match('/^[a-f0-9]{64}$/D',$state)||!is_string($code)||strlen($code)<1||strlen($code)>4096)Http::fail(400,'Paraşüt yetkilendirmesi geçersiz.');
        return TransactionRetry::run($this->db,function()use($company,$user,$state,$code){
            $hash=hash('sha256',$state);$r=$this->db->one('SELECT * FROM commerce_oauth WHERE state_hash=? AND company_id=?'.$this->db->lock(),[$hash,$company]);
            if(!$r||$r['used']||$r['expires']<time()||(int)$r['user_id']!==(int)$user['id']||!hash_equals($r['session_hash'],hash('sha256',(string)($user['token']??''))))Http::fail(403,'Paraşüt onay oturumu eşleşmiyor veya süresi doldu.');
            $v=$this->cipher->open($company,'commerce-oauth:'.$hash,$r['payload']);$c=(new CommerceConnections($this->db,$this->cipher))->read($company,'parasut');if(!$c||$c['version']!==$v['version'])Http::fail(409,'Bağlantı değişti; Paraşüt yetkilendirmesini yeniden başlatın.');
            $this->db->run('UPDATE commerce_oauth SET used=1 WHERE state_hash=?',[$hash]);
            return $this->queue->enqueue($company,'parasut','oauth',$hash,['code'=>$code,'verifier'=>$v['verifier'],'redirect'=>$v['redirect']]);
        });
    }
    public function context(array $user,mixed $state,mixed $mode='test'):array
    {
        Security::admin($user);if(!is_string($state)||!preg_match('/^[a-f0-9]{64}$/D',$state))Http::fail(400,'Paraşüt onay oturumu geçersiz.');
        if($mode!=='test')Http::fail(409,'Paraşüt canlı yetkilendirmesi henüz etkin değil.');
        $row=$this->db->one('SELECT company_id,user_id,session_hash,expires,used FROM commerce_oauth WHERE state_hash=?',[hash('sha256',$state)]);
        if(!$row||$row['used']||$row['expires']<time()||(int)$row['user_id']!==(int)$user['id']||!hash_equals($row['session_hash'],hash('sha256',(string)($user['token']??''))))Http::fail(403,'Paraşüt onay oturumu eşleşmiyor veya süresi doldu.');
        return ['company'=>(int)$row['company_id'],'mode'=>'test'];
    }
}
