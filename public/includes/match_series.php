<?php
declare(strict_types=1);

function dotaHasGraphableSeries(mixed $values): bool
{
    if (!is_array($values) || count($values) < 2) return false;
    foreach ($values as $value) {
        if ($value === null) continue;
        if (is_bool($value)) return true;
        if (is_int($value) || is_float($value)) {
            if (is_finite((float)$value)) return true;
            continue;
        }
        if (is_string($value) && (trim($value) === '' || is_numeric($value))) return true;
    }
    return false;
}

function dotaHasGraphableTimeSeries(mixed $match): bool
{
    if (!is_array($match)) return false;
    foreach (['radiant_gold_adv', 'radiant_xp_adv'] as $key) {
        if (dotaHasGraphableSeries($match[$key] ?? null)) return true;
    }
    foreach (is_array($match['players'] ?? null) ? $match['players'] : [] as $player) {
        if (!is_array($player)) continue;
        if (dotaHasGraphableSeries($player['gold_t'] ?? null) || dotaHasGraphableSeries($player['xp_t'] ?? null)) return true;
    }
    return false;
}
