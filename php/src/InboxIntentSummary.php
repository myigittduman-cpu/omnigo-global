<?php
declare(strict_types=1);

namespace Omnigo;

/** Read-only server projection. No question text, customer identifiers or drafts leave this classifier. */
final class InboxIntentSummary
{
    public const MAX_THREADS = 250;
    private const MAX_COMPANIES = 100;
    // Keep the nearest-neighbour corpus in sync with public/inbox-assistant.js.
    private const SAMPLES = [
        'delivery' => ['teslimat yapıyor musunuz','ilçeye gönderim var mı','adrese teslim mi','eve teslimatınız var mı','hangi illere gönderim yapıyorsunuz'],
        'timing' => ['ne zaman kargoya verilir','kaç günde gelir','ne zaman teslim edilir','kargo süresi nedir'],
        'stock' => ['stokta var mı','stok var mı','elinizde mevcut mu','ürün ne zaman gelecek'],
        'warranty' => ['garanti süresi nedir','kaç yıl garantili','garantisi var mı','yetkili servis garantili mi'],
        'install' => ['montaj dahil mi','kurulumu kim yapıyor','ücretsiz kurulum var mı'],
        'damage' => ['hasarlı geldi','kırık geldi','ürün bozuk','paket hasarlı','ürün çalışmıyor'],
        'color' => ['hangi renk','rengi nedir','beyaz mı','siyah mı','inox mu'],
        'capacity' => ['kaç kilogram','kaç kg','kaç litre','kapasitesi nedir','hacmi ne kadar'],
        'compatibility' => ['uyumlu mu','bu modele olur mu','cihazımla çalışır mı','hangi modeller ile uyumlu'],
        'programs' => ['kaç programlı','program sayısı nedir'],
        'size' => ['ölçüleri nedir','eni boyu kaç cm','genişliği kaç','boyutları nedir']
    ];

    /** @return array<int, array<string, int>> Company => counts across the latest active waiting threads. */
    public static function collect(Database $db): array
    {
        try {
            $companies = $db->all('SELECT id FROM companies WHERE id>0 ORDER BY id LIMIT '.(self::MAX_COMPANIES + 1));
            if (count($companies) > self::MAX_COMPANIES) {
                throw new \OverflowException();
            }
            $reply = InboxStatus::replyJoin();
            $status = InboxStatus::displayed();
            $active = InboxQuestionWindow::activeMessageSql($db);
            $body = "JSON_EXTRACT(m.payload,'$.body')";
            if ($db->mysql()) {
                $body = "JSON_UNQUOTE($body)";
            }
            $providers = array_keys(InboxQuestionFilters::PROVIDERS);
            $marks = implode(',', array_fill(0, count($providers), '?'));
            $sql = "SELECT CASE WHEN JSON_VALID(m.payload) THEN SUBSTR($body,1,2000) END AS question
                FROM inbox_threads t
                JOIN inbox_messages m ON m.id=(SELECT q.id FROM inbox_messages q
                    WHERE q.thread_id=t.id AND q.inbound=1 ORDER BY q.created DESC,q.id DESC LIMIT 1)
                $reply
                WHERE t.company_id=? AND t.provider IN ($marks) AND $active AND ($status)='waiting'
                ORDER BY m.created DESC,m.id DESC LIMIT ".self::MAX_THREADS;
            $model = new self();
            $result = [];
            foreach ($companies as $company) {
                $id = (int)$company['id'];
                $counts = [];
                foreach ($db->all($sql, [$id, ...$providers]) as $row) {
                    $intent = $model->classify((string)($row['question'] ?? ''));
                    $counts[$intent] = 1 + ($counts[$intent] ?? 0);
                }
                $result[$id] = $counts;
            }
            return $result;
        } catch (\Throwable) {
            throw new \RuntimeException('Inbox summary unavailable');
        }
    }

    /** @var array<string,int> */
    private array $frequencies = [];
    /** @var list<array{string,array<string,float>}> */
    private array $model = [];
    private int $sampleCount;

    private function __construct()
    {
        $training = [];
        foreach (self::SAMPLES as $intent => $examples) {
            foreach ($examples as $example) {
                $terms = self::terms($example);
                $training[] = [$intent, $terms];
                foreach ($terms as $term) {
                    $this->frequencies[$term] = 1 + ($this->frequencies[$term] ?? 0);
                }
            }
        }
        $this->sampleCount = count($training);
        foreach ($training as [$intent, $terms]) {
            $this->model[] = [$intent, $this->vector($terms)];
        }
    }

    /** @return list<string> */
    private static function terms(string $text): array
    {
        $text = mb_strtolower(strtr($text, ['I'=>'ı', 'İ'=>'i']), 'UTF-8');
        $text = strtr($text, ['ı'=>'i','ç'=>'c','ö'=>'o','ü'=>'u','ş'=>'s','ğ'=>'g','â'=>'a','î'=>'i','û'=>'u']);
        $text = preg_replace('/\p{M}/u', '', $text) ?? '';
        $terms = [];
        foreach (preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (preg_match('/^(merhaba|selam|efendim|urun|bu|mi|mu|iyi|gunler|tesekkurler)$/D', $word)) {
                continue;
            }
            $terms['='.$word] = true;
            $padded = '^'.$word.'$';
            for ($i = 0, $n = strlen($word); $i < $n; ++$i) {
                $terms[substr($padded, $i, 3)] = true;
            }
        }
        return array_map('strval', array_keys($terms));
    }

    /** @param list<string> $terms @return array<string,float> */
    private function vector(array $terms): array
    {
        $weights = [];
        $squared = 0.0;
        foreach ($terms as $term) {
            $weight = 1 + log(($this->sampleCount + 1) / (1 + ($this->frequencies[$term] ?? 0)));
            $weights[$term] = $weight;
            $squared += $weight * $weight;
        }
        $norm = sqrt($squared) ?: 1.0;
        return array_map(static fn(float $w): float => $w / $norm, $weights);
    }

    private function classify(string $question): string
    {
        $vector = $this->vector(self::terms($question));
        $scores = [];
        foreach ($this->model as [$intent, $example]) {
            $score = 0.0;
            foreach ($example as $term => $weight) {
                $score += $weight * ($vector[$term] ?? 0.0);
            }
            $scores[$intent] = max($score, $scores[$intent] ?? 0.0);
        }
        arsort($scores, SORT_NUMERIC);
        [$first, $second] = array_values($scores);
        return $first >= 0.32 && $first - $second >= 0.07 ? array_key_first($scores) : 'unknown';
    }
}
