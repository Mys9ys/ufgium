<?php

declare(strict_types=1);

/**
 * Проверка: botsRedeemVouchers гасит долг с баланса.
 *   php scripts/smoke_bot_redeem.php
 */

require_once dirname(__DIR__) . '/app/Game.php';

$db = Db::pdo();
$g = new Game();
$host = $g->create('RedeemTest', 'steklyshki', 'ink-yard');
$code = (string)$host['session']['code'];
$sid = (int)$db->query('SELECT id FROM game_sessions WHERE code = ' . $db->quote($code))->fetchColumn();
$pid = (int)$host['me']['id'];
$sec = (string)$host['me']['secret'];

$g->setTableSize($pid, $sec, 6);
$g->fillBots($pid, $sec);

$bots = $db->query(
    'SELECT id, name FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1'
)->fetchAll(PDO::FETCH_ASSOC);
if (!$bots) {
    fwrite(STDERR, "no bots\n");
    exit(1);
}

foreach ($bots as $b) {
    $db->prepare('UPDATE session_players SET balance = 10 WHERE id = ?')->execute([(int)$b['id']]);
    $db->prepare(
        'INSERT INTO vouchers (player_id, status, loan_limit, loaned_amount) VALUES (?, "used", 5, 5)'
    )->execute([(int)$b['id']]);
    $db->prepare(
        'INSERT INTO transactions (session_id, player_id, type, amount, spend) VALUES (?, ?, "loan_bank", 5, 0)'
    )->execute([$sid, (int)$b['id']]);
}

$ref = new ReflectionClass($g);
$m = $ref->getMethod('botsRedeemVouchers');
$m->setAccessible(true);
$m->invoke($g, $sid);

echo "session {$code} sid={$sid}\n";
$ok = true;
$rows = $db->query(
    'SELECT sp.name, sp.balance,
            COALESCE((
              SELECT SUM(v.loaned_amount) FROM vouchers v
              WHERE v.player_id = sp.id AND v.status IN ("used","leftover") AND v.loaned_amount > 0
            ), 0) AS debt,
            COALESCE((
              SELECT SUM(t.amount) FROM transactions t
              WHERE t.player_id = sp.id AND t.type = "redeem_voucher"
            ), 0) AS redeemed,
            (SELECT v.status FROM vouchers v WHERE v.player_id = sp.id ORDER BY v.id DESC LIMIT 1) AS vst
     FROM session_players sp
     WHERE sp.session_id = ' . $sid . ' AND sp.is_bot = 1
     ORDER BY sp.id'
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as $r) {
    echo sprintf(
        "  %s bal=%d debt=%d redeemed=%d status=%s\n",
        $r['name'],
        $r['balance'],
        $r['debt'],
        $r['redeemed'],
        $r['vst']
    );
    if ((int)$r['redeemed'] !== 5 || (int)$r['debt'] !== 0 || (int)$r['balance'] !== 5 || $r['vst'] !== 'redeemed') {
        $ok = false;
    }
}

if (!$ok) {
    fwrite(STDERR, "FAIL\n");
    exit(1);
}
echo "OK — bots redeemed vouchers\n";
