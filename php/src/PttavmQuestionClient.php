<?php
declare(strict_types=1);
namespace Omnigo;

final class PttavmQuestionClient
{
    public const JOB='PTT AVM Sorular';
    public const STATE_KEY='pttavm_questions';
    private const BASE='https://integration-api.pttavm.com/api/v1/product-questions/';
    public function __construct(private QuestionReadTransport $transport=new QuestionReadTransport()){}
    public function page(array $config,int $page,bool $answered,int $deadline,?string $through=null):array
    {
        if($page<1||$page>100)throw new SyncFailure(422);
        $query=['page'=>$page,'pageSize'=>100,'isAnswered'=>$answered?'true':'false'];
        if($answered){$end=new \DateTimeImmutable($through??'today',new \DateTimeZone('Europe/Istanbul'));$query+=['startDate'=>$end->modify('-29 days')->format('Y-m-d'),'endDate'=>$end->format('Y-m-d')];}
        $data=$this->get($config,'?'.http_build_query($query),$deadline);$rows=$data['items']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>100||($data['page']??null)!==$page||!is_bool($data['hasNextPage']??null)||($data['hasNextPage']&&(!$rows||$page===100))||!is_int($data['totalCount']??null)||$data['totalCount']<count($rows)||!is_int($data['totalPages']??null)||$data['hasNextPage']!==($page<$data['totalPages']))throw new SyncFailure(422);
        $threads=[];foreach($rows as $row){$thread=PttavmQuestionMapper::thread($row);if(isset($threads[$thread['id']]))throw new SyncFailure(422);$threads[$thread['id']]=$thread;}
        return ['threads'=>array_values($threads),'complete'=>!$data['hasNextPage']];
    }
    public function detail(array $config,string $id,int $deadline):array
    {
        $id=PttavmQuestionMapper::id($id);$thread=PttavmQuestionMapper::thread($this->get($config,rawurlencode($id),$deadline));
        if($thread['id']!==$id)throw new SyncFailure(422);return $thread;
    }
    public function reply(array $config,string $id,string $body,int $deadline,?callable $beforeSend=null):array
    {
        if(!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD',$id)||!mb_check_encoding($body,'UTF-8')||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$body)||mb_strlen(trim($body))<5||mb_strlen($body)>2000)throw new InboxFailure(422);
        try{
            $headers=$this->headers($config);if($beforeSend)$beforeSend();
            $reply=json_decode($this->transport->read(self::BASE.rawurlencode($id).'/answer',$headers,$deadline,json_encode(['text'=>$body],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),true,32,JSON_THROW_ON_ERROR);
            if(($reply['questionId']??null)!==$id||($reply['submitted']??null)!==true)throw new InboxFailure(502,0,true);
        }catch(SyncFailure $e){throw new InboxFailure($e->httpStatus,$e->retryAfter,!in_array($e->httpStatus,[400,401,403,404,409,413,415,422,429],true));}
        catch(\JsonException){throw new InboxFailure(502,0,true);}
        return ['accepted'=>true];
    }
    private function get(array $config,string $suffix,int $deadline):array
    {
        try{$data=json_decode($this->transport->read(self::BASE.$suffix,$this->headers($config),$deadline),true,64,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new SyncFailure(502);}
        if(!is_array($data)||array_is_list($data))throw new SyncFailure(422);return $data;
    }
    private function headers(array $config):array
    {
        if(empty($config['enabled']))throw new SyncFailure(403);
        foreach(['apiKey','accessToken'] as $key)if(!is_string($config[$key]??null)||trim($config[$key])===''||preg_match('/[\r\n]/',$config[$key]))throw new SyncFailure(422);
        return ['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'Content-Type: application/json','X-Correlation-Id: '.bin2hex(random_bytes(16))];
    }
}
