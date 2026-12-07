<?php

declare(strict_types=1);

/**
 * Итоговое коммюнике катки: банк, долги, команды, траты, хиты.
 */
final class Communique
{
    /**
     * @param array<string,mixed> $session row game_sessions
     * @param array<string,mixed> $cfg app config
     * @return array<string,mixed>
     */
    public static function build(PDO $db, array $session, array $cfg): array
    {
        $sid = (int)$session['id'];
        $rub = (int)($cfg['debt_rub_per_coin'] ?? 100);

        $txSum = static function (string $type) use ($db, $sid): array {
            $q = $db->prepare(
                'SELECT COALESCE(SUM(amount),0) AS amt, COUNT(*) AS n
                 FROM transactions WHERE session_id = ? AND type = ?'
            );
            $q->execute([$sid, $type]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: ['amt' => 0, 'n' => 0];
            return ['amount' => (int)$row['amt'], 'count' => (int)$row['n']];
        };

        $loaned = $txSum('loan_bank');
        $loanRollback = $txSum('loan_rollback');
        $loanNet = max(0, $loaned['amount'] - $loanRollback['amount']);

        $outstanding = (int)$db->query(
            'SELECT COALESCE(SUM(v.loaned_amount),0) FROM vouchers v
             JOIN session_players sp ON sp.id = v.player_id
             WHERE sp.session_id = ' . $sid . ' AND v.status = "used" AND v.loaned_amount > 0'
        )->fetchColumn();

        $depositIn = $txSum('deposit_bank');
        $depositOut = $txSum('deposit_payout');
        $depositUnits = (int)round($depositIn['amount'] / max(1, (int)($cfg['deposit_in'] ?? 5)));

        $bet = $txSum('bet');
        $betCancel = $txSum('bet_cancel');
        $betsNet = max(0, $bet['amount'] - $betCancel['amount']);

        $buyVouchBank = $txSum('buy_voucher_bank');
        $buyVouchP2p = $txSum('buy_voucher_p2p');
        $sellVouchBank = $txSum('sell_voucher_bank');
        $buyCardBank = $txSum('buy_card_bank');
        $buyCardP2p = $txSum('buy_card_p2p');
        $teamFee = $txSum('team_fee');
        $payout = $txSum('payout');

        $players = $db->query(
            'SELECT sp.id, sp.name, sp.token, sp.drink_tag, sp.is_bot, sp.bot_type, sp.balance, sp.spend,
                    sp.points_top, sp.points_volume, sp.team_id, t.name AS team_name, t.status AS team_status
             FROM session_players sp
             LEFT JOIN teams t ON t.id = sp.team_id
             WHERE sp.session_id = ' . $sid . '
             ORDER BY sp.spend DESC, sp.points_top DESC, sp.token'
        )->fetchAll(PDO::FETCH_ASSOC);

        $debtByPid = [];
        $dq = $db->query(
            'SELECT v.player_id, COALESCE(SUM(v.loaned_amount),0) AS debt
             FROM vouchers v
             JOIN session_players sp ON sp.id = v.player_id
             WHERE sp.session_id = ' . $sid . ' AND v.status = "used" AND v.loaned_amount > 0
             GROUP BY v.player_id'
        );
        foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $debtByPid[(int)$row['player_id']] = (int)$row['debt'];
        }

        $playerRows = [];
        foreach ($players as $i => $p) {
            $pid = (int)$p['id'];
            $token = (int)$p['token'];
            $side = $token % 2 === 0 ? 'white' : 'red';
            $debt = $debtByPid[$pid] ?? 0;
            $playerRows[] = [
                'rank' => $i + 1,
                'id' => $pid,
                'name' => (string)$p['name'],
                'token' => $token,
                'side' => $side,
                'drink' => (string)$p['drink_tag'],
                'is_bot' => (bool)$p['is_bot'],
                'bot_type' => $p['bot_type'] ?? null,
                'balance' => (int)$p['balance'],
                'spend' => (int)$p['spend'],
                'debt' => $debt,
                'debt_rub' => $debt * $rub,
                'points_top' => (int)$p['points_top'],
                'points_volume' => (int)$p['points_volume'],
                'points' => (int)$p['points_top'] + (int)$p['points_volume'],
                'team_id' => $p['team_id'] ? (int)$p['team_id'] : null,
                'team_name' => $p['team_name'] ?? null,
            ];
        }

        $aggGroup = static function (array $rows, callable $keyFn): array {
            $g = [];
            foreach ($rows as $p) {
                $k = $keyFn($p);
                if (!isset($g[$k])) {
                    $g[$k] = [
                        'key' => $k,
                        'players' => 0,
                        'spend' => 0,
                        'balance' => 0,
                        'debt' => 0,
                        'points_top' => 0,
                        'points_volume' => 0,
                        'points' => 0,
                    ];
                }
                $g[$k]['players']++;
                $g[$k]['spend'] += (int)$p['spend'];
                $g[$k]['balance'] += (int)$p['balance'];
                $g[$k]['debt'] += (int)$p['debt'];
                $g[$k]['points_top'] += (int)$p['points_top'];
                $g[$k]['points_volume'] += (int)$p['points_volume'];
                $g[$k]['points'] += (int)$p['points'];
            }
            $out = array_values($g);
            usort($out, static fn($a, $b) => $b['spend'] <=> $a['spend'] ?: $b['points'] <=> $a['points']);
            return $out;
        };

        $sides = $aggGroup($playerRows, static fn($p) => $p['side']);
        foreach ($sides as &$sg) {
            $sg['label'] = $sg['key'] === 'white' ? 'Белые' : 'Красные';
            $sg['debt_rub'] = $sg['debt'] * $rub;
        }
        unset($sg);

        $clans = $aggGroup($playerRows, static fn($p) => $p['drink']);
        foreach ($clans as &$cg) {
            $cg['label'] = $cg['key'] === 'blue' ? 'Синие' : 'Стеклышки';
            $cg['debt_rub'] = $cg['debt'] * $rub;
        }
        unset($cg);

        $teamsDb = $db->query(
            'SELECT * FROM teams WHERE session_id = ' . $sid . ' ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $teamsOut = [];
        foreach ($teamsDb as $tm) {
            $members = array_values(array_filter($playerRows, static fn($p) => $p['team_id'] === (int)$tm['id']));
            $spend = 0;
            $bal = 0;
            $debt = 0;
            $pts = 0;
            $names = [];
            foreach ($members as $m) {
                $spend += $m['spend'];
                $bal += $m['balance'];
                $debt += $m['debt'];
                $pts += $m['points'];
                $names[] = [
                    'name' => $m['name'],
                    'token' => $m['token'],
                    'side' => $m['side'],
                    'drink' => $m['drink'],
                ];
            }
            $teamsOut[] = [
                'id' => (int)$tm['id'],
                'name' => (string)$tm['name'],
                'status' => (string)$tm['status'],
                'captain_id' => (int)$tm['captain_id'],
                'members' => $names,
                'players' => count($members),
                'spend' => $spend,
                'balance' => $bal,
                'debt' => $debt,
                'debt_rub' => $debt * $rub,
                'points' => $pts,
            ];
        }
        usort($teamsOut, static fn($a, $b) => $b['spend'] <=> $a['spend'] ?: $b['points'] <=> $a['points']);

        $topPlayer = $playerRows[0] ?? null;
        $topTeam = $teamsOut[0] ?? null;
        $topSide = $sides[0] ?? null;
        $topClan = $clans[0] ?? null;

        $rounds = (int)$db->query(
            'SELECT COUNT(*) FROM rounds WHERE session_id = ' . $sid
        )->fetchColumn();

        $rules = $db->query(
            'SELECT rule_code, round_number FROM session_rules WHERE session_id = ' . $sid . ' ORDER BY round_number, rule_code'
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'meta' => [
                'session_id' => $sid,
                'code' => (string)$session['code'],
                'status' => (string)$session['status'],
                'pack_id' => (string)($session['pack_id'] ?? ''),
                'rounds_played' => $rounds,
                'max_rounds' => (int)$session['max_rounds'],
                'loan_limit' => (int)$session['loan_limit'],
                'debt_rub_per_coin' => $rub,
                'generated_at' => date('c'),
            ],
            'bank' => [
                'loaned_gross' => $loaned['amount'],
                'loaned_ops' => $loaned['count'],
                'loan_rollback' => $loanRollback['amount'],
                'loaned_net' => $loanNet,
                'outstanding_debt' => $outstanding,
                'outstanding_rub' => $outstanding * $rub,
                'note_rub' => 'Каждая монета долга по векселю ≈ ' . $rub . ' ₽ реальных (если не вернуть).',
                'vouchers_bought_bank' => $buyVouchBank,
                'vouchers_sold_bank' => $sellVouchBank,
                'vouchers_bought_p2p' => $buyVouchP2p,
                'deposits' => [
                    'ops' => $depositIn['count'],
                    'gold_in' => $depositIn['amount'],
                    'units' => $depositUnits,
                    'payout_ops' => $depositOut['count'],
                    'gold_out' => $depositOut['amount'],
                ],
            ],
            'spending' => [
                'bets_gross' => $bet['amount'],
                'bets_cancelled' => $betCancel['amount'],
                'bets_net' => $betsNet,
                'bets_ops' => $bet['count'],
                'vouchers_bank' => $buyVouchBank['amount'],
                'vouchers_p2p' => $buyVouchP2p['amount'],
                'cards_bank' => $buyCardBank['amount'],
                'cards_p2p' => $buyCardP2p['amount'],
                'team_fees' => $teamFee['amount'],
                'payouts_to_owners' => $payout['amount'],
            ],
            'highlights' => [
                'most_active_player' => $topPlayer ? [
                    'name' => $topPlayer['name'],
                    'token' => $topPlayer['token'],
                    'spend' => $topPlayer['spend'],
                    'points' => $topPlayer['points'],
                ] : null,
                'most_active_team' => $topTeam ? [
                    'name' => $topTeam['name'],
                    'spend' => $topTeam['spend'],
                    'players' => $topTeam['players'],
                ] : null,
                'most_active_side' => $topSide ? [
                    'key' => $topSide['key'],
                    'label' => $topSide['label'],
                    'spend' => $topSide['spend'],
                ] : null,
                'most_active_clan' => $topClan ? [
                    'key' => $topClan['key'],
                    'label' => $topClan['label'],
                    'spend' => $topClan['spend'],
                ] : null,
            ],
            'sides' => $sides,
            'clans' => $clans,
            'teams' => $teamsOut,
            'players' => $playerRows,
            'rules' => $rules,
            'transactions_by_type' => self::txByType($db, $sid),
        ];
    }

    /** @return list<array{type:string,count:int,amount:int}> */
    private static function txByType(PDO $db, int $sid): array
    {
        $q = $db->query(
            'SELECT type, COUNT(*) AS n, COALESCE(SUM(amount),0) AS amt
             FROM transactions WHERE session_id = ' . $sid . '
             GROUP BY type ORDER BY type'
        );
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'type' => (string)$row['type'],
                'count' => (int)$row['n'],
                'amount' => (int)$row['amt'],
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $r */
    public static function toMarkdown(array $r): string
    {
        $m = $r['meta'];
        $b = $r['bank'];
        $s = $r['spending'];
        $h = $r['highlights'];
        $lines = [];
        $lines[] = '# Коммюнике UFGium · ' . $m['code'];
        $lines[] = '';
        $lines[] = 'Сгенерировано: ' . $m['generated_at'];
        $lines[] = 'Катка: ' . $m['rounds_played'] . ' / ' . $m['max_rounds'] . ' туров · колода `' . $m['pack_id'] . '` · статус `' . $m['status'] . '`';
        $lines[] = 'Лимит векселя в конце: ' . $m['loan_limit'];
        $lines[] = '';
        $lines[] = '## Хиты';
        if ($h['most_active_player']) {
            $p = $h['most_active_player'];
            $lines[] = '- Самый активный игрок (траты): **№' . $p['token'] . ' ' . $p['name'] . '** — ' . $p['spend'] . ' зол., баллы ' . $p['points'];
        }
        if ($h['most_active_team']) {
            $t = $h['most_active_team'];
            $lines[] = '- Самая активная команда (тройка): **' . $t['name'] . '** — ' . $t['spend'] . ' зол. (' . $t['players'] . ' чел.)';
        }
        if ($h['most_active_side']) {
            $x = $h['most_active_side'];
            $lines[] = '- Самая активная сторона: **' . $x['label'] . '** — ' . $x['spend'] . ' зол.';
        }
        if ($h['most_active_clan']) {
            $x = $h['most_active_clan'];
            $lines[] = '- Самый активный департамент: **' . $x['label'] . '** — ' . $x['spend'] . ' зол.';
        }
        $lines[] = '';
        $lines[] = '## Банк';
        $lines[] = '- Занято по векселям (net): **' . $b['loaned_net'] . '** зол. (' . $b['loaned_ops'] . ' операций; откат ' . $b['loan_rollback'] . ')';
        $lines[] = '- Долг непогашенный сейчас: **' . $b['outstanding_debt'] . '** зол. ≈ **' . number_format($b['outstanding_rub'], 0, ',', ' ') . ' ₽**';
        $lines[] = '- ' . $b['note_rub'];
        $lines[] = '- Векселей куплено у банка: ' . $b['vouchers_bought_bank']['count'] . ' шт. / ' . $b['vouchers_bought_bank']['amount'] . ' зол.';
        $lines[] = '- Векселей продано банку: ' . $b['vouchers_sold_bank']['count'] . ' / ' . $b['vouchers_sold_bank']['amount'] . ' зол.';
        $lines[] = '- Векселей куплено с рук (P2P): ' . $b['vouchers_bought_p2p']['count'] . ' / ' . $b['vouchers_bought_p2p']['amount'] . ' зол.';
        $d = $b['deposits'];
        $lines[] = '- Вклады 5→6: положено **' . $d['units'] . '** ед. (' . $d['gold_in'] . ' зол.), выплат на конец: ' . $d['gold_out'] . ' зол. (' . $d['payout_ops'] . ' оп.)';
        $lines[] = '';
        $lines[] = '## Траты по каналам';
        $lines[] = '- Ставки (net): **' . $s['bets_net'] . '** зол. (gross ' . $s['bets_gross'] . ', отмены ' . $s['bets_cancelled'] . ', оп. ' . $s['bets_ops'] . ')';
        $lines[] = '- Покупка векселей у банка: ' . $s['vouchers_bank'] . ' зол.';
        $lines[] = '- Покупка векселей P2P: ' . $s['vouchers_p2p'] . ' зол.';
        $lines[] = '- Карты у банка: ' . $s['cards_bank'] . ' · с рук: ' . $s['cards_p2p'];
        $lines[] = '- Взносы в команды: ' . $s['team_fees'];
        $lines[] = '- Выплаты владельцам куч: ' . $s['payouts_to_owners'];
        $lines[] = '';
        $lines[] = '## Стороны · Белые / Красные';
        $lines[] = '| Сторона | Игр. | Траты | Монеты | Долг | Долг ₽ | Баллы |';
        $lines[] = '|---------|------|-------|--------|------|--------|-------|';
        foreach ($r['sides'] as $row) {
            $lines[] = '| ' . $row['label'] . ' | ' . $row['players'] . ' | ' . $row['spend'] . ' | ' . $row['balance'] . ' | ' . $row['debt'] . ' | ' . number_format($row['debt_rub'], 0, ',', ' ') . ' | ' . $row['points'] . ' |';
        }
        $lines[] = '';
        $lines[] = '## Департамент · Синие / Стеклышки';
        $lines[] = '| Клан | Игр. | Траты | Монеты | Долг | Долг ₽ | Баллы |';
        $lines[] = '|------|------|-------|--------|------|--------|-------|';
        foreach ($r['clans'] as $row) {
            $lines[] = '| ' . $row['label'] . ' | ' . $row['players'] . ' | ' . $row['spend'] . ' | ' . $row['balance'] . ' | ' . $row['debt'] . ' | ' . number_format($row['debt_rub'], 0, ',', ' ') . ' | ' . $row['points'] . ' |';
        }
        $lines[] = '';
        $lines[] = '## Команды (тройки)';
        $lines[] = '| Команда | Статус | Состав | Траты | Монеты | Долг | Долг ₽ | Баллы |';
        $lines[] = '|---------|--------|--------|-------|--------|------|--------|-------|';
        foreach ($r['teams'] as $t) {
            $comp = implode(', ', array_map(static fn($m) => '№' . $m['token'] . ' ' . $m['name'], $t['members']));
            $lines[] = '| ' . $t['name'] . ' | ' . $t['status'] . ' | ' . $comp . ' | ' . $t['spend'] . ' | ' . $t['balance'] . ' | ' . $t['debt'] . ' | ' . number_format($t['debt_rub'], 0, ',', ' ') . ' | ' . $t['points'] . ' |';
        }
        $lines[] = '';
        $lines[] = '## Личный рейтинг (по тратам)';
        $lines[] = '| # | № | Имя | Сторона | Клан | Траты | Монеты | Долг | Долг ₽ | Баллы | Команда |';
        $lines[] = '|---|----|-----|---------|------|-------|--------|------|--------|-------|---------|';
        foreach ($r['players'] as $p) {
            $clan = $p['drink'] === 'blue' ? 'Синие' : 'Стеклышки';
            $side = $p['side'] === 'white' ? 'Бел' : 'Крас';
            $lines[] = '| ' . $p['rank'] . ' | ' . $p['token'] . ' | ' . $p['name'] . ($p['is_bot'] ? ' (бот)' : '') . ' | ' . $side . ' | ' . $clan . ' | ' . $p['spend'] . ' | ' . $p['balance'] . ' | ' . $p['debt'] . ' | ' . number_format($p['debt_rub'], 0, ',', ' ') . ' | ' . $p['points'] . ' | ' . ($p['team_name'] ?? '—') . ' |';
        }
        $lines[] = '';
        $lines[] = '## Правила по турам';
        foreach ($r['rules'] as $rule) {
            $lines[] = '- T' . $rule['round_number'] . ': `' . $rule['rule_code'] . '`';
        }
        $lines[] = '';
        $lines[] = '## Гроссбух · суммы по типам';
        foreach ($r['transactions_by_type'] as $t) {
            $lines[] = '- `' . $t['type'] . '`: n=' . $t['count'] . ', Σ=' . $t['amount'];
        }
        $lines[] = '';
        $lines[] = '---';
        $lines[] = 'UFGium playtest log · сохранено для разбора.';
        return implode("\n", $lines) . "\n";
    }

    /** Excel SpreadsheetML (.xls) — открывается в Excel без библиотек. */
    public static function toExcelXml(array $r): string
    {
        $esc = static fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $sheet = static function (string $name, array $headers, array $rows) use ($esc): string {
            $xml = '<Worksheet ss:Name="' . $esc($name) . '"><Table>';
            $xml .= '<Row>';
            foreach ($headers as $h) {
                $xml .= '<Cell><Data ss:Type="String">' . $esc($h) . '</Data></Cell>';
            }
            $xml .= '</Row>';
            foreach ($rows as $row) {
                $xml .= '<Row>';
                foreach ($row as $cell) {
                    if (is_int($cell) || is_float($cell)) {
                        $xml .= '<Cell><Data ss:Type="Number">' . $cell . '</Data></Cell>';
                    } else {
                        $xml .= '<Cell><Data ss:Type="String">' . $esc($cell) . '</Data></Cell>';
                    }
                }
                $xml .= '</Row>';
            }
            $xml .= '</Table></Worksheet>';
            return $xml;
        };

        $m = $r['meta'];
        $b = $r['bank'];
        $s = $r['spending'];
        $h = $r['highlights'];
        $summary = [
            ['Код', $m['code']],
            ['Туров', $m['rounds_played'] . ' / ' . $m['max_rounds']],
            ['Колода', $m['pack_id']],
            ['Статус', $m['status']],
            ['Занято net (зол.)', $b['loaned_net']],
            ['Долг сейчас (зол.)', $b['outstanding_debt']],
            ['Долг сейчас (₽)', $b['outstanding_rub']],
            ['Ставки net', $s['bets_net']],
            ['Векселя банк', $s['vouchers_bank']],
            ['Векселя P2P', $s['vouchers_p2p']],
            ['Карты банк', $s['cards_bank']],
            ['Карты P2P', $s['cards_p2p']],
            ['Вклады ед.', $b['deposits']['units'] ?? 0],
            ['Вклады зол. внутрь', $b['deposits']['gold_in'] ?? 0],
            ['Вклады выплаты', $b['deposits']['gold_out'] ?? 0],
            ['Топ игрок', ($h['most_active_player']['name'] ?? '') . ' · ' . ($h['most_active_player']['spend'] ?? 0)],
            ['Топ команда', ($h['most_active_team']['name'] ?? '') . ' · ' . ($h['most_active_team']['spend'] ?? 0)],
            ['Топ сторона', ($h['most_active_side']['label'] ?? '') . ' · ' . ($h['most_active_side']['spend'] ?? 0)],
            ['Топ клан', ($h['most_active_clan']['label'] ?? '') . ' · ' . ($h['most_active_clan']['spend'] ?? 0)],
        ];

        $sides = array_map(static fn($x) => [
            $x['label'], $x['players'], $x['spend'], $x['balance'], $x['debt'], $x['debt_rub'], $x['points'],
        ], $r['sides']);
        $clans = array_map(static fn($x) => [
            $x['label'], $x['players'], $x['spend'], $x['balance'], $x['debt'], $x['debt_rub'], $x['points'],
        ], $r['clans']);
        $teams = array_map(static function ($t) {
            $comp = implode(', ', array_map(static fn($m) => '№' . $m['token'] . ' ' . $m['name'], $t['members']));
            return [$t['name'], $t['status'], $comp, $t['spend'], $t['balance'], $t['debt'], $t['debt_rub'], $t['points']];
        }, $r['teams']);
        $players = array_map(static fn($p) => [
            $p['rank'], $p['token'], $p['name'], $p['is_bot'] ? 'бот' : 'игрок',
            $p['side'] === 'white' ? 'Белые' : 'Красные',
            $p['drink'] === 'blue' ? 'Синие' : 'Стеклышки',
            $p['spend'], $p['balance'], $p['debt'], $p['debt_rub'], $p['points'], $p['team_name'] ?? '',
        ], $r['players']);
        $tx = array_map(static fn($t) => [$t['type'], $t['count'], $t['amount']], $r['transactions_by_type']);

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<?mso-application progid="Excel.Sheet"?>' . "\n"
            . '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"'
            . ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'
            . $sheet('Сводка', ['Поле', 'Значение'], $summary)
            . $sheet('Стороны', ['Сторона', 'Игр.', 'Траты', 'Монеты', 'Долг', 'Долг ₽', 'Баллы'], $sides)
            . $sheet('Кланы', ['Клан', 'Игр.', 'Траты', 'Монеты', 'Долг', 'Долг ₽', 'Баллы'], $clans)
            . $sheet('Команды', ['Команда', 'Статус', 'Состав', 'Траты', 'Монеты', 'Долг', 'Долг ₽', 'Баллы'], $teams)
            . $sheet('Игроки', ['#', '№', 'Имя', 'Тип', 'Сторона', 'Клан', 'Траты', 'Монеты', 'Долг', 'Долг ₽', 'Баллы', 'Команда'], $players)
            . $sheet('Гроссбух', ['Тип', 'Операций', 'Сумма'], $tx)
            . '</Workbook>';
    }

    /**
     * @param array<string,mixed> $report
     * @return array{json:string,md:string,xls:string,dir:string,basename:string}
     */
    public static function persist(array $report, string $projectRoot): array
    {
        $dir = rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($report['meta']['code'] ?? 'session')) ?: 'session';
        $sid = (int)($report['meta']['session_id'] ?? 0);
        $stamp = date('Ymd-His');
        $base = "session-{$sid}-{$code}-{$stamp}";
        $jsonPath = $dir . DIRECTORY_SEPARATOR . $base . '.json';
        $mdPath = $dir . DIRECTORY_SEPARATOR . $base . '.md';
        $xlsPath = $dir . DIRECTORY_SEPARATOR . $base . '.xls';
        $md = self::toMarkdown($report);
        $xls = self::toExcelXml($report);
        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        file_put_contents($jsonPath, $json);
        file_put_contents($mdPath, $md);
        file_put_contents($xlsPath, $xls);
        file_put_contents($dir . DIRECTORY_SEPARATOR . "session-{$sid}-{$code}-latest.json", $json);
        file_put_contents($dir . DIRECTORY_SEPARATOR . "session-{$sid}-{$code}-latest.md", $md);
        file_put_contents($dir . DIRECTORY_SEPARATOR . "session-{$sid}-{$code}-latest.xls", $xls);
        return [
            'json' => $jsonPath,
            'md' => $mdPath,
            'xls' => $xlsPath,
            'dir' => $dir,
            'basename' => $base,
        ];
    }
}
