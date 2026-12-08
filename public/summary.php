<?php
declare(strict_types=1);

require_once __DIR__ . '/data_dir.php';
require_once __DIR__ . '/includes/mode_labels.php';
require_once __DIR__ . '/includes/match_series.php';

const SUMMARY_BATCH_SIZE = 1000;
const SUMMARY_CACHE_VERSION = '3';
const SUMMARY_RECENCY_WINDOW_SECONDS = 7200;

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function percent(int $numerator, int $denominator): string
{
    return $denominator > 0 ? number_format(100 * $numerator / $denominator, 1) . '%' : '—';
}

function matchDuration(mixed $seconds): string
{
    if (!is_numeric($seconds) || (int)$seconds <= 0) return '—';
    $seconds = (int)$seconds;
    return intdiv($seconds, 60) . ':' . str_pad((string)($seconds % 60), 2, '0', STR_PAD_LEFT);
}

function summaryImageUrl(mixed $image): string
{
    if (!is_string($image) || $image === '' || $image[0] !== '/') return '';
    return 'https://cdn.cloudflare.steamstatic.com' . strtok($image, '?');
}

$dataDir = appDataDir();
$dbPath = $dataDir . '/collector.sqlite';
$error = null;
$fileCount = 0;
$indexedCount = 0;
$remainingCount = 0;
$matchStats = ['matches' => 0, 'radiant_wins' => 0, 'results' => 0, 'avg_duration' => null];
$rankedTimeSeriesStats = ['matches' => 0, 'available' => 0, 'missing' => 0];
$timeSeriesCoverageReady = false;
$totalHeroPicks = 0;
$heroStats = [];
$itemStats = [];
$modeStats = [];
$heroAssets = [];
$itemAssets = [];

$heroesPath = __DIR__ . '/assets/constants/heroes.json';
if (is_file($heroesPath)) {
    $heroesJson = file_get_contents($heroesPath);
    if ($heroesJson !== false) {
        $heroes = json_decode($heroesJson, true);
        if (is_array($heroes)) {
            foreach ($heroes as $hero) {
                if (is_array($hero) && isset($hero['id'])) {
                    $heroAssets[(int)$hero['id']] = [
                        'name' => (string)($hero['localized_name'] ?? 'Unknown hero'),
                        'image' => summaryImageUrl($hero['img'] ?? $hero['icon'] ?? ''),
                    ];
                }
            }
        }
    }
}

$itemsPath = __DIR__ . '/assets/constants/items.json';
if (is_file($itemsPath)) {
    $itemsJson = file_get_contents($itemsPath);
    if ($itemsJson !== false) {
        $items = json_decode($itemsJson, true);
        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_array($item) && isset($item['id'])) {
                    $itemAssets[(int)$item['id']] = [
                        'name' => (string)($item['dname'] ?? 'Unknown item'),
                        'image' => summaryImageUrl($item['img'] ?? ''),
                    ];
                }
            }
        }
    }
}

