<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,GmailMessages,GmailWorkspace,GmailWorkspaceRoutes,HttpError,Security};

function check(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function rejected(callable $action,int $status):void{
    try{$action();}catch(HttpError $error){check($error->getCode()===$status,'Unexpected rejection');return;}
    throw new RuntimeException('Request should have been rejected');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("INSERT INTO companies VALUES(1,'Fixture 1'),(2,'Fixture 2')");
$db->run("INSERT INTO users VALUES(1,'owner@example.test','Owner','unused','admin',NULL),(2,'other@example.test','Another admin','unused','admin',NULL),
    (3,'client@example.test','Client','unused','client',1),(4,'other-client@example.test','Other client','unused','client',2)");
$db->run('INSERT INTO sessions VALUES(?,?,?,?),(?,?,?,?)',['fixture-session',1,'fixture-csrf',time()+600,'client-session',3,'fixture-csrf',time()+600]);
$security=new Security($db,[]);
$saved=[];
$profile='account@example.test';
$scope='https://www.googleapis.com/auth/gmail.modify';
$mock=static function(string $method,string $url,array $headers,?string $body)use(&$saved,&$profile,&$scope):array{
    $saved[]=['method'=>$method,'url'=>$url];
    if(str_ends_with($url,'/messages/batchDelete'))return ['status'=>204,'body'=>''];
    $data=match(true){
        str_ends_with($url,'/token')=>['access_token'=>'fixture-access','scope'=>$scope,'refresh_token'=>'fixture-refresh'],
        str_ends_with($url,'/profile')=>['emailAddress'=>$profile],
        default=>['threads'=>[]]
    };
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
};
$gmail=new GmailWorkspace($db,['enabled'=>true,'client_id'=>'fixture.apps.googleusercontent.com','client_secret'=>'fixture-secret',
    'allowed_email'=>'account@example.test','callback_origin'=>'https://yonetim.omnigoglobal.com'],
    'https://portal.omnigoglobal.com',DeliveryCipher::withKey(str_repeat('k',32)),$mock);
$admin=['id'=>1,'role'=>'admin','token'=>'fixture-session'];
$client=['id'=>3,'role'=>'client','company_id'=>1,'token'=>'client-session'];
$auth=$gmail->authorize(0,0,$admin);
$pending=$db->one("SELECT preference_key FROM application_preferences WHERE preference_key LIKE 'gmail:oauth:%'");
check(strlen($pending['preference_key'])<=64,'OAuth state key fits the production preference column');
parse_str(parse_url($auth,PHP_URL_QUERY),$query);
check(strlen($query['state'])===43&&strlen($query['code_challenge'])===43,'Consent uses state and PKCE');
check($query['redirect_uri']==='https://yonetim.omnigoglobal.com/api/gmail/callback','Customer and administrator share canonical callback');
check($query['login_hint']==='account@example.test','Shared OAuth suggests only the configured account');
$gmail->accept($query['state'],'fixture-code',$security);
check($gmail->status(0,0)['email']==='account@example.test','Single corporate Gmail connection is available to administrator role');
check($gmail->status(0,2)['email']===null&&$gmail->status(1,3)['email']===null,'Corporate Gmail credentials are absent from personal mailboxes');
rejected(fn()=>$gmail->accept($query['state'],'fixture-code',$security),400);
$current=$gmail->gmail(0,0);
check($current('GET','threads')['threads']===[],'Authenticated read uses Gmail API');
$tokenRow=$db->one("SELECT preference_value FROM application_preferences WHERE preference_key='gmail:account:0:0'");
check(!str_contains($tokenRow['preference_value'],'fixture-refresh'),'Refresh token is encrypted at rest');
check(!$gmail->status(0,0)['canEmptyTrash'],'Ordinary connection has no permanent deletion scope');
$before=count($saved);
rejected(fn()=>$gmail->gmail(0,0,true),403);
check(count($saved)===$before,'Permission is checked before asking Google for a token');
parse_str(parse_url($gmail->authorize(0,0,$admin,true),PHP_URL_QUERY),$extended);
check($extended['scope']==='https://mail.google.com/','Permanent deletion asks for its dedicated Google consent');
rejected(fn()=>$gmail->accept($extended['state'],'no-extra-consent',$security),403);
check($gmail->status(0,0)['email']==='account@example.test'&&!$gmail->status(0,0)['canEmptyTrash'],'Declining extra access retains the mailbox');
$scope='https://mail.google.com/';
parse_str(parse_url($gmail->authorize(0,0,$admin,true),PHP_URL_QUERY),$extended);
$gmail->accept($extended['state'],'full-consent',$security);
check($gmail->status(0,0)['canEmptyTrash']&&!$gmail->status(1,3)['canEmptyTrash'],'Permanent deletion stays on the consenting mailbox');
check($gmail->gmail(0,0,true)('POST','messages/batchDelete',['ids'=>['fixture-trash']])===[],'Gmail batch deletion accepts HTTP 204');
$scope='https://www.googleapis.com/auth/gmail.modify';
rejected(fn()=>$gmail->gmail(0,0,true),403);

$routes=new GmailWorkspaceRoutes($db,$security,['origin'=>'https://yonetim.omnigoglobal.com']);
$_GET=['mailbox'=>'shared'];
rejected(fn()=>$routes->handle('/api/gmail/status','GET',$client),403);
rejected(fn()=>$routes->handle('/api/gmail/empty-trash','POST',$client),403);
rejected(fn()=>$routes->handle('/api/gmail/trash-selected','POST',$client),403);
rejected(fn()=>$routes->handle('/api/gmail/assignments/3','PUT',$client),403);
rejected(fn()=>$routes->handle('/api/gmail/mailboxes','GET',$client),403);
$_GET=['company'=>'2','mailbox'=>'customer:3'];
rejected(fn()=>$routes->handle('/api/gmail/status','GET',$admin),404);
check(GmailWorkspace::managedOwner($db,$security,1,3)&&!GmailWorkspace::managedOwner($db,$security,2,3),
    'A managed mailbox must belong to the selected store.');
$_GET=[];
rejected(fn()=>$gmail->assign(1,3,['email'=>'account@example.test']),400);
rejected(fn()=>$gmail->assign(1,3,['email'=>'external@gmail.com']),400);
$configured=$gmail->assign(1,3,['email'=>'external@gmail.com','clientId'=>'external-fixture.apps.googleusercontent.com','clientSecret'=>'external-fixture-secret']);
check($configured['hasSecret']&&!array_key_exists('clientSecret',$configured),'Stored OAuth secret is never returned');
$personal=$gmail->authorize(1,3,$client);
parse_str(parse_url($personal,PHP_URL_QUERY),$personalQuery);
check($personalQuery['client_id']==='external-fixture.apps.googleusercontent.com','Personal Gmail uses its assigned OAuth client');
rejected(fn()=>$gmail->accept($personalQuery['state'],'shared-account-code',$security),403);
$profile='external@gmail.com';
$personal=$gmail->authorize(1,3,$client);
parse_str(parse_url($personal,PHP_URL_QUERY),$personalQuery);
$gmail->accept($personalQuery['state'],'fixture-code',$security);
check($gmail->status(1,3)['email']==='external@gmail.com'&&$gmail->status(2,4)['email']===null,'Personal link belongs only to selected user and store');
parse_str(parse_url($gmail->authorize(1,3,$admin,false,true),PHP_URL_QUERY),$managedQuery);
$gmail->accept($managedQuery['state'],'managed-fixture-code',$security);
check($gmail->status(1,3)['email']==='external@gmail.com'&&$gmail->status(0,0)['email']==='account@example.test',
    'Administrative consent links only the selected managed mailbox.');
check($gmail->assign(1,3,['email'=>'external@gmail.com','clientId'=>'external-fixture.apps.googleusercontent.com'])['connected'],'Saving identical settings keeps the connection');
$gmail->assign(1,3,['email'=>'next@example.test']);
check($gmail->status(1,3)['email']===null&&$gmail->status(0,0)['email']==='account@example.test','Changing a personal address leaves shared mailbox intact');
rejected(fn()=>$gmail->gmail(1,3),409);

$sent=null;
$mail=new GmailMessages(static function(string $method,string $path,?array $data=null)use(&$sent):array{
    if($path==='messages/send'){$sent=$data;return ['threadId'=>'thread456'];}
    if($path==='messages/message123?format=metadata')return ['threadId'=>'thread456','payload'=>['headers'=>[
       ['name'=>'From','value'=>'Fixture <sender@example.test>'],['name'=>'Subject','value'=>'Test konu'],
       ['name'=>'Message-ID','value'=>'<original@example.test>'],
    ]]];
    if($path==='threads/thread456?format=full')return ['messages'=>[['id'=>'message123','payload'=>[
        'mimeType'=>'text/html','body'=>['data'=>GmailWorkspace::encode('<p>Örnek içerik</p>')]]]]];
    return [];
});
check($mail->thread('thread456')['messages'][0]['body']==='Örnek içerik','Message body becomes plain text');
check($mail->send(['replyToMessage'=>'message123','body'=>'Merhaba efendim'],'account@example.test')['threadId']==='thread456','Reply remains on its thread');
$decoded=base64_decode(strtr($sent['raw'],'-_','+/'),true);
check(str_contains($decoded,"In-Reply-To: <original@example.test>\r\n")&&str_contains($decoded,"To: sender@example.test\r\n"),'Reply uses provider headers');
rejected(fn()=>$mail->send(['to'=>"sample@example.test\r\nBcc: other@example.test",'body'=>'Fixture'],'account@example.test'),400);

$calls=[];
$trashPage=['messages'=>[['id'=>'trash-a','threadId'=>'mixed'],['id'=>'trash-b','threadId'=>'mixed']],'nextPageToken'=>'second-page'];
$mail=new GmailMessages(static function(string $method,string $path,?array $data=null)use(&$calls,&$trashPage):array{
    $calls[]=[$method,$path,$data];
    if(str_starts_with($path,'messages?'))return $trashPage;
    if($path==='threads/thread-b/trash')throw new HttpError('Fixture limit',429);
    return [];
});
rejected(fn()=>$mail->trashSelected(['thread-a','bad/path']),400);
check($calls===[],'All selected IDs are validated before moving any conversation');
check($mail->trashSelected(['thread-a','thread-a','thread-b','thread-c'])===['trashed'=>['thread-a'],'remaining'=>['thread-b','thread-c'],'limited'=>true],
    'Partial trash action preserves remaining selections and respects Google rate limits');
$result=$mail->emptyTrash();
check($result['processed']===2&&$result['hasMore']&&$calls[2]===['GET','messages?labelIds=TRASH&includeSpamTrash=true&maxResults=500',null]&&
    $calls[3]===['POST','messages/batchDelete',['ids'=>['trash-a','trash-b']]],'Trash is emptied by message, never by whole thread');
rejected(fn()=>$mail->emptyTrash($result['batch']),409);
check(count($calls)===5,'A repeated result is not sent to deletion again');
$trashPage=[];
check($mail->emptyTrash()['processed']===0&&count($calls)===6,'An empty folder makes no delete request');
echo "Gmail testleri geçti.\n";
