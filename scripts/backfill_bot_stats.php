<?php

declare(strict_types=1);

/**
 * Создать таблицы ботов (если нет) и залить итоги из всех redeem/finished сессий.
 *
 *   php scripts/backfill_bot_stats.php
 */

require_once dirname(__DIR__) . '/app/Db.php';
require_once dirname(__DIR__) . '/app/Bots.php';
require_once dirname(__DIR__) . '/app/BotStats.php';

$db = Db::pdo();
BotStats::syncCatalog($db);
$r = BotStats::backfillAll($db);
$board = BotStats::leaderboard($db, 15);

echo "sessions: {$r['sessions']}, result rows: {$r['rows']}\n";
echo "catalog: " . $db->query('SELECT COUNT(*) FROM bots')->fetchColumn() . " bots\n";
echo "with games: " . $db->query('SELECT COUNT(*) FROM bots WHERE games_played > 0')->fetchColumn() . "\n\n";
echo "Top by spend (XP):\n";
foreach ($board as $i => $row) {
    $n = $i + 1;
    echo sprintf(
        "  %2d. %s [%s] · games=%d spend=%d loaned=%d debt=%d pts=%d\n",
        $n,
        $row['name'],
        $row['talent'],
        $row['games_played'],
        $row['spend_total'],
        $row['loaned_total'],
        $row['debt_total'],
        $row['points_total']
    );
}