if (!is_file($dbPath)) {
    $error = 'Collector database not found. Start the collector before building a summary.';
} else {
    $db = null;
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('CREATE TABLE IF NOT EXISTS summary_matches (
            match_id INTEGER PRIMARY KEY,
            file_mtime INTEGER NOT NULL,
            file_size INTEGER NOT NULL,
            is_current INTEGER NOT NULL DEFAULT 0,
            valid INTEGER NOT NULL DEFAULT 0,
            duration INTEGER,
            radiant_win INTEGER,
            game_mode INTEGER,
            lobby_type INTEGER,
            has_time_series INTEGER NOT NULL DEFAULT 0
        )');
        $summaryColumns = $db->query('PRAGMA table_info(summary_matches)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('has_time_series', $summaryColumns, true)) {
            $db->exec('ALTER TABLE summary_matches ADD COLUMN has_time_series INTEGER NOT NULL DEFAULT 0');
        }
        $db->exec('CREATE TABLE IF NOT EXISTS summary_players (
            match_id INTEGER NOT NULL,
            player_index INTEGER NOT NULL,
            hero_id INTEGER NOT NULL,
            is_radiant INTEGER,
            won INTEGER,
            PRIMARY KEY (match_id, player_index)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS summary_player_items (
            match_id INTEGER NOT NULL,
            player_index INTEGER NOT NULL,
            item_id INTEGER NOT NULL,
            won INTEGER,
            PRIMARY KEY (match_id, player_index, item_id)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS summary_meta (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )');

        $cacheVersion = $db->query("SELECT value FROM summary_meta WHERE key = 'cache_version'")->fetchColumn();
        if ($cacheVersion !== SUMMARY_CACHE_VERSION) {
            $db->exec('UPDATE summary_matches SET is_current = 0');
            $setCacheVersion = $db->prepare("INSERT INTO summary_meta (key, value) VALUES ('cache_version', ?)
                ON CONFLICT(key) DO UPDATE SET value = excluded.value");
            $setCacheVersion->execute([SUMMARY_CACHE_VERSION]);
        }

        $files = glob($dataDir . '/final/*.json');
        if ($files === false) {
            throw new RuntimeException('Could not list saved final match files.');
        }
        $fileMetadata = [];
        foreach ($files as $path) {
            if (preg_match('/^([1-9]\d*)\.json$/D', basename($path), $matches) !== 1) continue;
            $matchId = (int)$matches[1];
            $stat = stat($path);
            if ($stat === false) {
                throw new RuntimeException('Could not inspect a saved match file.');
            }
            $fileMetadata[$matchId] = [
                'path' => $path,
                'mtime' => (int)$stat['mtime'],
                'size' => (int)$stat['size'],
            ];
        }
        $fileCount = count($fileMetadata);

        $cachedRows = $db->query('SELECT match_id, file_mtime, file_size, is_current FROM summary_matches')->fetchAll(PDO::FETCH_ASSOC);
        $cachedFiles = [];
        foreach ($cachedRows as $row) {
            $cachedFiles[(int)$row['match_id']] = [
                'mtime' => (int)$row['file_mtime'],
                'size' => (int)$row['file_size'],
                'is_current' => (int)$row['is_current'],
            ];
        }

        $removedIds = array_diff(array_keys($cachedFiles), array_keys($fileMetadata));
        $pending = [];
        $staleIds = [];
        foreach ($fileMetadata as $matchId => $metadata) {
            $cached = $cachedFiles[$matchId] ?? null;
            if ($cached === null || $cached['is_current'] !== 1 || $cached['mtime'] !== $metadata['mtime'] || $cached['size'] !== $metadata['size']) {
                $pending[] = ['match_id' => $matchId] + $metadata;
                if ($cached !== null) $staleIds[] = $matchId;
            }
        }

        $batch = array_slice($pending, 0, SUMMARY_BATCH_SIZE);
        $records = [];
        foreach ($batch as $file) {
            $content = file_get_contents($file['path']);
            if ($content === false) {
                $error = 'Could not read a saved match file. Check permissions on the data directory.';
                break;
            }
            try {
                $match = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $match = null;
            }
            unset($content);

            $record = [
                'match_id' => $file['match_id'],
                'file_mtime' => $file['mtime'],
                'file_size' => $file['size'],
                'valid' => is_array($match) && is_array($match['players'] ?? null),
                'duration' => is_array($match) && is_numeric($match['duration'] ?? null) ? max(0, (int)$match['duration']) : null,
                'radiant_win' => null,
                'game_mode' => is_array($match) && is_numeric($match['game_mode'] ?? null) ? (int)$match['game_mode'] : null,
                'lobby_type' => is_array($match) && is_numeric($match['lobby_type'] ?? null) ? (int)$match['lobby_type'] : null,
                'has_time_series' => dotaHasGraphableTimeSeries($match),
                'players' => [],
            ];
            if (is_array($match) && array_key_exists('radiant_win', $match)) {
                $winner = $match['radiant_win'];
                if (is_bool($winner)) {
                    $record['radiant_win'] = (int)$winner;
                } elseif (is_numeric($winner) && in_array((int)$winner, [0, 1], true)) {
                    $record['radiant_win'] = (int)$winner;
                }
            }
            if ($record['valid']) {
                foreach ($match['players'] as $index => $player) {
                    if (!is_array($player) || !is_numeric($player['hero_id'] ?? null)) continue;
                    $heroId = (int)$player['hero_id'];
                    if ($heroId <= 0) continue;

                    $isRadiant = null;
                    if (isset($player['isRadiant']) && (is_bool($player['isRadiant']) || (is_numeric($player['isRadiant']) && in_array((int)$player['isRadiant'], [0, 1], true)))) {
                        $isRadiant = (int)(bool)$player['isRadiant'];
                    } elseif (is_numeric($player['player_slot'] ?? null)) {
                        $isRadiant = (int)((int)$player['player_slot'] < 128);
                    }
                    $won = $record['radiant_win'] === null || $isRadiant === null
                        ? null
                        : (int)($isRadiant === $record['radiant_win']);
                    $playerItems = [];
                    for ($slot = 0; $slot < 6; $slot++) {
                        $itemId = $player['item_' . $slot] ?? null;
                        if (is_numeric($itemId) && (int)$itemId > 0) $playerItems[(int)$itemId] = true;
                    }
                    $record['players'][] = [
                        'player_index' => (int)$index,
                        'hero_id' => $heroId,
                        'is_radiant' => $isRadiant,
                        'won' => $won,
                        'items' => array_keys($playerItems),
                    ];
                }
            }
            $records[] = $record;
            unset($match);
        }

        $db->beginTransaction();
        $deletePlayers = $db->prepare('DELETE FROM summary_players WHERE match_id = ?');
        $deleteItems = $db->prepare('DELETE FROM summary_player_items WHERE match_id = ?');
        $deleteMatch = $db->prepare('DELETE FROM summary_matches WHERE match_id = ?');
        foreach ($removedIds as $matchId) {
            $deletePlayers->execute([$matchId]);
            $deleteItems->execute([$matchId]);
            $deleteMatch->execute([$matchId]);
        }
        $markStale = $db->prepare('UPDATE summary_matches SET is_current = 0 WHERE match_id = ?');
        foreach ($staleIds as $matchId) {
            $markStale->execute([$matchId]);
        }
        $saveMatch = $db->prepare('INSERT INTO summary_matches
            (match_id, file_mtime, file_size, is_current, valid, duration, radiant_win, game_mode, lobby_type, has_time_series)
            VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(match_id) DO UPDATE SET file_mtime = excluded.file_mtime,
                file_size = excluded.file_size, is_current = 1, valid = excluded.valid,
                duration = excluded.duration, radiant_win = excluded.radiant_win,
                game_mode = excluded.game_mode, lobby_type = excluded.lobby_type,
                has_time_series = excluded.has_time_series');
        $savePlayer = $db->prepare('INSERT INTO summary_players
            (match_id, player_index, hero_id, is_radiant, won) VALUES (?, ?, ?, ?, ?)');
        $saveItem = $db->prepare('INSERT INTO summary_player_items
            (match_id, player_index, item_id, won) VALUES (?, ?, ?, ?)');
        foreach ($records as $record) {
            $deletePlayers->execute([$record['match_id']]);
            $deleteItems->execute([$record['match_id']]);
            $saveMatch->execute([
                $record['match_id'],
                $record['file_mtime'],
                $record['file_size'],
                (int)$record['valid'],
                $record['duration'],
                $record['radiant_win'],
                $record['game_mode'],
                $record['lobby_type'],
                (int)$record['has_time_series'],
            ]);
            foreach ($record['players'] as $player) {
                $savePlayer->execute([
                    $record['match_id'],
                    $player['player_index'],
                    $player['hero_id'],
                    $player['is_radiant'],
                    $player['won'],
                ]);
                foreach ($player['items'] as $itemId) {
                    $saveItem->execute([
                        $record['match_id'],
                        $player['player_index'],
                        $itemId,
                        $player['won'],
                    ]);
                }
            }
        }
        $db->commit();

        $remainingCount = max(0, count($pending) - count($records));
        $indexedCount = $fileCount - $remainingCount;
        $summaryCutoff = time() - SUMMARY_RECENCY_WINDOW_SECONDS;
        $eligibleMatches = 'is_current = 1 AND valid = 1 AND lobby_type = 7 AND file_mtime <= ?';
        $eligibleJoinedMatches = 'm.is_current = 1 AND m.valid = 1 AND m.lobby_type = 7 AND m.file_mtime <= ?';
        $matchStatsQuery = $db->prepare("SELECT COUNT(*) AS matches,
                SUM(CASE WHEN radiant_win = 1 THEN 1 ELSE 0 END) AS radiant_wins,
                SUM(CASE WHEN radiant_win IS NOT NULL THEN 1 ELSE 0 END) AS results,
                AVG(CASE WHEN duration > 0 THEN duration END) AS avg_duration
            FROM summary_matches WHERE $eligibleMatches");
        $matchStatsQuery->execute([$summaryCutoff]);
        $matchStats = $matchStatsQuery->fetch(PDO::FETCH_ASSOC) ?: $matchStats;
        $matchStats['matches'] = (int)($matchStats['matches'] ?? 0);
        $matchStats['radiant_wins'] = (int)($matchStats['radiant_wins'] ?? 0);
        $matchStats['results'] = (int)($matchStats['results'] ?? 0);
        $matchStats['dire_wins'] = $matchStats['results'] - $matchStats['radiant_wins'];
        $rankedTimeSeriesQuery = $db->prepare("SELECT COUNT(*) AS matches,
                SUM(CASE WHEN has_time_series = 1 THEN 1 ELSE 0 END) AS available
            FROM summary_matches WHERE $eligibleMatches");
        $rankedTimeSeriesQuery->execute([$summaryCutoff]);
        $rankedTimeSeriesStats = $rankedTimeSeriesQuery->fetch(PDO::FETCH_ASSOC) ?: $rankedTimeSeriesStats;
        $rankedTimeSeriesStats['matches'] = (int)$rankedTimeSeriesStats['matches'];
        $rankedTimeSeriesStats['available'] = (int)($rankedTimeSeriesStats['available'] ?? 0);
        $rankedTimeSeriesStats['missing'] = $rankedTimeSeriesStats['matches'] - $rankedTimeSeriesStats['available'];
        $timeSeriesCoverageReady = $error === null && $remainingCount === 0;
        $totalHeroPicksQuery = $db->prepare("SELECT COUNT(*) FROM summary_players p
            JOIN summary_matches m ON m.match_id = p.match_id
            WHERE $eligibleJoinedMatches");
        $totalHeroPicksQuery->execute([$summaryCutoff]);
        $totalHeroPicks = (int)$totalHeroPicksQuery->fetchColumn();
        $heroStatsQuery = $db->prepare("SELECT p.hero_id, COUNT(*) AS picks,
                SUM(CASE WHEN p.won = 1 THEN 1 ELSE 0 END) AS wins,
                SUM(CASE WHEN p.won IS NOT NULL THEN 1 ELSE 0 END) AS games
            FROM summary_players p
            JOIN summary_matches m ON m.match_id = p.match_id
            WHERE $eligibleJoinedMatches
            GROUP BY p.hero_id ORDER BY picks DESC, p.hero_id LIMIT 30");
        $heroStatsQuery->execute([$summaryCutoff]);
        $heroStats = $heroStatsQuery->fetchAll(PDO::FETCH_ASSOC);
        $itemStatsQuery = $db->prepare("SELECT i.item_id, COUNT(*) AS picks,
                SUM(CASE WHEN i.won = 1 THEN 1 ELSE 0 END) AS wins,
                SUM(CASE WHEN i.won IS NOT NULL THEN 1 ELSE 0 END) AS games
            FROM summary_player_items i
            JOIN summary_matches m ON m.match_id = i.match_id
            WHERE $eligibleJoinedMatches
            GROUP BY i.item_id ORDER BY picks DESC, i.item_id LIMIT 30");
        $itemStatsQuery->execute([$summaryCutoff]);
        $itemStats = $itemStatsQuery->fetchAll(PDO::FETCH_ASSOC);
        $modeStatsQuery = $db->prepare("SELECT lobby_type, game_mode, COUNT(*) AS matches,
                SUM(CASE WHEN radiant_win = 1 THEN 1 ELSE 0 END) AS radiant_wins,
                SUM(CASE WHEN radiant_win IS NOT NULL THEN 1 ELSE 0 END) AS results
            FROM summary_matches WHERE $eligibleMatches
            GROUP BY lobby_type, game_mode ORDER BY matches DESC LIMIT 20");
        $modeStatsQuery->execute([$summaryCutoff]);
        $modeStats = $modeStatsQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
        $error = 'Could not build the summary. Check that the collector database is writable and the data directory is available.';
    } catch (RuntimeException $e) {
        if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$direWins = (int)$matchStats['dire_wins'];
$radiantRate = percent((int)$matchStats['radiant_wins'], (int)$matchStats['results']);
$direRate = percent($direWins, (int)$matchStats['results']);
$refresh = $error === null && $remainingCount > 0;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?php if ($refresh): ?><meta http-equiv="refresh" content="2"><?php endif; ?>
  <title>Match summary · Dota Observer</title>
  <link rel="stylesheet" href="assets/theme.css">
  <style>
    body{margin:0;background:#101214;color:#edf0f2;font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
    main{max-width:1180px;margin:auto;padding:30px 22px 55px}
    a{color:#9dffc2}
    .top{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
    .nav{display:flex;gap:12px}
    .intro{color:#929ba2;margin:5px 0 20px}
    .cards{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin:20px 0}
    .card,.panel{background:#171a1d;border:1px solid #292e32;border-radius:14px}
    .card{padding:16px}
    .label,.hint,.muted{color:#929ba2}
    .value{font-size:25px;font-weight:700;margin-top:5px}
    .panel{padding:18px;margin-top:16px}
    .panel h2{font-size:17px;margin:0 0 3px}
    .hint{font-size:12px}
    .tables{display:grid;grid-template-columns:1.2fr 1fr;gap:14px;margin-top:14px}
    .table-panel{background:#171a1d;border:1px solid #292e32;border-radius:14px;padding:18px;min-width:0}
    .table-wrap{overflow:auto;margin-top:12px}
    table{width:100%;border-collapse:collapse;white-space:nowrap}
    th,td{text-align:left;padding:10px 11px;border-bottom:1px solid #292e32}
    th{font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:#929ba2}
    .stat-name{display:flex;align-items:center;gap:9px}
    .stat-image{width:54px;height:34px;object-fit:cover;border-radius:5px;background:#24282b}
    .item-image{width:34px;height:28px;object-fit:contain;border-radius:5px;background:#24282b}
    .mode-panel{grid-column:1/-1}
    .notice{padding:12px 15px;border:1px solid #55482c;border-radius:10px;background:#241f15;color:#e5c985;margin-top:16px}
    .empty{color:#929ba2;padding:16px 0}
    @media(max-width:850px){.cards{grid-template-columns:repeat(3,1fr)}.tables{grid-template-columns:1fr}}
    @media(max-width:520px){main{padding:20px 13px}.cards{grid-template-columns:repeat(2,1fr)}.card{padding:13px}.value{font-size:21px}}
  </style>
</head>
<body>
<main>
  <header class="top">
    <div><a href="index.php">← Dashboard</a><h1>Match summary</h1></div>
    <nav class="nav"><a href="data.php">Browse data</a><a href="usage.php">API usage</a></nav>
  </header>
  <p class="intro">All statistics use ranked matches only (lobby type 7) and include every indexed final match file saved at least 2 hours ago. Files saved more recently are excluded so their data can settle. No additional API calls are made.</p>
  <?php if ($error !== null): ?><div class="notice"><?= h($error) ?></div><?php endif; ?>
  <?php if ($refresh): ?><div class="notice">Building the summary cache: <?= number_format($indexedCount) ?> of <?= number_format($fileCount) ?> saved files processed. This page will refresh automatically.</div><?php endif; ?>
  <section class="cards">
    <div class="card"><div class="label">Ranked matches analyzed</div><div class="value"><?= number_format($matchStats['matches']) ?></div><div class="hint"><?= number_format($indexedCount) ?> / <?= number_format($fileCount) ?> files indexed</div></div>
    <div class="card"><div class="label">Matches with a result</div><div class="value"><?= number_format($matchStats['results']) ?></div></div>
    <div class="card"><div class="label">Radiant win rate</div><div class="value"><?= h($radiantRate) ?></div><div class="hint"><?= number_format($matchStats['radiant_wins']) ?> wins</div></div>
    <div class="card"><div class="label">Dire win rate</div><div class="value"><?= h($direRate) ?></div><div class="hint"><?= number_format($direWins) ?> wins</div></div>
    <div class="card"><div class="label">Average duration</div><div class="value"><?= h(matchDuration($matchStats['avg_duration'])) ?></div></div>
  </section>
  <section class="panel">
    <h2>Ranked time-series coverage</h2>
    <?php if ($timeSeriesCoverageReady): ?>
      <div class="hint"><?= number_format($rankedTimeSeriesStats['available']) ?> of <?= number_format($rankedTimeSeriesStats['matches']) ?> eligible ranked final matches have graphable time-series data.</div>
      <div class="value"><?= h(percent($rankedTimeSeriesStats['available'], $rankedTimeSeriesStats['matches'])) ?></div>
      <div class="hint"><?= number_format($rankedTimeSeriesStats['missing']) ?> eligible matches have no graphable series in the saved final match data. Per-match availability for all tracked matches is shown on the dashboard.</div>
    <?php elseif ($error !== null): ?>
      <div class="value">—</div><div class="hint">Could not determine graph availability from saved match files.</div>
    <?php else: ?>
      <div class="value">Indexing…</div><div class="hint"><?= number_format($indexedCount) ?> of <?= number_format($fileCount) ?> final files checked. Coverage will appear when indexing completes.</div>
    <?php endif; ?>
  </section>
  <div class="tables">
    <section class="table-panel">
      <h2>Most picked heroes</h2><div class="hint"><?= number_format($totalHeroPicks) ?> recorded hero picks · win rate uses matches with a known result</div>
      <?php if (!$heroStats): ?><div class="empty">No hero pick data is available yet.</div><?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Hero</th><th>Picks</th><th>Wins</th><th>Win rate</th><th>Pick share</th></tr></thead><tbody>
        <?php foreach ($heroStats as $hero): $heroId = (int)$hero['hero_id']; $heroAsset = $heroAssets[$heroId] ?? []; $heroName = $heroAsset['name'] ?? "Hero $heroId"; $picks = (int)$hero['picks']; $wins = (int)$hero['wins']; $games = (int)$hero['games']; ?>
          <tr><td><span class="stat-name"><?php if (!empty($heroAsset['image'])): ?><img class="stat-image" src="<?= h($heroAsset['image']) ?>" alt="<?= h($heroName) ?>" width="54" height="34" loading="lazy" decoding="async"><?php endif; ?><span><?= h($heroName) ?></span></span></td><td><?= number_format($picks) ?></td><td><?= number_format($wins) ?></td><td><?= h(percent($wins, $games)) ?></td><td><?= h(percent($picks, $totalHeroPicks)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </section>
    <section class="table-panel">
      <h2>Item win rates</h2><div class="hint">Final six inventory slots · each item counted once per player · rate uses known match results</div>
      <?php if (!$itemStats): ?><div class="empty">No final inventory item data is available yet.</div><?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Item</th><th>Final picks</th><th>Wins</th><th>Result samples</th><th>Win rate</th></tr></thead><tbody>
        <?php foreach ($itemStats as $item): $itemId = (int)$item['item_id']; $itemAsset = $itemAssets[$itemId] ?? []; $itemName = $itemAsset['name'] ?? "Item $itemId"; $itemImage = $itemAsset['image'] ?? ''; $itemPicks = (int)$item['picks']; $itemWins = (int)$item['wins']; $itemGames = (int)$item['games']; ?>
          <tr><td><span class="stat-name"><?php if ($itemImage !== ''): ?><img class="item-image" src="<?= h($itemImage) ?>" alt="<?= h($itemName) ?>" width="34" height="28" loading="lazy" decoding="async"><?php endif; ?><span><?= h($itemName) ?></span></span></td><td><?= number_format($itemPicks) ?></td><td><?= number_format($itemWins) ?></td><td><?= number_format($itemGames) ?></td><td><?= h(percent($itemWins, $itemGames)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </section>
    <section class="table-panel mode-panel">
      <h2>Match modes</h2><div class="hint">Saved matches grouped by lobby and game mode</div>
      <?php if (!$modeStats): ?><div class="empty">No match mode data is available yet.</div><?php else: ?>
        <div class="table-wrap"><table><thead><tr><th>Mode</th><th>Matches</th><th>Radiant win rate</th><th>Dire win rate</th></tr></thead><tbody>
        <?php foreach ($modeStats as $mode): $modeResults = (int)$mode['results']; $modeRadiantWins = (int)$mode['radiant_wins']; $modeDireWins = $modeResults - $modeRadiantWins; ?>
          <tr><td><?= h(dotaMatchModeLabel($mode['lobby_type'], $mode['game_mode'])) ?></td><td><?= number_format((int)$mode['matches']) ?></td><td><?= h(percent($modeRadiantWins, $modeResults)) ?></td><td><?= h(percent($modeDireWins, $modeResults)) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </section>
  </div>
</main>
</body>
</html>
