<?php
declare(strict_types=1);

/**
 * Pulls users from the RVC-ONE User-sync API into the local users table.
 *
 * Incremental by default: `since` is the API's server_time from the last run that
 * finished every page (settings.oa_sync_since). A run that fails mid-way leaves
 * `since` untouched, so the next run re-fetches — upserts are idempotent.
 * Used by sync_users.php (cron / manual) and the admin "sync now" button.
 */
final class UserSync
{
    public const SINCE_KEY = 'oa_sync_since';
    public const LAST_KEY  = 'oa_sync_last';

    /** @var callable(string):void */
    private $log;

    public function __construct(private Repository $repo, private OaClient $client, ?callable $log = null)
    {
        $this->log = $log ?? static function (string $m): void {};
    }

    /**
     * @param bool        $full ignore the stored since and fetch everyone
     * @param string|null $type staff | student | all — null = config sync_type
     * @return array{mode:string,pages:int,total:int,added:int,updated:int,unchanged:int,suspended:int,server_time:?string}
     * @throws OaException|RuntimeException
     */
    public function run(bool $full = false, ?string $type = null): array
    {
        // cron and the web server may run as different users: a read-only handle can still flock
        $lockPath = dirname(__DIR__) . '/storage/oa_sync.lock';
        $lock = @fopen($lockPath, 'c') ?: @fopen($lockPath, 'r');
        if (!$lock) {
            throw new RuntimeException('สร้างไฟล์ล็อก storage/oa_sync.lock ไม่ได้ — ตรวจสอบสิทธิ์การเขียนโฟลเดอร์ storage/');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            ($this->log)('ข้าม: มีการซิงค์ผู้ใช้กำลังทำงานอยู่');
            throw new RuntimeException('มีการซิงค์ผู้ใช้กำลังทำงานอยู่ — ลองใหม่ภายหลัง');
        }

        $cfg   = App::oa();
        $since = $full ? null : $this->repo->getSetting(self::SINCE_KEY);
        $stats = [
            'mode' => $since === null ? 'full' : 'incremental', 'since' => $since,
            'pages' => 0, 'total' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'suspended' => 0,
            'server_time' => null,
        ];
        $first = [
            'type'  => $type ?? $cfg['sync_type'] ?? null,
            'since' => $since,
            'limit' => max(1, min(1000, (int) ($cfg['sync_limit'] ?? 500))),
        ];

        try {
            ($this->log)("เริ่มซิงค์แบบ {$stats['mode']}" . ($since !== null ? " (since {$since})" : ''));
            $params = $first;
            $restarted = false;
            while (true) {
                try {
                    $page = $this->fetchWithRetry($params, (int) ($cfg['sync_retries'] ?? 3));
                } catch (OaException $e) {
                    if ($e->apiError === 'bad_cursor' && !$restarted) {
                        ($this->log)('cursor ใช้ไม่ได้ — เริ่มรอบใหม่จากหน้าแรก');
                        $restarted = true;
                        $params = $first;
                        $stats = array_merge($stats, [
                            'pages' => 0, 'total' => 0, 'added' => 0, 'updated' => 0,
                            'unchanged' => 0, 'suspended' => 0, 'server_time' => null,
                        ]);
                        continue;
                    }
                    throw $e;
                }

                // every page of one run carries the same server_time; keep the first
                $stats['server_time'] ??= (string) ($page['server_time'] ?? '');
                $this->applyPage(is_array($page['users'] ?? null) ? $page['users'] : [], $stats);
                $stats['pages']++;

                if (!($page['has_more'] ?? false) || empty($page['next_cursor'])) {
                    break;
                }
                $params = ['cursor' => (string) $page['next_cursor'], 'limit' => $first['limit']];
            }

            if ($stats['server_time'] === '') {
                throw new RuntimeException('users API ไม่ส่ง server_time กลับมา — ไม่บันทึก since');
            }
            // only now, with every page applied, advance the watermark
            $this->repo->setSetting(self::SINCE_KEY, $stats['server_time']);
            $this->record(true, $stats);
            ($this->log)(sprintf(
                'สำเร็จ: %d หน้า · ทั้งหมด %d · เพิ่ม %d · อัปเดต %d · ไม่เปลี่ยน %d · ระงับ %d · since ถัดไป %s',
                $stats['pages'], $stats['total'], $stats['added'], $stats['updated'],
                $stats['unchanged'], $stats['suspended'], $stats['server_time']
            ));
            return $stats;
        } catch (Throwable $e) {
            $this->record(false, $stats, $e->getMessage());
            ($this->log)('ล้มเหลว: ' . $e->getMessage() . ' (ไม่ขยับ since)');
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> the last run's summary, or null if never run */
    public function lastRun(): ?array
    {
        $raw = $this->repo->getSetting(self::LAST_KEY);
        $data = $raw ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /** One page, retried with backoff for network errors / 429 / 5xx only. */
    private function fetchWithRetry(array $params, int $attempts): array
    {
        $attempts = max(1, $attempts);
        for ($i = 1; ; $i++) {
            try {
                return $this->client->fetchUsers($params);
            } catch (OaException $e) {
                if (!$e->isTransient() || $i >= $attempts) {
                    throw $e;
                }
                ($this->log)("เรียก API ไม่สำเร็จ (ครั้งที่ {$i}/{$attempts}): {$e->getMessage()} — ลองใหม่");
                sleep(2 ** ($i - 1));
            }
        }
    }

    /** Upsert a page in one transaction. */
    private function applyPage(array $users, array &$stats): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            foreach ($users as $u) {
                if (!is_array($u) || (int) ($u['id'] ?? 0) <= 0) {
                    continue;
                }
                $r = $this->repo->upsertOaUser($u);
                $stats['total']++;
                $stats[$r['action']]++;
                if ($r['suspended']) {
                    $stats['suspended']++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function record(bool $ok, array $stats, ?string $error = null): void
    {
        $this->repo->setSetting(self::LAST_KEY, json_encode(
            ['ok' => $ok, 'at' => date('c'), 'error' => $error] + $stats,
            JSON_UNESCAPED_UNICODE
        ));
    }
}
