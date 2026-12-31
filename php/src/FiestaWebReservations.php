<?php
declare(strict_types=1);
namespace Omnigo;

/** Website reservations are committed in the same transaction as the order. */
final class FiestaWebReservations
{
    public const SOURCE='fiesta-parasut-web-v1';
    private const SCOPE='fiesta-web-reservations:4:v1';
    private int $version=0;
    private array $items=[];

    public function __construct(private Database $db,private DeliveryCipher $cipher,private bool $write=false)
    {
        if($write&&!$db->pdo->inTransaction())throw new \LogicException('Transaction required.');
        $row=$db->one('SELECT version,preference_value FROM application_preferences WHERE preference_key=?'.($write?$db->lock():''),
            [hash('sha256',self::SCOPE)]);
        if(!$row)return;
        $this->version=(int)$row['version'];
        $data=$cipher->open(4,self::SCOPE,$row['preference_value']);
        if(($data['version']??0)!==$this->version||!is_array($data['items']??null))throw new \RuntimeException('Invalid reservation version.');
        $this->items=$data['items'];
    }

    public static function key(string $order):string
    {
        if(!preg_match('/^[a-f0-9]{24}$/D',$order))throw new \InvalidArgumentException('Invalid order key.');
        return FiestaParasutOrderSource::key('website','OG-'.strtoupper($order));
    }

    /** Stop reserving only after the worker has reconciled the physical stock movement. */
    public function pending(\PDO $ledger):array
    {
        foreach(array_chunk(array_keys($this->items),250) as $keys){
            $marks=implode(',',array_fill(0,count($keys),'?'));
            $stmt=$ledger->prepare("SELECT job_key FROM fiesta_parasut_orders WHERE company_id=4 AND job_key IN ($marks) AND state IN ('issued','syncing')");
            $stmt->execute($keys);
            foreach($stmt->fetchAll(\PDO::FETCH_COLUMN) as $key)unset($this->items[$key]);
        }
        return $this->items;
    }

    public function add(string $order,array $units):void
    {
        $key=self::key($order);
        if(!$units||isset($this->items[$key]))throw new \LogicException('Invalid or duplicate reservation.');
        $this->items[$key]=$units;
        $this->save();
    }

    public function release(string $order,array $units):void
    {
        $key=self::key($order);
        if(!isset($this->items[$key]))return;
        if($this->items[$key]!==$units)throw new \LogicException('Reservation mismatch.');
        unset($this->items[$key]);
        $this->save();
    }

    private function save():void
    {
        if(!$this->write||!$this->db->pdo->inTransaction())throw new \LogicException('Transaction required.');
        $id=hash('sha256',self::SCOPE);
        $sealed=$this->cipher->seal(4,self::SCOPE,['version'=>$this->version+1,'items'=>$this->items]);
        $result=$this->version===0
            ?$this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$id,$sealed,time()])
            :$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',[$sealed,time(),$id,$this->version]);
        if($result->rowCount()!==1)throw new \RuntimeException('Concurrent stock reservation.');
        $this->version++;
    }
}
