<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Game.php';

$g = new Game();
$ref = new ReflectionClass($g);
$dbProp = $ref->getProperty('db');
$dbProp->setAccessible(true);
/** @var PDO $pdo */
$pdo = $dbProp->getValue($g);

$sid = (int)$pdo->query("SELECT id FROM game_sessions WHERE code='GFWHHL'")->fetchColumn();
$s = $pdo->query('SELECT * FROM game_sessions WHERE id=' . $sid)->fetch(PDO::FETCH_ASSOC);
$r = $pdo->query('SELECT * FROM rounds WHERE session_id=' . $sid . ' ORDER BY number DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

$canLay = $ref->getMethod('canLay');
$canLay->setAccessible(true);
$canBet = $ref->getMethod('canBet');
$canBet->setAccessible(true);
$botCan = $ref->getMethod('botCanPrimaryAct');
$botCan->setAccessible(true);
$paced = $ref->getMethod('runBotsPaced');
$paced->setAccessible(true);

$bots = $pdo->query(
    'SELECT * FROM session_players WHERE session_id=' . $sid . ' AND is_bot=1 ORDER BY token'
)->fetchAll(PDO::FETCH_ASSOC);

$rows = [];
foreach ($bots as $bot) {
    $side = ((int)$bot['token'] % 2 === 0) ? 'white' : 'red';
    $rows[] = [
        'token' => (int)$bot['token'],
        'name' => $bot['name'],
        'side' => $side,
        'laid' => (int)$bot['laid'],
        'bet_done' => (int)$bot['bet_done'],
        'bal' => (int)$bot['balance'],
        'canBet' => $canBet->invoke($g, $bot, $r),
        'primary' => $botCan->invoke($g, $bot, $r),
    ];
}

echo "phase={$r['phase']} lay={$r['laying_side']} bet={$r['betting_side']}\n";
echo "before focus=" . json_encode([
    'id' => $s['bots_focus_id'] ?? null,
    'phase' => $s['bots_focus_phase'] ?? null,
    'next' => $s['bots_next_at'] ?? null,
], JSON_UNESCAPED_UNICODE) . "\n";

$primary = array_values(array_filter($rows, static fn($x) => $x['primary']));
echo "primary_count=" . count($primary) . "\n";
echo json_encode($primary ?: $rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

try {
    $spot = $paced->invoke($g, $sid);
    echo "paced_spot=" . json_encode($spot, JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    echo "paced_err=" . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
}

$s2 = $pdo->query(
    'SELECT bots_focus_id,bots_focus_phase,bots_focus_action,bots_next_at,bots_last_act_at FROM game_sessions WHERE id=' . $sid
)->fetch(PDO::FETCH_ASSOC);
echo "after=" . json_encode($s2, JSON_UNESCAPED_UNICODE) . "\n";
