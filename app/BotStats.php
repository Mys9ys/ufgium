<?php

declare(strict_types=1);

/**
 * Карьера ботов: каталог + снимок по каждой катке.
 * Ключ рейтинга: spend (траты) = XP.
 */
final class BotStats
{
    public static function ensureSchema(PDO $db): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $db->exec(
            'CREATE TABLE IF NOT EXISTS bots (
              bot_key VARCHAR(64) NOT NULL PRIMARY KEY,
              name VARCHAR(80) NOT NULL,
              talent VARCHAR(32) NOT NULL,
              bio VARCHAR(255) NULL,
              games_played INT UNSIGNED NOT NULL DEFAULT 0,
              spend_total INT NOT NULL DEFAULT 0,
              spend_max INT NOT NULL DEFAULT 0,
              points_total INT NOT NULL DEFAULT 0,
              debt_total INT NOT NULL DEFAULT 0,
              loaned_total INT NOT NULL DEFAULT 0,
              bets_total INT NOT NULL DEFAULT 0,
              vouchers_bought_total INT NOT NULL DEFAULT 0,
              cards_bought_total INT NOT NULL DEFAULT 0,
              payouts_total INT NOT NULL DEFAULT 0,
              team_games INT UNSIGNED NOT NULL DEFAULT 0,
              captain_games INT UNSIGNED NOT NULL DEFAULT 0,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_bots_spend (spend_total),
              KEY idx_bots_talent (talent)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS bot_game_results (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              bot_key VARCHAR(64) NOT NULL,
              session_id INT UNSIGNED NOT NULL,
              session_code CHAR(6) NOT NULL,
              player_id INT UNSIGNED NOT NULL,
              table_size TINYINT UNSIGNED NOT NULL,
              talent VARCHAR(32) NOT NULL,
              token SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              rank_spend SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              spend INT NOT NULL DEFAULT 0,
              balance INT NOT NULL DEFAULT 0,
              debt INT NOT NULL DEFAULT 0,
              points_top INT NOT NULL DEFAULT 0,
              points_volume INT NOT NULL DEFAULT 0,
              points INT NOT NULL DEFAULT 0,
              loaned INT NOT NULL DEFAULT 0,
              bets INT NOT NULL DEFAULT 0,
              vouchers_bought INT NOT NULL DEFAULT 0,
              cards_bought INT NOT NULL DEFAULT 0,
              payouts INT NOT NULL DEFAULT 0,
              team_fees INT NOT NULL DEFAULT 0,
              in_team TINYINT(1) NOT NULL DEFAULT 0,
              was_captain TINYINT(1) NOT NULL DEFAULT 0,
              team_name VARCHAR(80) NULL,
              recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_bot_session (session_id, bot_key),
              KEY idx_bgr_bot (bot_key),
              KEY idx_bgr_session (session_id),
              CONSTRAINT fk_bgr_bot FOREIGN KEY (bot_key) REFERENCES bots(bot_key) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $col = $db->query("SHOW COLUMNS FROM session_players LIKE 'bot_key'")->fetch();
        if (!$col) {
            $db->exec('ALTER TABLE session_players ADD COLUMN bot_key VARCHAR(64) NULL AFTER bot_type');
        }
        $done = true;
    }

    /** Синхронизировать 50 персонажей из CAST (имена/таланты). */
    public static function syncCatalog(PDO $db): void
    {
        self::ensureSchema($db);
        $ins = $db->prepare(
            'INSERT INTO bots (bot_key, name, talent, bio) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), talent = VALUES(talent), bio = VALUES(bio)'
        );
        foreach (Bots::CAST as $c) {
            $ins->execute([$c['key'], $c['name'], $c['type'], $c['bio']]);
        }
    }

    /**
     * Записать итоги ботов по сессии (идемпотентно).
     * @return int сколько строк результатов upsert-нуто
     */
    public static function recordSession(PDO $db, int $sid): int
    {
        self::syncCatalog($db);

        $s = $db->prepare('SELECT id, code, status FROM game_sessions WHERE id = ?');
        $s->execute([$sid]);
        $session = $s->fetch(PDO::FETCH_ASSOC);
        if (!$session) {
            return 0;
        }
        if (!in_array((string)$session['status'], ['redeem', 'finished'], true)) {
            return 0;
        }

        $players = $db->query(
            'SELECT sp.id, sp.name, sp.token, sp.bot_type, sp.bot_key, sp.balance, sp.spend,
                    sp.points_top, sp.points_volume, sp.team_id,
                    t.name AS team_name, t.captain_id, t.status AS team_status
             FROM session_players sp
             LEFT JOIN teams t ON t.id = sp.team_id
             WHERE sp.session_id = ' . $sid . ' AND sp.is_bot = 1
             ORDER BY sp.spend DESC, sp.points_top DESC, sp.token'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$players) {
            return 0;
        }

        $tableSize = (int)$db->query(
            'SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid
        )->fetchColumn();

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

        $txByPid = self::txByPlayer($db, $sid);

        $ensureBot = $db->prepare(
            'INSERT INTO bots (bot_key, name, talent, bio) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), talent = VALUES(talent)'
        );
        $upsert = $db->prepare(
            'INSERT INTO bot_game_results (
                bot_key, session_id, session_code, player_id, table_size, talent, token, rank_spend,
                spend, balance, debt, points_top, points_volume, points,
                loaned, bets, vouchers_bought, cards_bought, payouts, team_fees,
                in_team, was_captain, team_name
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                player_id = VALUES(player_id),
                table_size = VALUES(table_size),
                talent = VALUES(talent),
                token = VALUES(token),
                rank_spend = VALUES(rank_spend),
                spend = VALUES(spend),
                balance = VALUES(balance),
                debt = VALUES(debt),
                points_top = VALUES(points_top),
                points_volume = VALUES(points_volume),
                points = VALUES(points),
                loaned = VALUES(loaned),
                bets = VALUES(bets),
                vouchers_bought = VALUES(vouchers_bought),
                cards_bought = VALUES(cards_bought),
                payouts = VALUES(payouts),
                team_fees = VALUES(team_fees),
                in_team = VALUES(in_team),
                was_captain = VALUES(was_captain),
                team_name = VALUES(team_name),
                recorded_at = CURRENT_TIMESTAMP'
        );

        $code = (string)$session['code'];
        $keys = [];
        $rank = 0;
        foreach ($players as $p) {
            $rank++;
            $pid = (int)$p['id'];
            $talent = Bots::normalizeType((string)($p['bot_type'] ?? 'cautious'));
            $cast = null;
            $botKey = trim((string)($p['bot_key'] ?? ''));
            if ($botKey === '') {
                $cast = Bots::byName((string)$p['name']);
                $botKey = $cast['key'] ?? ('legacy_' . $pid);
            } else {
                $cast = Bots::byKey($botKey);
            }
            $name = $cast['name'] ?? (string)$p['name'];
            $bio = $cast['bio'] ?? null;
            if ($cast) {
                $talent = Bots::normalizeType($cast['type']);
            }
            $ensureBot->execute([$botKey, $name, $talent, $bio]);

            $tx = $txByPid[$pid] ?? [];
            $loaned = max(0, (int)($tx['loan_bank'] ?? 0) - (int)($tx['loan_rollback'] ?? 0));
            $bets = max(0, (int)($tx['bet'] ?? 0) - (int)($tx['bet_cancel'] ?? 0));
            $vouchers = (int)($tx['buy_voucher_bank'] ?? 0) + (int)($tx['buy_voucher_p2p'] ?? 0);
            $cards = (int)($tx['buy_card_bank'] ?? 0) + (int)($tx['buy_card_p2p'] ?? 0);
            $payouts = (int)($tx['payout'] ?? 0);
            $teamFees = (int)($tx['team_fee'] ?? 0);
            $inTeam = $p['team_id'] && ($p['team_status'] ?? '') === 'active' ? 1 : 0;
            $wasCaptain = $p['team_id'] && (int)($p['captain_id'] ?? 0) === $pid ? 1 : 0;
            $points = (int)$p['points_top'] + (int)$p['points_volume'];

            $upsert->execute([
                $botKey,
                $sid,
                $code,
                $pid,
                $tableSize,
                $talent,
                (int)$p['token'],
                $rank,
                (int)$p['spend'],
                (int)$p['balance'],
                $debtByPid[$pid] ?? 0,
                (int)$p['points_top'],
                (int)$p['points_volume'],
                $points,
                $loaned,
                $bets,
                $vouchers,
                $cards,
                $payouts,
                $teamFees,
                $inTeam,
                $wasCaptain,
                $inTeam || $wasCaptain ? ($p['team_name'] ?? null) : ($p['team_name'] ?? null),
            ]);
            $keys[$botKey] = true;

            if (trim((string)($p['bot_key'] ?? '')) === '') {
                $db->prepare('UPDATE session_players SET bot_key = ? WHERE id = ? AND is_bot = 1')
                    ->execute([$botKey, $pid]);
            }
        }

        self::recomputeCareer($db, array_keys($keys));
        return count($keys);
    }

    /**
     * Пересчитать карьеру по строкам bot_game_results.
     * @param list<string>|null $onlyKeys
     */
    public static function recomputeCareer(PDO $db, ?array $onlyKeys = null): void
    {
        self::ensureSchema($db);
        $where = '';
        $params = [];
        if ($onlyKeys !== null && $onlyKeys !== []) {
            $ph = implode(',', array_fill(0, count($onlyKeys), '?'));
            $where = " WHERE bot_key IN ($ph)";
            $params = array_values($onlyKeys);
        }
        $sql = "SELECT bot_key,
                       COUNT(*) AS games_played,
                       COALESCE(SUM(spend),0) AS spend_total,
                       COALESCE(MAX(spend),0) AS spend_max,
                       COALESCE(SUM(points),0) AS points_total,
                       COALESCE(SUM(debt),0) AS debt_total,
                       COALESCE(SUM(loaned),0) AS loaned_total,
                       COALESCE(SUM(bets),0) AS bets_total,
                       COALESCE(SUM(vouchers_bought),0) AS vouchers_bought_total,
                       COALESCE(SUM(cards_bought),0) AS cards_bought_total,
                       COALESCE(SUM(payouts),0) AS payouts_total,
                       COALESCE(SUM(in_team),0) AS team_games,
                       COALESCE(SUM(was_captain),0) AS captain_games
                FROM bot_game_results{$where}
                GROUP BY bot_key";
        $q = $db->prepare($sql);
        $q->execute($params);
        $upd = $db->prepare(
            'UPDATE bots SET
                games_played = ?, spend_total = ?, spend_max = ?, points_total = ?,
                debt_total = ?, loaned_total = ?, bets_total = ?, vouchers_bought_total = ?,
                cards_bought_total = ?, payouts_total = ?, team_games = ?, captain_games = ?
             WHERE bot_key = ?'
        );
        $seen = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['bot_key'];
            $seen[$key] = true;
            $upd->execute([
                (int)$row['games_played'],
                (int)$row['spend_total'],
                (int)$row['spend_max'],
                (int)$row['points_total'],
                (int)$row['debt_total'],
                (int)$row['loaned_total'],
                (int)$row['bets_total'],
                (int)$row['vouchers_bought_total'],
                (int)$row['cards_bought_total'],
                (int)$row['payouts_total'],
                (int)$row['team_games'],
                (int)$row['captain_games'],
                $key,
            ]);
        }
        if ($onlyKeys !== null) {
            foreach ($onlyKeys as $key) {
                if (!isset($seen[$key])) {
                    $db->prepare(
                        'UPDATE bots SET games_played=0, spend_total=0, spend_max=0, points_total=0,
                         debt_total=0, loaned_total=0, bets_total=0, vouchers_bought_total=0,
                         cards_bought_total=0, payouts_total=0, team_games=0, captain_games=0
                         WHERE bot_key = ?'
                    )->execute([$key]);
                }
            }
        }
    }

