<?php
declare(strict_types=1);

require __DIR__ . '/test_support.php';

function cleanupTestCsrf(string $html): string
{
    if (preg_match('/<input type="hidden" name="csrf" value="([^"]+)"/', $html, $matches) !== 1) {
        throw new RuntimeException('Cleanup CSRF token was not rendered.');
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$root = testCreateRoot();
$server = null;
try {
    $dataDir = $root . DIRECTORY_SEPARATOR . 'data';
    $db = testCreateDatabase($dataDir, [
        ['match_id' => 801, 'status' => 'parsed', 'avg_mmr' => 7000],
        ['match_id' => 802, 'status' => 'pending', 'avg_mmr' => 6500],
        ['match_id' => 803, 'status' => 'failed', 'avg_mmr' => 6000],
    ]);
    file_put_contents($dataDir . '/final/801.json', '{"players":[{"hero_id":1}]}');
    file_put_contents($dataDir . '/final/803.json', '{"players":[]}');
    $liveDir = $dataDir . DIRECTORY_SEPARATOR . 'live';
    mkdir($liveDir, 0777, true);
    file_put_contents($liveDir . DIRECTORY_SEPARATOR . '803.jsonl', "{\"t\":1,\"game\":{\"match_id\":803}}\n");
    $secret = bin2hex(random_bytes(32));
    file_put_contents($dataDir . '/cleanup.token', $secret . PHP_EOL);
    unset($db);

    [$server, $baseUrl] = testStartServer($root, ['DATA_DIR' => $dataDir], dirname(__DIR__) . '/public');
    $cookieJar = $root . DIRECTORY_SEPARATOR . 'cleanup-cookies.txt';

    [$status, $html] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar);
    testAssert($status === 200, 'Cleanup page should return HTTP 200.');
    testAssertContains('Cleanup access token', $html, 'Cleanup page should require its access token.');
    $csrf = cleanupTestCsrf($html);

    [$status] = testHttpRequest($baseUrl, 'cleanup.php?action=apply&confirmation=DELETE', $cookieJar);
    testAssert($status === 200, 'GET requests should only render the cleanup preview.');
    $db = new PDO('sqlite:' . $dataDir . '/collector.sqlite');
    testAssert((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 3, 'GET requests must not delete match records.');

    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => $csrf,
        'action' => 'apply',
        'confirmation' => 'DELETE',
    ]);
    testAssert($status === 403, 'Cleanup must reject apply requests before the page is unlocked.');
    testAssert((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 3, 'Unauthorized cleanup must preserve all records.');

    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => $csrf,
        'action' => 'unlock',
        'token' => $secret,
    ]);
    testAssert($status === 303, 'A valid token should unlock cleanup and redirect.');

    [$status, $html] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar);
    testAssert($status === 200, 'Unlocked cleanup page should return HTTP 200.');
    testAssertContains('802', $html, 'Cleanup preview should list records without final data.');
    testAssertContains('803', $html, 'Cleanup preview should list final files without player data.');
    testAssert(!str_contains($html, '<td>801</td>'), 'Cleanup preview should preserve records with usable player data.');
    $csrf = cleanupTestCsrf($html);

    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => 'invalid',
        'action' => 'apply',
        'confirmation' => 'DELETE',
    ]);
    testAssert($status === 400, 'Cleanup should reject invalid CSRF tokens.');
    testAssert((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 3, 'Invalid CSRF tokens must preserve all records.');

    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => $csrf,
        'action' => 'apply',
        'confirmation' => 'wrong',
    ]);
    testAssert($status === 400, 'Cleanup should require the exact confirmation phrase.');
    testAssert((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 3, 'Invalid confirmation must preserve all records.');

    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => $csrf,
        'action' => 'apply',
        'confirmation' => 'DELETE',
    ]);
    testAssert($status === 303, 'Confirmed cleanup should redirect after applying.');
    $remainingIds = $db->query('SELECT match_id FROM matches ORDER BY match_id')->fetchAll(PDO::FETCH_COLUMN);
    testAssert($remainingIds === [801], 'Web cleanup should remove only records without usable player data.');
    testAssert(is_file($dataDir . '/final/801.json'), 'Web cleanup should preserve valid match data.');
    testAssert(!is_file($dataDir . '/final/803.json'), 'Web cleanup should remove invalid final files.');
    testAssert(!is_file($liveDir . DIRECTORY_SEPARATOR . '803.jsonl'), 'Web cleanup should remove live snapshots for deleted records.');

    [$status, $html] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar);
    testAssert($status === 200, 'Cleanup result page should return HTTP 200.');
    testAssertContains('Removed 2 database record(s)', $html, 'Cleanup page should report the completed operation.');

    unlink($dataDir . '/cleanup.token');
    [$status, $html] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar);
    testAssert($status === 200, 'Cleanup page should remain available when token setup is missing.');
    testAssertContains('Web cleanup is disabled', $html, 'Cleanup should disable itself if its access token is removed.');
    [$status] = testHttpRequest($baseUrl, 'cleanup.php', $cookieJar, 'POST', [
        'csrf' => $csrf,
        'action' => 'apply',
        'confirmation' => 'DELETE',
    ]);
    testAssert($status === 503, 'Cleanup should reject apply requests while the token is not configured.');
    testAssert((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn() === 1, 'Disabling cleanup must not alter remaining records.');
    unset($db);
    echo "PASS: web cleanup access control, preview, confirmation, and deletion\n";
} finally {
    if ($server !== null) {
        testStopProcess($server);
    }
    testRemoveRoot($root);
}
