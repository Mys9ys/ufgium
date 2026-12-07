<?php

declare(strict_types=1);

/**
 * Хост-цикл для live24: ждём 4 людей → боты → старт → простой агент за хоста.
 *   php scripts/live24_host_loop.php
 */

require_once dirname(__DIR__) . '/app/Game.php';

$path = dirname(__DIR__) . '/data/logs/live24-latest.json';
if (!is_file($path)) {
    fwrite(STDERR, "no live24-latest.json — сначала start_live24.php\n");
    exit(1);
}
$meta = json_decode((string)file_get_contents($path), true);
$pid = (int)($meta['player_id'] ?? 0);
$secret = (string)($meta['secret'] ?? '');
$code = (string)($meta['code'] ?? '');
if ($pid < 1 || $secret === '') {
    fwrite(STDERR, "bad meta\n");
    exit(1);
}

$g = new Game();
echo "host loop code={$code} pid={$pid}\n";
echo "waiting for 4 humans (host + 3 guests)...\n";

$started = false;
$steps = 0;
$maxSteps = 20000;

while ($steps < $maxSteps) {
    $steps++;
    try {
        $st = $g->stateFor($pid, $secret);
    } catch (Throwable $e) {
        echo "state err: {$e->getMessage()}\n";
        sleep(2);
        continue;
    }
    $status = (string)($st['session']['status'] ?? '');
    $players = $st['players'] ?? [];
    $humans = 0;
    foreach ($players as $p) {
        if (empty($p['is_bot'])) {
            $humans++;
        }
    }

    if ($status === 'lobby') {
        echo "lobby humans={$humans}/4 total=" . count($players) . "\n";
        if ($humans >= 4 && !$started) {
            echo "→ fill bots + start\n";
            try {
                $g->fillBots($pid, $secret);
                $g->setBotsAuto($pid, $secret, true);
                $st = $g->start($pid, $secret);
                $started = true;
                echo "STARTED players=" . count($st['players'] ?? []) . "\n";
            } catch (Throwable $e) {
                echo "start err: {$e->getMessage()}\n";
            }
        }
        sleep(2);
        continue;
    }

    if ($status === 'redeem' || $status === 'finished') {
        echo "→ end status={$status}\n";
        $claim = (string)($meta['host_claim'] ?? '');
        echo "HOST end screen: {$claim}\n";
        break;
    }

    if ($status !== 'playing') {
        sleep(1);
        continue;
    }

    // Простой агент за хоста: займ/карта/ставка/готов/settle.
    $phase = (string)($st['round']['phase'] ?? '');
    $me = $st['me'];
    $flags = $st['flags'] ?? [];
    $acted = false;
    try {
        if (!empty($flags['loan_bank']) && empty($me['loans_this_round']) && (int)$me['balance'] < 2) {
            $blanks = count(array_filter($me['vouchers'] ?? [], static fn($v) => ($v['status'] ?? '') === 'blank'));
            if ($blanks < 1 && empty($me['voucher_buys_this_round']) && (int)$me['balance'] >= 1) {
                $g->buyVoucher($pid, $secret);
                $acted = true;
            }
            try {
                $g->loan($pid, $secret);
                $acted = true;
            } catch (Throwable) {
            }
        }
        if ($phase === 'lay' && empty($me['laid'])) {
            $hand = $st['hand'] ?? [];
            $cid = (int)(($hand[0]['id'] ?? 0));
            $g->lay($pid, $secret, $cid > 0 ? $cid : null);
            $acted = true;
        }
        if ($phase === 'bet' && empty($me['bet_done'])) {
            if (!empty($st['board']) && (int)$me['balance'] >= 1) {
                $slot = (int)($st['board'][0]['slot_num'] ?? $st['board'][0]['slot'] ?? 0);
                if ($slot > 0) {
                    try {
                        $g->bet($pid, $secret, $slot, 1);
                        $acted = true;
                    } catch (Throwable) {
                    }
                }
            }
            try {
                $g->ready($pid, $secret);
                $acted = true;
            } catch (Throwable) {
            }
        }
        if ($phase === 'settle') {
            $g->ackSettle($pid, $secret, 'like');
            $acted = true;
        }
    } catch (Throwable $e) {
        // не спамим
    }

    $roundNo = (int)($st['session']['current_round'] ?? 0);
    static $lastSig = '';
    $sig = "{$status}:T{$roundNo}:{$phase}";
    if ($sig !== $lastSig) {
        echo "  {$sig}" . ($acted ? " (host acted)\n" : "\n");
        $lastSig = $sig;
    }
    // Не долбим сервер: боты идут по таймеру ~5с, хосту хватает опроса раз в 1.5–2с.
    usleep($acted ? 1500000 : 2000000);
}

echo "done\n";
