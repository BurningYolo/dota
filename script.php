<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$modeLabelsPath = __DIR__ . '/public/includes/mode_labels.php';
if (!is_file($modeLabelsPath)) {
    $modeLabelsPath = __DIR__ . '/includes/mode_labels.php';
}
require_once $modeLabelsPath;

/**
 * Dota 2 final-match collector (OpenDota API)
 *
 * What it does
 *  1. Uses GET /live to discover active matches and appends changed game state
 *     to data/live/<id>.jsonl without sending per-match requests while live.
 *  2. Once a match disappears from /live, fetches its final JSON once from
 *     GET /matches/<id>, with backoff if OpenDota does not have it yet.
 *  3. Requests a replay parse (POST /request/<id>) once, then re-fetches later
 *     to replace the raw JSON with the parsed version (per-minute gold/xp arrays).
 *
 * Usage:   php script.php [--once]
 *          Without --once the collector runs continuously; use --once with cron.
 * Env:     OPENDOTA_API_KEY  optional key (higher limits)
 *          OPENDOTA_BASE_URL optional API root (defaults to OpenDota)
 *          MIN_MMR           default 5000
 *          POLL_SECONDS      default 30
 *          MIN_INTERVAL      min seconds between API calls, default 1.1
 *          DAILY_BUDGET      max API calls per UTC day; 0 disables the cap
 *          DATA_DIR          default ./data
 *
 * Requires: PHP 8+, ext-curl, ext-pdo_sqlite
 * Verify field names (match_id, average_mmr) against a real /live response;
 * the first poll logs the keys it sees.
 */

const MISSES_TO_END = 3;       // consecutive polls absent from /live => ended
const MAX_FETCH_ATTEMPTS = 8;  // for the first raw fetch
const MAX_PARSE_ATTEMPTS = 6;  // for the parsed re-fetch

$once = false;
foreach (array_slice($argv ?? [], 1) as $argument) {
    if ($argument === '--once') {
        $once = true;
        continue;
    }
    fwrite(STDERR, "Usage: php script.php [--once]\n");
    exit(2);
}

$apiBaseUrl  = rtrim((string)(getenv('OPENDOTA_BASE_URL') ?: 'https://api.opendota.com/api'), '/');
$apiKey      = (string)(getenv('OPENDOTA_API_KEY') ?: '');
$minMmr      = (int)(getenv('MIN_MMR') ?: 5000);
$pollSeconds = (int)(getenv('POLL_SECONDS') ?: 30);
$minInterval = (float)(getenv('MIN_INTERVAL') ?: 1.1);
$dailyBudget = (int)(getenv('DAILY_BUDGET') ?: 0);
$apiRequestCount = 0;
$collectorRunId = null;
$dataDir     = rtrim((string)(getenv('DATA_DIR') ?: __DIR__ . '/data'), '/');
// Optional comma-separated filters. An empty lobby filter includes all lobby types.
$gameModes   = dotaParseIdList((string)(getenv('GAME_MODES') ?: ''));
$lobbyTypesSetting = getenv('LOBBY_TYPES');
$lobbyTypes  = dotaParseIdList($lobbyTypesSetting === false ? '' : $lobbyTypesSetting);
$skipLeague  = (getenv('INCLUDE_LEAGUE_GAMES') ?: '0') !== '1'; // skip pro/league games by default
// If a /live entry's last_update_time stops changing for this long, treat the match as ended.
$staleSeconds = (int)(getenv('STALE_SECONDS') ?: 600);
const MMR_MONITOR_INTERVAL_SECONDS = 900;
const MMR_MONITOR_LAST_LOG_SETTING = 'mmr_monitor_last_log_at';

foreach ([$dataDir, "$dataDir/live", "$dataDir/final"] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create $dir\n");
        exit(1);
    }
}

