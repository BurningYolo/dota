<?php
declare(strict_types=1);

require_once __DIR__ . '/public/includes/cleanup_lib.php';

/**
 * Find collector records that contain no usable match data.
 * Dry run: php cleanup.php
 * Delete candidates: php cleanup.php --apply
 * Optional data path: set DATA_DIR before running.
 *
 * A match is useful only if it has a final JSON object with player data.
 */

$apply = in_array('--apply', $argv ?? [], true);
$dataDir = rtrim((string)(getenv('DATA_DIR') ?: __DIR__ . '/data'), '/\\');
$dbPath = $dataDir . '/collector.sqlite';

if (!is_file($dbPath)) {
    fwrite(STDERR, "No collector database at $dbPath\n");
    exit(1);
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $candidates = cleanupFindCandidates($db, $dataDir);
} catch (Throwable $e) {
    fwrite(STDERR, "Could not read the collector database: " . $e->getMessage() . "\n");
    exit(1);
}

if (!$candidates) {
    echo "No matches without usable data found.\n";
    exit(0);
}

echo ($apply ? 'Deleting' : 'Dry run: would delete') . ' ' . count($candidates) . " match record(s) with no usable final player data:\n";
foreach ($candidates as $match) {
    printf("  %s  status=%s  avg_mmr=%s\n", $match['match_id'], $match['status'], $match['avg_mmr'] ?? 'unknown');
}

if (!$apply) {
    echo "\nNothing was changed. Review the list, then run php cleanup.php --apply to delete these rows and their per-match files.\n";
    exit(0);
}

try {
    $removed = cleanupApplyCandidates($db, $dataDir, $candidates);
} catch (Throwable $e) {
    fwrite(STDERR, "Database deletion failed; no files were removed: " . $e->getMessage() . "\n");
    exit(1);
}

echo "Removed {$removed['records']} database record(s) and {$removed['files']} associated file(s).\n";
