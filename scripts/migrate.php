<?php

declare(strict_types=1);

/**
 * Миграция / первичная схема на Beget (без root).
 *
 * CLI:  php scripts/migrate.php
 * Web:  https://ufgium.ru/scripts/migrate.php?key=ВАШ_КЛЮЧ
 *       ключ = app.migrate_key из config.local.php
 */

require_once dirname(__DIR__) . '/app/Db.php';
require_once dirname(__DIR__) . '/app/Auth.php';
require_once dirname(__DIR__) . '/app/BotStats.php';

$cfg = require dirname(__DIR__) . '/app/config.php';
$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    $key = (string)($cfg['app']['migrate_key'] ?? '');
    $got = (string)($_GET['key'] ?? '');
    if ($key === '' || $key === 'CHANGE_ME' || !hash_equals($key, $got)) {
        http_response_code(403);
        echo "Forbidden: set app.migrate_key in config.local.php and open ?key=...\n";
        exit(1);
    }
}

function out(string $msg): void
{
    echo $msg . "\n";
}

try {
    $pdo = Db::pdo();
    out('DB ok: ' . ($cfg['db']['name'] ?? '?'));

    $schema = (string)file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
    // Режем по `;` на уровне строк без учёта сложных процедур — наша schema простая.
    $parts = preg_split('/;\s*\n/', $schema) ?: [];
    $n = 0;
    foreach ($parts as $sql) {
        $sql = trim($sql);
        if ($sql === '' || str_starts_with($sql, '--')) {
            continue;
        }
        // убрать ведущие комментарии-блоки
        $sql = preg_replace('/^--.*$/m', '', $sql) ?? $sql;
        $sql = trim($sql);
        if ($sql === '') {
            continue;
        }
        $pdo->exec($sql);
        $n++;
    }
    out("schema statements: {$n}");

    (new Auth($pdo))->ensureSchema();
    out('Auth ensureSchema: ok');

    BotStats::ensureSchema($pdo);
    out('BotStats ensureSchema: ok');

    $users = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $sit = (int)$pdo->query('SELECT COUNT(*) FROM situation_cards')->fetchColumn();
    $cards = (int)$pdo->query('SELECT COUNT(*) FROM association_cards')->fetchColumn();
    out("counts: users={$users} situations={$sit} association_cards={$cards}");

    if ($sit === 0 || $cards < 100) {
        out('HINT: situations/cards empty or thin — run install.php on a machine with DB create rights,');
        out('      or import a dump. Schema/auth tables are ready for login.');
    }

    out('DONE');
} catch (Throwable $e) {
    if (!$isCli) {
        http_response_code(500);
    }
    out('ERROR: ' . $e->getMessage());
    out('Если Access denied for root — создай app/config.local.php с логином БД из панели Beget.');
    exit(1);
}
