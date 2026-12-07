<?php

declare(strict_types=1);

/**
 * Рейтинг ботов по логам каток G6/G12/G18/G24.
 * Ключ: имя бота (каст) + archetype; XP = сумма трат по каткам.
 */

$files = [
    'data/logs/session-21-KRHSLP-20261027-105145.json',
    'data/logs/session-22-4Q7YNV-20261027-105300.json',
    'data/logs/session-23-4SZFFK-20261027-105626.json',
    'data/logs/session-24-WKXN4P-20261027-110200.json',
];

$typeNames = [
    'bot_shy' => 'Скромный одиночка',
    'bot_solo_active' => 'Активный одиночка',
    'bot_leader' => 'Активный лидер',
    'bot_team_mid' => 'Командный средний',
    'bot_team_active' => 'Активный командный',
    'bot_spectator' => 'Пассивный зритель',
    'bot_schemer' => 'Махинатор',
];

$byName = [];
$byType = [];
$sessions = [];

foreach ($files as $rel) {
    $path = dirname(__DIR__) . '/' . $rel;
    if (!is_file($path)) {
        fwrite(STDERR, "missing $rel\n");
        continue;
    }
    $j = json_decode(file_get_contents($path), true);
    $code = (string)($j['meta']['code'] ?? '?');
    $size = count($j['players'] ?? []);
    $sessions[] = [
        'code' => $code,
        'size' => $size,
        'file' => $rel,
        'bots' => 0,
        'humans' => 0,
        'bot_spend' => 0,
        'human_spend' => 0,
    ];
    $si = count($sessions) - 1;

    foreach ($j['players'] ?? [] as $p) {
        $spend = (int)($p['spend'] ?? 0);
        $points = (int)($p['points'] ?? ((int)($p['points_top'] ?? 0) + (int)($p['points_volume'] ?? 0)));
        $debt = (int)($p['debt'] ?? 0);
        $isBot = !empty($p['is_bot']);
        if ($isBot) {
            $sessions[$si]['bots']++;
            $sessions[$si]['bot_spend'] += $spend;
        } else {
            $sessions[$si]['humans']++;
            $sessions[$si]['human_spend'] += $spend;
            continue;
        }
        $name = (string)($p['name'] ?? 'Бот');
        $type = (string)($p['bot_type'] ?? 'unknown');
        $arch = $typeNames[$type] ?? $type;

        if (!isset($byName[$name])) {
            $byName[$name] = [
                'name' => $name,
                'bot_type' => $type,
                'archetype' => $arch,
                'games' => 0,
                'spend_total' => 0,
                'points_total' => 0,
                'debt_total' => 0,
                'spend_max' => 0,
                'appearances' => [],
            ];
        }
        $byName[$name]['games']++;
        $byName[$name]['spend_total'] += $spend;
        $byName[$name]['points_total'] += $points;
        $byName[$name]['debt_total'] += $debt;
        $byName[$name]['spend_max'] = max($byName[$name]['spend_max'], $spend);
        $byName[$name]['bot_type'] = $type;
        $byName[$name]['archetype'] = $arch;
        $byName[$name]['appearances'][] = [
            'code' => $code,
            'table' => $size,
            'token' => (int)($p['token'] ?? 0),
            'spend' => $spend,
            'points' => $points,
            'debt' => $debt,
            'team' => $p['team_name'] ?? null,
        ];

        if (!isset($byType[$type])) {
            $byType[$type] = [
                'bot_type' => $type,
                'archetype' => $arch,
                'n' => 0,
                'spend_total' => 0,
                'points_total' => 0,
                'debt_total' => 0,
            ];
        }
        $byType[$type]['n']++;
        $byType[$type]['spend_total'] += $spend;
        $byType[$type]['points_total'] += $points;
        $byType[$type]['debt_total'] += $debt;
    }
}

foreach ($byName as &$row) {
    $row['spend_avg'] = $row['games'] > 0 ? round($row['spend_total'] / $row['games'], 1) : 0;
    $row['points_avg'] = $row['games'] > 0 ? round($row['points_total'] / $row['games'], 1) : 0;
}
unset($row);

foreach ($byType as &$row) {
    $row['spend_avg'] = $row['n'] > 0 ? round($row['spend_total'] / $row['n'], 1) : 0;
    $row['points_avg'] = $row['n'] > 0 ? round($row['points_total'] / $row['n'], 1) : 0;
}
unset($row);

$leaderboard = array_values($byName);
usort($leaderboard, static fn($a, $b) => $b['spend_total'] <=> $a['spend_total'] ?: $b['points_total'] <=> $a['points_total']);

$archetypes = array_values($byType);
usort($archetypes, static fn($a, $b) => $b['spend_avg'] <=> $a['spend_avg']);

$report = [
    'meta' => [
        'generated_at' => date('c'),
        'source' => 'batch G6/G12/G18/G24 · 2026-10-27',
        'metric' => 'spend (траты) = XP рейтинга ботов',
        'sessions' => $sessions,
        'bots_unique_names' => count($leaderboard),
        'bot_seatings' => array_sum(array_column($sessions, 'bots')),
    ],
    'leaderboard' => $leaderboard,
    'archetypes' => $archetypes,
];

$outDir = dirname(__DIR__) . '/data/logs';
file_put_contents(
    $outDir . '/bot-ratings-batch-latest.json',
    json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
);

$md = "# Рейтинг ботов · batch G6/G12/G18/G24\n\n";
$md .= "Метрика: **траты (spend)** = XP. Источник: 4 катки от 27.10.2026.\n\n";
$md .= "## Катки\n\n";
$md .= "| Код | Стол | Боты | Траты ботов | Люди | Траты людей |\n|-----|------|------|-------------|------|-------------|\n";
foreach ($sessions as $s) {
    $md .= "| `{$s['code']}` | {$s['size']} | {$s['bots']} | {$s['bot_spend']} | {$s['humans']} | {$s['human_spend']} |\n";
}
$md .= "\n## Топ ботов (по сумме трат)\n\n";
$md .= "| # | Имя | Архетип | Каток | Σ трат | ср. | Σ баллы | max за катку |\n|---|-----|---------|-------|--------|-----|---------|-------------|\n";
foreach ($leaderboard as $i => $b) {
    $n = $i + 1;
    $md .= "| {$n} | {$b['name']} | {$b['archetype']} | {$b['games']} | **{$b['spend_total']}** | {$b['spend_avg']} | {$b['points_total']} | {$b['spend_max']} |\n";
}
$md .= "\n## Архетипы (средние траты за посадку)\n\n";
$md .= "| Архетип | Посадок | Σ трат | ср. траты | ср. баллы |\n|---------|---------|--------|-----------|----------|\n";
foreach ($archetypes as $a) {
    $md .= "| {$a['archetype']} | {$a['n']} | {$a['spend_total']} | **{$a['spend_avg']}** | {$a['points_avg']} |\n";
}
file_put_contents($outDir . '/bot-ratings-batch-latest.md', $md);

echo $md;
echo "\nJSON → data/logs/bot-ratings-batch-latest.json\n";
