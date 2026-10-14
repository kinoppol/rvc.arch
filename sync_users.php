<?php
declare(strict_types=1);

/**
 * Sync users from the RVC-ONE User-sync API (CLI only).
 *
 *   php sync_users.php                 incremental — only users changed since the last successful run
 *   php sync_users.php --full          fetch everyone again (ignores the stored since)
 *   php sync_users.php --type=staff    staff | student | all (default: config oa.sync_type / every allowed type)
 *
 * Schedule it, e.g. crontab every 30 minutes:
 *   0,30 * * * * cd /var/www/rvc.arch && php sync_users.php >> storage/oa_sync.log 2>&1
 * Exit code 0 = success, 1 = failure (since is not advanced on failure).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/app/App.php';
require __DIR__ . '/app/Database.php';
require __DIR__ . '/app/helpers.php';
require __DIR__ . '/app/Repository.php';
require __DIR__ . '/app/OaClient.php';
require __DIR__ . '/app/UserSync.php';

App::boot();

$opts = getopt('', ['full', 'type:']);
$type = isset($opts['type']) ? (string) $opts['type'] : null;
if ($type !== null && !in_array($type, ['staff', 'student', 'all'], true)) {
    fwrite(STDERR, "--type must be staff, student or all\n");
    exit(2);
}

$log = static function (string $m): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $m . "\n";
};

try {
    (new UserSync(new Repository(), OaClient::fromConfig(), $log))->run(isset($opts['full']), $type);
    exit(0);
} catch (Throwable $e) {
    exit(1); // already logged by UserSync
}
