<?php
declare(strict_types=1);

require_once __DIR__ . '/data_dir.php';

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$dbPath = appDataDir() . '/collector.sqlite';
$error = null;
$usage = [];
$endpointUsage = [];
$callsToday = 0;
$dailyBudget = 0;
$today = gmdate('Y-m-d');
$hasRequestLog = false;

if (!is_file($dbPath)) {
    $error = 'Collector database not found. Start the collector to record API usage.';
} else {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $statement = $db->prepare('SELECT calls FROM usage WHERE day = ?');
        $statement->execute([$today]);
        $callsToday = (int)($statement->fetchColumn() ?: 0);

        $statement = $db->prepare("SELECT value FROM settings WHERE name = 'daily_budget'");
        $statement->execute();
        $budgetValue = $statement->fetchColumn();
        if ($budgetValue === false) {
            throw new RuntimeException('Daily API budget setting is missing.');
        }
        $dailyBudget = max(0, (int)$budgetValue);

        $usage = $db->query('SELECT day, calls FROM usage ORDER BY day DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
        $hasRunsTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'collector_runs'")->fetchColumn();
        $hasRequestTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'collector_run_requests'")->fetchColumn();
        $hasRequestLog = $hasRunsTable && $hasRequestTable;
        if ($hasRequestLog) {
            $statement = $db->prepare("SELECT r.path, COUNT(*) AS calls,
                    SUM(CASE WHEN r.outcome = 'success' THEN 1 ELSE 0 END) AS successful,
                    SUM(CASE WHEN r.outcome != 'success' THEN 1 ELSE 0 END) AS unsuccessful
                FROM collector_run_requests r
                WHERE r.requested_at >= ?
                GROUP BY r.path
                ORDER BY calls DESC, r.path");
            $statement->execute([time() - 30 * 86400]);
            $endpointUsage = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
        $error = 'Could not read API usage. Check that the collector database is available and up to date.';
    } catch (RuntimeException $e) {
        $error = 'Could not read API usage: ' . $e->getMessage();
    }
}

$remainingCalls = $dailyBudget > 0 ? max(0, $dailyBudget - $callsToday) : null;
$budgetPercent = $dailyBudget > 0 ? min(100, (int)round(100 * $callsToday / $dailyBudget)) : 0;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>API usage · Dota Observer</title>
  <link rel="stylesheet" href="assets/theme.css">
  <style>
    body{margin:0;background:#101214;color:#edf0f2;font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
    main{max-width:1050px;margin:auto;padding:32px 20px}
    a{color:#9dffc2}
    .top{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
    .nav{display:flex;gap:14px}
    .cards{display:grid;grid-template-columns:repeat(4,1fr);gap:13px;margin:24px 0}
    .card,.panel{background:#171a1d;border:1px solid #292e32;border-radius:14px}
    .card{padding:17px}
    .label,.hint,.muted{color:#929ba2}
    .value{font-size:25px;font-weight:700;margin-top:5px}
    .panel{padding:18px;margin-top:16px}
    .panel h2{font-size:17px;margin:0 0 4px}
    .hint{font-size:12px}
    .table-wrap{overflow:auto;margin-top:12px}
    table{width:100%;border-collapse:collapse;white-space:nowrap}
    th,td{text-align:left;padding:11px 12px;border-bottom:1px solid #292e32}
    th{font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:#929ba2}
    .bar{height:5px;background:#292e32;border-radius:9px;margin-top:12px;overflow:hidden}
    .bar span{display:block;height:100%;background:#c43d35}
    .notice{padding:13px 15px;border:1px solid #55482c;border-radius:10px;background:#241f15;color:#e5c985;margin-top:16px}
    .empty{color:#929ba2;padding:16px 0}
    @media(max-width:760px){.cards{grid-template-columns:repeat(2,1fr)}}
    @media(max-width:480px){main{padding:22px 14px}.cards{grid-template-columns:1fr 1fr}.value{font-size:21px}}
  </style>
</head>
<body>
<main>
  <header class="top">
    <div><a href="index.php">← Dashboard</a><h1>API usage</h1></div>
    <nav class="nav"><a href="settings.php">Collector settings</a></nav>
  </header>
  <?php if ($error !== null): ?><div class="notice"><?= h($error) ?></div><?php endif; ?>
  <section class="cards">
    <div class="card"><div class="label">API calls today · UTC</div><div class="value"><?= $error === null ? number_format($callsToday) : '—' ?></div></div>
    <div class="card"><div class="label">Daily call limit</div><div class="value"><?= $error !== null ? '—' : ($dailyBudget > 0 ? number_format($dailyBudget) : 'Unlimited') ?></div></div>
    <div class="card"><div class="label">Calls remaining today</div><div class="value"><?= $error !== null ? '—' : ($remainingCalls === null ? '—' : number_format($remainingCalls)) ?></div></div>
    <div class="card"><div class="label">Cost</div><div class="value">Unavailable</div></div>
  </section>
  <?php if ($error === null && $dailyBudget > 0): ?>
    <section class="panel">
      <h2>Daily limit usage</h2>
      <div class="hint"><?= number_format($callsToday) ?> of <?= number_format($dailyBudget) ?> calls used today (UTC)</div>
      <div class="bar" aria-label="<?= $budgetPercent ?> percent of daily API call limit used"><span style="width:<?= $budgetPercent ?>%"></span></div>
    </section>
  <?php endif; ?>
  <section class="panel">
    <h2>Daily request totals</h2>
    <div class="hint">Last 30 recorded days · all collector requests · UTC</div>
    <?php if ($error !== null): ?><div class="empty">Usage history unavailable.</div>
    <?php elseif (!$usage): ?><div class="empty">No API calls recorded.</div><?php else: ?>
      <div class="table-wrap"><table><thead><tr><th>Date</th><th>Requests</th></tr></thead><tbody>
      <?php foreach ($usage as $day): ?><tr><td><?= h($day['day']) ?></td><td><?= number_format((int)$day['calls']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>
  <section class="panel">
    <h2>Requests by endpoint</h2>
    <div class="hint">Last 30 days. Detailed endpoint logging is available for one-shot collector runs only.</div>
    <?php if ($error !== null): ?><div class="empty">Request history unavailable.</div>
    <?php elseif (!$hasRequestLog): ?><div class="empty">Detailed request history is not available in this database yet.</div>
    <?php elseif (!$endpointUsage): ?><div class="empty">No one-shot request details recorded in the last 30 days.</div>
    <?php else: ?>
      <div class="table-wrap"><table><thead><tr><th>Endpoint</th><th>Requests</th><th>Successful</th><th>Unsuccessful</th></tr></thead><tbody>
      <?php foreach ($endpointUsage as $endpoint): ?><tr><td><code><?= h($endpoint['path']) ?></code></td><td><?= number_format((int)$endpoint['calls']) ?></td><td><?= number_format((int)$endpoint['successful']) ?></td><td><?= number_format((int)$endpoint['unsuccessful']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>
  <div class="notice">The collector can report call counts, but it does not receive billing totals from OpenDota. Cost is not estimated here; use the OpenDota account page for billed usage.</div>
  <p class="hint"><a href="https://www.opendota.com/api-keys" target="_blank" rel="noopener noreferrer">OpenDota API key and account page ↗</a></p>
</main>
</body>
</html>
