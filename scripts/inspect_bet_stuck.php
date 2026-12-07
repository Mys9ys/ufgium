<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Game.php';

$g = new Game();
$ref = new ReflectionClass($g);
$dbProp = $ref->getProperty('db');
$dbProp->setAccessible(true);
/** @var PDO $pdo */
$pdo = $dbProp->getValue($g);

$code = 'GFWHHL';
$sid = (int)$pdo->query("SELECT id FROM game_sessions WHERE code=" . $pdo->quote($code))->fetchColumn();
if ($sid < 1) {
    echo "no session\n";
    exit(1);
}

$s = $pdo->query(
    'SELECT id,status,current_round,bots_auto,bots_focus_id,bots_focus_phase,bots_focus_action,
            bots_next_at,bots_last_act_at,bots_focus_until
     FROM game_sessions WHERE id=' . $sid
)->fetch(PDO::FETCH_ASSOC);
$r = $pdo->query(
    'SELECT id,phase,number,laying_side,betting_side,lay_ends_at,bet_ends_at,settle_ends_at
     FROM rounds WHERE session_id=' . $sid . ' ORDER BY number DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);

$players = $pdo->query(
    'SELECT id,session_id,token,name,is_bot,laid,bet_done,balance,IFNULL(team_id,0) team_id,bot_type,
            CASE WHEN token%2=0 THEN "white" ELSE "red" END AS side
     FROM session_players WHERE session_id=' . $sid . ' ORDER BY token'
)->fetchAll(PDO::FETCH_ASSOC);

$betSide = (string)($r['betting_side'] ?? '');
$needBet = [];
$doneBet = [];
foreach ($players as $p) {
    $onSide = $betSide === '' || $p['side'] === $betSide;
    // all_can_bet may apply — check flags
    if ((int)$p['bet_done']) {
        $doneBet[] = $p;
    } elseif ($onSide || true) {
        $needBet[] = $p;
    }
}

$flagsCodes = $pdo->query(
    'SELECT rule_code FROM session_rules WHERE session_id=' . $sid
)->fetchAll(PDO::FETCH_COLUMN);

$canBet = $ref->getMethod('canBet');
$canBet->setAccessible(true);
$botCan = $ref->getMethod('botCanPrimaryAct');
$botCan->setAccessible(true);

$pendingBots = [];
$pendingHumans = [];
foreach ($players as $p) {
    $ok = $canBet->invoke($g, $p, $r);
    $primary = $botCan->invoke($g, $p, $r);
    if (!(int)$p['bet_done'] && $ok) {
        $row = [
            'token' => (int)$p['token'],
            'name' => $p['name'],
            'is_bot' => (int)$p['is_bot'],
            'bal' => (int)$p['balance'],
            'primary' => $primary,
            'side' => $p['side'],
        ];
        if ((int)$p['is_bot']) {
            $pendingBots[] = $row;
        } else {
            $pendingHumans[] = $row;
        }
    }
}

$bets = $pdo->query(
    'SELECT COUNT(*) c, COALESCE(SUM(amount),0) sum_amt FROM bets WHERE round_id=' . (int)$r['id']
)->fetch(PDO::FETCH_ASSOC);

$now = $pdo->query('SELECT NOW()')->fetchColumn();
$ready = $pdo->query(
    'SELECT IF(bots_next_at IS NULL OR bots_next_at <= NOW(), 1, 0) FROM game_sessions WHERE id=' . $sid
)->fetchColumn();

// poke once
$meta = json_decode((string)file_get_contents(dirname(__DIR__) . '/data/logs/live24-latest.json'), true);
$spotBefore = [
    'focus' => $s['bots_focus_id'],
    'phase' => $s['bots_focus_phase'],
    'next_at' => $s['bots_next_at'],
    'last' => $s['bots_last_act_at'],
];
$st = null;
$err = null;
try {
    $st = $g->stateFor((int)$meta['player_id'], (string)$meta['secret']);
} catch (Throwable $e) {
    $err = $e->getMessage();
}

$s2 = $pdo->query(
    'SELECT bots_focus_id,bots_focus_phase,bots_focus_action,bots_next_at,bots_last_act_at
     FROM game_sessions WHERE id=' . $sid
)->fetch(PDO::FETCH_ASSOC);

echo json_encode([
    'now' => $now,
    'ready_for_bot' => (int)$ready,
    'session' => $s,
    'round' => $r,
    'rules' => $flagsCodes,
    'bets' => $bets,
    'pending_bots' => $pendingBots,
    'pending_humans' => $pendingHumans,
    'pending_bots_n' => count($pendingBots),
    'pending_humans_n' => count($pendingHumans),
    'spot_before' => $spotBefore,
    'poke_err' => $err,
    'poke_spotlight' => $st['bot_spotlight'] ?? null,
    'poke_phase' => $st['round']['phase'] ?? null,
    'poke_seconds_left' => $st['round']['seconds_left'] ?? null,
    'after' => $s2,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
