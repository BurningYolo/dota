<?php
declare(strict_types=1);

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

function fileHasFinalPlayers(string $path): bool
{
    if (!is_file($path) || (int)filesize($path) === 0) return false;
    $json = json_decode((string)file_get_contents($path), true);
    return is_array($json) && isset($json['players']) && is_array($json['players']) && count($json['players']) > 0;
}

if (!is_file($dbPath)) {
    fwrite(STDERR, "No collector database at $dbPath\n");
    exit(1);
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $matches = $db->query('SELECT match_id, status, avg_mmr FROM matches ORDER BY match_id')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    fwrite(STDERR, "Could not read the collector database: " . $e->getMessage() . "\n");
    exit(1);
}

$candidates = [];
foreach ($matches as $match) {
    $id = (int)$match['match_id'];
    $hasFinal = fileHasFinalPlayers($dataDir . '/final/' . $id . '.json');
    if (!$hasFinal) $candidates[] = $match;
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

// Keep the DB changes atomic. File deletion is restricted to names derived
// from numeric match IDs and to the collector's final directory.
try {
    $db->beginTransaction();
    $delete = $db->prepare('DELETE FROM matches WHERE match_id = ?');
    foreach ($candidates as $match) $delete->execute([(int)$match['match_id']]);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Database deletion failed; no files were removed: " . $e->getMessage() . "\n");
    exit(1);
}

$removedFiles = 0;
foreach ($candidates as $match) {
    $id = (int)$match['match_id'];
    foreach ([$dataDir . '/final/' . $id . '.json'] as $path) {
        if (is_file($path) && unlink($path)) $removedFiles++;
    }
}
echo "Removed " . count($candidates) . " database record(s) and $removedFiles associated file(s).\n";
