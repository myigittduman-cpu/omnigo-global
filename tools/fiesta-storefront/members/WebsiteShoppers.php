<?php
declare(strict_types=1);
namespace Omnigo;

use PDO;
use PDOStatement;
use Throwable;

/** Store visitors never share tables, cookies or permissions with the operator portal. */
final class WebsiteShoppers
{
    private DeliveryCipher $cipher;
    private string $indexKey;
    private const DENIED = 'E-posta veya şifre hatalı ya da hesap kullanıma kapalı.';
    private const BAD_CODE = 'Kod geçersiz veya süresi doldu. Yeni bir kod isteyin.';
    private const SESSION_TTL = 604800;

    public static function open(int $company, string $project): self
    {
        if (!FiestaWebOrders::matches($company, $project)) Http::fail(404, 'Mağaza bulunamadı.');
        $root = dirname(__DIR__).'/storage/';
        try {
            $key = StorageKey::read($root.'backup.key');
            $path = $root.'shop-visitors-'.$company.'-'.$project.'.sqlite';
            $db = new PDO('sqlite:'.$path);
            if (!chmod($path, 0600)) throw new \RuntimeException();
            return new self($db, $company, $project, $key);
        } catch (Throwable $e) {
            error_log('shop-visitors open '.get_class($e));
            Http::fail(503, 'Üyelik servisi geçici olarak kullanılamıyor.');
        }
    }

