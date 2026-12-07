<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Db.php';

$db = Db::pdo();
$players = $db->query(
    "SELECT sp.id, sp.token, sp.name, sp.balance, sp.spend
     FROM session_players sp
     JOIN game_sessions s ON s.id = sp.session_id
     WHERE s.code = 'GFWHHL' AND sp.token IN (31, 35)"
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($players as $p) {
    echo "=== #{$p['token']} {$p['name']} id={$p['id']} bal={$p['balance']} spend={$p['spend']} ===\n";
    $tx = $db->prepare(
        'SELECT id, round_id, type, amount, spend, meta, created_at
         FROM transactions WHERE player_id = ? ORDER BY id'
    );
    $tx->execute([(int)$p['id']]);
    foreach ($tx->fetchAll(PDO::FETCH_ASSOC) as $t) {
        echo sprintf(
            "  %s r%s %-22s amt=%s spend=%s %s\n",
            $t['created_at'],
            $t['round_id'] ?? '-',
            $t['type'],
            $t['amount'],
            $t['spend'],
            $t['meta'] ?? ''
        );
    }
}