$collectorLock = fopen($dataDir . '/.collector.lock', 'c');
if ($collectorLock === false) {
    fwrite(STDERR, "Could not open collector lock file in $dataDir\n");
    exit(1);
}
if (!flock($collectorLock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another collector process is already running; skipping this cycle.\n");
    exit(0);
}

$db = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE IF NOT EXISTS matches (
    match_id   INTEGER PRIMARY KEY,
    status     TEXT NOT NULL,      -- pending | ended | fetched | parsed | unparsed | failed
    avg_mmr    INTEGER,
    first_seen INTEGER,
    last_seen  INTEGER,
    misses     INTEGER NOT NULL DEFAULT 0,
    attempts   INTEGER NOT NULL DEFAULT 0,
    next_at    INTEGER NOT NULL DEFAULT 0,
    game_mode  INTEGER,
    lobby_type INTEGER
)');
$db->exec('CREATE TABLE IF NOT EXISTS usage (day TEXT PRIMARY KEY, calls INTEGER NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
$existingLobbyTypes = $db->prepare('SELECT value FROM settings WHERE name = ?');
$existingLobbyTypes->execute(['lobby_types']);
$existingLobbyTypes = $existingLobbyTypes->fetchColumn();
$seedSetting = $db->prepare('INSERT OR IGNORE INTO settings (name, value) VALUES (?, ?)');
foreach ([
    'min_mmr' => (string)$minMmr,
    'poll_seconds' => (string)$pollSeconds,
    'min_interval' => (string)$minInterval,
    'daily_budget' => (string)$dailyBudget,
    'game_modes' => implode(',', $gameModes),
    'lobby_types' => implode(',', $lobbyTypes),
] as $name => $value) {
    $seedSetting->execute([$name, $value]);
}
$filterMigration = $db->prepare('SELECT value FROM settings WHERE name = ?');
$filterMigration->execute(['lobby_types_default_migrated']);
if ($filterMigration->fetchColumn() === false) {
    if ($existingLobbyTypes === '7') {
        $db->prepare('UPDATE settings SET value = ? WHERE name = ?')->execute(['*', 'lobby_types']);
    }
    $seedSetting->execute(['lobby_types_default_migrated', '1']);
}
// Added later: track the feed's last_update_time and when we last saw it change.
foreach ([
    'last_update INTEGER NOT NULL DEFAULT 0',
    'changed_at INTEGER NOT NULL DEFAULT 0',
    'game_mode INTEGER',
    'lobby_type INTEGER',
] as $col) {
    try {
        $db->exec("ALTER TABLE matches ADD COLUMN $col");
    } catch (PDOException $e) {
        // column already exists
    }
}
$db->exec("UPDATE matches SET status = 'pending' WHERE status = 'live'");

function logm(string $msg): void
{
    echo '[' . gmdate('H:i:s') . '] ' . $msg . PHP_EOL;
}

function logMmrMonitor(?array $games, string $status): void
{
    global $db, $dataDir, $minMmr;

    $now = time();
    $lastLogQuery = $db->prepare('SELECT value FROM settings WHERE name = ?');
    $lastLogQuery->execute([MMR_MONITOR_LAST_LOG_SETTING]);
    $lastLogAt = (int)($lastLogQuery->fetchColumn() ?: 0);
    if ($lastLogAt > 0 && $now - $lastLogAt < MMR_MONITOR_INTERVAL_SECONDS) {
        return;
    }

    $liveGames = $games === null ? 0 : count($games);
    $unknownMmr = 0;
    $eligible = 0;
    $mmrValues = [];
    foreach ($games ?? [] as $game) {
        if (!is_array($game) || !is_numeric($game['average_mmr'] ?? null)) {
            $unknownMmr++;
            continue;
        }
        $mmr = (int)$game['average_mmr'];
        $mmrValues[] = $mmr;
        if ($mmr >= $minMmr) {
            $eligible++;
        }
    }
    sort($mmrValues, SORT_NUMERIC);
    $measured = count($mmrValues);
    $belowMinimum = $measured - $eligible;
    if ($measured === 0) {
        $minimum = $median = $maximum = '-';
    } else {
        $middle = intdiv($measured, 2);
        $median = $measured % 2 === 1
            ? $mmrValues[$middle]
            : (int)round(($mmrValues[$middle - 1] + $mmrValues[$middle]) / 2);
        $minimum = $mmrValues[0];
        $maximum = $mmrValues[$measured - 1];
    }

    $line = sprintf(
        "%s status=%s min_mmr=%d live_games=%d measured_mmr=%d meeting_min=%d below_min=%d missing_mmr=%d mmr_min=%s mmr_median=%s mmr_max=%s\n",
        gmdate('Y-m-d\TH:i:s\Z', $now),
        $status,
        $minMmr,
        $liveGames,
        $measured,
        $eligible,
        $belowMinimum,
        $unknownMmr,
        $minimum,
        $median,
        $maximum
    );
    if (file_put_contents($dataDir . '/mmr-monitor.log', $line, FILE_APPEND | LOCK_EX) === false) {
        logm('Could not write the MMR monitor log.');
        return;
    }

    $saveLogTime = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?)
        ON CONFLICT(name) DO UPDATE SET value = excluded.value');
    $saveLogTime->execute([MMR_MONITOR_LAST_LOG_SETTING, (string)$now]);
    logm('MMR monitor snapshot saved: min=' . $minMmr . ', live games=' . $liveGames . ', meeting minimum=' . $eligible);
}

function loadCollectorSettings(): void
{
    global $db, $minMmr, $pollSeconds, $minInterval, $dailyBudget, $gameModes, $lobbyTypes;
    static $previousMinMmr = null;
    $settings = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $storedMinMmr = max(0, min(15000, (int)($settings['min_mmr'] ?? $minMmr)));
    if ($previousMinMmr !== null && $storedMinMmr !== $previousMinMmr) {
        logm("Minimum MMR updated to $storedMinMmr");
    }
    $previousMinMmr = $storedMinMmr;
    $minMmr = $storedMinMmr;
    $pollSeconds = max(10, min(3600, (int)($settings['poll_seconds'] ?? $pollSeconds)));
    $minInterval = max(0.02, min(60.0, (float)($settings['min_interval'] ?? $minInterval)));
    $dailyBudget = max(0, min(1000000, (int)($settings['daily_budget'] ?? $dailyBudget)));
    $gameModes = dotaParseIdList((string)($settings['game_modes'] ?? implode(',', $gameModes)));
    $lobbyTypesSetting = trim((string)($settings['lobby_types'] ?? implode(',', $lobbyTypes)));
    $lobbyTypes = $lobbyTypesSetting === '' || $lobbyTypesSetting === '*'
        ? []
        : dotaParseIdList($lobbyTypesSetting);
}

/** Returns [httpCode, body|null]. code 0 = not sent (budget) or network error. */
function api(string $method, string $path, array $query = []): array
{
    global $apiBaseUrl, $apiKey, $minInterval, $dailyBudget, $db, $apiRequestCount, $collectorRunId;
    static $last = 0.0;

    $day = gmdate('Y-m-d');
    $used = (int)$db->query("SELECT calls FROM usage WHERE day = '$day'")->fetchColumn();
    if ($dailyBudget > 0 && $used >= $dailyBudget) {
        return [0, null];
    }

    $wait = $minInterval - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int)($wait * 1_000_000));
    }

    if ($apiKey !== '') {
        $query['api_key'] = $apiKey;
    }
    $url = $apiBaseUrl . $path . ($query ? '?' . http_build_query($query) : '');

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_USERAGENT      => 'dota-research-collector/1.0',
    ]);
    $requestedAt = time();
    $requestStarted = microtime(true);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $last = microtime(true);
    $apiRequestCount++;

    $db->exec("INSERT INTO usage (day, calls) VALUES ('$day', 1)
               ON CONFLICT(day) DO UPDATE SET calls = calls + 1");

    if ($collectorRunId !== null) {
        $outcome = $body === false ? 'transport_error' : ($code >= 200 && $code < 400 ? 'success' : 'http_error');
        $request = $db->prepare('INSERT INTO collector_run_requests
            (run_id, requested_at, method, path, http_code, duration_ms, outcome)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $request->execute([
            $collectorRunId,
            $requestedAt,
            strtoupper($method),
            $path,
            $code,
            (int)round((microtime(true) - $requestStarted) * 1000),
            $outcome,
        ]);
    }

    if ($code === 429) {
        logm('429 rate limited, sleeping 60s');
        sleep(60);
    }
    return [$code, $body === false ? null : (string)$body];
}

function saveAtomic(string $path, string $content): void
{
    $tmp = $path . '.tmp';
    file_put_contents($tmp, $content, LOCK_EX);
    rename($tmp, $path);
}

function discoverMatches(): void
{
    global $db, $dataDir, $minMmr, $gameModes, $lobbyTypes, $skipLeague, $staleSeconds;
    static $loggedKeys = false;

    [$code, $body] = api('GET', '/live');
    if ($code !== 200 || $body === null) {
        logMmrMonitor(null, 'api_error_' . $code);
        logm("/live failed (code $code)");
        return;
    }
    $games = json_decode($body, true);
    if (!is_array($games)) {
        logMmrMonitor(null, 'invalid_response');
        logm('/live returned unexpected JSON');
        return;
    }
    logMmrMonitor($games, 'ok');
    if (!$loggedKeys && isset($games[0]) && is_array($games[0])) {
        logm('First /live game keys: ' . implode(', ', array_keys($games[0])));
        $loggedKeys = true;
        $dist = [];
        foreach ($games as $g) {
            $k = 'lobby_type=' . ($g['lobby_type'] ?? '?') . ' game_mode=' . ($g['game_mode'] ?? '?');
            $dist[$k] = ($dist[$k] ?? 0) + 1;
        }
        arsort($dist);
        logm('Mode mix in first /live poll: ' . json_encode($dist));
        $mm = array_map(fn($g) => (int)($g['average_mmr'] ?? 0), $games);
        sort($mm);
        logm('average_mmr min/median/max: ' . $mm[0] . '/' . $mm[intdiv(count($mm), 2)] . '/' . end($mm));
    }

    $now = time();
    $seen = [];
    $get = $db->prepare('SELECT status, last_update, changed_at FROM matches WHERE match_id = ?');
    $ins = $db->prepare("INSERT INTO matches (match_id, status, avg_mmr, first_seen, last_seen, last_update, changed_at, game_mode, lobby_type)
                         VALUES (?, 'pending', ?, ?, ?, ?, ?, ?, ?)");
    $insEnded = $db->prepare('INSERT INTO matches (match_id, status, avg_mmr, first_seen, last_seen, last_update, changed_at, next_at, game_mode, lobby_type)
                              VALUES (?, \'ended\', ?, ?, ?, ?, ?, ?, ?, ?)');
    $upd = $db->prepare('UPDATE matches SET last_seen = ?, misses = 0, avg_mmr = ?, last_update = ?, changed_at = ?, game_mode = ?, lobby_type = ? WHERE match_id = ?');
    $toEnded = $db->prepare("UPDATE matches SET status = 'ended', attempts = 0, next_at = ? WHERE match_id = ?");

    foreach ($games as $g) {
        $id  = (int)($g['match_id'] ?? 0);
        $mmr = (int)($g['average_mmr'] ?? 0);
        $gameMode = is_numeric($g['game_mode'] ?? null) ? (int)$g['game_mode'] : null;
        $lobbyType = is_numeric($g['lobby_type'] ?? null) ? (int)$g['lobby_type'] : null;
        if ($id <= 0 || $mmr < $minMmr) {
            continue;
        }
        if ($skipLeague && (int)($g['league_id'] ?? 0) > 0) {
            continue;
        }
        if ($gameModes && !in_array((int)($g['game_mode'] ?? -1), $gameModes, true)) {
            continue;
        }
        if ($lobbyTypes && !in_array((int)($g['lobby_type'] ?? -1), $lobbyTypes, true)) {
            continue;
        }
        $get->execute([$id]);
        $row = $get->fetch(PDO::FETCH_ASSOC);
        $status = $row['status'] ?? false;
        if ($status !== false && $status !== 'pending') {
            continue; // already ended/fetched: never track it again
        }
        $seen[$id] = true;
        $lu = (int)($g['last_update_time'] ?? 0);
        $saveSnapshot = false;
        if ($status === false) {
            if ($lu > 0 && ($now - $lu) > $staleSeconds) {
                // Feed entry is already stale (the game stopped updating long ago):
                // queue the final fetch now instead of polling a dead entry.
                $insEnded->execute([$id, $mmr, $now, $now, $lu, $now, $now, $gameMode, $lobbyType]);
                logm("Match $id already stale in /live (" . intdiv($now - $lu, 60) . ' min); queued for final fetch');
                continue;
            }
            $ins->execute([$id, $mmr, $now, $now, $lu, $now, $gameMode, $lobbyType]);
            logm("New match discovered $id (avg MMR $mmr)");
            $saveSnapshot = true;
        } else {
            $changed   = $lu !== (int)$row['last_update'];
            $changedAt = $changed ? $now : (int)$row['changed_at'];
            $upd->execute([$now, $mmr, $lu, $changedAt, $gameMode, $lobbyType, $id]);
            $saveSnapshot = $changed;
            if (!$changed && ($now - $changedAt) > $staleSeconds) {
                $toEnded->execute([$now + 60, $id]);
                logm("Match $id stopped updating for " . intdiv($now - $changedAt, 60) . ' min; queued for final fetch');
            }
        }
        if ($saveSnapshot) {
            $snapshot = json_encode(['t' => $now, 'game' => $g]);
            if ($snapshot === false) {
                logm("Could not encode live snapshot for $id: " . json_last_error_msg());
            } elseif (file_put_contents("$dataDir/live/$id.jsonl", $snapshot . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                logm("Could not save live snapshot for $id");
            }
        }
    }

    // Pending matches that disappeared from the live feed are ready for final fetches.
    $pendingIds = $db->query("SELECT match_id FROM matches WHERE status = 'pending'")->fetchAll(PDO::FETCH_COLUMN);
    $miss = $db->prepare('UPDATE matches SET misses = misses + 1 WHERE match_id = ?');
    $end  = $db->prepare("UPDATE matches SET status = 'ended', attempts = 0, next_at = ? WHERE match_id = ?");
    $chk  = $db->prepare('SELECT misses FROM matches WHERE match_id = ?');
    foreach ($pendingIds as $id) {
        if (isset($seen[(int)$id])) {
            continue;
        }
        $miss->execute([$id]);
        $chk->execute([$id]);
        if ((int)$chk->fetchColumn() >= MISSES_TO_END) {
            $end->execute([$now + 180, $id]); // give OpenDota a few minutes
            logm("Match $id ended; will fetch final JSON");
        }
    }
}

function fetchEnded(): void
{
    global $db, $dataDir;
    $now  = time();
    $rows = $db->query("SELECT match_id, attempts FROM matches
                        WHERE status = 'ended' AND next_at <= $now LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $id = (int)$r['match_id'];
        [$code, $body] = api('GET', "/matches/$id");
        if ($code === 0 && $body === null) {
            return; // budget or network; try later
        }
        $m = ($code === 200 && $body !== null) ? json_decode($body, true) : null;

        if (is_array($m) && isset($m['players'])) {
            saveAtomic("$dataDir/final/$id.json", $body);
            api('POST', "/request/$id"); // ask for a replay parse once
            $db->prepare("UPDATE matches SET status = 'fetched', attempts = 0, next_at = ? WHERE match_id = ?")
               ->execute([$now + 600, $id]);
            logm("Saved raw JSON for $id, parse requested");
            continue;
        }

        $attempts = (int)$r['attempts'] + 1;
        if ($attempts >= MAX_FETCH_ATTEMPTS) {
            $db->prepare("UPDATE matches SET status = 'failed', attempts = ? WHERE match_id = ?")
               ->execute([$attempts, $id]);
            logm("Giving up on $id (code $code)");
        } else {
            $delay = min(3600, 120 * (2 ** $attempts));
            $db->prepare('UPDATE matches SET attempts = ?, next_at = ? WHERE match_id = ?')
               ->execute([$attempts, $now + $delay, $id]);
            logm("Match $id not ready (code $code), retry in {$delay}s");
        }
    }
}

function refetchParsed(): void
{
    global $db, $dataDir;
    $now  = time();
    $rows = $db->query("SELECT match_id, attempts FROM matches
                        WHERE status = 'fetched' AND next_at <= $now LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $id = (int)$r['match_id'];
        [$code, $body] = api('GET', "/matches/$id");
        if ($code === 0 && $body === null) {
            return;
        }
        $m = ($code === 200 && $body !== null) ? json_decode($body, true) : null;

        if (is_array($m) && isset($m['players'][0]['gold_t'])) {
            saveAtomic("$dataDir/final/$id.json", $body);
            $db->prepare("UPDATE matches SET status = 'parsed' WHERE match_id = ?")->execute([$id]);
            logm("Parsed data saved for $id");
            continue;
        }

        $attempts = (int)$r['attempts'] + 1;
        if ($attempts >= MAX_PARSE_ATTEMPTS) {
            $db->prepare("UPDATE matches SET status = 'unparsed', attempts = ? WHERE match_id = ?")
               ->execute([$attempts, $id]);
            logm("Match $id never got parsed; keeping unparsed raw JSON");
        } else {
            $db->prepare('UPDATE matches SET attempts = ?, next_at = ? WHERE match_id = ?')
               ->execute([$attempts, $now + 600, $id]);
        }
    }
}

if ($once) {
    $db->exec('CREATE TABLE IF NOT EXISTS collector_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        started_at INTEGER NOT NULL,
        completed_at INTEGER,
        status TEXT NOT NULL,
        api_requests INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS collector_run_requests (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id INTEGER NOT NULL,
        requested_at INTEGER NOT NULL,
        method TEXT NOT NULL,
        path TEXT NOT NULL,
        http_code INTEGER NOT NULL,
        duration_ms INTEGER NOT NULL,
        outcome TEXT NOT NULL
    )');
    $run = $db->prepare("INSERT INTO collector_runs (started_at, status) VALUES (?, 'running')");
    $run->execute([time()]);
    $runId = (int)$db->lastInsertId();
    $collectorRunId = $runId;

    try {
        loadCollectorSettings();
        logm("Collector started (mode=one-shot, MIN_MMR=$minMmr, poll={$pollSeconds}s, budget=" . ($dailyBudget === 0 ? 'unlimited' : "$dailyBudget/day") . ')');
        discoverMatches();
        fetchEnded();
        refetchParsed();
        $finish = $db->prepare("UPDATE collector_runs SET completed_at = ?, status = 'completed', api_requests = ? WHERE id = ?");
        $finish->execute([time(), $apiRequestCount, $runId]);
        logm('One-shot collector cycle complete');
        exit(0);
    } catch (Throwable $e) {
        $finish = $db->prepare("UPDATE collector_runs SET completed_at = ?, status = 'failed', api_requests = ? WHERE id = ?");
        $finish->execute([time(), $apiRequestCount, $runId]);
        fwrite(STDERR, 'One-shot collector cycle failed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

loadCollectorSettings();
logm("Collector started (mode=continuous, MIN_MMR=$minMmr, poll={$pollSeconds}s, budget=" . ($dailyBudget === 0 ? 'unlimited' : "$dailyBudget/day") . ')');
while (true) {
    loadCollectorSettings();
    discoverMatches();
    fetchEnded();
    refetchParsed();
    sleep($pollSeconds);
}
