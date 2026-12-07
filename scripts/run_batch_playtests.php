<?php

declare(strict_types=1);

/**
 * Пакетный прогон: катки 6/12/18/24 с 1/2/3/4 живыми аккаунтами + боты.
 * Люди играют простым агентом (ставки, рынок, команды), боты — bots_auto.
 *
 * Запуск: php scripts/run_batch_playtests.php
 */

require_once dirname(__DIR__) . '/app/Game.php';

$baseUrl = getenv('UFGIUM_BASE') ?: 'http://ufgium.loc';
$plans = [
    ['size' => 6,  'humans' => 1, 'tag' => 'G6'],
    ['size' => 12, 'humans' => 2, 'tag' => 'G12'],
    ['size' => 18, 'humans' => 3, 'tag' => 'G18'],
    ['size' => 24, 'humans' => 4, 'tag' => 'G24'],
];

$humanNames = ['Ведущий', 'Напарник', 'Третий', 'Четвёртый'];
$drinks = ['steklyshki', 'blue', 'steklyshki', 'blue'];
$teamNames = ['Авангард', 'Якоря', 'Жрецы', 'Север'];

$g = new Game();
$summary = [
    'generated_at' => date('c'),
    'base_url' => $baseUrl,
    'games' => [],
];

foreach ($plans as $plan) {
    $tag = $plan['tag'];
    $size = $plan['size'];
    $nHumans = $plan['humans'];
    echo "\n=== {$tag}: стол {$size}, humans {$nHumans} ===\n";

    $accounts = [];
    $host = $g->create($humanNames[0] . '-' . $tag, $drinks[0], 'ink-yard');
    $code = (string)$host['session']['code'];
    $accounts[] = [
        'name' => $humanNames[0] . '-' . $tag,
        'player_id' => (int)$host['me']['id'],
        'secret' => (string)$host['me']['secret'],
        'is_host' => true,
    ];
    echo "  code={$code} host=#{$accounts[0]['player_id']}\n";

    $g->setTableSize($accounts[0]['player_id'], $accounts[0]['secret'], $size);

    for ($i = 1; $i < $nHumans; $i++) {
        $joined = $g->join($code, $humanNames[$i] . '-' . $tag, $drinks[$i]);
        $accounts[] = [
            'name' => $humanNames[$i] . '-' . $tag,
            'player_id' => (int)$joined['me']['id'],
            'secret' => (string)$joined['me']['secret'],
            'is_host' => false,
        ];
        echo "  joined {$accounts[$i]['name']} #{$accounts[$i]['player_id']}\n";
    }

    $g->fillBots($accounts[0]['player_id'], $accounts[0]['secret']);
    $g->setBotsAuto($accounts[0]['player_id'], $accounts[0]['secret'], true);
    $state = $g->start($accounts[0]['player_id'], $accounts[0]['secret']);
    $playersN = count($state['players'] ?? []);
    echo "  started players={$playersN} max_rounds={$state['session']['max_rounds']}\n";

    $createdTeam = [];
    $maxSteps = 8000;
    $stuck = 0;
    $lastSig = '';

    for ($step = 0; $step < $maxSteps; $step++) {
        $acted = false;
        foreach ($accounts as $idx => $acc) {
            try {
                $st = $g->stateFor($acc['player_id'], $acc['secret']);
            } catch (Throwable $e) {
                echo "  ! state {$acc['name']}: {$e->getMessage()}\n";
                continue;
            }
            $status = (string)($st['session']['status'] ?? '');
            if ($status === 'redeem' || $status === 'finished') {
                continue;
            }
            if ($status !== 'playing') {
                continue;
            }
            $phase = (string)($st['round']['phase'] ?? '');
            $me = $st['me'];
            $flags = $st['flags'] ?? [];
            $roundNo = (int)($st['session']['current_round'] ?? 0);

            // Экономика / рынок — лёгкий «прошаренный» агент.
            if (!empty($flags['loan_bank']) && empty($me['loans_this_round']) && (int)$me['balance'] < 3) {
                $blanks = count(array_filter($me['vouchers'] ?? [], static fn($v) => ($v['status'] ?? '') === 'blank'));
                if ($blanks < 1 && empty($me['voucher_buys_this_round']) && (int)$me['balance'] >= 1) {
                    try {
                        $g->buyVoucher($acc['player_id'], $acc['secret']);
                        $acted = true;
                    } catch (Throwable) {
                    }
                }
                try {
                    $g->loan($acc['player_id'], $acc['secret']);
                    $acted = true;
                } catch (Throwable) {
                }
            }
            if (!empty($flags['card_market']) && empty($me['card_sold_this_round']) && !empty($st['hand'])) {
                if ($roundNo >= 2 && ((int)$me['balance'] >= 2 || mt_rand(0, 100) < 35)) {
                    $cardId = (int)($st['hand'][array_rand($st['hand'])]['id'] ?? 0);
                    if ($cardId > 0) {
                        try {
                            $g->listAuction($acc['player_id'], $acc['secret'], $cardId);
                            $acted = true;
                        } catch (Throwable) {
                        }
                    }
                }
            }
            if (!empty($flags['card_market']) && empty($me['card_bought_this_round']) && (int)$me['balance'] > 3) {
                $lots = $st['card_auctions'] ?? [];
                if (is_array($lots)) {
                    foreach ($lots as $lot) {
                        if ((int)($lot['seller_id'] ?? 0) === $acc['player_id']) {
                            continue;
                        }
                        if ((int)($lot['price'] ?? 1) > (int)$me['balance']) {
                            continue;
                        }
                        try {
                            $g->buyAuction($acc['player_id'], $acc['secret'], (int)$lot['id']);
                            $acted = true;
                            break;
                        } catch (Throwable) {
                        }
                    }
                }
            }
            if (!empty($flags['voucher_sell']) && empty($me['voucher_sold_this_round'])) {
                $blanks = count(array_filter($me['vouchers'] ?? [], static fn($v) => ($v['status'] ?? '') === 'blank'));
                if ($blanks > 1 && (int)$me['balance'] >= 4) {
                    try {
                        $g->listVoucherAuction($acc['player_id'], $acc['secret']);
                        $acted = true;
                    } catch (Throwable) {
                    }
                }
            }

            // Команды: каждый человек капитанит свою, добивает ботами.
            if (!empty($flags['teams']) && empty($me['team_id']) && empty($createdTeam[$acc['player_id']])) {
                try {
                    $g->createTeam($acc['player_id'], $acc['secret'], $teamNames[$idx] ?? ('К' . ($idx + 1)));
                    $createdTeam[$acc['player_id']] = true;
                    $acted = true;
                    $st = $g->stateFor($acc['player_id'], $acc['secret']);
                    $me = $st['me'];
                } catch (Throwable) {
                }
            }
            if (!empty($flags['teams']) && !empty($me['team_id'])) {
                $invitesOut = $me['team_invites_out'] ?? [];
                $membersNeed = 3 - 1 - count($invitesOut);
                // invite free bots
                if ($membersNeed > 0) {
                    foreach ($st['players'] as $p) {
                        if (!empty($p['is_bot']) && empty($p['team_id']) && $membersNeed > 0) {
                            try {
                                $g->inviteTeam($acc['player_id'], $acc['secret'], (int)$p['id']);
                                $membersNeed--;
                                $acted = true;
                            } catch (Throwable) {
                            }
                        }
                    }
                }
                try {
                    $g->finalizeTeam($acc['player_id'], $acc['secret']);
                    $acted = true;
                } catch (Throwable) {
                }
            }
            foreach ($me['invites'] ?? [] as $inv) {
                try {
                    $g->acceptTeam($acc['player_id'], $acc['secret'], (int)$inv['team_id']);
                    $acted = true;
                } catch (Throwable) {
                }
            }

            if ($phase === 'lay' && empty($me['laid'])) {
                $canLay = !empty($flags['all_can_lay'])
                    || (($me['side'] ?? '') === ($st['round']['laying_side'] ?? ''));
                if ($canLay) {
                    $cardId = null;
                    if (!empty($st['hand'])) {
                        $cardId = (int)$st['hand'][array_rand($st['hand'])]['id'];
                    }
                    try {
                        $g->lay($acc['player_id'], $acc['secret'], $cardId);
                        $acted = true;
                    } catch (Throwable $e) {
                        // сторона не кладёт — ок
                    }
                }
            }

            if ($phase === 'bet') {
                $canBet = !empty($flags['all_can_bet'])
                    || (($me['side'] ?? '') === ($st['round']['betting_side'] ?? ''));
                if ($canBet && empty($me['ready'])) {
                    if (empty($me['bet_done'])) {
                        $board = $st['board'] ?? [];
                        $bal = (int)$me['balance'];
                        $placed = false;
                        if ($bal >= 1 && $board) {
                            // Не ставим на свою карту — перебираем слоты.
                            shuffle($board);
                            foreach ($board as $slotRow) {
                                if ((int)($slotRow['player_id'] ?? 0) === $acc['player_id']) {
                                    continue;
                                }
                                $slot = (int)($slotRow['slot_num'] ?? 0);
                                if ($slot < 1) {
                                    continue;
                                }
                                $amt = 1;
                                if (!empty($flags['bet_split']) && $bal >= 2 && mt_rand(0, 100) < 40) {
                                    $amt = min(2, (int)($flags['bet_total_cap'] ?? 3), $bal);
                                }
                                try {
                                    $g->bet($acc['player_id'], $acc['secret'], $slot, $amt);
                                    $placed = true;
                                    $acted = true;
                                    break;
                                } catch (Throwable) {
                                }
                            }
                        }
                        if (!$placed) {
                            try {
                                $g->passBet($acc['player_id'], $acc['secret']);
                                $acted = true;
                            } catch (Throwable) {
                            }
                        }
                    }
                    // Человек после ставки обязан нажать «Готов» (ready не ставится сам).
                    try {
                        $g->ready($acc['player_id'], $acc['secret']);
                        $acted = true;
                    } catch (Throwable) {
                    }
                }
            }

            if ($phase === 'settle') {
                try {
                    $g->ackSettle($acc['player_id'], $acc['secret'], 'like');
                    $acted = true;
                } catch (Throwable) {
                }
            }
        }

        // Хост-полл гоняет bots_auto.
        try {
            $st = $g->stateFor($accounts[0]['player_id'], $accounts[0]['secret']);
        } catch (Throwable $e) {
            echo "  ! host poll: {$e->getMessage()}\n";
            break;
        }
        $status = (string)($st['session']['status'] ?? '');
        $phase = (string)($st['round']['phase'] ?? '-');
        $roundNo = (int)($st['session']['current_round'] ?? 0);
        $sig = "{$status}:T{$roundNo}:{$phase}";
        if ($sig !== $lastSig) {
            echo "  {$sig}\n";
            $lastSig = $sig;
            $stuck = 0;
        } else {
            $stuck++;
        }
        if ($status === 'redeem' || $status === 'finished') {
            echo "  → end status={$status}\n";
            break;
        }
        if ($stuck > 120) {
            echo "  ! stuck at {$sig}, force hostEnd\n";
            try {
                $g->hostEnd($accounts[0]['player_id'], $accounts[0]['secret']);
            } catch (Throwable $e) {
                echo "  ! hostEnd: {$e->getMessage()}\n";
            }
            break;
        }
        if (!$acted && $stuck > 5 && $stuck % 10 === 0) {
            // подтолкнуть ботов тиком
            try {
                $g->tickBots($accounts[0]['player_id'], $accounts[0]['secret']);
            } catch (Throwable) {
            }
        }
    }

    $report = $g->communiqueFor($accounts[0]['player_id'], $accounts[0]['secret']);
    $files = $report['files'] ?? [];
    $meta = $report['communique']['meta'] ?? [];
    $claimUrls = [];
    foreach ($accounts as $acc) {
        $claimUrls[] = [
            'name' => $acc['name'],
            'url' => $baseUrl . '/?claim=' . $acc['player_id'] . '&k=' . rawurlencode($acc['secret']),
        ];
    }
    $entry = [
        'tag' => $tag,
        'code' => $code,
        'table_size' => $size,
        'humans' => $nHumans,
        'session_id' => $meta['session_id'] ?? null,
        'rounds_played' => $meta['rounds_played'] ?? null,
        'log_basename' => $files['basename'] ?? null,
        'rel_json' => $files['rel_json'] ?? null,
        'rel_md' => $files['rel_md'] ?? null,
        'claim_urls' => $claimUrls,
        'host_end_url' => $claimUrls[0]['url'] ?? null,
    ];
    $summary['games'][] = $entry;
    echo "  log={$entry['rel_md']}\n";
    echo "  end={$entry['host_end_url']}\n";
}

$outDir = dirname(__DIR__) . '/data/logs';
$stamp = date('Ymd-His');
$outPath = $outDir . '/batch-playtest-' . $stamp . '.json';
$latest = $outDir . '/batch-playtest-latest.json';
file_put_contents($outPath, json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
file_put_contents($latest, json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

$md = "# Batch playtest {$stamp}\n\n";
foreach ($summary['games'] as $game) {
    $md .= "## {$game['tag']} · код `{$game['code']}` · стол {$game['table_size']}\n";
    $md .= "- Лог: `{$game['rel_md']}`\n";
    $md .= "- Экран окончания (хост): {$game['host_end_url']}\n";
    foreach ($game['claim_urls'] as $u) {
        $md .= "  - {$u['name']}: {$u['url']}\n";
    }
    $md .= "\n";
}
file_put_contents($outDir . '/batch-playtest-' . $stamp . '.md', $md);
file_put_contents($outDir . '/batch-playtest-latest.md', $md);

echo "\nDONE → data/logs/batch-playtest-latest.md\n";
