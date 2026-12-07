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
require_once dirname(__DIR__) . '/app/Bots.php';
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

    seedSituations($pdo);
    seedPackCards($pdo);
    BotStats::syncCatalog($pdo);
    out('bots catalog: ' . tableCount($pdo, 'bots'));

    $users = tableCount($pdo, 'users');
    $sit = tableCount($pdo, 'situation_cards');
    $cards = tableCount($pdo, 'association_cards');
    out("counts: users={$users} situations={$sit} association_cards={$cards}");

    if ($cards < 100) {
        out('WARN: association_cards still thin — check data/packs.json on server');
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

function seedSituations(PDO $pdo): void
{
    $sit = tableCount($pdo, 'situation_cards');
    if ($sit > 0) {
        out("situations already: {$sit}");
        return;
    }
    $situations = [
        'Когда ударился мизинцем о ножку кровати',
        'Когда на большой тусе выходишь на балкон и начинаешь разговаривать с малознакомым чуваком',
        'Когда пятница 13-е, а ты уже в ресторане',
        'Когда ЦБ поднимает ключевую ставку, а ты поднимаешь бокал',
        'Когда коллега говорит «это на 5 минут»',
        'Когда пароль от Wi-Fi — дата рождения директора',
        'Когда в чат кидают «надо созвониться» без темы',
        'Когда кот сел в кейс с реквизитом и не отдаёт',
        'Когда вексель обещал вернуть «после зарплаты»',
        'Когда все делают вид, что поняли ситуацию',
        'Когда твоя карта на стенде, а друзья делают вид, что не знают',
        'Когда золотых больше, чем здравого смысла',
        'Когда синие смотрят на стеклышек с жалостью и завистью одновременно',
        'Когда хост сказал «последний тур» уже третий раз',
        'Когда номер 14 кажется элитой, а 13 так и не выдали',
        'Когда ассоциация очевидна только тебе',
        'Когда в гроссбух не записали, и сделка внезапно не существует',
        'Когда команда из трёх собирается за 4 секунды до конца таймера',
        'Когда банк выдаёт монеты с лицом человека, который знает про 100 рублей',
        'Когда департамент странных синих дел открывает сверхурочную смену',
        'Когда в чат кинули голосовуху на 4 минуты, а ты в метро без наушников',
        'Когда все кладут карту «метро», потому что так написано на стикере',
        'Когда белые идут по часовой, а красные уже забыли протокол',
        'Когда рейтинг трат важнее победы в ассоциации',
        'Когда староверы ещё читают ситуацию, а махинаторы уже заняли у банка',
        'Когда QR на салфетке размазался соусом',
        'Когда удалённый игрок комментирует стол громче тех, кто за ним сидит',
        'Когда гомункул на бирке смотрит прямо в душу',
        'Когда «урок финансовой грамотности» закончился минусом в профиле',
        'Когда закрытие катки совпало с заседанием ЦБ',
    ];
    $ins = $pdo->prepare('INSERT INTO situation_cards (body) VALUES (?)');
    foreach ($situations as $t) {
        $ins->execute([$t]);
    }
    out('seeded situations: ' . count($situations));
}

function seedPackCards(PDO $pdo): void
{
    $packCount = (int)$pdo->query('SELECT COUNT(*) FROM association_cards WHERE pack_id IS NOT NULL')->fetchColumn();
    if ($packCount >= 288) {
        out("pack cards already: {$packCount}");
        return;
    }
    $packsPath = dirname(__DIR__) . '/data/packs.json';
    if (!is_file($packsPath)) {
        out('WARN: data/packs.json missing');
        return;
    }
    $packsJson = json_decode((string)file_get_contents($packsPath), true);
    if (empty($packsJson['packs']) || !is_array($packsJson['packs'])) {
        out('WARN: packs.json empty');
        return;
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec('DELETE FROM bets');
    $pdo->exec('DELETE FROM board_slots');
    $pdo->exec('DELETE FROM player_cards');
    $pdo->exec('DELETE FROM association_cards');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

    $ins = $pdo->prepare(
        'INSERT INTO association_cards (title, body, pack_id, art_id, image_path) VALUES (?,?,?,?,?)'
    );
    $n = 0;
    foreach ($packsJson['packs'] as $pack) {
        $pid = (string)$pack['id'];
        foreach ($pack['cards'] as $c) {
            $art = (string)$c['id'];
            $img = "/assets/packs/{$pid}/{$art}.jpg";
            $body = (string)($c['scene'] ?? $c['title']);
            $ins->execute([(string)$c['title'], $body, $pid, $art, $img]);
            $n++;
        }
    }
    out("seeded pack cards: {$n}");
}
