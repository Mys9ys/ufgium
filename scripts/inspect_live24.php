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
$s = $pdo->query(
    'SELECT id,status,current_round,bots_auto,bots_focus_id,bots_focus_phase,bots_focus_action,bots_next_at,bots_last_act_at
     FROM game_sessions WHERE id=' . $sid
)->fetch(PDO::FETCH_ASSOC);
$r = $pdo->query(
    'SELECT id,phase,number,laying_side,betting_side,lay_ends_at,bet_ends_at
     FROM rounds WHERE session_id=' . $sid . ' ORDER BY number DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);

$bots = $pdo->query(
    'SELECT id,token,name,laid,bet_done,IFNULL(team_id,0) AS team_id,bot_type,
            CASE WHEN token % 2 = 0 THEN "white" ELSE "red" END AS side
     FROM session_players WHERE session_id=' . $sid . ' AND is_bot=1 ORDER BY token'
)->fetchAll(PDO::FETCH_ASSOC);

$humans = $pdo->query(
    'SELECT id,token,name,laid,bet_done,IFNULL(team_id,0) AS team_id,
            CASE WHEN token % 2 = 0 THEN "white" ELSE "red" END AS side
     FROM session_players WHERE session_id=' . $sid . ' AND is_bot=0 ORDER BY token'
)->fetchAll(PDO::FETCH_ASSOC);

$bySide = ['white' => ['laid' => 0, 'pending' => 0], 'red' => ['laid' => 0, 'pending' => 0]];
$pending = [];
foreach ($bots as $b) {
    $side = $b['side'];
    if ((int)$b['laid']) {
        $bySide[$side]['laid']++;
    } else {
        $bySide[$side]['pending']++;
        $pending[] = ['token' => (int)$b['token'], 'name' => $b['name'], 'side' => $side, 'team_id' => (int)$b['team_id']];
    }
}

$meta = json_decode((string)file_get_contents(dirname(__DIR__) . '/data/logs/live24-latest.json'), true);
$st = $g->stateFor((int)$meta['player_id'], (string)$meta['secret']);

$roster = $pdo->query(
    'SELECT team_id, COUNT(*) c,
            GROUP_CONCAT(CONCAT(token, ":", name, ":", IF(token%2=0,"W","R"), ":laid", laid) ORDER BY token SEPARATOR " | ") m
     FROM session_players
     WHERE session_id=' . $sid . ' AND IFNULL(team_id,0)>0
     GROUP BY team_id'
)->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    'session' => $s,
    'round' => $r,
    'bots_by_side' => $bySide,
    'pending_bots' => $pending,
    'humans' => $humans,
    'team_roster' => $roster,
    'after_poke_spotlight' => $st['bot_spotlight'] ?? null,
    'after_focus' => $pdo->query(
        'SELECT bots_focus_id,bots_focus_phase,bots_focus_action,bots_next_at,bots_last_act_at FROM game_sessions WHERE id=' . $sid
    )->fetch(PDO::FETCH_ASSOC),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
