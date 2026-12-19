<?php
declare(strict_types=1);
namespace Omnigo;

final class GmailMessages
{
    private const LABELS=['inbox'=>'INBOX','sent'=>'SENT','starred'=>'STARRED','trash'=>'TRASH','all'=>''];

    public function __construct(private \Closure $api){}

    public function list(string $folder,string $query,string $page):array
    {
        if(!array_key_exists($folder,self::LABELS)||strlen($query)>500||strlen($page)>1024)Http::fail(400,'Posta filtresi geçersiz.');
        $fields=['maxResults'=>10,'includeSpamTrash'=>$folder==='trash'?'true':'false'];
        if(self::LABELS[$folder]!=='')$fields['labelIds']=self::LABELS[$folder];
        if($page!=='')$fields['pageToken']=$page;
        if($query!=='')$fields['q']=$query;
        $data=($this->api)('GET','threads?'.http_build_query($fields));
        $items=[];$stop=microtime(true)+5;
        foreach($data['threads']??[] as $thread){
            $id=self::id($thread['id']??null);
            $preview=['id'=>$id,'snippet'=>(string)($thread['snippet']??''),'subject'=>'','from'=>'','date'=>'','labels'=>[]];
            if(microtime(true)<$stop){
                try{
                    $details=($this->api)('GET','threads/'.$id.'?format=metadata');
                    $messages=$details['messages']??[];
                    $last=end($messages);
                    if(is_array($last)){
                        $preview=self::display($last,false)+$preview;
                        foreach($messages as $message)if(in_array('UNREAD',$message['labelIds']??[],true)){
                            if(!in_array('UNREAD',$preview['labels'],true))$preview['labels'][]='UNREAD';
                            break;
                        }
                    }
                }catch(HttpError $error){if($error->getCode()===429)break;}
            }
            $items[]=$preview;
        }
        return ['items'=>$items,'nextPage'=>$data['nextPageToken']??''];
    }

    public function thread(string $id):array
    {
        $record=($this->api)('GET','threads/'.self::id($id).'?format=full');
        return ['id'=>$id,'messages'=>array_map(static fn(array $message):array=>self::display($message,true),$record['messages']??[])];
    }

    public function send(array $input,string $author):array
    {
        $to=$input['to']??null;
        $subject=$input['subject']??'';
        $body=$input['body']??null;
        $messageId=$input['replyToMessage']??null;
        $thread=null;$refs='';
        if($messageId!==null){
            $message=($this->api)('GET','messages/'.self::id($messageId).'?format=metadata');
            $headers=self::headers($message);
            $from=$headers['reply-to']??$headers['from']??'';
            if(preg_match('/<([^<>]+)>/',$from,$match))$from=$match[1];
            $to=$from;
            $subject=$headers['subject']??'';
            $original=$headers['message-id']??'';
            if(!preg_match('/^<[^\s<>@]+@[^\s<>@]+>$/D',$original))Http::fail(400,'Yanıtın ileti kimliği doğrulanamadı.');
            $refs="In-Reply-To: $original\r\nReferences: $original\r\n";
            $thread=self::id($message['threadId']??null);
        }
        if(!is_string($to)||!filter_var($to,FILTER_VALIDATE_EMAIL)||!filter_var($author,FILTER_VALIDATE_EMAIL))Http::fail(400,'Geçerli bir e-posta adresi girin.');
        if(!is_string($subject)||preg_match('/[\r\n\x00]/',$subject)||mb_strlen($subject)>250||
            !is_string($body)||trim($body)===''||strlen($body)>50000)Http::fail(400,'Konu ve ileti içeriğini kontrol edin.');
        $encoded=mb_encode_mimeheader($subject,'UTF-8','B',"\r\n",9);
        $message="From: $author\r\nTo: $to\r\nSubject: $encoded\r\n".$refs
            ."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .chunk_split(base64_encode($body),76,"\r\n");
        $payload=['raw'=>GmailWorkspace::encode($message)];
        if($thread!==null)$payload['threadId']=$thread;
        $sent=($this->api)('POST','messages/send',$payload);
        return ['sent'=>true,'threadId'=>$sent['threadId']??$thread];
    }

