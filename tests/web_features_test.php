<?php
declare(strict_types=1);

require __DIR__ . '/test_support.php';

function extractCsrf(string $html): string
{
    if (preg_match('/<input type="hidden" name="csrf" value="([^"]+)"/', $html, $matches) !== 1) {
        throw new RuntimeException('CSRF token was not rendered.');
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$root = testCreateRoot();
$server = null;
try {
    $dataDir = $root . DIRECTORY_SEPARATOR . 'data';
    $now = time();
    $matches = [];
    for ($id = 101; $id <= 152; $id++) {
        $matches[] = [
            'match_id' => $id,
            'status' => $id === 101 ? 'parsed'
                : ($id === 102 ? 'pending' : ($id === 103 || $id === 105 ? 'unparsed' : ($id === 104 ? 'fetched' : 'ended'))),
            'avg_mmr' => 6000 + $id,
            'first_seen' => $now - 3600,
            'last_seen' => $now - ($id - 100),
            'game_mode' => $id === 101 || $id === 103 ? 1 : null,
            'lobby_type' => $id === 101 ? 0 : (in_array($id, [103, 104, 105], true) ? 7 : null),
        ];
    }
    $today = gmdate('Y-m-d');
    $yesterday = gmdate('Y-m-d', $now - 86400);
    $db = testCreateDatabase($dataDir, $matches, [
        'min_mmr' => '5000',
        'poll_seconds' => '30',
        'min_interval' => '1.1',
        'daily_budget' => '10',
    ], [$today => 7, $yesterday => 4]);
    $db->exec('CREATE TABLE collector_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        started_at INTEGER NOT NULL,
        completed_at INTEGER,
        status TEXT NOT NULL,
        api_requests INTEGER NOT NULL DEFAULT 0
    )');
    $db->prepare('INSERT INTO collector_runs (started_at, completed_at, status, api_requests) VALUES (?, ?, ?, ?)')
        ->execute([$now - 60, $now, 'completed', 2]);
    $runId = (int)$db->lastInsertId();
    $db->exec('CREATE TABLE collector_run_requests (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id INTEGER NOT NULL,
        requested_at INTEGER NOT NULL,
        method TEXT NOT NULL,
        path TEXT NOT NULL,
        http_code INTEGER NOT NULL,
        duration_ms INTEGER NOT NULL,
        outcome TEXT NOT NULL
    )');
    $db->prepare('INSERT INTO collector_run_requests
        (run_id, requested_at, method, path, http_code, duration_ms, outcome) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$runId, $now - 60, 'GET', '/live', 200, 125, 'success']);

    $match = [
        'match_id' => 101,
        'lobby_type' => 0,
        'game_mode' => 1,
        'duration' => 1200,
        'pre_game_duration' => 90,
        'radiant_win' => true,
        'radiant_team' => ['name' => 'Radiant Test'],
        'dire_team' => ['name' => 'Dire Test'],
        'radiant_gold_adv' => [0, 100, 200],
        'radiant_xp_adv' => [0, 50, 100],
        'players' => [
            [
                'player_slot' => 0, 'isRadiant' => true, 'hero_id' => 1, 'level' => 20,
                'kills' => 5, 'deaths' => 2, 'assists' => 3, 'item_0' => 1, 'gold_t' => [0, 100, 200],
                'xp_t' => [0, 50, 100], 'ability_upgrades_arr' => [],
            ],
            [
                'player_slot' => 128, 'isRadiant' => false, 'hero_id' => 2, 'level' => 19,
                'kills' => 2, 'deaths' => 5, 'assists' => 1, 'item_0' => 1, 'gold_t' => [0, 80, 140],
                'xp_t' => [0, 40, 90], 'ability_upgrades_arr' => [],
            ],
        ],
    ];
    file_put_contents($dataDir . '/final/101.json', json_encode($match, JSON_THROW_ON_ERROR));
    $rankedMatch = $match;
    $rankedMatch['match_id'] = 103;
    $rankedMatch['lobby_type'] = 7;
    foreach ($rankedMatch['players'] as &$rankedPlayer) {
        unset($rankedPlayer['gold_t'], $rankedPlayer['xp_t']);
    }
    unset($rankedPlayer);
    $oldMatchPath = $dataDir . '/final/103.json';
    file_put_contents($oldMatchPath, json_encode($rankedMatch, JSON_THROW_ON_ERROR));
    if (!touch($oldMatchPath, $now - 10800)) {
        throw new RuntimeException('Could not age the old ranked match fixture.');
    }
    for ($id = 200; $id < 215; $id++) {
        $olderMatch = $rankedMatch;
        $olderMatch['match_id'] = $id;
        $olderMatchPath = $dataDir . '/final/' . $id . '.json';
        file_put_contents($olderMatchPath, json_encode($olderMatch, JSON_THROW_ON_ERROR));
        if (!touch($olderMatchPath, $now - 10800)) {
            throw new RuntimeException('Could not age an older ranked match fixture.');
        }
    }
    $recentRankedMatch = $rankedMatch;
    $recentRankedMatch['match_id'] = 104;
    $recentRankedMatch['radiant_win'] = false;
    $recentRankedMatch['players'][0]['hero_id'] = 3;
    $recentRankedMatch['players'][0]['item_0'] = 2;
    file_put_contents($dataDir . '/final/104.json', json_encode($recentRankedMatch, JSON_THROW_ON_ERROR));
    file_put_contents($dataDir . '/mmr-monitor.log', "2026-12-08T00:00:00Z status=ok min_mmr=3000 live_games=4 measured_mmr=4 meeting_min=3 below_min=1 missing_mmr=0 mmr_min=2500 mmr_median=5000 mmr_max=7000\n");
    unset($db);

    [$server, $baseUrl] = testStartServer($root, [
        'DATA_DIR' => $dataDir,
    ], dirname(__DIR__) . '/public');
    $cookieJar = $root . DIRECTORY_SEPARATOR . 'cookies.txt';

    [$status, $html] = testHttpRequest($baseUrl, 'index.php', $cookieJar);
    testAssert($status === 200, 'Dashboard should return HTTP 200.');
    testAssertContains('Match collector', $html, 'Dashboard heading should render.');
    testAssertContains('data-search="101 parsed"', $html, 'Dashboard should render match rows.');
    testAssertContains('52', $html, 'Dashboard should render the fixture match count.');
    testAssertContains('Page 1 of 3', $html, 'Dashboard should paginate its match rows.');
    testAssertContains('Unranked All Pick', $html, 'Dashboard should render readable lobby and game mode names.');
    testAssertContains(number_format(7), $html, 'Dashboard should render today’s API usage.');
    testAssertContains('Recent collector runs', $html, 'Dashboard should show the collector run log.');
    testAssertContains('2 API requests', $html, 'Dashboard should show the request count for a collector run.');
    testAssertContains('run.php?id=' . $runId, $html, 'Dashboard should link to collector run details.');
    testAssertContains('summary.php', $html, 'Dashboard should link to the match summary page.');
    testAssertContains('mmr-log.php', $html, 'Dashboard should link to the MMR monitor log.');
    testAssertContains('cleanup.php', $html, 'Dashboard should link to the cleanup page.');
    testAssertContains('Ranked time series', $html, 'Dashboard should summarize ranked time-series availability.');
    testAssertContains('Open Match summary to index graph coverage', $html, 'Dashboard should explain when graph coverage has not been indexed.');
    testAssert(preg_match('/<tr data-search="103 unparsed".*?<td><span class="badge violet">Available<\\/span><\\/td>/s', $html) === 1, 'Dashboard should use graph data rather than collector status for per-match availability.');
    echo "PASS: dashboard summary and pagination\n";

    [$status, $html] = testHttpRequest($baseUrl, 'mmr-log.php', $cookieJar);
    testAssert($status === 200, 'MMR monitor log page should return HTTP 200.');
    testAssertContains('MMR monitor log', $html, 'MMR monitor page should render its heading.');
    testAssertContains('min_mmr=3000', $html, 'MMR monitor page should show the configured MMR threshold.');
    testAssertContains('mmr_median=5000', $html, 'MMR monitor page should show the sampled MMR summary.');

    [$status, $html] = testHttpRequest($baseUrl, 'summary.php', $cookieJar);
    testAssert($status === 200, 'Match summary page should return HTTP 200.');
    testAssertContains('Radiant win rate', $html, 'Match summary should show Radiant win rate.');
    testAssertContains('Ranked matches analyzed', $html, 'Match summary should label ranked-only match totals.');
    testAssert(preg_match('/<div class="label">Ranked matches analyzed<\\/div><div class="value">16<\\/div>/', $html) === 1, 'Match summary should include all 16 older ranked matches while excluding recent and unranked matches.');
    testAssertContains('16 of 16 eligible ranked final matches have graphable time-series data.', $html, 'Match summary should show graph-based time-series coverage for eligible older matches.');
    testAssertContains('100.0%', $html, 'Match summary should calculate coverage and win rates from eligible older matches only.');
    testAssertContains('100.0%', $html, 'Match summary should calculate the Radiant win rate.');
    testAssertContains('0.0%', $html, 'Match summary should calculate the Dire win rate.');
    testAssertContains('Anti-Mage', $html, 'Match summary should include hero pick totals.');
    testAssertContains('Axe', $html, 'Match summary should include Dire hero picks.');
    testAssertContains('32 recorded hero picks', $html, 'Hero pick totals should include all older ranked matches and exclude recent matches.');
    testAssertContains('Blink Dagger', $html, 'Match summary should include item names.');
    testAssertContains('Item win rates', $html, 'Match summary should show item win rates.');
    testAssertContains('50.0%', $html, 'Match summary should calculate item win rate across wins and losses.');
    testAssert(preg_match('/Blink Dagger.*?<td>32<\\/td><td>16<\\/td><td>32<\\/td><td>50\\.0%/s', $html) === 1, 'Item pick and win totals should include all older ranked matches and exclude recent matches.');
    testAssertContains('cdn.cloudflare.steamstatic.com/apps/dota2/images/dota_react/heroes/antimage.png', $html, 'Match summary should render hero artwork.');
    testAssertContains('cdn.cloudflare.steamstatic.com/apps/dota2/images/dota_react/items/blink.png', $html, 'Match summary should render item icons.');
    testAssertContains('Ranked All Pick', $html, 'Match summary should show ranked match modes.');
    testAssert(!str_contains($html, 'Unranked All Pick'), 'Match summary should exclude unranked matches.');
    [$status, $dashboardHtml] = testHttpRequest($baseUrl, 'index.php', $cookieJar);
    testAssert($status === 200, 'Dashboard should return HTTP 200 after graph coverage is indexed.');
    testAssertContains('66.7%', $dashboardHtml, 'Dashboard should show graph-based ranked time-series coverage for all tracked ranked matches after indexing.');
    $summaryDb = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
    $summaryDb->exec('UPDATE summary_matches SET is_current = 0 WHERE match_id = 101');
    unset($summaryDb);
    [$status, $html] = testHttpRequest($baseUrl, 'summary.php', $cookieJar);
    testAssert($status === 200, 'Match summary should recover stale cached matches.');
    $summaryDb = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
    $isCurrent = (int)$summaryDb->query('SELECT is_current FROM summary_matches WHERE match_id = 101')->fetchColumn();
    testAssert($isCurrent === 1, 'Summary should re-index a cached match marked as non-current.');
    unset($summaryDb);
    echo "PASS: match summary aggregates results, hero picks, and modes\n";

    [$status, $html] = testHttpRequest($baseUrl, 'usage.php', $cookieJar);
    testAssert($status === 200, 'API usage page should return HTTP 200.');
    testAssertContains('7 of 10 calls used today', $html, 'API usage page should show daily budget usage.');
    testAssertContains('3</div>', $html, 'API usage page should show calls remaining today.');
    testAssertContains('/live', $html, 'API usage page should show recorded endpoint usage.');
    testAssertContains('Cost is not estimated here', $html, 'API usage page should not invent billing costs.');
    echo "PASS: API usage page reports totals and configured budget without inventing costs\n";

    [$status, $html] = testHttpRequest($baseUrl, 'run.php?id=' . $runId, $cookieJar);
    testAssert($status === 200, 'Collector run detail should return HTTP 200.');
    testAssertContains('GET', $html, 'Collector run detail should show the request method.');
    testAssertContains('/live', $html, 'Collector run detail should show the endpoint path.');
    testAssertContains('125 ms', $html, 'Collector run detail should show request duration.');
    testAssert(!str_contains($html, 'api_key'), 'Collector run detail should not reveal API query values.');
    echo "PASS: collector run request details hide query values\n";

    [, $html] = testHttpRequest($baseUrl, 'index.php?q=101', $cookieJar);
    testAssertContains('data-search="101 parsed"', $html, 'Dashboard search should include the matching ID.');
    testAssert(!str_contains($html, 'data-search="102 pending"'), 'Dashboard search should exclude other IDs.');
    [, $html] = testHttpRequest($baseUrl, 'index.php?status=pending', $cookieJar);
    testAssertContains('data-search="102 pending"', $html, 'Dashboard status filter should include pending matches.');
    testAssert(!str_contains($html, 'data-search="101 parsed"'), 'Dashboard status filter should exclude parsed matches.');
    echo "PASS: dashboard search and status filters\n";

    [$status, $html] = testHttpRequest($baseUrl, 'data.php?table=matches', $cookieJar);
    testAssert($status === 200, 'Data browser should return HTTP 200.');
    testAssertContains('SQLite browser', $html, 'Data browser should show the selected SQLite table.');
    testAssertContains('Page 1 of 2', $html, 'Data browser should paginate SQLite rows.');
    testAssertContains('Unranked</td>', $html, 'SQLite browser should label lobby type IDs.');
    testAssertContains('All Pick</td>', $html, 'SQLite browser should label game mode IDs.');
    [, $html] = testHttpRequest($baseUrl, 'data.php?table=matches&q=101', $cookieJar);
    testAssertContains('href="data.php?match=101"', $html, 'Data browser match IDs should link to raw match files.');
    testAssert(!str_contains($html, 'href="data.php?match=102"'), 'Data browser filter should exclude unrelated matches.');
    [, $html] = testHttpRequest($baseUrl, 'data.php?match=101', $cookieJar);
    testAssertContains('Radiant Test', $html, 'Data browser should display final match JSON.');
    testAssertContains('Match mode:</strong> Unranked All Pick', $html, 'Final JSON browser should show the friendly match mode.');
    [, $html] = testHttpRequest($baseUrl, 'data.php?match=9999', $cookieJar);
    testAssertContains('No file has been saved for this match yet.', $html, 'Data browser should explain missing match files.');
    echo "PASS: SQLite browser, filtering, pagination, and JSON files\n";

    [$status, $archiveBody] = testHttpRequest($baseUrl, 'download.php', $cookieJar);
    testAssert($status === 200, 'Data download should be accessible without authentication.');
    echo "PASS: data download is publicly accessible\n";

    [$status, $html] = testHttpRequest($baseUrl, 'match.php?id=101', $cookieJar);
    testAssert($status === 200, 'Match report should return HTTP 200.');
    testAssertContains('Radiant Test', $html, 'Match report should render the team names.');
    testAssertContains('Time-series graph data available', $html, 'Match report should recognize graphable player time-series data.');
    testAssertContains('Radiant Player 1', $html, 'Match report should render player details.');
    testAssertContains('Unranked All Pick', $html, 'Match report should render a friendly combined mode label.');
    testAssertContains('>All Pick</span>', $html, 'Match report context should label game mode IDs.');
    [$status, $html] = testHttpRequest($baseUrl, 'match.php?id=103', $cookieJar);
    testAssert($status === 200, 'Match report should return HTTP 200 for a match with advantage series.');
    testAssertContains('Time-series graph data available', $html, 'Match report should recognize advantage series even without player series.');
    [, $html] = testHttpRequest($baseUrl, 'match.php?id=9999', $cookieJar);
    testAssertContains('No saved final JSON exists for this match yet.', $html, 'Match report should handle missing match data.');
    [, $html] = testHttpRequest($baseUrl, 'match.php?id=invalid', $cookieJar);
    testAssertContains('Enter a valid match ID from the dashboard.', $html, 'Match report should reject invalid IDs.');
    echo "PASS: match report data and invalid-ID handling\n";

    [$status, $html] = testHttpRequest($baseUrl, 'settings.php', $cookieJar);
    testAssert($status === 200, 'Settings page should return HTTP 200.');
    testAssertContains('Collector controls', $html, 'Settings page should expose controls by default.');
    testAssertContains('All Pick</label>', $html, 'Settings should offer named game mode filters.');
    testAssertContains('Ranked</label>', $html, 'Settings should offer named lobby type filters.');
    $csrf = extractCsrf($html);

    $liveDirectory = $dataDir . DIRECTORY_SEPARATOR . 'live';
    mkdir($liveDirectory, 0777, true);
    file_put_contents($liveDirectory . DIRECTORY_SEPARATOR . '101.jsonl', "{\"t\":1,\"game\":{\"match_id\":101}}\n");
    [$status, $archiveBody] = testHttpRequest($baseUrl, 'download.php', $cookieJar);
    testAssert($status === 200, 'Data download should return HTTP 200.');
    $archivePath = $root . DIRECTORY_SEPARATOR . 'download.tar.gz';
    file_put_contents($archivePath, $archiveBody);
    $archive = new PharData($archivePath);
    testAssert(isset($archive['data/collector.sqlite']), 'Download should include a SQLite database snapshot.');
    testAssert(isset($archive['data/final/101.json']), 'Download should include final match JSON.');
    testAssert(isset($archive['data/live/101.jsonl']), 'Download should include live match snapshots.');
    $extractPath = $root . DIRECTORY_SEPARATOR . 'download-extracted';
    $archive->extractTo($extractPath);
    $downloadedDb = new PDO('sqlite:' . $extractPath . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'collector.sqlite');
    $downloadedCount = (int)$downloadedDb->query('SELECT COUNT(*) FROM matches')->fetchColumn();
    testAssert($downloadedCount === 52, 'Downloaded SQLite file should be a valid copy of the collector database.');
    unset($downloadedDb, $archive);
    echo "PASS: download archive includes SQLite and match files\n";

    [, $html] = testHttpRequest($baseUrl, 'settings.php', $cookieJar);
    $csrf = extractCsrf($html);
    $invalidValues = [
        'csrf' => $csrf, 'action' => 'save', 'min_mmr' => '16000',
        'poll_seconds' => '45', 'min_interval' => '0.5', 'daily_budget' => '250',
    ];
    [, $html] = testHttpRequest($baseUrl, 'settings.php', $cookieJar, 'POST', $invalidValues);
    testAssertContains('Enter values within the ranges shown below.', $html, 'Settings should reject values outside their allowed ranges.');

    $validValues = [
        'csrf' => $csrf, 'action' => 'save', 'min_mmr' => '7000',
        'poll_seconds' => '45', 'min_interval' => '0.5', 'daily_budget' => '250',
        'game_modes' => ['1'], 'lobby_types' => ['7'],
    ];
    [, $html] = testHttpRequest($baseUrl, 'settings.php', $cookieJar, 'POST', $validValues);
    testAssertContains('Settings saved.', $html, 'Valid settings should be saved.');
    $db = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
    $savedSettings = $db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    testAssert($savedSettings['min_mmr'] === '7000', 'Minimum MMR should persist in SQLite.');
    testAssert($savedSettings['poll_seconds'] === '45', 'Polling interval should persist in SQLite.');
    testAssert($savedSettings['min_interval'] === '0.5', 'API interval should persist in SQLite.');
    testAssert($savedSettings['daily_budget'] === '250', 'Daily budget should persist in SQLite.');
    testAssert($savedSettings['game_modes'] === '1', 'Selected game mode filters should persist in SQLite.');
    testAssert($savedSettings['lobby_types'] === '7', 'Selected lobby type filters should persist in SQLite.');
    unset($db);

    $allFilterValues = $validValues;
    unset($allFilterValues['game_modes'], $allFilterValues['lobby_types']);
    $allFilterValues['all_game_modes'] = '1';
    $allFilterValues['all_lobby_types'] = '1';
    [, $html] = testHttpRequest($baseUrl, 'settings.php', $cookieJar, 'POST', $allFilterValues);
    testAssertContains('Settings saved.', $html, 'Settings should accept unrestricted mode filters.');
    $db = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
    $savedFilters = $db->query("SELECT name, value FROM settings WHERE name IN ('game_modes', 'lobby_types')")->fetchAll(PDO::FETCH_KEY_PAIR);
    testAssert($savedFilters['game_modes'] === '' && $savedFilters['lobby_types'] === '*', 'All-mode and all-lobby selections should persist as unfiltered settings.');
    unset($db);

    echo "PASS: settings validation and persistence\n";

    $emptyServer = null;
    try {
        [$emptyServer, $emptyUrl] = testStartServer($root, [
            'DATA_DIR' => $root . DIRECTORY_SEPARATOR . 'empty-data',
        ], dirname(__DIR__) . '/public');
        $emptyCookieJar = $root . DIRECTORY_SEPARATOR . 'empty-cookies.txt';
        [, $html] = testHttpRequest($emptyUrl, 'index.php', $emptyCookieJar);
        testAssertContains('Collector database not found yet.', $html, 'Dashboard should explain that collector data is not ready.');
        [, $html] = testHttpRequest($emptyUrl, 'data.php', $emptyCookieJar);
        testAssertContains('Collector database not found yet.', $html, 'Data browser should explain that its database is missing.');
        [, $html] = testHttpRequest($emptyUrl, 'settings.php', $emptyCookieJar);
        testAssertContains('Settings unavailable', $html, 'Settings should explain when the database is missing.');
        [, $html] = testHttpRequest($emptyUrl, 'summary.php', $emptyCookieJar);
        testAssertContains('Collector database not found.', $html, 'Summary should explain when collector data is missing.');
        echo "PASS: web pages explain missing database and settings configuration\n";
    } finally {
        if ($emptyServer !== null) {
            testStopProcess($emptyServer);
        }
    }
} finally {
    if ($server !== null) {
        testStopProcess($server);
    }
    testRemoveRoot($root);
}
