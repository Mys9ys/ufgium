<?php
require __DIR__ . '/../app/Game.php';
$g = new Game();
$ref = new ReflectionClass($g);
$db = $ref->getProperty('db');
$db->setAccessible(true);
$pdo = $db->getValue($g);
$sid = (int)($argv[1] ?? 17);
$r = $pdo->query('SELECT id, number, phase, betting_side, laying_side FROM rounds WHERE session_id=' . $sid . ' ORDER BY number DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
echo "round: " . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
$ps = $pdo->query('SELECT id,name,token,is_bot,balance,laid,bet_done,ready FROM session_players WHERE session_id=' . $sid)->fetchAll(PDO::FETCH_ASSOC);
foreach ($ps as $p) {
    echo sprintf(
        "%s tok=%s bot=%s bal=%s laid=%s bet=%s ready=%s\n",
        $p['name'],
        $p['token'],
        $p['is_bot'],
        $p['balance'],
        $p['laid'],
        $p['bet_done'],
        $p['ready']
    );
}
$s = $pdo->query('SELECT id,code,status,bots_auto,current_round FROM game_sessions WHERE id=' . $sid)->fetch(PDO::FETCH_ASSOC);
echo 'session: ' . json_encode($s, JSON_UNESCAPED_UNICODE) . PHP_EOL;
