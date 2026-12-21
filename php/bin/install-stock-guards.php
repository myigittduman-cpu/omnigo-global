<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerPermissions,Database,MarketplaceStockSchema};

final class StockGuardInstaller
{
    private const PREFIX='stock_owner:entegra:';

    /** @return array{int,bool} */
    private static function owner(Database $db,bool $lock=false):array
    {
        $suffix=$lock?$db->lock():'';
        $companies=$db->all('SELECT id,name FROM companies ORDER BY id'.$suffix);
        $keys=$db->all("SELECT preference_key FROM application_preferences WHERE preference_key LIKE 'stock!_owner:entegra:%' ESCAPE '!'".$suffix);
        $matches=[];
        $known=[];
        foreach($companies as $company){
            $id=(int)$company['id'];
            $known[self::PREFIX.$id]=$id;
            if(CustomerPermissions::isVizyonaName($company['name']))$matches[]=$id;
        }
        $registered=$keys!==[];
        $id=$registered?($known[$keys[0]['preference_key']]??0):($matches[0]??0);
        if(count($keys)>1||$id<1||($matches!==[]&&$matches!==[$id])){
            throw new DomainException('Vizyona mağazası tekil olarak doğrulanamadı. Mevcut Entegra kaydını ve mağaza adlarını kontrol edin.');
        }
        return [$id,$registered];
    }

    public static function run(Database $db,bool $apply,bool $migrate=false):string
    {
        [$id,$registered]=self::owner($db);
        if(!$apply)return $registered?'Mevcut Entegra kaydı korunacak.':'Entegra kaydı eklenecek.';
        // MySQL DDL implicitly commits. Resolve identity before DDL and recheck under lock afterwards.
        if($migrate)MarketplaceStockSchema::installSubmissionTiming($db);
        elseif(!MarketplaceStockSchema::hasSubmissionTiming($db)){
            $db->one('SELECT preference_key,preference_value,version,updated FROM application_preferences WHERE 1=0');
        }
        return $db->transaction(static function()use($db,$id,$registered):string{
            [$current,$exists]=self::owner($db,true);
            if($current!==$id||($registered&&!$exists))throw new DomainException('Mağaza eşleşmesi işlem sırasında değişti.');
            if($exists)return 'Mevcut Entegra kaydı korundu.';
            $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
                [self::PREFIX.$id,'1',time()]);
            return 'Entegra kaydı eklendi.';
        });
    }
}

if(realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__)return;
try{
    if(!in_array(array_slice($argv,1),[[],['--apply'],['--apply','--migrate']],true))throw new DomainException('Kullanım: php install-stock-guards.php [--apply [--migrate]]');
    $config=require (getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');
    echo StockGuardInstaller::run(new Database($config['database']),$argc>=2,$argc===3),PHP_EOL;
}catch(Throwable $error){
    fwrite(STDERR,($error instanceof DomainException?$error->getMessage():'Stok korumaları doğrulanamadı. Yapılandırmayı ve tablo durumunu kontrol edin.').PHP_EOL);
    exit(1);
}
