<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Db.php';

$db = Db::pdo();
$rows = $db->query(
    "SELECT sp.token, sp.name, sp.is_bot, sp.balance, sp.spend, sp.points_top, sp.points_volume,
            (SELECT COALESCE(SUM(v.loaned_amount),0) FROM vouchers v
             WHERE v.player_id = sp.id AND v.status IN ('used','leftover') AND v.loaned_amount > 0) AS debt
     FROM session_players sp
     JOIN game_sessions s ON s.id = sp.session_id
     WHERE s.code = 'GFWHHL' AND sp.token IN (31, 35)
     ORDER BY sp.token"
)->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

$neg = $db->query(
    "SELECT sp.token, sp.name, sp.balance, sp.spend
     FROM session_players sp
     JOIN game_sessions s ON s.id = sp.session_id
     WHERE s.code = 'GFWHHL' AND sp.balance < 0
     ORDER BY sp.token"
)->fetchAll(PDO::FETCH_ASSOC);
echo "negative balances:\n";
echo json_encode($neg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
