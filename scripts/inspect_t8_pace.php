<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Db.php';

$pdo = Db::pdo();
$sid = (int)$pdo->query("SELECT id FROM game_sessions WHERE code='GFWHHL'")->fetchColumn();
$rid = (int)$pdo->query(
    'SELECT id FROM rounds WHERE session_id=' . $sid . ' AND number=8'
)->fetchColumn();

$tx = $pdo->query(
    "SELECT t.id, t.type, t.amount, t.created_at, p.token, p.name, p.is_bot
     FROM transactions t
     JOIN session_players p ON p.id = t.player_id
     WHERE t.round_id = {$rid}
     ORDER BY t.id"
)->fetchAll(PDO::FETCH_ASSOC);

$byType = [];
foreach ($tx as $row) {
    $k = $row['type'];
    $byType[$k] = ($byType[$k] ?? 0) + 1;
}

$bets = $pdo->query(
    'SELECT b.player_id, b.amount, b.slot_num, p.token, p.name, p.is_bot, p.bet_done
     FROM bets b
     JOIN session_players p ON p.id = b.player_id
     WHERE b.round_id=' . $rid . '
     ORDER BY b.id'
)->fetchAll(PDO::FETCH_ASSOC);

$betDone = $pdo->query(
    'SELECT is_bot, SUM(bet_done) done, COUNT(*) total
     FROM session_players WHERE session_id=' . $sid . ' GROUP BY is_bot'
)->fetchAll(PDO::FETCH_ASSOC);

// First/last bot-ish actions by time
$first = $tx[0]['created_at'] ?? null;
$last = $tx ? $tx[count($tx) - 1]['created_at'] : null;
$botBetTx = array_values(array_filter($tx, static fn($t) => $t['type'] === 'bet' && (int)$t['is_bot'] === 1));
$marketTx = array_values(array_filter(
    $tx,
    static fn($t) => in_array($t['type'], [
        'list_card_auction', 'buy_card_auction', 'list_voucher_auction',
        'buy_voucher_auction', 'buy_card_p2p', 'sell_card_p2p',
    ], true)
));

echo json_encode([
    'round_id' => $rid,
    'tx_count' => count($tx),
    'by_type' => $byType,
    'bet_done_groups' => $betDone,
    'bets_n' => count($bets),
    'bets' => $bets,
    'bot_bet_tx_n' => count($botBetTx),
    'market_tx_n' => count($marketTx),
    'first_tx' => $first,
    'last_tx' => $last,
    'sample_tx' => array_slice($tx, 0, 40),
    'market_sample' => array_slice($marketTx, 0, 30),
    'bot_bets_sample' => $botBetTx,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
