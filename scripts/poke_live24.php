<?php

declare(strict_types=1);

/** Один stateFor хоста — прогоняет tick() с актуальным кодом. */
require_once dirname(__DIR__) . '/app/Game.php';

$meta = json_decode((string)file_get_contents(dirname(__DIR__) . '/data/logs/live24-latest.json'), true);
$pid = (int)($meta['player_id'] ?? 0);
$secret = (string)($meta['secret'] ?? '');
$g = new Game();
$st = $g->stateFor($pid, $secret);
$r = $st['round'] ?? null;
echo json_encode([
    'status' => $st['session']['status'] ?? null,
    'current_round' => $st['session']['current_round'] ?? null,
    'phase' => $r['phase'] ?? null,
    'number' => $r['number'] ?? null,
    'ends_at' => $r['ends_at'] ?? null,
    'seconds_left' => $r['seconds_left'] ?? null,
    'bot_spotlight' => $st['bot_spotlight'] ?? null,
], JSON_UNESCAPED_UNICODE) . "\n";