    /** Залить все сессии в redeem/finished. @return array{sessions:int,rows:int} */
    public static function backfillAll(PDO $db): array
    {
        self::syncCatalog($db);
        $ids = $db->query(
            "SELECT id FROM game_sessions WHERE status IN ('redeem','finished') ORDER BY id"
        )->fetchAll(PDO::FETCH_COLUMN);
        $rows = 0;
        foreach ($ids as $id) {
            $rows += self::recordSession($db, (int)$id);
        }
        return ['sessions' => count($ids), 'rows' => $rows];
    }

    /** @return list<array<string,mixed>> */
    public static function leaderboard(PDO $db, int $limit = 50, bool $castOnly = true): array
    {
        self::ensureSchema($db);
        $lim = max(1, min(200, $limit));
        $where = 'games_played > 0';
        if ($castOnly) {
            $keys = array_column(Bots::CAST, 'key');
            if ($keys) {
                $ph = implode(',', array_map(static fn(string $k): string => $db->quote($k), $keys));
                $where .= " AND bot_key IN ($ph)";
            }
        }
        $rows = $db->query(
            "SELECT bot_key, name, talent, games_played, spend_total, spend_max, points_total,
                    debt_total, loaned_total, bets_total, vouchers_bought_total, cards_bought_total,
                    payouts_total, team_games, captain_games,
                    CASE WHEN games_played > 0 THEN ROUND(spend_total / games_played, 1) ELSE 0 END AS spend_avg
             FROM bots
             WHERE {$where}
             ORDER BY spend_total DESC, points_total DESC, name
             LIMIT {$lim}"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $talent = Bots::normalizeType((string)$row['talent']);
            $row['talent'] = $talent;
            $row['talent_name'] = Bots::TYPES[$talent]['name'] ?? $talent;
            $row['xp'] = (int)$row['spend_total'];
        }
        unset($row);
        return $rows;
    }

