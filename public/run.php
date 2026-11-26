<?php
declare(strict_types=1);

require_once __DIR__ . '/data_dir.php';

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$runId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$run = null;
$requests = [];
$message = null;
$dbPath = appDataDir() . '/collector.sqlite';

if ($runId === false || $runId === null) {
    http_response_code(400);
    $message = 'Enter a valid collector run ID.';
} elseif (!is_file($dbPath)) {
    http_response_code(404);
    $message = 'Collector database not found.';
} else {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $statement = $db->prepare('SELECT id, started_at, completed_at, status, api_requests FROM collector_runs WHERE id = ?');
    $statement->execute([$runId]);
    $run = $statement->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($run === null) {
        http_response_code(404);
        $message = 'Collector run not found.';
    } else {
        $hasRequestLog = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'collector_run_requests'")->fetchColumn();
        if ($hasRequestLog) {
            $statement = $db->prepare('SELECT requested_at, method, path, http_code, duration_ms, outcome
                FROM collector_run_requests WHERE run_id = ? ORDER BY id');
            $statement->execute([$runId]);
            $requests = $statement->fetchAll(PDO::FETCH_ASSOC);
            if (!$requests && (int)$run['api_requests'] > 0) {
                $message = 'Detailed request history was not recorded for this run.';
            }
        } else {
            $message = 'Request details are available for runs started after detailed logging was deployed.';
        }
    }
}

$runStatus = (string)($run['status'] ?? '');
$statusColor = $runStatus === 'completed' ? 'green' : ($runStatus === 'failed' ? 'red' : 'amber');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Collector run details · Dota Observer</title>
  <link rel="stylesheet" href="assets/theme.css">
  <style>
    body{margin:0;background:#101214;color:#edf0f2;font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
    main{max-width:1000px;margin:auto;padding:32px 20px}
    a{color:#9dffc2}
    .panel{margin-top:20px;padding:20px;background:#171a1d;border:1px solid #292e32;border-radius:14px}
    .summary{display:flex;flex-wrap:wrap;gap:12px;align-items:center;color:#c8d0d4}
    .badge{display:inline-block;border:1px solid #292e32;border-radius:99px;padding:4px 10px;font-size:12px}
    .badge.green{color:#74d6a2;border-color:#315543}.badge.red{color:#ee8179;border-color:#633b39}.badge.amber{color:#e7bd70;border-color:#57492c}
    .table-wrap{overflow:auto;margin-top:12px}
    table{width:100%;border-collapse:collapse;white-space:nowrap}
    th{text-align:left;color:#929ba2;font-size:11px;text-transform:uppercase;letter-spacing:.08em}
    th,td{padding:12px;border-bottom:1px solid #292e32}
    .empty{color:#929ba2;padding:20px 0}
    code{color:#d6dce0}
  </style>
</head>
<body>
<main>
  <a href="index.php">← Back to dashboard</a>
  <h1>Collector run details</h1>
  <?php if ($run !== null): ?>
    <section class="panel">
      <div class="summary">
        <strong>Run #<?= (int)$run['id'] ?></strong>
        <span><?= h(gmdate('Y-m-d H:i:s', (int)$run['started_at'])) ?> UTC</span>
        <span class="badge <?= h($statusColor) ?>"><?= h(ucfirst($runStatus)) ?></span>
        <span><?= number_format((int)$run['api_requests']) ?> API requests</span>
      </div>
    </section>
    <section class="panel">
      <h2>Requests</h2>
      <?php if ($message !== null): ?>
        <p class="empty"><?= h($message) ?></p>
      <?php elseif (!$requests): ?>
        <p class="empty">No API requests were sent during this run.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Time (UTC)</th><th>Method</th><th>Endpoint</th><th>HTTP</th><th>Result</th><th>Duration</th></tr></thead>
            <tbody>
              <?php foreach ($requests as $request): ?>
                <tr>
                  <td><?= h(gmdate('H:i:s', (int)$request['requested_at'])) ?></td>
                  <td><?= h($request['method']) ?></td>
                  <td><code><?= h($request['path']) ?></code></td>
                  <td><?= (int)$request['http_code'] ?></td>
                  <td><?= h(str_replace('_', ' ', $request['outcome'])) ?></td>
                  <td><?= number_format((int)$request['duration_ms']) ?> ms</td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p class="empty">Request query values, headers, and response bodies are not stored.</p>
      <?php endif; ?>
    </section>
  <?php else: ?>
    <section class="panel"><p class="empty"><?= h((string)$message) ?></p></section>
  <?php endif; ?>
</main>
</body>
</html>
