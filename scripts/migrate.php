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
    // Сначала убрать SQL-комментарии, иначе первый CREATE (после шапки -- ...) пропускался.
    $schema = preg_replace('/^\s*--.*$/m', '', $schema) ?? $schema;
    $parts = preg_split('/;\s*\R/', $schema) ?: [];
    $n = 0;
    $failed = [];
    foreach ($parts as $sql) {
        $sql = trim($sql);
        if ($sql === '') {
            continue;
        }
        try {
            $pdo->exec($sql);
            $n++;
        } catch (Throwable $e) {
            $failed[] = substr(preg_replace('/\s+/', ' ', $sql) ?? $sql, 0, 80) . '… → ' . $e->getMessage();
        }
    }
    out("schema statements: {$n}");
    foreach ($failed as $f) {
        out('schema warn: ' . $f);
    }

    (new Auth($pdo))->ensureSchema();
    out('Auth ensureSchema: ok');

    BotStats::ensureSchema($pdo);
    out('BotStats ensureSchema: ok');

    $tables = ['users', 'situation_cards', 'association_cards', 'game_sessions', 'session_players'];
    foreach ($tables as $t) {
        $exists = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn();
        out($exists ? "table ok: {$t}" : "table MISSING: {$t}");
    }

    $users = tableCount($pdo, 'users');
    $sit = tableCount($pdo, 'situation_cards');
    $cards = tableCount($pdo, 'association_cards');
    out("counts: users={$users} situations={$sit} association_cards={$cards}");

    if ($sit === 0 || $cards < 100) {
        out('HINT: situations/cards empty or thin — login/VK already ok; cards seed later via dump/install.');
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

function tableCount(PDO $pdo, string $table): int
{
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    } catch (Throwable) {
        return -1;
    }
}
