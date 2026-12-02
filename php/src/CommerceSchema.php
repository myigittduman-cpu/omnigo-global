<?php
declare(strict_types=1);
namespace Omnigo;

/** Ayrı, açık kurulum; portal ve pazaryeri bağlantıları bu şemaya taşınmaz. */
final class CommerceSchema
{
    public const TABLES=['commerce_connections','commerce_jobs','commerce_oauth'];
    public static function ready(Database $db):bool
    {
        foreach(self::TABLES as $table)if(!IntegrationImportSchema::tableAvailable($db,$table,'company_id'))return false;
        return true;
    }
    public static function install(Database $db):void
    {
        $text=$db->mysql()?'MEDIUMTEXT':'TEXT';$tail=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run("CREATE TABLE IF NOT EXISTS commerce_connections (company_id INT NOT NULL,provider VARCHAR(16) NOT NULL,payload $text NOT NULL,version INT NOT NULL,updated BIGINT NOT NULL,PRIMARY KEY(company_id,provider),FOREIGN KEY(company_id) REFERENCES companies(id))".$tail);
        $db->run("CREATE TABLE IF NOT EXISTS commerce_jobs (job_key CHAR(32) PRIMARY KEY,company_id INT NOT NULL,provider VARCHAR(16) NOT NULL,operation VARCHAR(32) NOT NULL,request_key CHAR(64) NOT NULL,request_hash CHAR(64) NOT NULL,connection_version INT NOT NULL,payload $text NOT NULL,result $text NULL,state VARCHAR(20) NOT NULL,attempts INT NOT NULL DEFAULT 0,next_run BIGINT NOT NULL,lease_token CHAR(32) NULL,lease_until BIGINT NOT NULL DEFAULT 0,error VARCHAR(250) NULL,created BIGINT NOT NULL,updated BIGINT NOT NULL,UNIQUE(company_id,provider,operation,request_key),FOREIGN KEY(company_id) REFERENCES companies(id))".$tail);
        $db->run("CREATE TABLE IF NOT EXISTS commerce_oauth (state_hash CHAR(64) PRIMARY KEY,company_id INT NOT NULL,user_id INT NOT NULL,session_hash CHAR(64) NOT NULL,payload $text NOT NULL,expires BIGINT NOT NULL,used INT NOT NULL DEFAULT 0,FOREIGN KEY(company_id) REFERENCES companies(id))".$tail);
        foreach(['commerce_jobs_due'=>'state,next_run,created','commerce_jobs_lease'=>'company_id,provider,state,lease_until'] as $name=>$columns){
            if($db->mysql()){$exists=$db->one('SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',['commerce_jobs',$name]);if(!$exists)$db->run("CREATE INDEX $name ON commerce_jobs ($columns)");}
            else $db->run("CREATE INDEX IF NOT EXISTS $name ON commerce_jobs ($columns)");
        }
    }
}
