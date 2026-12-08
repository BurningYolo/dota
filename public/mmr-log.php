<?php
declare(strict_types=1);

require_once __DIR__ . '/data_dir.php';

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$logPath = appDataDir() . '/mmr-monitor.log';
$error = null;
$lines = [];
if (is_file($logPath)) {
    $handle = fopen($logPath, 'rb');
    if ($handle === false) {
        $error = 'Could not open the MMR monitor log. Check data-directory permissions.';
    } else {
        if (fseek($handle, 0, SEEK_END) !== 0) {
            $error = 'Could not read the MMR monitor log.';
        } else {
            $fileSize = ftell($handle);
            if ($fileSize === false) {
                $error = 'Could not read the MMR monitor log.';
            } else {
                $offset = max(0, $fileSize - 65536);
                if (fseek($handle, $offset) !== 0) {
                    $error = 'Could not read the MMR monitor log.';
                } else {
                    $contents = stream_get_contents($handle);
                    if ($contents === false) {
                        $error = 'Could not read the MMR monitor log.';
                    } else {
                        $readLines = explode("\n", $contents);
                        if ($offset > 0) {
                            array_shift($readLines);
                        }
                        $readLines = array_values(array_filter($readLines, static fn(string $line): bool => $line !== ''));
                        $lines = array_reverse(array_slice($readLines, -200));
                    }
                }
            }
        }
        fclose($handle);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>MMR monitor · Dota Observer</title>
  <link rel="stylesheet" href="assets/theme.css">
  <style>
    body{margin:0;background:#101214;color:#edf0f2;font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
    main{max-width:1180px;margin:auto;padding:30px 22px 55px}
    a{color:#9dffc2}
    .top{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
    .muted{color:#929ba2}
    .panel{background:#171a1d;border:1px solid #292e32;border-radius:14px;padding:18px;margin-top:16px}
    .entry{padding:10px 0;border-bottom:1px solid #292e32;font:12px/1.6 ui-monospace,SFMono-Regular,Consolas,monospace;overflow-wrap:anywhere}
    .entry:last-child{border-bottom:0}
    .notice{padding:12px 15px;border:1px solid #55482c;border-radius:10px;background:#241f15;color:#e5c985;margin-top:16px}
  </style>
</head>
<body>
<main>
  <header class="top">
    <div><a href="index.php">← Dashboard</a><h1>MMR monitor log</h1></div>
    <a href="mmr-log.php">Refresh</a>
  </header>
  <p class="muted">A summary is written at most once every 15 minutes from the collector's existing OpenDota /live response. No extra API calls are made. Showing the latest <?= number_format(count($lines)) ?> entries.</p>
  <?php if ($error !== null): ?><div class="notice"><?= h($error) ?></div>
  <?php elseif (!$lines): ?><div class="panel muted">No monitor entries yet. The collector writes one after its next successful or failed /live check.</div>
  <?php else: ?><section class="panel"><?php foreach ($lines as $line): ?><div class="entry"><?= h($line) ?></div><?php endforeach; ?></section><?php endif; ?>
</main>
</body>
</html>
