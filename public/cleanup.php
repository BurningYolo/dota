<?php
declare(strict_types=1);

require_once __DIR__ . '/data_dir.php';
require_once __DIR__ . '/includes/cleanup_lib.php';

$dataDir = appDataDir();
$dbPath = $dataDir . '/collector.sqlite';
$tokenPath = $dataDir . '/cleanup.token';
$cleanupToken = '';
if (is_file($tokenPath) && is_readable($tokenPath)) {
    $tokenContents = file_get_contents($tokenPath);
    if ($tokenContents !== false) $cleanupToken = trim($tokenContents);
}
$tokenConfigured = strlen($cleanupToken) >= 32;
$tokenFingerprint = $tokenConfigured ? hash('sha256', $cleanupToken) : '';

session_name('dota_observer_cleanup');
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Strict',
    'path' => '/',
]);
session_start();

function cleanupPageEscape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cleanupPageCsrfToken(): string
{
    if (!isset($_SESSION['cleanup_csrf'])) {
        $_SESSION['cleanup_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['cleanup_csrf'];
}

function cleanupPageRedirect(): never
{
    header('Location: cleanup.php', true, 303);
    exit;
}

$error = null;
$notice = isset($_SESSION['cleanup_notice']) ? (string)$_SESSION['cleanup_notice'] : null;
unset($_SESSION['cleanup_notice']);
$isAuthenticated = $tokenConfigured
    && isset($_SESSION['cleanup_token_fingerprint'])
    && hash_equals($tokenFingerprint, (string)$_SESSION['cleanup_token_fingerprint']);
if (!$isAuthenticated) {
    unset($_SESSION['cleanup_token_fingerprint']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$tokenConfigured) {
        http_response_code(503);
        $error = 'Web cleanup is disabled. Configure a private token of at least 32 characters in data/cleanup.token.';
    } elseif (!hash_equals(cleanupPageCsrfToken(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        $error = 'Your form session expired. Reload the page and try again.';
    } elseif ((string)($_POST['action'] ?? '') === 'unlock') {
        if (hash_equals($cleanupToken, (string)($_POST['token'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['cleanup_token_fingerprint'] = $tokenFingerprint;
            cleanupPageRedirect();
        }
        http_response_code(403);
        $error = 'The access token was not accepted.';
    } elseif (!$isAuthenticated) {
        http_response_code(403);
        $error = 'Unlock the cleanup page before submitting changes.';
    } elseif ((string)($_POST['action'] ?? '') === 'apply') {
        if ((string)($_POST['confirmation'] ?? '') !== 'DELETE') {
            http_response_code(400);
            $error = 'Type DELETE exactly to confirm cleanup.';
        } elseif (!is_file($dbPath)) {
            http_response_code(503);
            $error = 'Collector database not found.';
        } else {
            try {
                $db = new PDO('sqlite:' . $dbPath);
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $candidates = cleanupFindCandidates($db, $dataDir);
                $removed = cleanupApplyCandidates($db, $dataDir, $candidates);
                $_SESSION['cleanup_notice'] = $removed['records'] === 0
                    ? 'No matches without usable final player data were found.'
                    : "Removed {$removed['records']} database record(s) and {$removed['files']} associated file(s).";
                cleanupPageRedirect();
            } catch (Throwable $e) {
                http_response_code(500);
                $error = 'Cleanup failed: ' . $e->getMessage();
            }
        }
    } else {
        http_response_code(400);
        $error = 'Invalid cleanup action.';
    }
}

$candidates = [];
if ($isAuthenticated && is_file($dbPath)) {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $candidates = cleanupFindCandidates($db, $dataDir);
    } catch (Throwable $e) {
        http_response_code(500);
        $error = 'Could not read cleanup candidates: ' . $e->getMessage();
    }
} elseif ($isAuthenticated) {
    http_response_code(503);
    $error = 'Collector database not found.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dota Observer · Cleanup</title>
  <link rel="stylesheet" href="assets/theme.css">
  <style>
    body{margin:0;color:#edf0f2;font:14px/1.5 system-ui,sans-serif;background:#101214}
    .shell{max-width:900px;margin:auto;padding:32px 20px 60px}.brand{color:inherit;text-decoration:none;font-weight:700}
    .panel{margin-top:24px;padding:22px;border:1px solid #292e32;border-radius:14px;background:#171a1d}
    h1{margin:28px 0 5px}.muted{color:#929ba2}.alert{margin:15px 0;padding:13px;border:1px solid #65413d;border-radius:9px;color:#ffb5ab;background:#261817}
    label{display:block;margin:14px 0 6px}input{padding:10px;border-radius:8px;max-width:100%}
    button{margin-top:12px;padding:10px 14px;border:1px solid #a34a42;border-radius:8px;background:#632b27;color:#fff;cursor:pointer}
    table{width:100%;margin-top:16px;border-collapse:collapse;text-align:left}th,td{padding:10px;border-bottom:1px solid #292e32}
    .danger{color:#ffb5ab}.notice{color:#9dffc2}.topline{display:flex;justify-content:space-between;align-items:center;gap:12px}
  </style>
</head>
<body>
<main class="shell">
  <div class="topline"><a class="brand" href="index.php">Dota Observer</a><a href="index.php">Dashboard</a></div>
  <h1>Cleanup unusable match records</h1>
  <p class="muted">This removes database records that have no final JSON with player data, plus any associated final file. Review the dry-run list before applying.</p>
  <?php if ($error !== null): ?><div class="alert" role="alert"><?= cleanupPageEscape($error) ?></div><?php endif; ?>
  <?php if ($notice !== null): ?><p class="notice" role="status"><?= cleanupPageEscape($notice) ?></p><?php endif; ?>
  <section class="panel">
    <?php if (!$tokenConfigured): ?>
      <p class="danger">Web cleanup is disabled. Create <code>data/cleanup.token</code> with a private random token of at least 32 characters. Keep this file private.</p>
    <?php elseif (!$isAuthenticated): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= cleanupPageEscape(cleanupPageCsrfToken()) ?>">
        <input type="hidden" name="action" value="unlock">
        <label for="token">Cleanup access token</label>
        <input id="token" name="token" type="password" minlength="32" autocomplete="current-password" required>
        <button type="submit">Unlock cleanup</button>
      </form>
    <?php else: ?>
      <p><strong><?= number_format(count($candidates)) ?></strong> record(s) would be removed.</p>
      <?php if ($candidates): ?>
        <div style="overflow:auto">
          <table>
            <thead><tr><th>Match ID</th><th>Status</th><th>Average MMR</th></tr></thead>
            <tbody><?php foreach ($candidates as $match): ?>
              <tr><td><?= cleanupPageEscape($match['match_id']) ?></td><td><?= cleanupPageEscape($match['status']) ?></td><td><?= $match['avg_mmr'] === null ? '—' : number_format((int)$match['avg_mmr']) ?></td></tr>
            <?php endforeach; ?></tbody>
          </table>
        </div>
        <form method="post" onsubmit="return confirm('Delete the listed records and their associated files?')">
          <input type="hidden" name="csrf" value="<?= cleanupPageEscape(cleanupPageCsrfToken()) ?>">
          <input type="hidden" name="action" value="apply">
          <label for="confirmation">Type DELETE to confirm</label>
          <input id="confirmation" name="confirmation" autocomplete="off" required>
          <button type="submit">Delete listed records</button>
        </form>
      <?php else: ?>
        <p class="muted">No matches without usable final player data were found.</p>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