    public function __construct(private PDO $db, private int $company, private string $project, string $key)
    {
        $this->indexKey = hash_hkdf('sha256', $key, 32, 'shopper-index:'.$company.':'.$project);
        $this->cipher = DeliveryCipher::withKey($key);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA busy_timeout=4000');
        $db->exec('PRAGMA foreign_keys=ON');
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() === 0) {
            $db->exec('CREATE TABLE IF NOT EXISTS shoppers(
                id INTEGER PRIMARY KEY, identity TEXT NOT NULL UNIQUE, profile TEXT NOT NULL, password TEXT,
                status TEXT NOT NULL CHECK(status IN ("active","inactive","archived")), created INTEGER NOT NULL,
                last_login INTEGER, verified INTEGER, revision INTEGER NOT NULL DEFAULT 1);
                CREATE TABLE IF NOT EXISTS shopper_sessions(
                token TEXT PRIMARY KEY, shopper INTEGER NOT NULL REFERENCES shoppers(id), expires INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS by_shopper ON shopper_sessions(shopper);
                CREATE INDEX IF NOT EXISTS session_expiry ON shopper_sessions(expires);
                CREATE TABLE IF NOT EXISTS challenges(identity TEXT PRIMARY KEY, proof TEXT NOT NULL, expires INTEGER NOT NULL, attempts INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS attempts(bucket TEXT PRIMARY KEY, count INTEGER NOT NULL, expires INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS preferences(name TEXT PRIMARY KEY, value TEXT NOT NULL);
                PRAGMA user_version=1');
        }
    }

    private function run(string $sql, array $args=[]): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    private function transaction(callable $work): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function digest(string $value): string
    {
        return hash_hmac('sha256', $value, $this->indexKey);
    }

    private function limit(string $key, int $maximum, int $period): void
    {
        $bucket = $this->digest('rate:'.$key.':'.intdiv(time(),$period));
        $this->run('INSERT INTO attempts VALUES(?,1,?) ON CONFLICT(bucket) DO UPDATE SET count=count+1', [$bucket,time()+$period]);
        if ((int)$this->run('SELECT count FROM attempts WHERE bucket=?',[$bucket])->fetchColumn() > $maximum) {
            Http::fail(429, 'Çok sayıda deneme yapıldı. Lütfen daha sonra tekrar deneyin.');
        }
    }

    private static function field(array $body, string $name, int $max, int $min=0): string
    {
        $value = $body[$name] ?? '';
        if (!is_string($value) || mb_strlen(trim($value)) < $min || mb_strlen($value)>$max ||
            preg_match('/[\x00-\x1f\x7f]/u',$value)) Http::fail(422,'Bilgilerinizi kontrol edin.');
        return trim($value);
    }

    private static function email(array $input): string
    {
        $email = strtolower(self::field($input,'email',160,3));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) Http::fail(422,'Geçerli bir e-posta girin.');
        return $email;
    }

    private static function password(array $input): string
    {
        $password = $input['password'] ?? null;
        if (!is_string($password) || mb_strlen(trim($password))<10 || strlen($password)>72 || str_contains($password,"\0")) {
            Http::fail(422,'Şifreniz en az 10 karakter ve en fazla 72 bayt olmalıdır.');
        }
        return $password;
    }

    private static function details(array $input, bool $manager=false): array
    {
        $phone = self::field($input,'phone',24);
        if ($phone!=='' && !preg_match('/^\+?[\d ()-]{7,24}$/D',$phone)) Http::fail(422,'Telefon numarasını kontrol edin.');
        $values = ['name'=>self::field($input,'name',120,2),'phone'=>$phone];
        if ($manager) {
            foreach (['business'=>120,'code'=>40,'note'=>500,'group'=>65,'birthday'=>10,'city'=>80] as $key=>$max) {
                $values[$key]=self::field($input,$key,$max);
            }
            $date=$values['birthday'];
            if ($date!=='' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts) ||
                !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]) || $date>gmdate('Y-m-d'))) Http::fail(422,'Doğum tarihini kontrol edin.');
        }
        return $values;
    }

    private function scope(string $id): string { return 'shopper:'.$this->project.':'.$id; }

    private function profile(array $row, bool $manager=false): array
    {
        $data=$this->cipher->open($this->company,$this->scope($row['identity']),$row['profile']);
        if (!$manager) return array_intersect_key($data,array_flip(['email','name','phone']));
        return $data+array_intersect_key($row,array_flip(['id','status','created','last_login','verified','revision']));
    }

    private function insert(string $identity, array $profile, ?string $hash): int
    {
        $sealed=$this->cipher->seal($this->company,$this->scope($identity),$profile);
        $this->run("INSERT INTO shoppers(identity,profile,password,status,created,verified) VALUES(?,?,?,'active',?,?)",
            [$identity,$sealed,$hash,time(),$hash===null?null:time()]);
        return (int)$this->db->lastInsertId();
    }

    private function signIn(int $id, array $profile): array
    {
        $token=bin2hex(random_bytes(32));
        $this->run('UPDATE shoppers SET last_login=? WHERE id=?',[time(),$id]);
        $this->run('DELETE FROM shopper_sessions WHERE expires<=?',[time()]);
        $this->run('INSERT INTO shopper_sessions VALUES(?,?,?)',[$this->digest('session:'.$token),$id,time()+self::SESSION_TTL]);
        return ['customer'=>array_intersect_key($profile,array_flip(['name','phone','email'])),'token'=>$token];
    }

    public function visitor(array $input,string $session,string $source,callable $notify): array
    {
        $op=self::field($input,'action',16,2);
        if (in_array($op,['current','logout','profile'],true)) {
            $token=$this->digest('session:'.$session);
            if ($op==='logout') {
                $this->run('DELETE FROM shopper_sessions WHERE token=?',[$token]);
                return ['customer'=>null];
            }
            $row=$this->run("SELECT s.* FROM shoppers s JOIN shopper_sessions t ON t.shopper=s.id WHERE t.token=? AND t.expires>? AND s.status='active'",[$token,time()])->fetch();
            if (!$row && $op==='profile') Http::fail(401,'Lütfen tekrar giriş yapın.');
            if ($op==='profile') {
                $data=self::details($input)+$this->cipher->open($this->company,$this->scope($row['identity']),$row['profile']);
                $row['profile']=$this->cipher->seal($this->company,$this->scope($row['identity']),$data);
                $updated=$this->run('UPDATE shoppers SET profile=?,revision=revision+1 WHERE id=? AND revision=?',[$row['profile'],$row['id'],$row['revision']]);
                if (!$updated->rowCount()) Http::fail(409,'Hesap değişti. Yeniden deneyin.');
            }
            return ['customer'=>$row?$this->profile($row):null];
        }
        if (!in_array($op,['code','register','login','reset'],true)) Http::fail(400,'Geçersiz hesap işlemi.');
        $email=self::email($input);
        $id=$this->digest('email:'.$email);
        $this->limit('source:'.$source,100,600);
        if (random_int(1,20)===1) {
            $this->run('DELETE FROM attempts WHERE expires<=?',[time()]);
            $this->run('DELETE FROM challenges WHERE expires<=?',[time()]);
        }
        if ($op==='code') {
            $purpose=self::field($input,'purpose',12,4);
            if (!in_array($purpose,['register','reset'],true)) Http::fail(400,'İşlem seçin.');
            $this->limit('mail:'.$id,4,900);
            $this->limit('send:'.$source,20,900);
            $code=(string)random_int(100000,999999);
            $proof=$this->digest('otp:'.$id.':'.$purpose.':'.$code);
            $this->run('INSERT OR REPLACE INTO challenges VALUES(?,?,?,0)',[$id,$proof,time()+600]);
            try {
                if (!$notify($email,$purpose,$code)) throw new \RuntimeException();
            } catch (Throwable) {
                $this->run('DELETE FROM challenges WHERE identity=? AND proof=?',[$id,$proof]);
                Http::fail(503,'Kod gönderilemedi. Lütfen daha sonra tekrar deneyin.');
            }
            return ['sent'=>true];
        }
        $password=self::password($input);
        $this->limit('account:'.$id,12,600);
        if ($op==='login') {
            $row=$this->run('SELECT * FROM shoppers WHERE identity=?',[$id])->fetch();
            $verified=password_verify($password,$row['password']??password_hash(bin2hex(random_bytes(22)),PASSWORD_DEFAULT));
            if (!$row || !$verified || $row['status']!=='active') Http::fail(401,self::DENIED);
            return $this->transaction(function()use($row):array{
                $current=$this->run("SELECT * FROM shoppers WHERE id=? AND password=? AND status='active'",[$row['id'],$row['password']])->fetch();
                if (!$current) Http::fail(401,self::DENIED);
                return $this->signIn((int)$current['id'],$this->profile($current));
            });
        }
        $details=[];
        if ($op==='register') {
            if (($input['accepted']??null)!==true) Http::fail(422,'Hesap açma talebinizi onaylayın.');
            $details=self::details($input)+['email'=>$email,'acceptedAt'=>time()];
        }
        $code=self::field($input,'code',6,6);
        $proof=$this->digest('otp:'.$id.':'.$op.':'.$code);
        $this->run('UPDATE challenges SET attempts=attempts+1 WHERE identity=?',[$id]);
        $challenge=$this->run('SELECT * FROM challenges WHERE identity=? AND expires>? AND attempts<=5',[$id,time()])->fetch();
        if (!$challenge || !hash_equals($challenge['proof'],$proof)) Http::fail(422,self::BAD_CODE);
        $hash=password_hash($password,PASSWORD_DEFAULT);
        return $this->transaction(function()use($id,$proof,$op,$details,$hash):array{
            $used=$this->run('DELETE FROM challenges WHERE identity=? AND proof=? AND expires>? AND attempts<=5',[$id,$proof,time()]);
            if (!$used->rowCount()) Http::fail(422,self::BAD_CODE);
            $row=$this->run('SELECT * FROM shoppers WHERE identity=?',[$id])->fetch();
            if ($op==='register') {
                if ($row) Http::fail(409,'Bu adres kayıtlı. Giriş yapın veya şifrenizi yenileyin.');
                return $this->signIn($this->insert($id,$details,$hash),$details);
            }
            if (!$row || $row['status']!=='active') Http::fail(409,'Aktif üyelik bulunamadı.');
            $this->run('UPDATE shoppers SET password=?,verified=COALESCE(verified,?),revision=revision+1 WHERE id=?',[$hash,time(),$row['id']]);
            $this->run('DELETE FROM shopper_sessions WHERE shopper=?',[$row['id']]);
            return $this->signIn((int)$row['id'],$this->profile($row));
        });
    }

    public function manage(array $input): array
    {
        return $this->transaction(function()use($input):array{
            $action=self::field($input,'action',16,2);
            if ($action==='create') {
                $email=self::email($input);
                $id=$this->digest('email:'.$email);
                if ($this->run('SELECT 1 FROM shoppers WHERE identity=?',[$id])->fetchColumn()) Http::fail(409,'Bu adres zaten kayıtlı.');
                return ['id'=>$this->insert($id,self::details($input,true)+['email'=>$email],null)];
            }
            $row=$this->run('SELECT * FROM shoppers WHERE id=?',[(int)($input['id']??0)])->fetch();
            if (!$row) Http::fail(404,'Üye bulunamadı.');
            if ((int)$row['revision']!==($input['revision']??null)) Http::fail(409,'Kayıt değişti. Listeyi yenileyin.');
            if ($action==='update') {
                $scope=$this->scope($row['identity']);
                $details=self::details($input,true)+$this->cipher->open($this->company,$scope,$row['profile']);
                $this->run('UPDATE shoppers SET profile=?,revision=revision+1 WHERE id=?',
                    [$this->cipher->seal($this->company,$scope,$details),$row['id']]);
            } elseif (in_array($action,['active','inactive','archived','revoke'],true)) {
                $status=$action==='revoke'?$row['status']:$action;
                $this->run('UPDATE shoppers SET status=?,revision=revision+1 WHERE id=?',[$status,$row['id']]);
                $this->run('DELETE FROM shopper_sessions WHERE shopper=?',[$row['id']]);
                $this->run('DELETE FROM challenges WHERE identity=?',[$row['identity']]);
            } else Http::fail(400,'İşlem bulunamadı.');
            return ['id'=>$row['id']];
        });
    }

    public function customers(int $offset): array
    {
        $rows=$this->run('SELECT id,identity,profile,status,created,last_login,verified,revision FROM shoppers ORDER BY id DESC LIMIT 201 OFFSET '.max(0,$offset))->fetchAll();
        $more=count($rows)>200;
        if ($more) array_pop($rows);
        return ['items'=>array_map(fn($r)=>$this->profile($r,true),$rows),'more'=>$more];
    }

    public function counts(int $since): array
    {
        return $this->run('SELECT COUNT(*) AS total,MAX(id) AS latest,
            COALESCE(SUM(created>=CAST(? AS INTEGER)),0) AS registrations,
            COALESCE(SUM(last_login>=CAST(? AS INTEGER)),0) AS logins FROM shoppers',[$since,$since])->fetch();
    }

    public static function orders(Database $db,string $project):\Generator
    {
        $last=null;
        do {
            $cursor=$last?' AND (created<? OR (created=? AND order_key<?))':'';
            $params=$last?[$project,$last['created'],$last['created'],$last['order_key']]:[$project];
            $orders=$db->all("SELECT project_key,order_key,payload,status,method,total_cents,created FROM website_orders
                WHERE project_key=? AND status NOT IN ('cancelled','returned')".$cursor." ORDER BY created DESC,order_key DESC LIMIT 250",$params);
            foreach ($orders as $row) yield $row;
            $last=end($orders);
        } while (count($orders)===250);
    }

    public function buyers(Database $db): array
    {
        $buyers=[];
        foreach (self::orders($db,$this->project) as $row) {
            $details=$this->cipher->open($this->company,$this->project.':'.$row['order_key'],$row['payload']);
            $buyer=$details['buyer'];
            $email=strtolower(trim($buyer['email']));
            if ($email==='') continue;
            $buyers[$email]??=['label'=>$buyer['name'],'code'=>$email,'count'=>0,'totalCents'=>0,
                'lastOrder'=>$row['created'],'orderKey'=>$row['order_key']];
            $buyers[$email]['count']++;
            $buyers[$email]['totalCents']+=(int)$row['total_cents'];
        }
        return ['rows'=>array_values($buyers),'truncated'=>false];
    }

    private function allMembers():\Generator
    {
        $cursor=0;
        do {
            $rows=$this->run('SELECT id,identity,profile,status,created,last_login,verified,revision FROM shoppers WHERE id>? ORDER BY id LIMIT 200',[$cursor])->fetchAll();
            foreach ($rows as $row) {
                $cursor=$row['id'];
                yield $this->profile($row,true);
            }
        } while (count($rows)===200);
    }

    public function customerSheet(array $rows,bool $guests):array
    {
        foreach ($this->allMembers() as $member) {
            $id=strtolower($member['email']);
            if ($guests) { unset($rows[$id]);continue; }
            if ($member['status']==='archived') continue;
            $rows[$id]=[$member['name'],$member['email'],$member['phone']?:($rows[$id][2]??''),
                ($member['city']??'')?:($rows[$id][3]??''),$rows[$id][4]??0,$rows[$id][5]??0];
        }
        return $rows;
    }

    public function birthdays(array $report):array
    {
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $days=[];
        for ($i=0;$i<=30;$i++) $days[$today->modify("+$i day")->format('m-d')]=$i;
        $records=[];
        foreach ($report['rows']??[] as $row) $records[strtolower($row[0])]=[...$row,'Abone'];
        foreach ($this->allMembers() as $member) {
            if ($member['status']!=='active'||empty($member['birthday'])) continue;
            $date=substr($member['birthday'],-5);
            $id=strtolower($member['email']);
            $origin=isset($records[$id])?'Üye ve abone':'Üye';
            unset($records[$id]);
            if (isset($days[$date])) $records[$id]=[$member['email'],implode('.',array_reverse(explode('-',$date))),$days[$date],$origin];
        }
        usort($records,static fn($a,$b)=>$a[2]<=>$b[2]?:strcmp($a[0],$b[0]));
        return ['head'=>['E-posta','Gün / Ay','Kalan gün','Kaynak'],'rows'=>$records,
            'note'=>'Önümüzdeki 30 gün · Üyelik tek başına pazarlama izni vermez.'];
    }

    public function metrics(Database $db): array
    {
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $since=$today->setTimezone(new \DateTimeZone('UTC'))->format('c');
        $summary=$db->one("SELECT COUNT(*) AS orders, SUM(total_cents) AS gross,
            SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN total_cents ELSE 0 END) AS net,
            SUM(CASE WHEN status NOT IN ('cancelled','returned') THEN 1 ELSE 0 END) AS valid
            FROM website_orders WHERE project_key=? AND created>=?",[$this->project,$since]);
        $inbox=new WebsiteAudience($this->company,$this->project);
        $pending=[];
        foreach (['requests','restock','reviews'] as $kind) {
            $pending[$kind]=count(array_filter($inbox->report($kind)['inbox']??[],static fn($r)=>empty($r['archived']) && ($r['state']??'')==='Yeni'));
        }
        return ['members'=>$this->counts($today->getTimestamp()),'sales'=>$summary,'pending'=>$pending];
    }

    public static function sendCode(string $email, string $purpose, string $code): bool
    {
        require_once __DIR__.'/MailTransport.php';
        $mail=PortalConfiguration::load(dirname(__DIR__).'/config.php')['mail']??[];
        if (($mail['enabled']??false)!==true || !filter_var($mail['from']??'',FILTER_VALIDATE_EMAIL)) return false;
        $transport=new MailTransport($mail);
        $title=$purpose==='register'?'Üyelik doğrulama':'Şifre yenileme';
        return $transport->ready() && $transport->send($email,'Fiesta Ankastre · '.$title,
            "Fiesta Ankastre\n\n$title kodunuz $code\n\nKod 10 dakika geçerlidir. Kimseyle paylaşmayın. İşlemi siz başlatmadıysanız bu e-postayı dikkate almayın.");
    }


    public const PROVINCES='Adana,Adıyaman,Afyonkarahisar,Ağrı,Aksaray,Amasya,Ankara,Antalya,Ardahan,Artvin,Aydın,Balıkesir,Bartın,Batman,Bayburt,Bilecik,Bingöl,Bitlis,Bolu,Burdur,Bursa,Çanakkale,Çankırı,Çorum,Denizli,Diyarbakır,Düzce,Edirne,Elazığ,Erzincan,Erzurum,Eskişehir,Gaziantep,Giresun,Gümüşhane,Hakkari,Hatay,Iğdır,Isparta,İstanbul,İzmir,Kahramanmaraş,Karabük,Karaman,Kars,Kastamonu,Kayseri,Kırıkkale,Kırklareli,Kırşehir,Kilis,Kocaeli,Konya,Kütahya,Malatya,Manisa,Mardin,Mersin,Muğla,Muş,Nevşehir,Niğde,Ordu,Osmaniye,Rize,Sakarya,Samsun,Siirt,Sinop,Sivas,Şanlıurfa,Şırnak,Tekirdağ,Tokat,Trabzon,Tunceli,Uşak,Van,Yalova,Yozgat,Zonguldak';

    private static function fold(string $name):string
    {
        return strtr(mb_strtolower(str_replace('İ','i',trim($name))),['ı'=>'i','ö'=>'o','ü'=>'u','ğ'=>'g','ç'=>'c','ş'=>'s','â'=>'a']);
    }

    private static function cents(string $amount):int
    {
        [$whole,$part]=array_pad(explode('.',$amount,2),2,'');
        return (int)$whole*100+(int)str_pad($part,2,'0');
    }

    private static function regions(array $site):array
    {
        $groups=[];
        foreach ($site['modules']['regions']??[] as $row) {
            $groups[self::fold($row['name'])]=array_map([self::class,'fold'],explode(',',$row['cities']));
        }
        return $groups;
    }

    private static function provinces():array
    {
        $cities=explode(',',self::PROVINCES);
        return array_combine(array_map([self::class,'fold'],$cities),$cities);
    }

    /** Apply the same published rules in the cart and the final locked order. */
    public static function calculate(int $company,string $project,array $site,array $items,string $method,array $choices,bool $final,?array $tier):array
    {
        if (!FiestaWebOrders::matches($company,$project)) return WebsitePricing::quote($site,$items,$method,$choices,$final,$tier);
        return self::open($company,$project)->regionalQuote($site,$items,$method,$choices,$final,$tier);
    }

    public function regionalQuote(array $site,array $items,string $method,array $choices,bool $final,?array $tier=null):array
    {
        $destination=$choices['city'];
        if ($choices['pickup']!=='') {
            $point=array_column($site['modules']['pickup']??[],null,'name')[$choices['pickup']]??null;
            if (!$point) Http::fail(400,'Geçerli bir teslim noktası seçin.');
            $destination=$point['city']??'';
        }
        $city=self::fold($destination);
        $places=self::provinces();
        if (($final||$city!==''||$choices['pickup']!=='')&&!isset($places[$city])) Http::fail(422,'Teslimat için Türkiye içinden bir il seçin.');
        $choices['city']=$places[$city]??'';
        $groups=self::regions($site);
        $prices=[];
        if ($city!=='') foreach ($this->options('localPrices')['rows'] as $rule) {
            if (($rule['enabled']??false)!==true) continue;
            $key=self::fold($rule['region']);
            $sku=$rule['sku'];
            // A province overrides a group. Ties follow the administrator's row order.
            if ($key===$city) $prices[$sku]=self::cents($rule['amount']);
            elseif (!isset($places[$key])&&in_array($city,$groups[$key]??[],true)) $prices[$sku]??=self::cents($rule['amount']);
        }
        $applied=[];
        foreach ($site['catalog'] as $index=>$product) {
            $sku=$product['sku'];
            if (!isset($items[$product['key']],$prices[$sku])||$product['priceCents']<1) continue;
            $site['catalog'][$index]['priceCents']=$prices[$sku];
            $applied[]=$product['key'];
        }
        $result=WebsitePricing::quote($site,$items,$method,$choices,$final,$tier);
        if ($method==='paytr'&&$choices['coupon']==='') {
            $result=self::cardDiscount($result,$this->cardCampaign());
        }
        if ($applied) $result['regionalCity']=$choices['city'];
        if (!$final) $result['unitPrices']=array_combine(array_keys($items),array_column($result['lines'],'unitCents'));
        return $result;
    }

    private function cardCampaign():?array
    {
        $path=dirname(__DIR__).'/storage/web-services-'.$this->company.'-'.$this->project;
        if (!is_file($path)) return null;
        try {
            $raw=file_get_contents($path);
            if ($raw===false) throw new \RuntimeException();
            $drafts=$this->cipher->open($this->company,'web-services:'.$this->project,$raw);
            $offer=$drafts['cardOffer']??[];
            return ($offer['enabled']??false)===true?$offer['values']:null;
        } catch (Throwable) {
            Http::fail(503,'Kart kampanyası kontrol edilemedi. Tekrar deneyin.');
        }
    }

    public static function cardDiscount(array $quote,?array $offer):array
    {
        if (!$offer||strtolower($offer[0])!=='paytr'||$quote['coupon']!=='') return $quote;
        $today=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $subtotal=$quote['subtotalCents'];
        if ($offer[4]>$today||$offer[5]<$today||$subtotal<self::cents($offer[1])) return $quote;
        $rate=self::cents($offer[2]);
        $discount=min(self::cents($offer[3]),intdiv($subtotal,10000)*$rate+intdiv(($subtotal%10000)*$rate+5000,10000));
        if ($discount<=$quote['discountCents']||$discount>=$subtotal) return $quote;
        $quote['offer']='PayTR kart indirimi';
        $quote['group']='cardOffer';
        $quote['discountCents']=$discount;
        $quote['totalCents']=$subtotal-$discount+$quote['shippingCents'];
        return $quote;
    }

    public function options(string $name,?array $input=null,?array $published=null): array
    {
        $schema=[
            'localPrices'=>['region'=>60,'sku'=>100,'amount'=>12],
            'customs'=>['country'=>2,'rate'=>6],
            'mediaEpoch'=>[],
            'storeTheme'=>['scheme'=>16],
            'geo'=>['country'=>2,'target'=>20],
            'mediaRules'=>['photoKey'=>18,'value'=>12],
            'words'=>['label'=>24,'value'=>40]
        ];
        if (!isset($schema[$name])) Http::fail(404,'Ayar bulunamadı.');
        $raw=$this->run('SELECT value FROM preferences WHERE name=?',[$name])->fetchColumn();
        $current=$raw===false?['version'=>0,'rows'=>[]]:json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if ($input===null) return $current;
        $rows=$name==='mediaEpoch'?[]:($input['rows']??null);
        if (!is_array($rows)||!array_is_list($rows)||count($rows)>100) Http::fail(422,'En fazla 100 satır ekleyin.');
        $clean=[];
        if ($name==='localPrices') {
            $regions=self::provinces()+self::regions($published??[]);
            $sellable=[];
            foreach ($published['catalog']??[] as $p) if ($p['priceCents']>0) $sellable[$p['sku']]=true;
        }
        foreach ($rows as $r) {
            if (!is_array($r)) Http::fail(422,'Alanları doldurun.');
            $item=[];
            foreach ($schema[$name] as $field=>$length) $item[$field]=self::field($r,$field,$length,1);
            if (isset($item['country'])&&!preg_match('/^[A-Z]{2}$/D',$item['country'])) Http::fail(422,'İki harfli ülke kodu kullanın.');
            if (isset($item['amount'])&&!preg_match('/^\d{1,9}(\.\d{1,2})?$/D',$item['amount'])) Http::fail(422,'Geçerli bir fiyat girin.');
            if (isset($item['rate'])&&(!preg_match('/^\d{1,3}(\.\d{1,2})?$/D',$item['rate'])||(float)$item['rate']>100)) Http::fail(422,'Oran 0 ile 100 arasında olmalı.');
            if (isset($item['target'])&&!in_array($item['target'],['catalog','contact','home'],true)) Http::fail(422,'Geçersiz hedef.');
            if (isset($item['label'])&&!in_array($item['label'],['login','register','profile','reset','logout','forgot','remember','save','code','verify','mail','name','phone','password','newPassword','favorites','compare','contact','cart','search','more','add','restock','quote','summary','subtotal','shipping','discount','total','coupon','city','district','address','retry','productInfo','description'],true)) Http::fail(422,'Geçersiz metin.');
            if ($name==='storeTheme') {
                if (count($rows)>1||!in_array($item['scheme'],['classic','graphite','ocean'],true)) Http::fail(422,'Geçersiz tema.');
                $clean['theme']=$item;
                continue;
            }
            if (isset($item['photoKey'])) {
                $allowed=match ($item['photoKey']) {
                    'childToParent','parentToChild','parentCover'=>['on','off'],
                    'resolution'=>['standard','original'],
                    default=>[]
                };
                if (!in_array($item['value'],$allowed,true)) Http::fail(422,'Fotoğraf ayarını kontrol edin.');
            }
            if ($name==='localPrices') {
                $item['enabled']=$r['enabled']??false;
                if (!is_bool($item['enabled'])||self::cents($item['amount'])<=0||self::cents($item['amount'])>999999999) Http::fail(422,'Geçerli bir bölge fiyatı girin.');
                if ($item['enabled']&&(!isset($regions[self::fold($item['region'])])||!isset($sellable[$item['sku']]))) {
                    Http::fail(422,'Etkin kurallar için Türkiye ili veya yayındaki bölge ve satış fiyatı olan yayındaki ürün kodu gerekiyor.');
                }
            }
            $id=isset($item['sku'])?self::fold($item['region']).'/'.$item['sku']:($item['photoKey']??$item['label']??$item['country']);
            if (isset($clean[$id])) Http::fail(422,'Aynı kuralı iki kez eklemeyin.');
            $clean[$id]=$item;
        }
        $next=['version'=>$current['version']+1,'rows'=>array_values($clean)];
        if ($current['version']!==($input['version']??null)) Http::fail(409,'Ayar değişti. Yenileyin.');
        $saved=$this->run('INSERT INTO preferences(name,value) VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value WHERE value=?',
            [$name,json_encode($next,JSON_THROW_ON_ERROR),$raw===false?'':$raw]);
        if (!$saved->rowCount()) Http::fail(409,'Ayar değişti. Yenileyin.');
        return $next;
    }

}