    /**
     * Последний пакетный прогон из data/logs/batch-playtest-latest.json.
     * @return array{path:string,generated_at:?string,games:list<array<string,mixed>>,session_ids:list<int>}|null
     */
    public static function latestBatch(?string $root = null): ?array
    {
        $root ??= dirname(__DIR__);
        $path = $root . '/data/logs/batch-playtest-latest.json';
        if (!is_file($path)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($path), true);
        if (!is_array($j) || empty($j['games']) || !is_array($j['games'])) {
            return null;
        }
        $ids = [];
        $games = [];
        foreach ($j['games'] as $g) {
            if (!is_array($g)) {
                continue;
            }
            $sid = (int)($g['session_id'] ?? 0);
            if ($sid > 0) {
                $ids[] = $sid;
            }
            $games[] = $g;
        }
        if (!$ids) {
            return null;
        }
        return [
            'path' => 'data/logs/batch-playtest-latest.json',
            'generated_at' => isset($j['generated_at']) ? (string)$j['generated_at'] : null,
            'games' => $games,
            'session_ids' => $ids,
        ];
    }

    /**
     * Рейтинг, собранный только по выбранным сессиям (из bot_game_results).
     * @param list<int> $sessionIds
     * @return list<array<string,mixed>>
     */
    public static function leaderboardForSessions(PDO $db, array $sessionIds, bool $castOnly = true, int $limit = 100): array
    {
        self::ensureSchema($db);
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn(int $id): bool => $id > 0)));
        if (!$ids) {
            return [];
        }
        $lim = max(1, min(200, $limit));
        $ph = implode(',', $ids);
        $castFilter = '';
        if ($castOnly) {
            $keys = array_column(Bots::CAST, 'key');
            if ($keys) {
                $kq = implode(',', array_map(static fn(string $k): string => $db->quote($k), $keys));
                $castFilter = " AND r.bot_key IN ($kq)";
            }
        }
        $rows = $db->query(
            "SELECT r.bot_key,
                    COALESCE(MAX(b.name), MAX(r.bot_key)) AS name,
                    COALESCE(MAX(b.talent), MAX(r.talent)) AS talent,
                    COUNT(*) AS games_played,
                    COALESCE(SUM(r.spend),0) AS spend_total,
                    COALESCE(MAX(r.spend),0) AS spend_max,
                    COALESCE(SUM(r.points),0) AS points_total,
                    COALESCE(SUM(r.debt),0) AS debt_total,
                    COALESCE(SUM(r.loaned),0) AS loaned_total,
                    COALESCE(SUM(r.bets),0) AS bets_total,
                    COALESCE(SUM(r.vouchers_bought),0) AS vouchers_bought_total,
                    COALESCE(SUM(r.cards_bought),0) AS cards_bought_total,
                    COALESCE(SUM(r.payouts),0) AS payouts_total,
                    COALESCE(SUM(r.in_team),0) AS team_games,
                    COALESCE(SUM(r.was_captain),0) AS captain_games,
                    CASE WHEN COUNT(*) > 0 THEN ROUND(SUM(r.spend) / COUNT(*), 1) ELSE 0 END AS spend_avg
             FROM bot_game_results r
             LEFT JOIN bots b ON b.bot_key = r.bot_key
             WHERE r.session_id IN ($ph){$castFilter}
             GROUP BY r.bot_key
             ORDER BY spend_total DESC, points_total DESC, name
             LIMIT {$lim}"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $talent = Bots::normalizeType((string)$row['talent']);
            $row['talent'] = $talent;
            $row['talent_name'] = Bots::TYPES[$talent]['name'] ?? $talent;
            $row['xp'] = (int)$row['spend_total'];
        }
        unset($row);
        return $rows;
    }

    /**
     * Публичный payload для API / страницы рейтинга.
     * @param 'batch'|'career' $scope
     * @return array<string,mixed>
     */
    public static function ratingPayload(PDO $db, bool $castOnly = true, string $scope = 'batch'): array
    {
        self::syncCatalog($db);
        $batch = self::latestBatch();
        if ($scope === 'batch' && $batch) {
            $board = self::leaderboardForSessions($db, $batch['session_ids'], $castOnly, 100);
            $sessionLabels = [];
            foreach ($batch['games'] as $g) {
                $tag = (string)($g['tag'] ?? '');
                $code = (string)($g['code'] ?? '');
                $size = (int)($g['table_size'] ?? 0);
                $sessionLabels[] = trim($tag . ' · ' . $code . ($size ? " ({$size})" : ''));
            }
            return [
                'metric' => 'spend',
                'metric_label' => 'Траты',
                'scope' => 'batch',
                'note' => 'Рейтинг по последнему прогону 6/12/18/24. Траты — spend; займы — взяли у банка; долг — что осталось после выкупа векселей.',
                'cast_only' => $castOnly,
                'batch' => [
                    'generated_at' => $batch['generated_at'],
                    'session_ids' => $batch['session_ids'],
                    'labels' => $sessionLabels,
                    'games' => array_map(static fn(array $g): array => [
                        'tag' => (string)($g['tag'] ?? ''),
                        'code' => (string)($g['code'] ?? ''),
                        'table_size' => (int)($g['table_size'] ?? 0),
                        'session_id' => (int)($g['session_id'] ?? 0),
                        'host_end_url' => (string)($g['host_end_url'] ?? ''),
                    ], $batch['games']),
                ],
                'meta' => [
                    'catalog' => count(Bots::CAST),
                    'with_games' => count($board),
                    'seatings' => array_sum(array_map(static fn(array $r): int => (int)$r['games_played'], $board)),
                    'sessions' => count($batch['session_ids']),
                ],
                'leaderboard' => $board,
            ];
        }

        $board = self::leaderboard($db, 100, $castOnly);
        $meta = $db->query(
            'SELECT
                (SELECT COUNT(*) FROM bots) AS catalog,
                (SELECT COUNT(*) FROM bots WHERE games_played > 0) AS with_games,
                (SELECT COUNT(*) FROM bot_game_results) AS seatings,
                (SELECT COUNT(DISTINCT session_id) FROM bot_game_results) AS sessions'
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'metric' => 'spend',
            'metric_label' => 'Траты',
            'scope' => 'career',
            'note' => 'Карьера ботов по всем завершённым каткам в базе. Займы — монеты у банка по векселю; долг — сколько не вернули.',
            'cast_only' => $castOnly,
            'batch' => $batch ? [
                'generated_at' => $batch['generated_at'],
                'session_ids' => $batch['session_ids'],
            ] : null,
            'meta' => [
                'catalog' => (int)($meta['catalog'] ?? 0),
                'with_games' => (int)($meta['with_games'] ?? 0),
                'seatings' => (int)($meta['seatings'] ?? 0),
                'sessions' => (int)($meta['sessions'] ?? 0),
            ],
            'leaderboard' => $board,
        ];
    }

    /**
     * @return array<int, array<string,int>>
     */
    private static function txByPlayer(PDO $db, int $sid): array
    {
        $q = $db->query(
            'SELECT player_id, type, COALESCE(SUM(amount),0) AS amt
             FROM transactions
             WHERE session_id = ' . $sid . ' AND player_id IS NOT NULL
             GROUP BY player_id, type'
        );
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int)$row['player_id'];
            $out[$pid][(string)$row['type']] = (int)$row['amt'];
        }
        return $out;
    }
}
