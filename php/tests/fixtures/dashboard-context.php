<?php
declare(strict_types=1);

function prepareDashboardTestSchema(\Omnigo\Database $db):void
{
    \Omnigo\DeliverySchema::install($db);
    \Omnigo\ShipmentSchema::install($db);
    \Omnigo\RecentOrderSchema::install($db);
    \Omnigo\NotificationSchema::migrate($db);
}

function dashboardTestActor(\Omnigo\Database $db,string $role,?int $company=null):array
{
    $scope=$role==='client'?$company:null;
    $user=$db->one('SELECT id FROM users WHERE role=? AND '.($scope===null?'company_id IS NULL':'company_id=?').' ORDER BY id LIMIT 1',
        $scope===null?[$role]:[$role,$scope]);
    if(!$user){
        $db->run('INSERT INTO users(email,name,password,role,company_id) VALUES(?,?,?,?,?)',
            ['fixture-'.$role.'-'.($scope??0).'@example.invalid','Örnek kullanıcı','unused',$role,$scope]);
        $user=['id'=>$db->insertId()];
    }
    return ['id'=>(int)$user['id'],'role'=>$role,...($scope===null?[]:['company_id'=>$scope])];
}