    public function update(string $id,string $operation):array
    {
        $path='threads/'.self::id($id);
        match($operation){
            'archive'=>($this->api)('POST',$path.'/modify',['removeLabelIds'=>['INBOX']]),
            'read'=>($this->api)('POST',$path.'/modify',['removeLabelIds'=>['UNREAD']]),
            'unread'=>($this->api)('POST',$path.'/modify',['addLabelIds'=>['UNREAD']]),
            'star'=>($this->api)('POST',$path.'/modify',['addLabelIds'=>['STARRED']]),
            'unstar'=>($this->api)('POST',$path.'/modify',['removeLabelIds'=>['STARRED']]),
            'trash'=>($this->api)('POST',$path.'/trash'),
            'restore'=>($this->api)('POST',$path.'/untrash'),
            default=>Http::fail(400,'Bu Gmail işlemi desteklenmiyor.'),
        };
        return ['updated'=>true];
    }

    public function trashSelected(mixed $ids):array
    {
        if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>10)Http::fail(400,'Bir sayfadan en fazla 10 konuşma seçin.');
        $ids=array_values(array_unique(array_map(self::id(...),$ids)));
        $trashed=[];$deadline=microtime(true)+14;$limited=false;
        foreach($ids as $id){
            if(microtime(true)>=$deadline)break;
            try{
                $this->update($id,'trash');
                $trashed[]=$id;
            }catch(HttpError $error){
                if($error->getCode()===429){$limited=true;break;}
            }
        }
        return ['trashed'=>$trashed,'remaining'=>array_values(array_diff($ids,$trashed)),'limited'=>$limited];
    }

    public function emptyTrash(string $previousBatch=''):array
    {
        // Read message IDs directly. A conversation can contain messages outside Trash.
        $data=($this->api)('GET','messages?labelIds=TRASH&includeSpamTrash=true&maxResults=500');
        $messages=$data['messages']??[];
        if(!is_array($messages)||!array_is_list($messages)||count($messages)>500||(!$messages&&!empty($data['nextPageToken'])))
            Http::fail(502,'Çöp kutusundaki iletiler doğrulanamadı.');
        if(!$messages)return ['processed'=>0,'hasMore'=>false,'batch'=>''];
        $ids=[];
        foreach($messages as $message)$ids[self::id($message['id']??null)]=true;
        $ids=array_map('strval',array_keys($ids));
        sort($ids,SORT_STRING);
        $batch=hash('sha256',implode(',', $ids));
        if($batch===$previousBatch)Http::fail(409,'Google çöp kutusunu güncelliyor. Kalan iletileri biraz sonra yeniden kontrol edin.');
        ($this->api)('POST','messages/batchDelete',['ids'=>$ids]);
        return ['processed'=>count($ids),'hasMore'=>!empty($data['nextPageToken']),'batch'=>$batch];
    }

    private static function id(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$value))Http::fail(400,'İleti kimliği geçersiz.');
        return $value;
    }

    private static function headers(array $message):array
    {
        $headers=[];
        foreach($message['payload']['headers']??[] as $field){
            if(is_string($field['name']??null)&&is_string($field['value']??null))
                $headers[strtolower($field['name'])]=trim(preg_replace('/[\r\n]+[ \t]*/',' ',$field['value']));
        }
        return $headers;
    }

    private static function display(array $message,bool $full):array
    {
        $fields=self::headers($message);
        $display=['messageId'=>$message['id']??'','subject'=>$fields['subject']??'','from'=>$fields['from']??'',
            'date'=>$fields['date']??'','labels'=>$message['labelIds']??[]];
        if($full){
            $bodies=['text/plain'=>[],'text/html'=>[]];
            self::parts($message['payload']??[],$bodies,0);
            $plain=implode("\n\n",$bodies['text/plain']);
            $display['body']=mb_substr($plain!==''?$plain:html_entity_decode(strip_tags(implode("\n\n",$bodies['text/html'])),ENT_QUOTES|ENT_HTML5,'UTF-8'),0,70000);
        }
        return $display;
    }

    private static function parts(array $part,array &$bodies,int $depth):void
    {
        if($depth>12||!empty($part['filename']))return;
        $mime=$part['mimeType']??'';
        $data=$part['body']['data']??null;
        if(isset($bodies[$mime])&&is_string($data)&&strlen($data)<1000000){
            $decoded=base64_decode(strtr($data,'-_','+/'),true);
            if($decoded!==false)$bodies[$mime][]=mb_convert_encoding($decoded,'UTF-8','UTF-8');
        }
        foreach($part['parts']??[] as $child)if(is_array($child))self::parts($child,$bodies,$depth+1);
    }
}
