<?php
declare(strict_types=1);
namespace Omnigo;

/** Private, disconnected recovery data. No application or worker points at this database. */
final class WebsiteRecoveryArchive
{
    private const PANEL=['website_panel_members','website_panel_owner','website_panel_control','website_panel_events','website_owner_domains'];

    public static function companion(string $storage,string $path,string $key):void
    {
        $source=$storage.'/website-panel-members.sqlite';
        if(!is_file($source))return;
        if(is_link($source))throw new \RuntimeException('Invalid member registry');
        $registry=new Database(['dsn'=>'sqlite:'.$source]);
        $archive=$path.'.web';
        $temporary=$archive.'.tmp';
        try{
            $registry->transaction(static function()use($registry,$key,$temporary,$path){
                $records=(static function()use($registry,$path){
                    yield ['type'=>'registry','archive'=>basename($path)];
                    foreach(self::PANEL as $table){
                        if(!$registry->one("SELECT name FROM sqlite_master WHERE type='table' AND name=?",[$table]))continue;
                        $columns=array_column($registry->all("PRAGMA table_info(`$table`)"),'name');
                        yield ['type'=>'table','name'=>$table,'columns'=>$columns];
                        $query=$registry->run("SELECT * FROM `$table`");
                        while($row=$query->fetch())yield ['type'=>'row','value'=>$row];
                    }
                })();
                BackupStream::write($temporary,$key,$records);
            });
            foreach(BackupStream::records($temporary,$key) as $unused){}
            if(!chmod($temporary,0600)||!rename($temporary,$archive))throw new \RuntimeException('Registry backup failed');
        }finally{if(is_file($temporary))unlink($temporary);}
    }

    private static function table(Database $target,string $table,array $columns):\PDOStatement
    {
        if(!$columns||!preg_match('/^[a-z0-9_]+$/D',$table))throw new \RuntimeException('Invalid recovery table');
        foreach($columns as $column)if(!is_string($column)||!preg_match('/^[a-z0-9_]+$/D',$column))throw new \RuntimeException('Invalid column');
        $names=implode(',',array_map(static fn(string $name):string=>'`'.$name.'`'.($name==='company_id'?' INTEGER':''),$columns));
        $target->run("CREATE TABLE `$table` ($names)");
        return $target->pdo->prepare("INSERT INTO `$table` VALUES (".implode(',',array_fill(0,count($columns),'?')).')');
    }

    private static function registry(Database $db,string $path,string $key):void
    {
        $header=false;$statement=null;
        foreach(BackupStream::records($path.'.web',$key) as $record){
            if(!$header){
                if($record!==['type'=>'registry','archive'=>basename($path)])throw new \RuntimeException('Different registry');
                $header=true;
            }elseif($record['type']==='table'&&in_array($record['name'],self::PANEL,true)){
                $statement=self::table($db,$record['name'],$record['columns']);
            }elseif($record['type']==='row'&&$statement)$statement->execute(array_values($record['value']));
            else throw new \RuntimeException('Invalid registry');
        }
        if(!$header)throw new \RuntimeException('Missing header');
    }

    /** Only the authenticated archive supplies schema identifiers, never SQL or a DSN. */
    public static function extract(string $source,string $key,string $destination,callable $progress):array
    {
        if(PHP_SAPI!=='cli'||file_exists($destination)||is_link($destination)||!mkdir($destination,0700))throw new \RuntimeException('New destination required');
        $file=null;$target=null;$statement=null;$started=time();
        try{
            $target=new Database(['dsn'=>'sqlite:'.$destination.'/portal.sqlite']);
            $target->pdo->exec('PRAGMA journal_mode=DELETE; PRAGMA max_page_count=1835008; PRAGMA temp_store=MEMORY; PRAGMA synchronous=NORMAL');
            if(!chmod($destination.'/portal.sqlite',0600))throw new \RuntimeException('Private file required');
            $rowCount=0;$fileBytes=0;$table='';$last=time();
            $details=$target->transaction(static function()use($source,$target,$key,$progress,$destination,&$file,&$statement,&$rowCount,&$fileBytes,&$table,&$last,$started){
                $details=BackupVerification::inspect($source,$key,static function(array $record)use($target,$destination,&$file,&$statement,&$rowCount,&$fileBytes,&$table,&$last,$progress,$started){
                    if(time()>$last+8){
                        $last=time();
                        if($last-$started>3600||disk_free_space($destination)<1073741824)throw new \RuntimeException('Recovery budget exhausted');
                        $progress($rowCount.' kayıt ayrılmış alana aktarıldı.');
                    }
                    switch($record['type']){
                        case 'table':
                            $table=$record['name'];
                            $statement=self::table($target,$table,$record['columns']);break;
                        case 'row':
                            $row=$record['value'];
                            if($table==='jobs'){$row['state']='blocked';$row['lease_until']=null;$row['lease_token']=null;$row['error']='Isolated recovery';}
                            if($table==='inbox_jobs'&&in_array($row['state'],['pending','running','unknown'],true)){
                                $row['state']=$row['kind']==='reply'?'unknown':'failed';$row['lease_until']=null;$row['lease_token']=null;
                            }
                            $statement->execute(array_values(BackupArchive::restoredRow($table,$row)));$rowCount++;break;
                        case 'tableEnd':
                            $statement=null;
                            if((int)$target->one("SELECT COUNT(*) n FROM `$table`")['n']!==$record['count'])throw new \RuntimeException('Record count differs');
                            break;
                        case 'file':
                            $path=$destination.'/documents/'.$record['path'];
                            if(!is_dir(dirname($path))&&!mkdir(dirname($path),0700,true))throw new \RuntimeException('Cannot create directory');
                            $file=fopen($path,'xb');
                            if(!$file||!chmod($path,0600))throw new \RuntimeException('Cannot open document');
                            break;
                        case 'chunk':
                            $chunk=base64_decode($record['data'],true);
                            $fileBytes+=strlen($chunk);
                            if($fileBytes>2147483648)throw new \RuntimeException('Document limit exceeded');
                            BackupStream::put($file,$chunk);break;
                        case 'fileEnd':
                            if(!fflush($file)||!fclose($file))throw new \RuntimeException('Cannot finish document');
                            $file=null;break;
                    }
                });
                if(is_link($source.'.web'))throw new \RuntimeException('Invalid companion');
                if(is_file($source.'.web'))self::registry($target,$source,$key);
                return $details;
            });
            if($target->pdo->query('PRAGMA quick_check')->fetchColumn()!=='ok')throw new \RuntimeException('Recovery consistency check failed');
            return ['date'=>$details['createdAt'],'tables'=>count($details['rows']),'rows'=>$rowCount,'documents'=>$details['documents'],
                'web'=>is_file($source.'.web'),'sites'=>isset($details['rows']['website_projects']),'bytes'=>filesize($destination.'/portal.sqlite')+$details['documentBytes']];
        }catch(\Throwable $error){
            if(is_resource($file))fclose($file);
            $statement=null;$target=null;
            BackupFiles::removeStaging($destination);
            throw $error;
        }
    }
}
