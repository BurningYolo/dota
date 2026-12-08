<?php
declare(strict_types=1);

const DOTA_GAME_MODES = [
    0 => 'Unknown',
    1 => 'All Pick',
    2 => "Captain's Mode",
    3 => 'Random Draft',
    4 => 'Single Draft',
    5 => 'All Random',
    6 => 'Intro',
    7 => 'Diretide',
    8 => "Reverse Captain's Mode",
    9 => 'Greeviling',
    10 => 'Tutorial',
    11 => 'Mid Only',
    12 => 'Least Played',
    13 => 'New Player Pool',
    14 => 'Compendium Matchmaking',
    15 => 'Custom',
    16 => "Captain's Draft",
    17 => 'Balanced Draft',
    18 => 'Ability Draft',
    19 => 'Event',
    20 => 'All Random Deathmatch',
    21 => '1v1 Mid',
    22 => 'All Draft',
    23 => 'Turbo',
    24 => 'Mutation',
    25 => "Coach's Challenge",
];

const DOTA_LOBBY_TYPES = [
    0 => 'Unranked',
    1 => 'Practice',
    2 => 'Tournament',
    3 => 'Tutorial',
    4 => 'Co-op Bots',
    5 => 'Team Match',
    6 => 'Solo Queue',
    7 => 'Ranked',
    8 => '1v1 Mid',
    9 => 'Battle Cup',
];

function dotaParseIdList(string $value): array
{
    $ids = [];
    foreach (explode(',', $value) as $part) {
        $part = trim($part);
        if ($part !== '' && preg_match('/^-?\d+$/D', $part) === 1) {
            $ids[] = (int)$part;
        }
    }
    return array_values(array_unique($ids));
}

function dotaGameModeName(mixed $id): string
{
    if (!is_numeric($id)) return 'Unavailable';
    $id = (int)$id;
    return DOTA_GAME_MODES[$id] ?? "Unknown mode ($id)";
}

function dotaLobbyTypeName(mixed $id): string
{
    if (!is_numeric($id)) return 'Unavailable';
    $id = (int)$id;
    return DOTA_LOBBY_TYPES[$id] ?? "Unknown lobby ($id)";
}

function dotaMatchModeLabel(mixed $lobbyType, mixed $gameMode): string
{
    $lobbyName = is_numeric($lobbyType) ? dotaLobbyTypeName($lobbyType) : null;
    $gameModeName = is_numeric($gameMode) ? dotaGameModeName($gameMode) : null;
    if ($lobbyName !== null && $gameModeName !== null && $lobbyName === $gameModeName) return $lobbyName;
    $parts = array_values(array_filter([$lobbyName, $gameModeName]));
    return $parts ? implode(' ', $parts) : 'Unavailable';
}
