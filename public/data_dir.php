<?php
declare(strict_types=1);

function appDataDir(): string
{
    $configured = getenv('DATA_DIR');
    if ($configured !== false && $configured !== '') {
        return rtrim($configured, '/\\');
    }

    $appDir = basename(__DIR__) === 'public' ? dirname(__DIR__) : __DIR__;
    return rtrim($appDir . '/data', '/\\');
}
