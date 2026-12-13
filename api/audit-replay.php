<?php
declare(strict_types=1);

/**
 * Replay audit events that could not be written when they happened.
 *
 *   php api/audit-replay.php --dry-run
 *   php api/audit-replay.php
 *
 * audit() appends failed inserts to a durable spool (api/logs/audit-spool.jsonl
 * by default). This tool inserts them into audit_log and keeps only the lines
 * that still fail. Delivery is at-least-once: if the process dies between the
 * insert and removing the line, an event can be inserted twice. For an audit
 * trail a duplicate is safer than a gap, and the duplicate is visible.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require __DIR__ . '/src/db.php';
require __DIR__ . '/src/helpers.php';

date_default_timezone_set((string) config('timezone', 'Asia/Manila'));

$dryRun = in_array('--dry-run', $argv, true);
$spool = audit_spool_path();

if (!is_file($spool)) {
    echo "No spooled audit events at {$spool}.\n";
    exit(0);
}

$lines = file($spool, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$replayed = 0;
$kept = [];
foreach ($lines as $line) {
    $record = json_decode($line, true);
    $event = is_array($record) && is_array($record['event'] ?? null) ? $record['event'] : null;
    if ($event === null) {
        fwrite(STDERR, "Skipping an unreadable spool line.\n");
        $kept[] = $line;
        continue;
    }
    if ($dryRun) {
        $replayed++;
        continue;
    }
    try {
        audit_insert($event);
        $replayed++;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Replay failed: ' . $e->getMessage() . "\n");
        $kept[] = $line;
    }
}

if (!$dryRun) {
    file_put_contents($spool, $kept === [] ? '' : implode("\n", $kept) . "\n", LOCK_EX);
}

echo ($dryRun ? 'Would replay ' : 'Replayed ') . $replayed . ' event(s); '
    . count($kept) . " still spooled.\n";
exit($kept === [] ? 0 : 1);
