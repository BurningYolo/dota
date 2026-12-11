<?php
declare(strict_types=1);

function cleanupFileHasFinalPlayers(string $path): bool
{
    if (!is_file($path) || (int)filesize($path) === 0) return false;
    $json = json_decode((string)file_get_contents($path), true);
    return is_array($json) && isset($json['players']) && is_array($json['players']) && count($json['players']) > 0;
}

function cleanupFindCandidates(PDO $db, string $dataDir): array
{
    $matches = $db->query('SELECT match_id, status, avg_mmr FROM matches ORDER BY match_id')->fetchAll(PDO::FETCH_ASSOC);
    $candidates = [];
    foreach ($matches as $match) {
        $id = (int)$match['match_id'];
        if (!cleanupFileHasFinalPlayers($dataDir . '/final/' . $id . '.json')) $candidates[] = $match;
    }
    return $candidates;
}

function cleanupApplyCandidates(PDO $db, string $dataDir, array $candidates): array
{
    if (!$candidates) return ['records' => 0, 'files' => 0];

    $db->beginTransaction();
    try {
        $delete = $db->prepare('DELETE FROM matches WHERE match_id = ?');
        foreach ($candidates as $match) $delete->execute([(int)$match['match_id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    $removedFiles = 0;
    foreach ($candidates as $match) {
        $id = (int)$match['match_id'];
        foreach ([
            $dataDir . '/final/' . $id . '.json',
            $dataDir . '/live/' . $id . '.jsonl',
        ] as $path) {
            if (is_file($path) && unlink($path)) $removedFiles++;
        }
    }
    return ['records' => count($candidates), 'files' => $removedFiles];
}
