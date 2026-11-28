<?php
declare(strict_types=1);
namespace Omnigo;

/** Yeni kurulum satırlarını tanır; işletme verisi içeren hedefleri değiştirmez. */
final class BackupRestoreTarget
{
    public static function prepare(Database $target,array $tables):void
    {
        if(!$target->pdo->inTransaction())throw new \LogicException('Geri yükleme hedefi işlem içinde denetlenmeli.');
        foreach($tables as $table){
            $rows=$target->all("SELECT * FROM `$table` LIMIT 2".$target->lock());
            $seededInstall=$table==='install_state'&&count($rows)===1&&(string)($rows[0]['id']??'')==='1';
            $seededPreference=$table==='application_preferences'&&count($rows)===1
                &&($rows[0]['preference_key']??null)==='operation_mail_enabled'
                &&in_array((string)($rows[0]['preference_value']??''),['0','1'],true)
                &&(string)($rows[0]['version']??'')==='1';
            if($rows&&!$seededInstall&&!$seededPreference)throw new \RuntimeException('Hedef boş değil; mevcut verilerin üzerine yazılmadı.');
        }
        $target->run('DELETE FROM install_state');
        if(in_array('application_preferences',$tables,true))
            $target->run("DELETE FROM application_preferences WHERE preference_key='operation_mail_enabled'");
    }
}
