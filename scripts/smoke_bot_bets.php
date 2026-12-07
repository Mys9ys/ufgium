<?php

declare(strict_types=1);

/**
 * Smoke: стол 6 + правила дробной ставки. Боты обязаны закрыть bet_done без залипания.
 *   php scripts/smoke_bot_bets.php
 */

require_once dirname(__DIR__) . '/app/Game.php';

$g = new Game();
$st = $g->create('Smoke-хост', 'steklyshki', 'ink-yard');
$pid = (int)$st['me']['id'];
$secret = (string)$st['me']['secret'];
$code = (string)$st['session']['code'];

$g->setTableSize($pid, $secret, 6);
$g->fillBots($pid, $secret);
$g->setBotsAuto($pid, $secret, true);
$st = $g->start($pid, $secret);

$ref = new ReflectionClass($g);
$dbProp = $ref->getProperty('db');
$dbProp->setAccessible(true);
/** @var PDO $pdo */
$pdo = $dbProp->getValue($g);
$sid = (int)$pdo->query('SELECT session_id FROM session_players WHERE id = ' . $pid)->fetchColumn();

// Как на «сломанном» live: дробление + лимит 3 + все ставят.
foreach (['rule_all_can_bet', 'rule_bet_3_one', 'rule_bet_split'] as $rule) {
    $pdo->prepare(
        'INSERT IGNORE INTO session_rules (session_id, round_number, rule_code) VALUES (?,?,?)'
    )->execute([$sid, 1, $rule]);
}

$pdo->prepare(
    'UPDATE rounds SET lay_ends_at = DATE_ADD(NOW(), INTERVAL 2 HOUR), bet_ends_at = NULL
     WHERE session_id = ? AND number = 1'
)->execute([$sid]);
// Монеты на ставку у всех.
$pdo->exec('UPDATE session_players SET balance = GREATEST(balance, 5) WHERE session_id = ' . $sid);

$hostTok = (int)$pdo->query('SELECT token FROM session_players WHERE id = ' . $pid)->fetchColumn();
$hostSide = ($hostTok % 2 === 0) ? 'white' : 'red';

$betPhaseSeen = false;
$max = 80;
$ticks = 0;
$lastPhase = '';

for ($i = 0; $i < $max; $i++) {
    $ticks++;
    $st = $g->stateFor($pid, $secret);
    $phase = (string)($st['round']['phase'] ?? '');
    $me = $st['me'];
    $laySide = (string)($st['round']['laying_side'] ?? '');
    $betSide = (string)($st['round']['betting_side'] ?? '');
    if ($phase !== $lastPhase) {
        echo "phase={$phase} lay={$laySide} bet={$betSide} host={$hostSide}\n";
        $lastPhase = $phase;
    }

    try {
        if ($phase === 'lay' && empty($me['laid']) && $hostSide === $laySide) {
            $hand = $st['hand'] ?? [];
            $cid = (int)($hand[0]['id'] ?? 0);
            $g->lay($pid, $secret, $cid > 0 ? $cid : null);
        }
        if ($phase === 'bet') {
            $betPhaseSeen = true;
            if (empty($me['bet_done']) && !empty($me['can_bet'])) {
                $board = $st['board'] ?? [];
                foreach ($board as $slot) {
                    $sn = (int)($slot['slot_num'] ?? $slot['slot'] ?? 0);
                    if ($sn < 1) {
                        continue;
                    }
                    if ((int)($slot['player_id'] ?? 0) === $pid) {
                        continue;
                    }
                    try {
                        $g->bet($pid, $secret, $sn, min(3, (int)$me['balance']));
                        break;
                    } catch (Throwable) {
                    }
                }
                try {
                    $g->ready($pid, $secret);
                } catch (Throwable) {
                }
            }
        }
        if ($phase === 'settle') {
            break;
        }
    } catch (Throwable $e) {
        echo "host err: {$e->getMessage()}\n";
    }

    try {
        $g->tickBots($pid, $secret);
    } catch (Throwable $e) {
        echo "tick err: {$e->getMessage()}\n";
    }

    if ($betPhaseSeen) {
        $pending = (int)$pdo->query(
            'SELECT COUNT(*) FROM session_players
             WHERE session_id = ' . $sid . ' AND is_bot = 1 AND bet_done = 0'
        )->fetchColumn();
        if ($pending === 0) {
            echo "all bots bet_done at tick {$ticks}\n";
            // Не зовём ready хостом пачкой — проверяем факт закрытия ботов.
            break;
        }
    }
}

$bots = $pdo->query(
    'SELECT token, name, bet_done, ready, balance FROM session_players
     WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY token'
)->fetchAll(PDO::FETCH_ASSOC);
$pending = array_values(array_filter($bots, static fn($b) => !(int)$b['bet_done']));
$rid = (int)$pdo->query(
    'SELECT id FROM rounds WHERE session_id = ' . $sid . ' AND number = 1'
)->fetchColumn();
$betsN = (int)$pdo->query('SELECT COUNT(*) FROM bets WHERE round_id = ' . $rid)->fetchColumn();
$betSum = (int)$pdo->query('SELECT COALESCE(SUM(amount),0) FROM bets WHERE round_id = ' . $rid)->fetchColumn();

$ok = $betPhaseSeen && $pending === [] && $betsN > 0;
echo json_encode([
    'ok' => $ok,
    'code' => $code,
    'sid' => $sid,
    'ticks' => $ticks,
    'bet_phase_seen' => $betPhaseSeen,
    'bets_n' => $betsN,
    'bet_sum' => $betSum,
    'bots_pending' => array_map(static fn($b) => (int)$b['token'], $pending),
    'bots' => $bots,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

exit($ok ? 0 : 1);
