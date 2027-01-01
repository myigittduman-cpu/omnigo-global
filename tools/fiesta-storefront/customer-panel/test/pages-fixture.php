<?php
declare(strict_types=1);
namespace Omnigo;

final class PagesFixture
{
    public array $calls=[];
    public bool $denied=false;
    public bool $swap=false;
    public ?string $host=null;
    public string $domainStatus='pending';
    public bool $lost=false;
    public bool $foreign=false;
    public ?string $worker=null;
    public ?string $marker=null;
    public ?array $manifest=null;

    public function __invoke(string $method,string $path,string|array|null $body,bool $jwt):array
    {
        $this->calls[]=$method.' '.$path;
        $data=is_string($body)?json_decode($body,true,16,JSON_THROW_ON_ERROR):$body;
        if($this->denied)return [403,'{}'];
        if(str_starts_with($path,'/pages/assets/')){
            if(!$jwt)throw new \RuntimeException('Missing asset authorization');
            $result=match(basename($path)){
                'check-missing'=>$data['hashes'],
                'upload'=>$this->upload($data),
                'upsert-hashes'=>[],
            };
        }else{
            if($jwt||!preg_match('~^/accounts/[a-f0-9]{32}/pages/projects(?:\?per_page=1|/(og-[a-f0-9]{24})(/.*)?)?$~D',$path,$matches))
                throw new \RuntimeException('Unexpected request');
            $name=$matches[1]??$data['name']??'';
            $latest=$this->foreign?['id'=>'unrelated']:($this->marker?['id'=>'published-id','deployment_trigger'=>['metadata'=>['commit_message'=>$this->marker]]]:null);
            $result=match($matches[2]??''){
                ''=>$name===''?[]:['id'=>$this->swap?'unexpected':'project-id','name'=>$name,'production_branch'=>'main','subdomain'=>$name.'.pages.dev',
                    'latest_deployment'=>$latest,'canonical_deployment'=>$latest],
                '/upload-token'=>['jwt'=>bin2hex(random_bytes(30))],
                '/deployments'=>$this->deploy($data),
                '/deployments/published-id'=>['id'=>'published-id','environment'=>'production','latest_stage'=>['name'=>'deploy','status'=>'success']],
                '/domains'=>$method==='POST'?['name'=>$this->host=$data['name']]:
                    ($this->host===null?[]:[['name'=>$this->host,'status'=>$this->domainStatus]])
            };
            if($this->lost&&str_ends_with($path,'/deployments'))return [502,'{}'];
        }
        return [200,json_encode(['success'=>true,'result'=>$result],JSON_THROW_ON_ERROR)];
    }

    private function upload(array $data):array
    {
        if(count($data)<50)throw new \RuntimeException('No assets');
        foreach($data as $file){
            if(!$file['base64']||base64_decode($file['value'],true)===false||!preg_match('/^[a-f0-9]{32}$/D',$file['key']))
                throw new \RuntimeException('Invalid asset');
        }
        return [];
    }

    private function deploy(array $data):array
    {
        $this->worker=$data['_worker.js']->data;
        $this->manifest=json_decode($data['manifest'],true,16,JSON_THROW_ON_ERROR);
        if(!str_contains($this->worker,'export default')||$data['branch']!=='main'||count($this->manifest)<50||
            isset($this->manifest['/_worker.js'])||!str_contains($data['_routes.json']->data,'/*'))throw new \RuntimeException('Bad form');
        $this->marker=$data['commit_message'];
        return ['id'=>'published-id'];
    }
}
