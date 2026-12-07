<?php

declare(strict_types=1);

/**
 * Живой стол 24: хост = агент, трое людей заходят по ссылке.
 *   php scripts/start_live24.php
 */

require_once dirname(__DIR__) . '/app/Game.php';

$base = getenv('UFGIUM_BASE') ?: 'http://ufgium.loc';
$g = new Game();
$host = $g->create('Агент-стол', 'steklyshki', 'ink-yard');
$pid = (int)$host['me']['id'];
$secret = (string)$host['me']['secret'];
$code = (string)$host['session']['code'];

$g->setTableSize($pid, $secret, 24);
$g->setBotsAuto($pid, $secret, true);

$join = rtrim($base, '/') . '/?join=' . rawurlencode($code);
$claim = rtrim($base, '/') . '/?claim=' . $pid . '&k=' . rawurlencode($secret);

$out = [
    'code' => $code,
    'table_size' => 24,
    'host_name' => 'Агент-стол',
    'host_claim' => $claim,
    'join_url' => $join,
    'player_id' => $pid,
    'secret' => $secret,
    'note' => 'Люди: открыть join_url в 3 браузерах, войти разными никами. Хост жмёт «Добить ботами» и «Старт».',
];

$dir = dirname(__DIR__) . '/data/logs';
file_put_contents($dir . '/live24-latest.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "CODE {$code}\n";
echo "JOIN {$join}\n";
echo "HOST {$claim}\n";
