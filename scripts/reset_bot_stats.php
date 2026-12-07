<?php

declare(strict_types=1);

/**
 * Обнулить карьеру и результаты ботов, заново синхронизировать каст C50.
 *   php scripts/reset_bot_stats.php
 */

require_once dirname(__DIR__) . '/app/Db.php';
require_once dirname(__DIR__) . '/app/Bots.php';
require_once dirname(__DIR__) . '/app/BotStats.php';

$db = Db::pdo();
BotStats::ensureSchema($db);
$db->exec('SET FOREIGN_KEY_CHECKS=0');
$db->exec('TRUNCATE TABLE bot_game_results');
$db->exec('TRUNCATE TABLE bots');
$db->exec('SET FOREIGN_KEY_CHECKS=1');
BotStats::syncCatalog($db);

echo 'bots: ' . $db->query('SELECT COUNT(*) FROM bots')->fetchColumn() . " (catalog)\n";
echo 'results: ' . $db->query('SELECT COUNT(*) FROM bot_game_results')->fetchColumn() . "\n";
echo "OK reset\n";
