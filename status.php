<?php
declare(strict_types=1);

/**
 * Status report for the live and final-match collector
 * Usage (run from the same folder as the collector): php status.php
 * Optional: set DATA_DIR if you changed it.
 */

$dataDir = rtrim((string)(getenv('DATA_DIR') ?: __DIR__ . '/data'), '/\\');
$dbPath  = $dataDir . '/collector.sqlite';
if (!is_file($dbPath)) {
    fwrite(STDERR, "No database at $dbPath. Has the collector run yet?\n");
    exit(1);
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "== Matches by status ==\n";
foreach ($db->query('SELECT status, COUNT(*) AS n FROM matches GROUP BY status ORDER BY n DESC') as $r) {
    printf("  %-10s %d\n", $r['status'], $r['n']);
}

echo "\n== API calls per day ==\n";
foreach ($db->query('SELECT day, calls FROM usage ORDER BY day DESC LIMIT 7') as $r) {
    printf("  %s  %d\n", $r['day'], $r['calls']);
}

function dirSize(string $dir): int
{
    $bytes = 0;
    foreach (glob($dir . '/*') ?: [] as $f) {
        $bytes += is_file($f) ? (int)filesize($f) : 0;
    }
    return $bytes;
}
$liveFiles = glob($dataDir . '/live/*.jsonl') ?: [];
$finalFiles = glob($dataDir . '/final/*.json') ?: [];
printf("\n== Disk ==\n  live:  %d files, %.1f MB\n  final: %d files, %.1f MB\n",
    count($liveFiles), dirSize($dataDir . '/live') / 1048576,
    count($finalFiles), dirSize($dataDir . '/final') / 1048576);