<?php
declare(strict_types=1);
namespace Omnigo;

/**
 * Temporary setup probes reserve their namespace on the very first companies INSERT.
 * No profile, user, channel or external DNS operation has to exist at that point.
 * The provisioning and cleanup tools keep access to the underlying records.
 */
final class PortalCompanies
{
    private const PROBE = '^omnigo ([a-z0-9-]+ )*test [0-9a-f]{12}$';
    private static ?\WeakMap $registered = null;

    public static function isProbe(string $name): bool
    {
        return preg_match('/'.self::PROBE.'/iD', $name) === 1;
    }

    public static function requireCustomerName(string $name): void
    {
        if (self::isProbe($name)) Http::fail(400, 'Bu ad otomatik kurulum testlerine ayrılmıştır. Mağazanın gerçek adını yazın.');
    }

    /** Use this predicate before sorting, counts, aggregation or pagination. */
    public static function visible(Database $db, string $name='name'): string
    {
        self::column($name);
        if ($db->mysql()) return "LOWER($name) NOT REGEXP '".self::PROBE."'";
        // SQLite has no native REGEXP. Register the same policy once per connection.
        self::$registered ??= new \WeakMap();
        if (!isset(self::$registered[$db])) {
            $pdo=$db->pdo;
            $register=method_exists($pdo,'createFunction')?'createFunction':'sqliteCreateFunction';
            $ok=$pdo->$register('omnigo_probe', static fn(string $value): int => (int)self::isProbe($value), 1);
            if (!$ok) throw new \RuntimeException('Mağaza filtresi hazırlanamadı.');
            self::$registered[$db]=true;
        }
        return "omnigo_probe($name)=0";
    }

    /** Keep unscoped administrators, admin-only threads and historical audit references. */
    public static function related(Database $db, string $column): string
    {
        self::column($column);
        $visible=self::visible($db);
        return "($column IS NULL OR $column NOT IN (SELECT id FROM companies WHERE NOT ($visible)))";
    }

    private static function column(string $column): void
    {
        if (!preg_match('/^[a-z_]+(?:\.[a-z_]+)?$/D', $column)) throw new \InvalidArgumentException('Geçersiz sütun.');
    }

    /** @return list<array{id:int|string,name:string}> */
    public static function all(Database $db, bool $alphabetical=false, ?int $limit=null, int $offset=0): array
    {
        $sql='SELECT id,name FROM companies WHERE id>0 AND '.self::visible($db)
            .($alphabetical?' ORDER BY name,id':' ORDER BY id');
        if ($limit!==null) $sql.=' LIMIT '.max(0,$limit).' OFFSET '.max(0,$offset);
        return $db->all($sql);
    }

    /** @return array{id:int|string,name:string}|null */
    public static function find(Database $db, int $id, bool $lock=false): ?array
    {
        if ($id<1) return null;
        $row=$db->one('SELECT id,name FROM companies WHERE id=?'.($lock?$db->lock():''), [$id]);
        return $row && !self::isProbe($row['name']) ? $row : null;
    }

    public static function forUser(Database $db, array $user): array
    {
        if (($user['role']??null)==='admin') return self::all($db);
        return self::selected($db,(int)($user['company_id']??0));
    }

    public static function selected(Database $db, int $company): array
    {
        $store=self::find($db,$company);
        return $store ? [$store] : [];
    }
}
