<?php
declare(strict_types=1);
namespace Omnigo;

/** Bounded page per job; thread saves are idempotent so retries are safe. */
final class KoctasQuestionAdapter implements ScheduledReadAdapter
{
    public const JOB = 'Koçtaş Sorular';
    private const PAGE_DELAY = 65;
    private int $delay = self::PAGE_DELAY;

    public function __construct(
        private Database $db,
        private IntegrationVault $vault,
        private ?\Closure $readPage = null
    ) {}

    public function nextDelay(): int { return $this->delay; }

    public static function stateKey(int $company): string
    {
        return 'koctas_question_scan:'.$company;
    }

    public function syncReadOnly(int $companyId, int $deadline): void
    {
        $this->delay = self::PAGE_DELAY;
        $config = $this->vault->get($companyId, 'koctas');
        if (!$config || empty($config['enabled']) || !CustomerSetupSelection::hasLive($this->db, $companyId, 'inbox')) {
            throw new SyncFailure(403);
        }

        $row   = $this->state($companyId);
        $state = $row ? json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR) : [];
        if (($state['nextRequestAt'] ?? 0) > time()) throw new SyncFailure(429, $state['nextRequestAt'] - time());

        $revision = $config['revision'] ?? null;
        // A config change resets the cursor so the full thread list is re-scanned.
        if (($state['revision'] ?? null) !== $revision) $state = [];
        $cursor = $state['cursor'] ?? null;
        $scanStartedAt = $cursor !== null ? ($state['scanStartedAt'] ?? time()) : time();
        $checkpoint = $state['checkpoint'] ?? null;
        $updatedSince = $checkpoint === null ? InboxQuestionWindow::START
            : gmdate('c', max(strtotime(InboxQuestionWindow::START), $checkpoint - 300));

        try {
            $result = $this->readPage
                ? ($this->readPage)($config, $cursor, $deadline, $updatedSince)
                : (new KoctasInboxClient($config['apiKey'], (int)$config['shopId']))->threads($cursor, $deadline, $updatedSince);
            if (!is_array($result['data'] ?? null)) throw new SyncFailure(502);

            $threads = [];
            foreach ($result['data'] as $raw) {
                $thread = InboxMapping::thread($raw);
                if ($thread) $threads[] = $thread;
            }

            $nextCursor = $result['next_page_token'] ?? null;
            $complete = $nextCursor === null;
            $visited = $state['visited'] ?? [];
            if (!$complete && (!is_string($nextCursor) || $nextCursor === '' || strlen($nextCursor) > 2000
                || $nextCursor === $cursor || in_array($nextCursor, $visited, true) || count($visited) >= 100)) {
                $this->commit($companyId, $row, $revision, [
                    'revision'=>$revision, 'checkpoint'=>$checkpoint, 'lastSuccessAt'=>$state['lastSuccessAt']??null,
                ], []);
                throw new SyncFailure(502);
            }

            $next = [
                'revision'      => $revision,
                'cursor'        => $nextCursor,
                'scanStartedAt' => $scanStartedAt,
                'checkpoint'   => $checkpoint,
                'phase'         => $complete ? 'ready' : 'syncing',
                'lastPageAt'    => gmdate('c'),
                'nextRequestAt' => time() + self::PAGE_DELAY,
            ];
            if ($complete) {
                $next['lastSuccessAt'] = gmdate('c');
                $next['checkpoint'] = $scanStartedAt;
                unset($next['cursor'], $next['scanStartedAt']);
                $this->delay = 900;
            } else {
                $next['visited'] = [...$visited, $nextCursor];
                if (isset($state['lastSuccessAt'])) {
                    $next['lastSuccessAt'] = $state['lastSuccessAt'];
                }
            }

            $this->commit($companyId, $row, $revision, $next, $threads);
        } catch (InboxFailure $error) {
            throw new SyncFailure($error->status, $error->retryAfter);
        }
    }

    private function state(int $company): ?array
    {
        return $this->db->one(
            'SELECT preference_value AS payload,version FROM application_preferences WHERE preference_key=?',
            [self::stateKey($company)]
        );
    }

    private function commit(int $company, ?array $before, ?string $revision, array $next, array $threads): void
    {
        $this->db->transaction(function () use ($company, $before, $revision, $next, $threads) {
            $this->db->one('SELECT id FROM companies WHERE id=?' . $this->db->lock(), [$company]);
            $current = $this->state($company);
            $fresh   = $this->vault->get($company, 'koctas');
            if (($current['version'] ?? 0) !== ($before['version'] ?? 0)
                || empty($fresh['enabled']) || ($fresh['revision'] ?? null) !== $revision
                || !CustomerSetupSelection::hasLive($this->db, $company, 'inbox')) {
                throw new SyncFailure(409);
            }
            $repo = new InboxRepository($this->db);
            foreach ($threads as $thread) $repo->save($company, $thread, 'koctas');
            $payload = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($current) {
                $this->db->run(
                    'UPDATE application_preferences SET preference_value=?,updated=?,version=version+1 WHERE preference_key=?',
                    [$payload, time(), self::stateKey($company)]
                );
            } else {
                $this->db->run(
                    'INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
                    [self::stateKey($company), $payload, time()]
                );
            }
        });
    }

    public static function schedule(Database $db, IntegrationVault $vault, SyncQueue $queue): void
    {
        if (!(new InboxRepository($db))->ready()) return;
        foreach ($db->all("SELECT company_id FROM records WHERE kind='integration_koctas'") as $row) {
            $company = (int)$row['company_id'];
            $config  = $vault->get($company, 'koctas');
            if (!empty($config['enabled']) && CustomerSetupSelection::hasLive($db, $company, 'inbox')) {
                $queue->enqueue($company, self::JOB);
            }
        }
    }
}
