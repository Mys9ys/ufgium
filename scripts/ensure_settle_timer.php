<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Game.php';

$g = new Game();
$ref = new ReflectionClass(Game::class);
$m = $ref->getMethod('ensureRoundSettleSchema');
$m->setAccessible(true);
$m->invoke($g);

$db = Db::pdo();
$col = $db->query("SHOW COLUMNS FROM rounds LIKE 'settle_ends_at'")->fetch();
echo $col ? "col=ok\n" : "col=missing\n";

$row = $db->query(
    "SELECT r.id, r.number, r.phase, r.settle_ends_at, s.code, s.status
     FROM rounds r
     JOIN game_sessions s ON s.id = r.session_id
     WHERE s.code = 'GFWHHL'
     ORDER BY r.number DESC
     LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);
echo json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";

// Мягкий бэкофилл текущего итога, если ещё без дедлайна.
if ($row && ($row['phase'] ?? '') === 'settle' && empty($row['settle_ends_at'])) {
    $until = time() + 180;
    $db->prepare('UPDATE rounds SET settle_ends_at = FROM_UNIXTIME(?) WHERE id = ? AND settle_ends_at IS NULL')
        ->execute([$until, (int)$row['id']]);
    echo "backfilled settle_ends_at +180s for current settle (no restart)\n";
}
