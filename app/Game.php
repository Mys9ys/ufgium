<?php

declare(strict_types=1);

require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Bots.php';
require_once __DIR__ . '/BotStats.php';
require_once __DIR__ . '/Rules.php';
require_once __DIR__ . '/Communique.php';

final class Game
{
    /** Сколько карт можно продать / выставить на аукцион за тур. */
    private const CARD_MARKET_MAX = 3;

    private PDO $db;
    private array $cfg;
    private bool $runningBots = false;
    /** @var array<string,mixed>|null */
    private ?array $botSpotlight = null;

    public function __construct()
    {
        $this->db = Db::pdo();
        $this->cfg = (require __DIR__ . '/config.php')['app'];
        BotStats::ensureSchema($this->db);
        (new Auth($this->db))->ensureSchema();
    }

    public function create(string $name, string $drink = 'steklyshki', string $packId = 'ink-yard', ?int $userId = null): array
    {
        $name = $this->cleanName($name);
        $drink = $this->drink($drink ?: 'steklyshki');
        $packId = $this->packId($packId);
        $code = $this->uniqueCode();
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO game_sessions (code, status, pack_id, target_players) VALUES (?, "lobby", ?, 6)')
                ->execute([$code, $packId]);
            $sid = (int)$this->db->lastInsertId();
            $player = $this->addPlayer($sid, $name, $drink, true, false, null, null, $userId);
            $this->db->prepare('UPDATE game_sessions SET host_player_id = ? WHERE id = ?')->execute([$player['id'], $sid]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($player['id'], $player['secret']);
    }

    public function join(string $code, string $name, string $drink, ?int $userId = null): array
    {
        $s = $this->sessionByCode($code);
        if (!$s) {
            throw new RuntimeException('Комната не найдена');
        }
        $clean = $this->cleanName($name);
        $sid = (int)$s['id'];
        // Сначала по аккаунту, потом по нику (старые катки / гости без логина).
        $existing = $userId ? $this->findHumanByUserId($sid, $userId) : null;
        if (!$existing) {
            $existing = $this->findHumanByName($sid, $clean);
        }
        if ($existing) {
            if (!in_array($s['status'], ['lobby', 'playing', 'redeem'], true)) {
                throw new RuntimeException('Эта катка уже закончилась');
            }
            if ($userId && empty($existing['user_id'])) {
                $this->db->prepare('UPDATE session_players SET user_id = ? WHERE id = ?')
                    ->execute([$userId, (int)$existing['id']]);
            }
            return $this->stateFor((int)$existing['id'], (string)$existing['secret']);
        }
        if ($s['status'] !== 'lobby') {
            throw new RuntimeException('Игра уже началась — войди тем же ником, что был за столом');
        }
        $n = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid)->fetchColumn();
        if ($n >= $this->cfg['max_players']) {
            throw new RuntimeException('Стол полный (24)');
        }
        $player = $this->addPlayer($sid, $clean, $this->drink($drink), false, false, null, null, $userId);
        return $this->stateFor($player['id'], $player['secret']);
    }

    /** Живой игрок с этим ником за столом (без ботов). */
    private function findHumanByName(int $sid, string $name): ?array
    {
        $q = $this->db->prepare(
            'SELECT id, secret, name, user_id FROM session_players
             WHERE session_id = ? AND is_bot = 0 AND LOWER(name) = LOWER(?)
             ORDER BY id ASC LIMIT 1'
        );
        $q->execute([$sid, $name]);
        $row = $q->fetch();
        return $row ?: null;
    }

    private function findHumanByUserId(int $sid, int $userId): ?array
    {
        if ($userId < 1) {
            return null;
        }
        $q = $this->db->prepare(
            'SELECT id, secret, name, user_id FROM session_players
             WHERE session_id = ? AND is_bot = 0 AND user_id = ?
             ORDER BY id ASC LIMIT 1'
        );
        $q->execute([$sid, $userId]);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function fillBots(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост добавляет ботов');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'lobby') {
            throw new RuntimeException('Ботов можно добить только в лобби');
        }
        $this->fillSandboxBots((int)$s['id']);
        return $this->stateFor($pid, $secret);
    }

    public function setTableSize(int $pid, string $secret, int $size): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост задаёт размер стола');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'lobby') {
            throw new RuntimeException('Размер стола меняется только в лобби');
        }
        $max = (int)$this->cfg['max_players'];
        if ($size < 2 || $size > $max) {
            throw new RuntimeException("Размер стола: от 2 до {$max}");
        }
        $humans = (int)$this->db->query(
            'SELECT COUNT(*) FROM session_players WHERE session_id = ' . (int)$s['id'] . ' AND is_bot = 0'
        )->fetchColumn();
        if ($size < $humans) {
            throw new RuntimeException("Уже за столом {$humans} живых — меньше нельзя");
        }
        $this->db->prepare('UPDATE game_sessions SET target_players = ? WHERE id = ?')
            ->execute([$size, $s['id']]);
        $this->trimBotsToTarget((int)$s['id'], $size);
        return $this->stateFor($pid, $secret);
    }

    public function start(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост стартует игру');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'lobby') {
            throw new RuntimeException('Уже запущено');
        }
        $this->fillSandboxBots((int)$s['id']);
        $n = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . (int)$s['id'])->fetchColumn();
        if ($n < 2) {
            throw new RuntimeException('Нужно минимум 2 игрока (или добей ботами)');
        }
        $this->db->beginTransaction();
        try {
            $this->assignSeatTokens((int)$s['id']);
            $this->dealHands((int)$s['id']);
            $this->db->prepare('UPDATE game_sessions SET status = "playing", current_round = 1 WHERE id = ?')->execute([$s['id']]);
            $this->openRound((int)$s['id'], 1);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function lay(int $pid, string $secret, ?int $cardId): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        $this->tick($s, $r);
        $r = $this->currentRound($this->session((int)$s['id']));
        if ($r['phase'] !== 'lay') {
            throw new RuntimeException('Сейчас не фаза выкладки');
        }
        if (!$this->canLay($me, $r)) {
            throw new RuntimeException('В этом туре карты кладёт другая сторона');
        }
        if ($me['laid']) {
            throw new RuntimeException('Карта уже выложена');
        }
        if ($cardId !== null) {
            $has = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
            $has->execute([$pid, $cardId]);
            if (!$has->fetch()) {
                throw new RuntimeException('Этой карты нет в руке');
            }
            $this->db->prepare('DELETE FROM player_cards WHERE player_id = ? AND card_id = ?')->execute([$pid, $cardId]);
            $slot = (int)$this->db->query('SELECT COALESCE(MAX(slot_num),0)+1 FROM board_slots WHERE round_id = ' . (int)$r['id'])->fetchColumn();
            $this->db->prepare('INSERT INTO board_slots (round_id, slot_num, card_id, player_id, pile) VALUES (?,?,?,?,0)')
                ->execute([$r['id'], $slot, $cardId, $pid]);
        }
        $this->db->prepare('UPDATE session_players SET laid = 1 WHERE id = ?')->execute([$pid]);
        $this->maybeCloseLay((int)$s['id'], (int)$r['id']);
        return $this->stateFor($pid, $secret);
    }

    public function bet(int $pid, string $secret, int $slot, int $amount = 1): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        $this->tick($s, $r);
        $r = $this->currentRound($this->session((int)$s['id']));
        if ($r['phase'] !== 'bet') {
            throw new RuntimeException('Сейчас не фаза ставок');
        }
        if (!$this->canBet($me, $r)) {
            throw new RuntimeException('Вы не ставите в этом туре');
        }
        if ($me['bet_done']) {
            throw new RuntimeException('Ставка уже сделана');
        }
        $flags = $this->flags((int)$s['id']);
        $cap = (int)$flags['bet_total_cap'];
        $slotCap = (int)$flags['bet_max_per_slot'];
        $amount = max(1, min($amount, $cap, $slotCap));
        $already = $this->betTotal((int)$r['id'], $pid);
        $left = $cap - $already;
        if ($left <= 0) {
            throw new RuntimeException('Лимит ставки за тур исчерпан');
        }
        $amount = min($amount, $left);
        $onSlot = $this->betOnSlot((int)$r['id'], $pid, $slot);
        $amount = min($amount, $slotCap - $onSlot);
        if ($amount < 1) {
            throw new RuntimeException('На эту карту больше нельзя');
        }
        if ((int)$me['balance'] < $amount) {
            throw new RuntimeException('Не хватает золотых');
        }
        $slotRow = $this->db->prepare('SELECT * FROM board_slots WHERE round_id = ? AND slot_num = ?');
        $slotRow->execute([$r['id'], $slot]);
        $slotRow = $slotRow->fetch();
        if (!$slotRow) {
            throw new RuntimeException('Нет такого слота');
        }
        if ((int)$slotRow['player_id'] === $pid) {
            throw new RuntimeException('На свою карту ставить нельзя');
        }
        $done = (!$flags['bet_split'] || ($already + $amount) >= $cap) ? 1 : 0;
        // ready только по кнопке «Готов» / пас — до этого ставку можно снять и переставить.
        $autoReady = !empty($me['is_bot']) ? $done : 0;
        $this->db->beginTransaction();
        try {
            // Атомарно: не уходим в минус при гонке двух ставок (бот × несколько воркеров).
            $upd = $this->db->prepare(
                'UPDATE session_players SET balance = balance - ?, spend = spend + ?, bet_done = ?, ready = ?
                 WHERE id = ? AND balance >= ?'
            );
            $upd->execute([$amount, $amount, $done, $autoReady, $pid, $amount]);
            if ($upd->rowCount() < 1) {
                throw new RuntimeException('Не хватает золотых');
            }
            $this->db->prepare('UPDATE board_slots SET pile = pile + ? WHERE id = ?')->execute([$amount, $slotRow['id']]);
            $this->db->prepare('INSERT INTO bets (round_id, player_id, slot_num, amount) VALUES (?,?,?,?)')
                ->execute([$r['id'], $pid, $slot, $amount]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'bet', $amount, true, 'slot ' . $slot);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->maybeCloseBet((int)$s['id'], (int)$r['id']);
        return $this->stateFor($pid, $secret);
    }

    /** Снять свои ставки в текущем туре (пока не нажал «Готов» / фаза ещё bet). */
    public function cancelBet(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        if ($r['phase'] !== 'bet') {
            throw new RuntimeException('Сейчас не фаза ставок');
        }
        if (!$this->canBet($me, $r)) {
            throw new RuntimeException('Вы не ставите в этом туре');
        }
        if (!empty($me['ready'])) {
            throw new RuntimeException('Уже нажал «Готов» — ставку не меняем');
        }
        $rid = (int)$r['id'];
        $bets = $this->db->prepare('SELECT * FROM bets WHERE round_id = ? AND player_id = ?');
        $bets->execute([$rid, $pid]);
        $rows = $bets->fetchAll();
        if (!$rows) {
            throw new RuntimeException('Ставок нет');
        }
        $this->db->beginTransaction();
        try {
            foreach ($rows as $b) {
                $amt = (int)$b['amount'];
                $this->db->prepare('UPDATE board_slots SET pile = GREATEST(0, pile - ?) WHERE round_id = ? AND slot_num = ?')
                    ->execute([$amt, $rid, (int)$b['slot_num']]);
                $this->db->prepare('UPDATE session_players SET balance = balance + ?, spend = GREATEST(0, spend - ?) WHERE id = ?')
                    ->execute([$amt, $amt, $pid]);
                $this->db->prepare('DELETE FROM bets WHERE id = ?')->execute([(int)$b['id']]);
                $this->tx((int)$s['id'], $rid, $pid, 'bet_cancel', $amt, false, 'undo slot ' . $b['slot_num']);
            }
            $this->db->prepare('UPDATE session_players SET bet_done = 0, ready = 0 WHERE id = ?')->execute([$pid]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function passBet(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        if ($r['phase'] !== 'bet') {
            throw new RuntimeException('Сейчас не фаза ставок');
        }
        if (!$this->canBet($me, $r)) {
            throw new RuntimeException('Вы не ставите в этом туре');
        }
        if ($this->betTotal((int)$r['id'], $pid) > 0) {
            throw new RuntimeException('Сначала сними ставку, потом пас — или жми «Готов»');
        }
        $this->db->prepare('UPDATE session_players SET bet_done = 1, ready = 1 WHERE id = ?')->execute([$pid]);
        $this->maybeCloseBet((int)$s['id'], (int)$r['id']);
        return $this->stateFor($pid, $secret);
    }

    public function ready(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        if ($r['phase'] !== 'bet') {
            throw new RuntimeException('Готов только на ставках');
        }
        if (!$this->canBet($me, $r)) {
            throw new RuntimeException('Вы не ставите в этом туре');
        }
        $this->db->prepare('UPDATE session_players SET bet_done = 1, ready = 1 WHERE id = ?')->execute([$pid]);
        $this->maybeCloseBet((int)$s['id'], (int)$r['id']);
        return $this->stateFor($pid, $secret);
    }

    public function loan(int $pid, string $secret, ?int $amount = null): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        $flags = $this->flags((int)$s['id']);
        if (empty($flags['loan_bank'])) {
            throw new RuntimeException('Займ по векселю ещё закрыт — откроется правилом с 3-го тура');
        }
        if ($r['phase'] === 'settle' || $s['status'] !== 'playing') {
            throw new RuntimeException('Сейчас займ недоступен');
        }
        if ((int)$me['loans_this_round'] >= 1) {
            throw new RuntimeException('Один займ за тур');
        }
        $v = $this->db->prepare('SELECT * FROM vouchers WHERE player_id = ? AND status = "blank" ORDER BY id LIMIT 1');
        $v->execute([$pid]);
        $v = $v->fetch();
        if (!$v) {
            throw new RuntimeException('Нужен пустой вексель');
        }
        $limit = max(1, (int)$s['loan_limit']);
        $take = $amount === null ? $limit : (int)$amount;
        if ($take < 1 || $take > $limit) {
            throw new RuntimeException("Можно занять от 1 до {$limit} монеток");
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE vouchers SET status = "used", loan_limit = ?, loaned_amount = ? WHERE id = ?')
                ->execute([$limit, $take, $v['id']]);
            $this->db->prepare('UPDATE session_players SET balance = balance + ?, loans_this_round = 1 WHERE id = ?')
                ->execute([$take, $pid]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'loan_bank', $take, false, 'voucher ' . $v['id'] . ' · ' . $take . '/' . $limit);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function buyVoucher(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        if ((int)$me['voucher_buys_this_round'] >= 1) {
            throw new RuntimeException('Один вексель за тур');
        }
        $price = (int)$this->cfg['voucher_bank_price'];
        if ((int)$me['balance'] < $price) {
            throw new RuntimeException('Нужен 1 золотой');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ?, voucher_buys_this_round = 1 WHERE id = ?')
                ->execute([$price, $price, $pid]);
            $this->db->prepare('INSERT INTO vouchers (player_id, status, loan_limit, loaned_amount) VALUES (?, "blank", ?, 0)')
                ->execute([$pid, (int)$s['loan_limit']]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'buy_voucher_bank', $price, true, null);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function sellVoucher(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        if ((int)$me['voucher_sold_this_round'] >= 1) {
            throw new RuntimeException('Одна продажа векселя за тур');
        }
        $v = $this->db->prepare('SELECT * FROM vouchers WHERE player_id = ? AND status = "blank" ORDER BY id LIMIT 1');
        $v->execute([$pid]);
        $v = $v->fetch();
        if (!$v) {
            throw new RuntimeException('Нет пустого векселя');
        }
        // Цена векселя: текущий лимит займа − 1 (3→2, 5→4).
        $price = max(1, (int)$s['loan_limit'] - 1);
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM vouchers WHERE id = ?')->execute([$v['id']]);
            $this->db->prepare('UPDATE session_players SET balance = balance + ?, voucher_sold_this_round = 1 WHERE id = ?')->execute([$price, $pid]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'sell_voucher_bank', $price, false, 'voucher ' . $v['id']);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    /** Выставить вексель на аукцион игрокам (цена = лимит − 1). Не в банк. */
    public function listVoucherAuction(int $pid, string $secret): array
    {
        $this->ensureVoucherAuctionSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        if ((int)$me['voucher_sold_this_round'] >= 1) {
            throw new RuntimeException('Одна продажа векселя за тур');
        }
        $open = $this->db->prepare(
            'SELECT COUNT(*) FROM voucher_auctions WHERE session_id = ? AND seller_id = ? AND status = "open"'
        );
        $open->execute([(int)$s['id'], $pid]);
        if ((int)$open->fetchColumn() > 0) {
            throw new RuntimeException('Вексель уже висит на аукционе');
        }
        $v = $this->db->prepare('SELECT * FROM vouchers WHERE player_id = ? AND status = "blank" ORDER BY id LIMIT 1');
        $v->execute([$pid]);
        $v = $v->fetch();
        if (!$v) {
            throw new RuntimeException('Нет пустого векселя');
        }
        $price = max(1, (int)$s['loan_limit'] - 1);
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO voucher_auctions (session_id, seller_id, voucher_id, price, status, round_number)
                 VALUES (?,?,?,?,"open",?)'
            )->execute([(int)$s['id'], $pid, (int)$v['id'], $price, (int)$s['current_round']]);
            $this->db->prepare('UPDATE session_players SET voucher_sold_this_round = 1 WHERE id = ?')->execute([$pid]);
            $this->tx(
                (int)$s['id'],
                (int)$r['id'],
                $pid,
                'list_voucher_auction',
                $price,
                false,
                'voucher ' . $v['id'] . ' listed_T' . (int)$s['current_round'] . ' price ' . $price
            );
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    /** Купить вексель с аукциона (с рук). */
    public function buyVoucherAuction(int $pid, string $secret, int $lotId): array
    {
        $this->ensureVoucherAuctionSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        if ((int)($me['voucher_buys_this_round'] ?? 0) >= 1) {
            throw new RuntimeException('Одну покупку векселя за тур уже сделал');
        }
        $this->db->beginTransaction();
        try {
            $lot = $this->db->prepare(
                'SELECT * FROM voucher_auctions WHERE id = ? AND session_id = ? AND status = "open" FOR UPDATE'
            );
            $lot->execute([$lotId, (int)$s['id']]);
            $lot = $lot->fetch();
            if (!$lot) {
                throw new RuntimeException('Лот уже забрали');
            }
            $sellerId = (int)$lot['seller_id'];
            $voucherId = (int)$lot['voucher_id'];
            $price = (int)$lot['price'];
            if ($sellerId === $pid) {
                throw new RuntimeException('Свой вексель с аукциона не купить');
            }
            if ((int)$me['balance'] < $price) {
                throw new RuntimeException('Нужно ' . $price . ' монет');
            }
            $v = $this->db->prepare('SELECT * FROM vouchers WHERE id = ? AND player_id = ? AND status = "blank" FOR UPDATE');
            $v->execute([$voucherId, $sellerId]);
            $v = $v->fetch();
            if (!$v) {
                $this->db->prepare('UPDATE voucher_auctions SET status = "cancelled" WHERE id = ?')->execute([$lotId]);
                throw new RuntimeException('Векселя уже нет у продавца');
            }
            $this->db->prepare('UPDATE vouchers SET player_id = ? WHERE id = ?')->execute([$pid, $voucherId]);
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ?, voucher_buys_this_round = 1 WHERE id = ?')
                ->execute([$price, $price, $pid]);
            $this->db->prepare('UPDATE session_players SET balance = balance + ? WHERE id = ?')->execute([$price, $sellerId]);
            $this->db->prepare('UPDATE voucher_auctions SET status = "sold" WHERE id = ?')->execute([$lotId]);
            $listedRound = (int)($lot['round_number'] ?? $s['current_round']);
            $this->tx(
                (int)$s['id'],
                (int)$r['id'],
                $pid,
                'buy_voucher_auction',
                $price,
                true,
                'lot ' . $lotId . ' from ' . $sellerId . ' voucher ' . $voucherId
                . ' listed_T' . $listedRound . ' bought_T' . (int)$s['current_round'] . ' price ' . $price
            );
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function buyBankCard(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        $flags = $this->flags((int)$s['id']);
        if (!$flags['card_bank']) {
            throw new RuntimeException('Ещё нет правила докупки у банка');
        }
        if ((int)$me['bank_card_this_round'] >= 1) {
            throw new RuntimeException('Одна карта из банка за тур');
        }
        $price = (int)$this->cfg['card_bank_price'];
        if ((int)$me['balance'] < $price) {
            throw new RuntimeException('Нужен 1 золотой');
        }
        $cid = $this->randomCardNotInHand($pid);
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ?, bank_card_this_round = 1 WHERE id = ?')->execute([$price, $price, $pid]);
            $this->db->prepare('INSERT INTO player_cards (player_id, card_id) VALUES (?,?)')->execute([$pid, $cid]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'buy_card_bank', $price, true, 'card ' . $cid);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function sellCard(int $pid, string $secret, int $toPid, int $cardId): array
    {
        $this->ensureCardMarketSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        $flags = $this->flags((int)$s['id']);
        if (!$flags['card_market']) {
            throw new RuntimeException('Ещё нет рынка карт');
        }
        if ($toPid === $pid) {
            throw new RuntimeException('Себе продать нельзя');
        }
        if ((int)$me['card_sold_this_round'] >= self::CARD_MARKET_MAX) {
            throw new RuntimeException('Уже ' . self::CARD_MARKET_MAX . ' карты за тур');
        }
        $buyer = $this->db->prepare('SELECT * FROM session_players WHERE id = ? AND session_id = ?');
        $buyer->execute([$toPid, $s['id']]);
        $buyer = $buyer->fetch();
        if (!$buyer) {
            throw new RuntimeException('Нет такого игрока');
        }
        if ((int)($buyer['card_bought_this_round'] ?? 0) >= 1) {
            throw new RuntimeException('Покупатель уже купил карту в этом туре');
        }
        $price = (int)$this->cfg['card_trade_price'];
        if ((int)$buyer['balance'] < $price) {
            throw new RuntimeException('У покупателя нет монеты');
        }
        $has = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
        $has->execute([$pid, $cardId]);
        if (!$has->fetch()) {
            throw new RuntimeException('Этой карты нет в руке');
        }
        $dup = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
        $dup->execute([$toPid, $cardId]);
        if ($dup->fetch()) {
            throw new RuntimeException('У покупателя уже есть такая карта');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM player_cards WHERE player_id = ? AND card_id = ?')->execute([$pid, $cardId]);
            $this->db->prepare('INSERT INTO player_cards (player_id, card_id) VALUES (?,?)')->execute([$toPid, $cardId]);
            $this->db->prepare('UPDATE session_players SET balance = balance + ?, card_sold_this_round = card_sold_this_round + 1 WHERE id = ?')->execute([$price, $pid]);
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ?, card_bought_this_round = 1 WHERE id = ?')
                ->execute([$price, $price, $toPid]);
            // Снять с аукциона, если эта карта там висела.
            $this->db->prepare('UPDATE card_auctions SET status = "sold" WHERE session_id = ? AND seller_id = ? AND card_id = ? AND status = "open"')
                ->execute([(int)$s['id'], $pid, $cardId]);
            $this->tx((int)$s['id'], (int)$r['id'], $toPid, 'buy_card_p2p', $price, true, 'from ' . $pid . ' card ' . $cardId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    /** Снять свой лот с аукциона — карта возвращается в руку. */
    public function cancelAuction(int $pid, string $secret, int $lotId): array
    {
        $this->ensureCardMarketSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $flags = $this->flags((int)$s['id']);
        if (empty($flags['card_market'])) {
            throw new RuntimeException('Ещё нет рынка карт');
        }
        $this->db->beginTransaction();
        try {
            $lot = $this->db->prepare(
                'SELECT * FROM card_auctions WHERE id = ? AND session_id = ? AND status = "open" FOR UPDATE'
            );
            $lot->execute([$lotId, (int)$s['id']]);
            $lot = $lot->fetch();
            if (!$lot) {
                throw new RuntimeException('Лота уже нет');
            }
            if ((int)$lot['seller_id'] !== $pid) {
                throw new RuntimeException('Это не твой лот');
            }
            $cardId = (int)$lot['card_id'];
            $this->db->prepare('UPDATE card_auctions SET status = "cancelled" WHERE id = ?')->execute([$lotId]);
            $this->db->prepare('INSERT IGNORE INTO player_cards (player_id, card_id) VALUES (?,?)')
                ->execute([$pid, $cardId]);
            $this->db->prepare(
                'UPDATE session_players SET card_sold_this_round = GREATEST(0, card_sold_this_round - 1) WHERE id = ?'
            )->execute([$pid]);
            $r = $this->currentRound($s);
            $this->tx((int)$s['id'], $r ? (int)$r['id'] : null, $pid, 'cancel_card_auction', 0, false, 'lot ' . $lotId . ' card ' . $cardId);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    /** Снять свой вексель с аукциона. */
    public function cancelVoucherAuction(int $pid, string $secret, int $lotId): array
    {
        $this->ensureVoucherAuctionSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $this->db->beginTransaction();
        try {
            $lot = $this->db->prepare(
                'SELECT * FROM voucher_auctions WHERE id = ? AND session_id = ? AND status = "open" FOR UPDATE'
            );
            $lot->execute([$lotId, (int)$s['id']]);
            $lot = $lot->fetch();
            if (!$lot) {
                throw new RuntimeException('Лота уже нет');
            }
            if ((int)$lot['seller_id'] !== $pid) {
                throw new RuntimeException('Это не твой лот');
            }
            $this->db->prepare('UPDATE voucher_auctions SET status = "cancelled" WHERE id = ?')->execute([$lotId]);
            $this->db->prepare('UPDATE session_players SET voucher_sold_this_round = 0 WHERE id = ?')->execute([$pid]);
            $r = $this->currentRound($s);
            $this->tx((int)$s['id'], $r ? (int)$r['id'] : null, $pid, 'cancel_voucher_auction', 0, false, 'lot ' . $lotId);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    /** Выставить карту из руки на аукцион (1 монета). */
    public function listAuction(int $pid, string $secret, int $cardId): array
    {
        $this->ensureCardMarketSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $flags = $this->flags((int)$s['id']);
        if (empty($flags['card_market'])) {
            throw new RuntimeException('Ещё нет рынка карт');
        }
        if ((int)($me['card_sold_this_round'] ?? 0) >= self::CARD_MARKET_MAX) {
            throw new RuntimeException('Уже ' . self::CARD_MARKET_MAX . ' карты на рынке за тур');
        }
        $has = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
        $has->execute([$pid, $cardId]);
        if (!$has->fetch()) {
            throw new RuntimeException('Этой карты нет в руке');
        }
        $oq = $this->db->prepare(
            'SELECT COUNT(*) FROM card_auctions WHERE session_id = ? AND seller_id = ? AND status = "open"'
        );
        $oq->execute([(int)$s['id'], $pid]);
        if ((int)$oq->fetchColumn() >= self::CARD_MARKET_MAX) {
            throw new RuntimeException('Уже ' . self::CARD_MARKET_MAX . ' лота на аукционе');
        }
        if (!$this->listCardAuction((int)$s['id'], $pid, $cardId, (int)$s['current_round'])) {
            throw new RuntimeException('Эта карта уже на аукционе');
        }
        $this->db->prepare('UPDATE session_players SET card_sold_this_round = card_sold_this_round + 1 WHERE id = ?')->execute([$pid]);
        // Боты-сокомандники с монетами сразу перехватывают лот (у кого больше — тот и берёт).
        $this->teammateBotSnatchLot((int)$s['id'], $pid);
        return $this->stateFor($pid, $secret);
    }

    /**
     * Попросить сокомандника-бота выставить карту на аукцион (без автоперехвата ботами).
     */
    public function requestMateAuction(int $pid, string $secret, int $mateId): array
    {
        $this->ensureCardMarketSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $flags = $this->flags((int)$s['id']);
        if (empty($flags['card_market'])) {
            throw new RuntimeException('Ещё нет рынка карт');
        }
        $teamId = (int)($me['team_id'] ?? 0);
        if ($teamId <= 0) {
            throw new RuntimeException('Нужна команда');
        }
        if ($mateId === $pid) {
            throw new RuntimeException('Себе запросить нельзя');
        }
        $mate = $this->db->prepare('SELECT * FROM session_players WHERE id = ? AND session_id = ?');
        $mate->execute([$mateId, (int)$s['id']]);
        $mate = $mate->fetch();
        if (!$mate || (int)($mate['team_id'] ?? 0) !== $teamId) {
            throw new RuntimeException('Только сокомандник');
        }
        if (!(int)$mate['is_bot']) {
            throw new RuntimeException('Запросить можно только у бота');
        }
        if ((int)($mate['card_sold_this_round'] ?? 0) >= self::CARD_MARKET_MAX) {
            throw new RuntimeException('Он уже выставил ' . self::CARD_MARKET_MAX . ' карты в туре');
        }
        $cardId = $this->pickHandCardForBuyer($mateId, $pid);
        if (!$cardId) {
            throw new RuntimeException('У него нет подходящей карты в руке');
        }
        if (!$this->listCardAuction((int)$s['id'], $mateId, $cardId, (int)$s['current_round'])) {
            throw new RuntimeException('Карта уже на аукционе');
        }
        $this->db->prepare('UPDATE session_players SET card_sold_this_round = card_sold_this_round + 1 WHERE id = ?')->execute([$mateId]);
        // Не вызываем teammateBotSnatchLot — лот ждёт человека.
        return $this->stateFor($pid, $secret);
    }

    /** Купить лот с аукциона (1 монета, 1 покупка за тур). */
    public function buyAuction(int $pid, string $secret, int $lotId): array
    {
        $this->ensureCardMarketSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $r = $this->currentRound($s);
        $flags = $this->flags((int)$s['id']);
        if (empty($flags['card_market'])) {
            throw new RuntimeException('Ещё нет рынка карт');
        }
        if ((int)($me['card_bought_this_round'] ?? 0) >= 1) {
            throw new RuntimeException('Одну карту за тур уже купил');
        }
        $price = (int)$this->cfg['card_trade_price'];
        if ((int)$me['balance'] < $price) {
            throw new RuntimeException('Нужна 1 монетка');
        }
        $this->db->beginTransaction();
        try {
            $lot = $this->db->prepare(
                'SELECT * FROM card_auctions WHERE id = ? AND session_id = ? AND status = "open" FOR UPDATE'
            );
            $lot->execute([$lotId, (int)$s['id']]);
            $lot = $lot->fetch();
            if (!$lot) {
                throw new RuntimeException('Лот уже забрали');
            }
            $sellerId = (int)$lot['seller_id'];
            $cardId = (int)$lot['card_id'];
            if ($sellerId === $pid) {
                throw new RuntimeException('Свою карту с аукциона не купить');
            }
            // Карта уже снята с руки при выставлении — лежит «на витрине».
            $dup = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
            $dup->execute([$pid, $cardId]);
            if ($dup->fetch()) {
                throw new RuntimeException('У тебя уже есть такая карта');
            }
            $this->db->prepare('DELETE FROM player_cards WHERE player_id = ? AND card_id = ?')->execute([$sellerId, $cardId]);
            $this->db->prepare('INSERT INTO player_cards (player_id, card_id) VALUES (?,?)')->execute([$pid, $cardId]);
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ?, card_bought_this_round = 1 WHERE id = ?')
                ->execute([$price, $price, $pid]);
            // card_sold уже учтён при выставлении лота.
            $this->db->prepare('UPDATE session_players SET balance = balance + ? WHERE id = ?')
                ->execute([$price, $sellerId]);
            $this->db->prepare('UPDATE card_auctions SET status = "sold" WHERE id = ?')->execute([$lotId]);
            $listedRound = (int)($lot['round_number'] ?? $s['current_round']);
            $this->tx(
                (int)$s['id'],
                (int)$r['id'],
                $pid,
                'buy_card_auction',
                $price,
                true,
                'lot ' . $lotId . ' from ' . $sellerId . ' card ' . $cardId . ' listed_T' . $listedRound . ' bought_T' . (int)$s['current_round']
            );
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function p2pLoan(int $pid, string $secret, int $toPid): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        $flags = $this->flags((int)$s['id']);
        if (!$flags['p2p_loan']) {
            throw new RuntimeException('Ещё нет дружеского кредита');
        }
        if ($toPid === $pid) {
            throw new RuntimeException('Себе занять нельзя');
        }
        if ((int)$me['p2p_given_this_round'] >= 1) {
            throw new RuntimeException('Один займ другу за тур');
        }
        $amt = (int)$this->cfg['p2p_loan_amount'];
        if ((int)$me['balance'] < $amt) {
            throw new RuntimeException('Нет монеты');
        }
        $to = $this->db->prepare('SELECT id FROM session_players WHERE id = ? AND session_id = ?');
        $to->execute([$toPid, $s['id']]);
        if (!$to->fetch()) {
            throw new RuntimeException('Нет такого игрока');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, p2p_given_this_round = 1 WHERE id = ?')->execute([$amt, $pid]);
            $this->db->prepare('UPDATE session_players SET balance = balance + ? WHERE id = ?')->execute([$amt, $toPid]);
            $this->db->prepare('INSERT INTO p2p_debts (session_id, lender_id, borrower_id, amount) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE amount = amount + VALUES(amount)')
                ->execute([$s['id'], $pid, $toPid, $amt]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'loan_p2p', $amt, false, 'to ' . $toPid);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function p2pRepay(int $pid, string $secret, int $lenderId): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if (!in_array($s['status'], ['playing', 'redeem'], true)) {
            throw new RuntimeException('Сейчас нельзя вернуть долг');
        }
        $d = $this->db->prepare('SELECT * FROM p2p_debts WHERE session_id = ? AND lender_id = ? AND borrower_id = ?');
        $d->execute([$s['id'], $lenderId, $pid]);
        $d = $d->fetch();
        if (!$d || (int)$d['amount'] < 1) {
            throw new RuntimeException('Нет долга этому игроку');
        }
        if ((int)$me['balance'] < 1) {
            throw new RuntimeException('Нет монеты');
        }
        $rid = null;
        if ($s['status'] === 'playing') {
            $rid = (int)$this->currentRound($s)['id'];
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE session_players SET balance = balance - 1 WHERE id = ?')->execute([$pid]);
            $this->db->prepare('UPDATE session_players SET balance = balance + 1 WHERE id = ?')->execute([$lenderId]);
            $this->db->prepare('UPDATE p2p_debts SET amount = amount - 1 WHERE id = ?')->execute([$d['id']]);
            $this->tx((int)$s['id'], $rid, $pid, 'repay_p2p', 1, false, 'to ' . $lenderId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function deposit(int $pid, string $secret): array
    {
        $this->ensureDepositSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        $flags = $this->flags((int)$s['id']);
        if (!$flags['deposit']) {
            throw new RuntimeException('Ещё нет правила вклада');
        }
        // Один вклад за тур; каждый следующий тур можно снова — единицы копятся до конца катки.
        if ((int)($me['deposits_this_round'] ?? 0) >= 1) {
            throw new RuntimeException('Один вклад за тур — следующий тур снова можно');
        }
        $need = (int)$this->cfg['deposit_in'];
        if ((int)$me['balance'] < $need) {
            throw new RuntimeException('Нужно 5 золотых');
        }
        $units = (int)$me['deposited'];
        $this->db->beginTransaction();
        try {
            // Вклад — не трата: отложили 5, в конце каждая единица вернётся как 6.
            $this->db->prepare(
                'UPDATE session_players SET balance = balance - ?, deposited = deposited + 1, deposits_this_round = 1 WHERE id = ?'
            )->execute([$need, $pid]);
            $this->tx(
                (int)$s['id'],
                (int)$r['id'],
                $pid,
                'deposit_bank',
                $need,
                false,
                '5→6 ×' . ($units + 1) . ' в конце'
            );
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    public function createTeam(int $pid, string $secret, string $name): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        $flags = $this->flags((int)$s['id']);
        if (!$flags['teams']) {
            throw new RuntimeException('Команды ещё не открыты');
        }
        if ($me['team_id']) {
            throw new RuntimeException('Ты уже в команде');
        }
        // Набор бесплатный; 2 монетки капитана — при «Завершить создание».
        $name = $this->cleanName($name);
        $this->db->prepare('INSERT INTO teams (session_id, name, captain_id, status, created_round) VALUES (?,?,?,"forming",?)')
            ->execute([$s['id'], $name, $pid, $s['current_round']]);
        $tid = (int)$this->db->lastInsertId();
        $this->db->prepare('UPDATE session_players SET team_id = ? WHERE id = ?')->execute([$tid, $pid]);
        $this->tx((int)$s['id'], (int)$r['id'], $pid, 'team_draft', 0, false, $name);
        return $this->stateFor($pid, $secret);
    }

    public function inviteTeam(int $pid, string $secret, int $toPid, ?int $replacePid = null): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $this->thisPlayingRound($s);
        if (!$me['team_id']) {
            throw new RuntimeException('Сначала начни набор — укажи имя команды');
        }
        $t = $this->db->query('SELECT * FROM teams WHERE id = ' . (int)$me['team_id'])->fetch();
        if (!$t || (int)$t['captain_id'] !== $pid || $t['status'] !== 'forming') {
            throw new RuntimeException('Инвайт может капитан формирующейся команды');
        }
        $accepted = (int)$this->db->query(
            'SELECT COUNT(*) FROM team_invites WHERE team_id = ' . (int)$t['id'] . ' AND status = "accepted"'
        )->fetchColumn();
        if ($accepted >= 2) {
            if (!$replacePid) {
                throw new RuntimeException('Уже двое приняли — укажи, кого выкинуть, или сними крестиком в составе');
            }
            $this->kickTeamMemberInternal((int)$t['id'], $pid, $replacePid);
        }
        $to = $this->db->prepare('SELECT * FROM session_players WHERE id = ? AND session_id = ?');
        $to->execute([$toPid, $s['id']]);
        $to = $to->fetch();
        if (!$to || $to['team_id']) {
            throw new RuntimeException('Игрок недоступен');
        }
        $this->db->prepare('INSERT INTO team_invites (team_id, player_id, status) VALUES (?,?, "pending") ON DUPLICATE KEY UPDATE status = "pending"')
            ->execute([$t['id'], $toPid]);
        if (!empty($to['is_bot'])) {
            $this->botAnswerTeamInvite($to, (int)$t['id']);
        }
        return $this->stateFor($pid, $secret);
    }

    public function kickTeamMember(int $pid, string $secret, int $memberPid): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $this->thisPlayingRound($s);
        if (!$me['team_id']) {
            throw new RuntimeException('Нет команды');
        }
        $t = $this->db->query('SELECT * FROM teams WHERE id = ' . (int)$me['team_id'])->fetch();
        if (!$t || (int)$t['captain_id'] !== $pid || $t['status'] !== 'forming') {
            throw new RuntimeException('Выкинуть можно только из набора');
        }
        $this->kickTeamMemberInternal((int)$t['id'], $pid, $memberPid);
        return $this->stateFor($pid, $secret);
    }

    public function finalizeTeam(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        if (!$me['team_id']) {
            throw new RuntimeException('Сначала набери команду');
        }
        $t = $this->db->query('SELECT * FROM teams WHERE id = ' . (int)$me['team_id'])->fetch();
        if (!$t || (int)$t['captain_id'] !== $pid || $t['status'] !== 'forming') {
            throw new RuntimeException('Завершить может капитан набора');
        }
        $capFee = (int)$this->cfg['team_captain_fee'];
        $memFee = (int)$this->cfg['team_member_fee'];
        if ((int)$me['balance'] < $capFee) {
            throw new RuntimeException(
                "Нужно {$capFee} монетки у капитана, у тебя " . (int)$me['balance']
                . '. Займи по векселю — и заверши создание.'
            );
        }
        // Максимум трое (капитан + до 2), можно завершить и с меньшим составом.
        $members = $this->db->query(
            'SELECT sp.* FROM session_players sp
             JOIN team_invites i ON i.player_id = sp.id
             WHERE i.team_id = ' . (int)$t['id'] . ' AND i.status = "accepted" LIMIT 2'
        )->fetchAll();
        foreach ($members as $m) {
            if ((int)$m['balance'] < $memFee) {
                throw new RuntimeException($m['name'] . ': нужна 1 монетка взноса');
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ? WHERE id = ?')
                ->execute([$capFee, $capFee, $pid]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'team_fee', $capFee, true, 'капитан · ' . $t['name']);
            foreach ($members as $m) {
                $this->db->prepare('UPDATE session_players SET balance = balance - ?, spend = spend + ? WHERE id = ?')
                    ->execute([$memFee, $memFee, $m['id']]);
                $this->tx((int)$s['id'], (int)$r['id'], (int)$m['id'], 'team_fee', $memFee, true, 'участник');
            }
            $this->db->prepare('UPDATE team_invites SET status = "expired" WHERE team_id = ? AND status = "pending"')
                ->execute([$t['id']]);
            $this->db->prepare('UPDATE teams SET status = "active" WHERE id = ?')->execute([$t['id']]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    private function kickTeamMemberInternal(int $teamId, int $captainPid, int $memberPid): void
    {
        if ($memberPid <= 0) {
            throw new RuntimeException('Не указан игрок');
        }
        if ($memberPid === $captainPid) {
            throw new RuntimeException('Капитана выкинуть нельзя');
        }
        $onTeam = $this->db->prepare('SELECT id FROM session_players WHERE id = ? AND team_id = ?');
        $onTeam->execute([$memberPid, $teamId]);
        $hasInvite = $this->db->prepare(
            'SELECT id FROM team_invites WHERE team_id = ? AND player_id = ? AND status IN ("accepted","pending")'
        );
        $hasInvite->execute([$teamId, $memberPid]);
        if (!$onTeam->fetch() && !$hasInvite->fetch()) {
            throw new RuntimeException('Этого игрока нет в составе набора');
        }
        $this->db->prepare('UPDATE team_invites SET status = "declined" WHERE team_id = ? AND player_id = ? AND status IN ("accepted","pending")')
            ->execute([$teamId, $memberPid]);
        $this->db->prepare('UPDATE session_players SET team_id = NULL WHERE id = ? AND team_id = ?')
            ->execute([$memberPid, $teamId]);
    }

    public function declineTeam(int $pid, string $secret, int $teamId): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $this->thisPlayingRound($s);
        $inv = $this->db->prepare('SELECT * FROM team_invites WHERE team_id = ? AND player_id = ? AND status = "pending"');
        $inv->execute([$teamId, $pid]);
        if (!$inv->fetch()) {
            throw new RuntimeException('Нет приглашения');
        }
        $this->db->prepare('UPDATE team_invites SET status = "declined" WHERE team_id = ? AND player_id = ?')
            ->execute([$teamId, $pid]);
        return $this->stateFor($pid, $secret);
    }

    public function acceptTeam(int $pid, string $secret, int $teamId): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->thisPlayingRound($s);
        if ($me['team_id']) {
            throw new RuntimeException('Ты уже в команде');
        }
        $t = $this->db->prepare('SELECT * FROM teams WHERE id = ? AND session_id = ?');
        $t->execute([$teamId, $s['id']]);
        $t = $t->fetch();
        if (!$t || $t['status'] !== 'forming') {
            throw new RuntimeException('Команда недоступна');
        }
        $inv = $this->db->prepare('SELECT * FROM team_invites WHERE team_id = ? AND player_id = ? AND status = "pending"');
        $inv->execute([$teamId, $pid]);
        if (!$inv->fetch()) {
            throw new RuntimeException('Нет приглашения');
        }
        $memFee = (int)$this->cfg['team_member_fee'];
        if ((int)$me['balance'] < $memFee) {
            throw new RuntimeException(
                "Чтобы войти в команду, нужна {$memFee} монетка взноса, у тебя " . (int)$me['balance']
                . '. Займи по векселю или заработай — и прими снова.'
            );
        }
        $acceptedAlready = (int)$this->db->query('SELECT COUNT(*) FROM team_invites WHERE team_id = ' . $teamId . ' AND status = "accepted"')->fetchColumn();
        if ($acceptedAlready >= 2) {
            throw new RuntimeException('В наборе уже двое — капитан должен кого-то выкинуть');
        }
        $this->db->prepare('UPDATE team_invites SET status = "accepted" WHERE team_id = ? AND player_id = ?')->execute([$teamId, $pid]);
        $this->db->prepare('UPDATE session_players SET team_id = ? WHERE id = ?')->execute([$teamId, $pid]);
        return $this->stateFor($pid, $secret);
    }

    public function hostEnd(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $this->enterRedeem((int)$me['session_id']);
        return $this->stateFor($pid, $secret);
    }

    public function redeem(int $pid, string $secret, ?int $voucherId = null): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'redeem' && $s['status'] !== 'playing') {
            throw new RuntimeException('Выкуп недоступен');
        }
        if ($voucherId !== null) {
            $v = $this->db->prepare('SELECT * FROM vouchers WHERE id = ? AND player_id = ? AND status = "used"');
            $v->execute([$voucherId, $pid]);
            $v = $v->fetch();
            if (!$v) {
                throw new RuntimeException('Нет такого векселя');
            }
            $need = (int)$v['loaned_amount'];
            if ($need < 1) {
                throw new RuntimeException('Этот вексель уже без долга');
            }
            if ((int)$me['balance'] < $need) {
                throw new RuntimeException("Нужно {$need} монет на руках");
            }
            $this->db->beginTransaction();
            try {
                $this->db->prepare('UPDATE session_players SET balance = balance - ? WHERE id = ?')->execute([$need, $pid]);
                $this->db->prepare('UPDATE vouchers SET status = "redeemed", loaned_amount = 0 WHERE id = ?')->execute([$voucherId]);
                $this->tx((int)$s['id'], null, $pid, 'redeem_voucher', $need, false, 'voucher ' . $voucherId);
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            return $this->stateFor($pid, $secret);
        }
        $this->payDownVouchers($pid, (int)$me['balance'], (int)$s['id']);
        return $this->stateFor($pid, $secret);
    }

    /**
     * Гасим used-векселя с баланса: полный выкуп → redeemed, частичный → leftover.
     * @return int сколько монет осталось на руках
     */
    private function payDownVouchers(int $pid, int $balance, int $sid): int
    {
        $vs = $this->db->prepare(
            'SELECT * FROM vouchers WHERE player_id = ? AND status = "used" AND loaned_amount > 0 ORDER BY loaned_amount ASC, id ASC'
        );
        $vs->execute([$pid]);
        $left = max(0, $balance);
        foreach ($vs->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $need = (int)$v['loaned_amount'];
            $pay = min($left, $need);
            if ($pay <= 0) {
                $this->db->prepare('UPDATE vouchers SET status = "leftover" WHERE id = ?')->execute([(int)$v['id']]);
                continue;
            }
            $left -= $pay;
            $st = $pay >= $need ? 'redeemed' : 'leftover';
            $this->db->prepare('UPDATE vouchers SET status = ?, loaned_amount = loaned_amount - ? WHERE id = ?')
                ->execute([$st, $pay, (int)$v['id']]);
            $this->tx($sid, null, $pid, 'redeem_voucher', $pay, false, $st);
        }
        // Остальные used без долга тоже закрываем как leftover/redeemed не трогаем — уже 0.
        $this->db->prepare('UPDATE session_players SET balance = ? WHERE id = ?')->execute([$left, $pid]);
        return $left;
    }

    /** Боты в конце катки автоматически гасят векселя с того, что есть на руках. */
    private function botsRedeemVouchers(int $sid): void
    {
        $bots = $this->db->query(
            'SELECT id, balance FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bots as $bot) {
            $this->payDownVouchers((int)$bot['id'], (int)$bot['balance'], $sid);
        }
    }

    public function stateFor(int $pid, string $secret): array
    {
        $this->ensureDepositSchema();
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $this->assignBotCast((int)$s['id']);
        if ($s['status'] === 'playing') {
            $r = $this->currentRound($s);
            $this->tick($s, $r);
            $s = $this->session((int)$s['id']);
            if ($s['status'] === 'playing' && !$this->runningBots && $this->botsAuto($s)) {
                $this->runBots((int)$s['id'], 1, false);
                $s = $this->session((int)$s['id']);
            }
            $me = $this->auth($pid, $secret);
        }
        $flags = $this->flags((int)$s['id']);
        $activeRules = $this->activeRules((int)$s['id']);
        $players = $this->db->prepare('SELECT sp.id, sp.name, sp.drink_tag, sp.token, sp.is_host, sp.balance, sp.spend, sp.points_top, sp.points_volume, sp.is_bot, sp.bot_type, sp.team_id, sp.deposited, sp.card_sold_this_round, t.name AS team_name FROM session_players sp LEFT JOIN teams t ON t.id = sp.team_id AND t.status = "active" WHERE sp.session_id = ? ORDER BY sp.token');
        $players->execute([$s['id']]);
        $players = $players->fetchAll();
        $debtByPid = $this->sessionDebtsByPlayer((int)$s['id']);
        $tokensReady = $s['status'] !== 'lobby';
        foreach ($players as &$p) {
            $tok = (int)$p['token'];
            $p['id'] = (int)$p['id'];
            $p['token_ready'] = $tokensReady;
            if ($tokensReady) {
                $p['side'] = ($tok % 2 === 0) ? 'white' : 'red';
            } else {
                $p['token'] = null;
                $p['side'] = null;
            }
            $p['balance'] = (int)$p['balance'];
            $p['spend'] = (int)$p['spend'];
            $p['debt'] = (int)($debtByPid[$p['id']] ?? 0);
            $p['card_sold_this_round'] = (int)($p['card_sold_this_round'] ?? 0);
            $p['is_bot'] = (bool)$p['is_bot'];
            $p['deposited'] = (int)$p['deposited']; // число активных вкладов (каждый 5→6 в конце)
            $cast = $p['is_bot'] ? Bots::byName((string)$p['name']) : null;
            $p['bio'] = $cast['bio'] ?? null;
            $p['bot_archetype'] = $cast
                ? (Bots::TYPES[$cast['type']]['name'] ?? $cast['type'])
                : (($p['is_bot'] && !empty($p['bot_type']))
                    ? (Bots::profile((string)$p['bot_type'])['name'] ?? null)
                    : null);
        }
        unset($p);

        $round = null;
        $hand = [];
        $board = [];
        $situation = null;
        $hide = false;
        if ((int)$s['current_round'] > 0) {
            $round = $this->currentRound($s);
            $hs = $this->db->prepare('SELECT c.id, c.title, c.body, c.image_path AS image, c.pack_id, c.art_id FROM player_cards pc JOIN association_cards c ON c.id = pc.card_id WHERE pc.player_id = ? ORDER BY c.id');
            $hs->execute([$pid]);
            $hand = $hs->fetchAll();
            if ($round['situation_id']) {
                $st = $this->db->prepare('SELECT id, body FROM situation_cards WHERE id = ?');
                $st->execute([$round['situation_id']]);
                $situation = $st->fetch() ?: null;
            }
            $hide = !empty($flags['hide_owners']) && $round['phase'] === 'bet';
            $bs = $this->db->prepare(
                'SELECT bs.slot_num, bs.pile, bs.card_id, bs.player_id, c.title, c.body, c.image_path AS image, c.pack_id, c.art_id,
                        p.token, p.name, p.team_id
                 FROM board_slots bs
                 JOIN association_cards c ON c.id = bs.card_id
                 JOIN session_players p ON p.id = bs.player_id
                 WHERE bs.round_id = ? ORDER BY bs.slot_num'
            );
            $bs->execute([$round['id']]);
            $bettersBySlot = [];
            $bq = $this->db->prepare(
                'SELECT b.slot_num, b.amount, p.token, p.name, p.id AS player_id, p.team_id
                 FROM bets b JOIN session_players p ON p.id = b.player_id
                 WHERE b.round_id = ? ORDER BY b.id'
            );
            $bq->execute([$round['id']]);
            foreach ($bq->fetchAll() as $b) {
                $sn = (int)$b['slot_num'];
                if (!isset($bettersBySlot[$sn])) {
                    $bettersBySlot[$sn] = [];
                }
                $key = (int)$b['player_id'];
                if (!isset($bettersBySlot[$sn][$key])) {
                    if ($hide) {
                        // Инкогнито: без токена/имени/стороны — только факт ставки.
                        $bettersBySlot[$sn][$key] = [
                            'amount' => 0,
                            'anon' => true,
                        ];
                    } else {
                        $bettersBySlot[$sn][$key] = [
                            'token' => (int)$b['token'],
                            'name' => $b['name'],
                            'amount' => 0,
                            'side' => ((int)$b['token'] % 2 === 0) ? 'white' : 'red',
                            'team_id' => $b['team_id'] ? (int)$b['team_id'] : null,
                        ];
                    }
                }
                $bettersBySlot[$sn][$key]['amount'] += (int)$b['amount'];
            }
            foreach ($bs->fetchAll() as $row) {
                $sn = (int)$row['slot_num'];
                $slotBetters = array_values($bettersBySlot[$sn] ?? []);
                if ($hide && count($slotBetters) > 1) {
                    shuffle($slotBetters);
                }
                $item = [
                    'slot' => $sn,
                    'pile' => (int)$row['pile'],
                    'title' => $row['title'],
                    'body' => $row['body'],
                    'image' => $row['image'],
                    'mine' => (int)$row['player_id'] === $pid,
                    'betters' => $slotBetters,
                ];
                if (!$hide || $round['phase'] === 'settle' || (int)$row['player_id'] === $pid) {
                    $item['owner_token'] = (int)$row['token'];
                    $item['owner_name'] = $row['name'];
                    $item['owner_team_id'] = $row['team_id'] ? (int)$row['team_id'] : null;
                }
                $board[] = $item;
            }
        }

        $tx = $this->db->prepare(
            'SELECT t.type, t.amount, t.spend, t.meta, t.created_at,
                    p.token AS player_token, p.name AS player_name, p.is_bot AS player_is_bot
             FROM transactions t
             LEFT JOIN session_players p ON p.id = t.player_id
             WHERE t.session_id = ?
             ORDER BY t.id DESC LIMIT 80'
        );
        $tx->execute([$s['id']]);
        $ledgerRows = $tx->fetchAll();
        // Пока ставки инкогнито — в гроссбухе не светим, кто поставил.
        if ($hide) {
            foreach ($ledgerRows as &$trow) {
                if (in_array((string)$trow['type'], ['bet', 'bet_cancel'], true)) {
                    $trow['player_token'] = null;
                    $trow['player_name'] = null;
                    $trow['player_is_bot'] = null;
                }
            }
            unset($trow);
        }

        $vouchers = $this->db->prepare('SELECT id, status, loan_limit, loaned_amount FROM vouchers WHERE player_id = ?');
        $vouchers->execute([$pid]);

        $betTotal = $round ? $this->betTotal((int)$round['id'], $pid) : 0;
        $myBets = [];
        if ($round) {
            $mb = $this->db->prepare('SELECT slot_num, amount FROM bets WHERE round_id = ? AND player_id = ? ORDER BY id');
            $mb->execute([(int)$round['id'], $pid]);
            foreach ($mb->fetchAll() as $row) {
                $myBets[] = ['slot' => (int)$row['slot_num'], 'amount' => (int)$row['amount']];
            }
        }
        $ruleCard = ($round && $round['rule_code']) ? Rules::card((string)$round['rule_code']) : null;

        $teamsOut = [];
        $tq = $this->db->prepare('SELECT * FROM teams WHERE session_id = ?');
        $tq->execute([$s['id']]);
        foreach ($tq->fetchAll() as $tm) {
            $mem = $this->db->prepare('SELECT id, name, token, spend, balance FROM session_players WHERE team_id = ?');
            $mem->execute([$tm['id']]);
            $members = $mem->fetchAll();
            $spendSum = 0;
            $debtSum = 0;
            $goldSum = 0;
            foreach ($members as &$m) {
                $m['id'] = (int)$m['id'];
                $m['token'] = (int)$m['token'];
                $m['spend'] = (int)$m['spend'];
                $m['balance'] = (int)$m['balance'];
                $m['debt'] = (int)($debtByPid[$m['id']] ?? 0);
                $spendSum += $m['spend'];
                $debtSum += $m['debt'];
                $goldSum += $m['balance'];
            }
            unset($m);
            $teamsOut[] = [
                'id' => (int)$tm['id'],
                'name' => $tm['name'],
                'status' => $tm['status'],
                'captain_id' => (int)$tm['captain_id'],
                'spend' => $spendSum,
                'balance' => $goldSum,
                'debt' => $debtSum,
                'members' => $members,
            ];
        }

        $iq = $this->db->prepare('SELECT i.id, i.team_id, i.status, t.name AS team_name, p.name AS captain_name FROM team_invites i JOIN teams t ON t.id = i.team_id JOIN session_players p ON p.id = t.captain_id WHERE i.player_id = ? AND i.status = "pending" AND t.status = "forming"');
        $iq->execute([$pid]);

        $teamInvitesOut = [];
        if (!empty($me['team_id'])) {
            $oq = $this->db->prepare(
                'SELECT i.status, p.id AS player_id, p.name, p.token, p.is_bot
                 FROM team_invites i
                 JOIN session_players p ON p.id = i.player_id
                 WHERE i.team_id = ?
                 ORDER BY i.id DESC'
            );
            $oq->execute([(int)$me['team_id']]);
            foreach ($oq->fetchAll() as $row) {
                $teamInvitesOut[] = [
                    'player_id' => (int)$row['player_id'],
                    'name' => $row['name'],
                    'token' => (int)$row['token'],
                    'status' => $row['status'],
                    'is_bot' => (bool)$row['is_bot'],
                ];
            }
        }

        $owed = $this->db->prepare('SELECT d.lender_id, d.amount, p.name, p.token FROM p2p_debts d JOIN session_players p ON p.id = d.lender_id WHERE d.session_id = ? AND d.borrower_id = ? AND d.amount > 0');
        $owed->execute([$s['id'], $pid]);
        $lent = $this->db->prepare('SELECT d.borrower_id, d.amount, p.name, p.token FROM p2p_debts d JOIN session_players p ON p.id = d.borrower_id WHERE d.session_id = ? AND d.lender_id = ? AND d.amount > 0');
        $lent->execute([$s['id'], $pid]);

        return [
            'me' => [
                'id' => (int)$me['id'],
                'secret' => $me['secret'],
                'name' => $me['name'],
                'token' => $tokensReady ? (int)$me['token'] : null,
                'token_ready' => $tokensReady,
                'side' => $tokensReady ? (((int)$me['token'] % 2 === 0) ? 'white' : 'red') : null,
                'drink_tag' => $me['drink_tag'],
                'is_host' => (bool)$me['is_host'],
                'balance' => (int)$me['balance'],
                'spend' => (int)$me['spend'],
                'debt' => (int)($debtByPid[(int)$me['id']] ?? 0),
                'points_top' => (int)$me['points_top'],
                'points_volume' => (int)$me['points_volume'],
                'laid' => (bool)$me['laid'],
                'bet_done' => (bool)$me['bet_done'],
                'ready' => (bool)$me['ready'],
                'team_id' => $me['team_id'] ? (int)$me['team_id'] : null,
                'deposited' => (int)$me['deposited'], // число активных вкладов
                'deposits_this_round' => (int)($me['deposits_this_round'] ?? 0),
                'card_bought_this_round' => (int)($me['card_bought_this_round'] ?? 0),
                'card_sold_this_round' => (int)($me['card_sold_this_round'] ?? 0),
                'voucher_buys_this_round' => (int)($me['voucher_buys_this_round'] ?? 0),
                'voucher_sold_this_round' => (int)($me['voucher_sold_this_round'] ?? 0),
                'loans_this_round' => (int)($me['loans_this_round'] ?? 0),
                'bank_card_this_round' => (int)($me['bank_card_this_round'] ?? 0),
                'bet_total' => $betTotal,
                'bet_left' => max(0, (int)$flags['bet_total_cap'] - $betTotal),
                'my_bets' => $myBets,
                'vouchers' => $vouchers->fetchAll(),
                'invites' => $iq->fetchAll(),
                'team_invites_out' => $teamInvitesOut,
                'debts_owed' => $owed->fetchAll(),
                'debts_lent' => $lent->fetchAll(),
            ],
            'session' => [
                'code' => $s['code'],
                'status' => $s['status'],
                'current_round' => (int)$s['current_round'],
                'max_rounds' => (int)$s['max_rounds'],
                'loan_limit' => (int)$s['loan_limit'],
                'pack_id' => $s['pack_id'] ?? 'ink-yard',
                'target_players' => (int)($s['target_players'] ?? 6),
                'bots_auto' => $this->botsAuto($s),
                'token_buy_rub' => (int)($this->cfg['token_buy_rub'] ?? 7000),
            ],
            'flags' => $flags,
            'rules' => $activeRules,
            'teams' => $teamsOut,
            'round' => $round ? $this->roundPublic($round, $ruleCard, (int)$s['max_rounds']) : null,
            'situation' => $situation,
            'hand' => $hand,
            'board' => $board,
            'players' => $players,
            'ledger' => $ledgerRows,
            'card_auctions' => $this->openCardAuctions((int)$s['id']),
            'voucher_auctions' => $this->openVoucherAuctions((int)$s['id']),
            'bots_cast' => !empty($me['is_host']) ? Bots::catalog() : null,
            'settle' => ($round && $round['phase'] === 'settle')
                ? $this->settleView((int)$round['id'], $pid)
                : null,
            'bot_spotlight' => $this->botSpotlight ?? $this->readBotSpotlight((int)$s['id']),
            'communique_ready' => in_array((string)$s['status'], ['redeem', 'finished'], true),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function openCardAuctions(int $sid): array
    {
        $this->ensureCardMarketSchema();
        $q = $this->db->prepare(
            'SELECT a.id, a.card_id, a.price, a.seller_id, a.round_number,
                    sp.token AS seller_token, sp.name AS seller_name, sp.team_id AS seller_team_id,
                    c.title AS card_title, c.image_path AS card_image
             FROM card_auctions a
             JOIN session_players sp ON sp.id = a.seller_id
             JOIN association_cards c ON c.id = a.card_id
             WHERE a.session_id = ? AND a.status = "open"
             ORDER BY a.id ASC'
        );
        $q->execute([$sid]);
        return $q->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    private function openVoucherAuctions(int $sid): array
    {
        $this->ensureVoucherAuctionSchema();
        $q = $this->db->prepare(
            'SELECT a.id, a.voucher_id, a.price, a.seller_id, a.round_number,
                    sp.token AS seller_token, sp.name AS seller_name, sp.team_id AS seller_team_id,
                    v.loan_limit
             FROM voucher_auctions a
             JOIN session_players sp ON sp.id = a.seller_id
             JOIN vouchers v ON v.id = a.voucher_id
             WHERE a.session_id = ? AND a.status = "open"
             ORDER BY a.id ASC'
        );
        $q->execute([$sid]);
        return $q->fetchAll();
    }

    private function ensureVoucherAuctionSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS voucher_auctions (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              session_id INT UNSIGNED NOT NULL,
              seller_id INT UNSIGNED NOT NULL,
              voucher_id INT UNSIGNED NOT NULL,
              price TINYINT UNSIGNED NOT NULL DEFAULT 1,
              status ENUM("open","sold","expired","cancelled") NOT NULL DEFAULT "open",
              round_number TINYINT UNSIGNED NOT NULL DEFAULT 1,
              KEY idx_va_session (session_id, status),
              CONSTRAINT fk_va_session FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $done = true;
    }

    private function settleView(int $rid, int $pid): array
    {
        $payouts = $this->db->prepare(
            'SELECT t.amount, t.meta, p.token, p.name, p.is_bot
             FROM transactions t
             JOIN session_players p ON p.id = t.player_id
             WHERE t.round_id = ? AND t.type = "payout"
             ORDER BY t.amount DESC, p.token'
        );
        $payouts->execute([$rid]);
        $rows = [];
        foreach ($payouts->fetchAll() as $row) {
            $slot = null;
            if (preg_match('/slot\s+(\d+)/', (string)$row['meta'], $m)) {
                $slot = (int)$m[1];
            }
            $tok = (int)$row['token'];
            $rows[] = [
                'token' => $tok,
                'name' => $row['name'],
                'gold' => (int)$row['amount'],
                'slot' => $slot,
                'side' => ($tok % 2 === 0) ? 'white' : 'red',
                'is_bot' => (bool)$row['is_bot'],
            ];
        }
        $humans = (int)$this->db->query(
            'SELECT COUNT(*) FROM session_players sp
             JOIN rounds r ON r.session_id = sp.session_id
             WHERE r.id = ' . $rid . ' AND sp.is_bot = 0'
        )->fetchColumn();
        $ackedHumans = (int)$this->db->query(
            'SELECT COUNT(*) FROM round_acks a
             JOIN session_players p ON p.id = a.player_id
             WHERE a.round_id = ' . $rid . ' AND p.is_bot = 0'
        )->fetchColumn();
        $mine = $this->db->prepare('SELECT choice FROM round_acks WHERE round_id = ? AND player_id = ?');
        $mine->execute([$rid, $pid]);
        $my = $mine->fetchColumn();
        return [
            'payouts' => $rows,
            'me_acked' => $my !== false && $my !== null,
            'me_choice' => $my ?: null,
            'acks_humans' => $ackedHumans,
            'humans' => $humans,
        ];
    }

    private function openRound(int $sid, int $num): void
    {
        $this->ensureCardMarketSchema();
        $lay = $num % 2 === 1 ? 'white' : 'red';
        $bet = $lay === 'white' ? 'red' : 'white';
        $sit = (int)$this->db->query('SELECT id FROM situation_cards ORDER BY RAND() LIMIT 1')->fetchColumn();
        $rules = Rules::forRound($num);
        $primary = $rules[0] ?? null;
        if ($rules) {
            $ins = $this->db->prepare('INSERT IGNORE INTO session_rules (session_id, rule_code, round_number) VALUES (?,?,?)');
            foreach ($rules as $code) {
                $ins->execute([$sid, $code, $num]);
                if ($code === 'rule_loan_limit_5') {
                    $this->db->prepare('UPDATE game_sessions SET loan_limit = 5 WHERE id = ?')->execute([$sid]);
                }
            }
        }
        $now = time();
        $this->db->prepare('INSERT INTO rounds (session_id, number, phase, laying_side, betting_side, situation_id, rule_code, lay_ends_at) VALUES (?,?, "lay", ?,?,?,?, FROM_UNIXTIME(?))')
            ->execute([$sid, $num, $lay, $bet, $sit, $primary, $now + $this->cfg['lay_seconds']]);
        $this->ensureDepositSchema();
        $this->db->prepare('UPDATE session_players SET ready = 0, laid = 0, bet_done = 0, loans_this_round = 0, voucher_buys_this_round = 0, p2p_given_this_round = 0, card_sold_this_round = 0, card_bought_this_round = 0, bank_card_this_round = 0, voucher_sold_this_round = 0, deposits_this_round = 0 WHERE session_id = ?')->execute([$sid]);
        // Открытые лоты аукциона переносятся на следующий тур (не expire).
    }

    private function tick(array $s, array $r): void
    {
        if ($s['status'] !== 'playing') {
            return;
        }
        // Таймеры фазы всегда закрывают этап (и за живым столом, и с ботами).
        $this->ensureRoundSettleSchema();
        if ($r['phase'] === 'lay' && $r['lay_ends_at'] && strtotime((string)$r['lay_ends_at']) <= time()) {
            $this->closeLay((int)$s['id'], (int)$r['id']);
        } elseif ($r['phase'] === 'bet' && $r['bet_ends_at'] && strtotime((string)$r['bet_ends_at']) <= time()) {
            $this->settle((int)$s['id'], (int)$r['id']);
        } elseif ($r['phase'] === 'settle') {
            // Уже открытый итог без дедлайна — мягко ставим 3 мин, катку не трогаем.
            if (empty($r['settle_ends_at'])) {
                $until = time() + (int)($this->cfg['settle_seconds'] ?? 180);
                $this->db->prepare(
                    'UPDATE rounds SET settle_ends_at = FROM_UNIXTIME(?) WHERE id = ? AND settle_ends_at IS NULL'
                )->execute([$until, (int)$r['id']]);
            } elseif (strtotime((string)$r['settle_ends_at']) <= time()) {
                $this->maybeAdvanceAfterSettle((int)$s['id'], (int)$r['id'], true);
            }
        }
    }

    /** Колонка settle_ends_at — без пересоздания столов. */
    private function ensureRoundSettleSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $col = $this->db->query("SHOW COLUMNS FROM rounds LIKE 'settle_ends_at'")->fetch();
        if (!$col) {
            $this->db->exec('ALTER TABLE rounds ADD COLUMN settle_ends_at DATETIME NULL AFTER bet_ends_at');
        }
        $done = true;
    }

    /**
     * Хост: добавить время к текущей фазе (lay / bet).
     * @param int $seconds 60|180|300|600
     */
    public function extendPhase(int $pid, string $secret, int $seconds): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $allowed = [60, 180, 300, 600];
        if (!in_array($seconds, $allowed, true)) {
            throw new RuntimeException('Можно +1 / +3 / +5 / +10 минут');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Игра не идёт');
        }
        $r = $this->currentRound($s);
        $phase = (string)$r['phase'];
        $this->ensureRoundSettleSchema();
        if ($phase === 'lay') {
            $base = $r['lay_ends_at'] ? strtotime((string)$r['lay_ends_at']) : time();
            $until = max($base, time()) + $seconds;
            $this->db->prepare('UPDATE rounds SET lay_ends_at = FROM_UNIXTIME(?) WHERE id = ?')
                ->execute([$until, (int)$r['id']]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'extend_phase', $seconds, false, 'lay +' . ($seconds / 60) . 'm');
        } elseif ($phase === 'bet') {
            $base = $r['bet_ends_at'] ? strtotime((string)$r['bet_ends_at']) : time();
            $until = max($base, time()) + $seconds;
            $this->db->prepare('UPDATE rounds SET bet_ends_at = FROM_UNIXTIME(?) WHERE id = ?')
                ->execute([$until, (int)$r['id']]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'extend_phase', $seconds, false, 'bet +' . ($seconds / 60) . 'm');
        } elseif ($phase === 'settle') {
            $base = !empty($r['settle_ends_at']) ? strtotime((string)$r['settle_ends_at']) : time();
            $until = max($base, time()) + $seconds;
            $this->db->prepare('UPDATE rounds SET settle_ends_at = FROM_UNIXTIME(?) WHERE id = ?')
                ->execute([$until, (int)$r['id']]);
            $this->tx((int)$s['id'], (int)$r['id'], $pid, 'extend_phase', $seconds, false, 'settle +' . ($seconds / 60) . 'm');
        } else {
            throw new RuntimeException('Продление только на выкладке, ставках или итоге');
        }
        return $this->stateFor($pid, $secret);
    }

    private function botsAuto(array $s): bool
    {
        return !isset($s['bots_auto']) || (int)$s['bots_auto'] === 1;
    }

    /** Хост: автоботы вкл/выкл (для пошагового прогона со мной). */
    public function setBotsAuto(int $pid, string $secret, bool $on): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $this->db->prepare('UPDATE game_sessions SET bots_auto = ? WHERE id = ?')
            ->execute([$on ? 1 : 0, (int)$me['session_id']]);
        return $this->stateFor($pid, $secret);
    }

    /**
     * Хост: ровно один бот делает ход (выкладка или ставка).
     * Для пошагового прогона: «следующий бот».
     */
    public function tickBots(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Игра не идёт');
        }
        // Сначала волна команд (после людей), потом обычный шаг выкладки/ставки.
        $who = null;
        $flags = $this->flags((int)$s['id']);
        if (!empty($flags['teams'])) {
            $who = $this->waveBotTeams((int)$s['id']);
        }
        if (!$who) {
            $who = $this->runBots((int)$s['id'], 1, true);
        }
        $state = $this->stateFor($pid, $secret);
        $state['bot_tick'] = $who;
        return $state;
    }

    /**
     * Хост: откат текущего тура к выкладке — карты со стенда в руки, ставки возвращены.
     * Для пошагового теста, не ломает общую схему катки.
     */
    public function rewindRound(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $s = $this->session((int)$me['session_id']);
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Откат только в игре');
        }
        $r = $this->currentRound($s);
        $rid = (int)$r['id'];
        $sid = (int)$s['id'];

        $this->db->beginTransaction();
        try {
            $bets = $this->db->query('SELECT player_id, amount FROM bets WHERE round_id = ' . $rid)->fetchAll();
            foreach ($bets as $b) {
                $this->db->prepare('UPDATE session_players SET balance = balance + ?, spend = GREATEST(0, spend - ?) WHERE id = ?')
                    ->execute([(int)$b['amount'], (int)$b['amount'], (int)$b['player_id']]);
            }
            $this->db->prepare('DELETE FROM bets WHERE round_id = ?')->execute([$rid]);

            $slots = $this->db->query('SELECT card_id, player_id FROM board_slots WHERE round_id = ' . $rid)->fetchAll();
            $ins = $this->db->prepare('INSERT IGNORE INTO player_cards (player_id, card_id) VALUES (?,?)');
            foreach ($slots as $slot) {
                $ins->execute([(int)$slot['player_id'], (int)$slot['card_id']]);
            }
            $this->db->prepare('DELETE FROM board_slots WHERE round_id = ?')->execute([$rid]);

            $until = time() + 86400;
            $this->db->prepare('UPDATE rounds SET phase = "lay", bet_ends_at = NULL, lay_ends_at = FROM_UNIXTIME(?) WHERE id = ?')
                ->execute([$until, $rid]);
            $this->db->prepare('UPDATE session_players SET ready = 0, laid = 0, bet_done = 0 WHERE session_id = ?')
                ->execute([$sid]);
            $this->db->prepare('UPDATE game_sessions SET bots_auto = 0 WHERE id = ?')->execute([$sid]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    private function maybeCloseLay(int $sid, int $rid): void
    {
        $r = $this->db->query('SELECT * FROM rounds WHERE id = ' . $rid)->fetch();
        $flags = $this->flags($sid);
        if (!empty($flags['all_can_lay'])) {
            $need = (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid")->fetchColumn();
            $done = (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid AND laid = 1")->fetchColumn();
        } else {
            $need = $this->sidePlayers($sid, $r['laying_side']);
            $done = (int)$this->db->query(
                'SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid
                . ' AND laid = 1 AND token % 2 ' . ($r['laying_side'] === 'white' ? '= 0' : '= 1')
            )->fetchColumn();
        }
        if ($done >= $need && $need > 0) {
            $this->closeLay($sid, $rid);
        }
    }

    private function closeLay(int $sid, int $rid): void
    {
        $r = $this->db->query('SELECT * FROM rounds WHERE id = ' . $rid)->fetch();
        if ($r['phase'] !== 'lay') {
            return;
        }
        $slots = $this->db->query('SELECT id FROM board_slots WHERE round_id = ' . $rid)->fetchAll(PDO::FETCH_COLUMN);
        if ($slots) {
            shuffle($slots);
            $n = 1;
            $tmp = 100;
            foreach ($slots as $id) {
                $this->db->prepare('UPDATE board_slots SET slot_num = ? WHERE id = ?')->execute([$tmp++, $id]);
            }
            foreach ($slots as $id) {
                $this->db->prepare('UPDATE board_slots SET slot_num = ? WHERE id = ?')->execute([$n++, $id]);
            }
        }
        $until = time() + $this->cfg['bet_seconds'];
        $this->db->prepare('UPDATE rounds SET phase = "bet", bet_ends_at = FROM_UNIXTIME(?) WHERE id = ?')->execute([$until, $rid]);
    }

    private function maybeCloseBet(int $sid, int $rid): void
    {
        $r = $this->db->query('SELECT * FROM rounds WHERE id = ' . $rid)->fetch();
        if ($r['phase'] !== 'bet') {
            return;
        }
        $flags = $this->flags($sid);
        if (!empty($flags['all_can_bet'])) {
            $need = (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid")->fetchColumn();
            $ready = (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid AND ready = 1")->fetchColumn();
        } else {
            $need = $this->sidePlayers($sid, $r['betting_side']);
            $mod = $r['betting_side'] === 'white' ? '= 0' : '= 1';
            $ready = (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid AND token % 2 $mod AND ready = 1")->fetchColumn();
        }
        if ($need > 0 && $ready >= $need) {
            $this->settle($sid, $rid);
        }
    }

    private function settle(int $sid, int $rid): void
    {
        $r = $this->db->query('SELECT * FROM rounds WHERE id = ' . $rid)->fetch();
        if ($r['phase'] !== 'bet') {
            return;
        }
        $this->db->beginTransaction();
        try {
            $slots = $this->db->query('SELECT * FROM board_slots WHERE round_id = ' . $rid)->fetchAll();
            $max = 0;
            foreach ($slots as $sl) {
                $max = max($max, (int)$sl['pile']);
            }
            foreach ($slots as $sl) {
                $pile = (int)$sl['pile'];
                if ($pile > 0) {
                    $this->db->prepare('UPDATE session_players SET balance = balance + ? WHERE id = ?')->execute([$pile, $sl['player_id']]);
                    $this->tx($sid, $rid, (int)$sl['player_id'], 'payout', $pile, false, 'slot ' . $sl['slot_num']);
                }
                if ($max > 0 && $pile === $max) {
                    $this->db->prepare('UPDATE session_players SET points_top = points_top + 1 WHERE id = ?')->execute([$sl['player_id']]);
                }
            }
            $bets = $this->db->query('SELECT player_id, SUM(amount) t FROM bets WHERE round_id = ' . $rid . ' GROUP BY player_id')->fetchAll();
            foreach ($bets as $b) {
                $this->db->prepare('UPDATE session_players SET points_volume = points_volume + ? WHERE id = ?')->execute([(int)$b['t'], $b['player_id']]);
            }
            // Итоги на экране: ждём лайки живых ИЛИ таймер settle_seconds.
            $this->ensureRoundSettleSchema();
            $until = time() + (int)($this->cfg['settle_seconds'] ?? 180);
            $this->db->prepare('UPDATE rounds SET phase = "settle", settle_ends_at = FROM_UNIXTIME(?) WHERE id = ?')
                ->execute([$until, $rid]);
            $bots = $this->db->query('SELECT id FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1')->fetchAll(PDO::FETCH_COLUMN);
            $ack = $this->db->prepare('INSERT IGNORE INTO round_acks (round_id, player_id, choice) VALUES (?,?,?)');
            foreach ($bots as $bid) {
                $ack->execute([$rid, (int)$bid, 'like']);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->maybeAdvanceAfterSettle($sid, $rid);
    }

    /** Лайк / крест на экране итогов тура. */
    public function ackSettle(int $pid, string $secret, string $choice = 'like'): array
    {
        $me = $this->auth($pid, $secret);
        $s = $this->session((int)$me['session_id']);
        $r = $this->currentRound($s);
        if ($r['phase'] !== 'settle') {
            throw new RuntimeException('Сейчас не экран итогов');
        }
        $choice = $choice === 'dislike' ? 'dislike' : 'like';
        $this->db->prepare('INSERT INTO round_acks (round_id, player_id, choice) VALUES (?,?,?) ON DUPLICATE KEY UPDATE choice = VALUES(choice)')
            ->execute([(int)$r['id'], $pid, $choice]);
        $this->maybeAdvanceAfterSettle((int)$s['id'], (int)$r['id']);
        return $this->stateFor($pid, $secret);
    }

    /**
     * @param bool $force по таймеру — не ждём оставшихся живых
     */
    private function maybeAdvanceAfterSettle(int $sid, int $rid, bool $force = false): void
    {
        $r = $this->db->query('SELECT * FROM rounds WHERE id = ' . $rid)->fetch();
        if (!$r || $r['phase'] !== 'settle') {
            return;
        }
        if (!$force) {
            // Ждём только живых игроков; боты уже авто-лайкнули.
            $humans = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 0')->fetchColumn();
            $acked = (int)$this->db->query(
                'SELECT COUNT(*) FROM round_acks a
                 JOIN session_players p ON p.id = a.player_id
                 WHERE a.round_id = ' . $rid . ' AND p.is_bot = 0'
            )->fetchColumn();
            if ($humans > 0 && $acked < $humans) {
                return;
            }
        }
        $s = $this->session($sid);
        $next = (int)$r['number'] + 1;
        if ($next > (int)$s['max_rounds']) {
            $this->enterRedeem($sid);
            return;
        }
        $this->db->prepare('UPDATE game_sessions SET current_round = ? WHERE id = ?')->execute([$next, $sid]);
        $this->openRound($sid, $next);
    }

    private function dealHands(int $sid): void
    {
        $s = $this->session($sid);
        $pack = $this->packId((string)($s['pack_id'] ?? 'ink-yard'));
        $st = $this->db->prepare('SELECT id FROM association_cards WHERE pack_id = ?');
        $st->execute([$pack]);
        $cards = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$cards) {
            $cards = $this->db->query('SELECT id FROM association_cards')->fetchAll(PDO::FETCH_COLUMN);
        }
        if (!$cards) {
            throw new RuntimeException('Нет карт ассоциаций');
        }
        shuffle($cards);
        $players = $this->db->query('SELECT id FROM session_players WHERE session_id = ' . $sid)->fetchAll(PDO::FETCH_COLUMN);
        $i = 0;
        $ins = $this->db->prepare('INSERT INTO player_cards (player_id, card_id) VALUES (?,?)');
        $v = $this->db->prepare('INSERT INTO vouchers (player_id, status, loan_limit, loaned_amount) VALUES (?,"blank",3,0)');
        foreach ($players as $pid) {
            $v->execute([$pid]);
            $given = [];
            $tries = 0;
            while (count($given) < $this->cfg['hand_size'] && $tries < 400) {
                $tries++;
                if (!isset($cards[$i])) {
                    $moreSt = $this->db->prepare('SELECT id FROM association_cards WHERE pack_id = ?');
                    $moreSt->execute([$pack]);
                    $more = $moreSt->fetchAll(PDO::FETCH_COLUMN);
                    if (!$more) {
                        $more = $this->db->query('SELECT id FROM association_cards')->fetchAll(PDO::FETCH_COLUMN);
                    }
                    shuffle($more);
                    $cards = array_merge($cards, $more);
                }
                $cid = (int)$cards[$i];
                $i++;
                if (isset($given[$cid])) {
                    continue;
                }
                $ins->execute([$pid, $cid]);
                $given[$cid] = true;
            }
        }
    }

    private function addPlayer(
        int $sid,
        string $name,
        string $drink,
        bool $host,
        bool $bot = false,
        ?string $botType = null,
        ?string $botKey = null,
        ?int $userId = null
    ): array {
        // В лобби — временный «посадочный» номер 1000+, боевой жетон раздаём только на старте.
        $max = (int)$this->db->query('SELECT COALESCE(MAX(token), 999) FROM session_players WHERE session_id = ' . $sid)->fetchColumn();
        $token = max(1000, $max + 1);
        $secret = bin2hex(random_bytes(16));
        $uid = (!$bot && $userId && $userId > 0) ? $userId : null;
        $this->db->prepare(
            'INSERT INTO session_players (session_id, user_id, name, drink_tag, token, secret, is_host, balance, is_bot, bot_type, bot_key)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $sid,
            $uid,
            $name,
            $drink,
            $token,
            $secret,
            $host ? 1 : 0,
            $this->cfg['start_gold'],
            $bot ? 1 : 0,
            $botType,
            $bot ? $botKey : null,
        ]);
        $id = (int)$this->db->lastInsertId();
        return ['id' => $id, 'secret' => $secret];
    }

    /**
     * Рассадка: места 14..(14+N-1) подряд, игроков на места — случайно.
     * Чёт = белые, нечёт = красные → чередование по кругу.
     * Нечётное N → одна сторона на одного меньше — ок.
     * Позже: купить конкретный номер за token_buy_rub.
     */
    private function assignSeatTokens(int $sid): void
    {
        $players = $this->db->query('SELECT id FROM session_players WHERE session_id = ' . $sid . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $n = count($players);
        if ($n === 0) {
            return;
        }
        $min = (int)$this->cfg['start_token'];
        $max = (int)($this->cfg['token_max'] ?? 99);
        if ($min + $n - 1 > $max) {
            throw new RuntimeException('Пул номеров слишком мал для стола');
        }
        $seats = range($min, $min + $n - 1);
        shuffle($players);

        $upd = $this->db->prepare('UPDATE session_players SET token = ? WHERE id = ?');
        foreach ($players as $i => $pid) {
            $upd->execute([2000 + $i, $pid]);
        }
        foreach ($players as $i => $pid) {
            $upd->execute([(int)$seats[$i], $pid]);
        }
    }

    /** Хост: перераспределить рассадку 14.. и подрезать руку до hand_size (пошаговый стол). */
    public function reseatTable(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        if (!$me['is_host']) {
            throw new RuntimeException('Только хост');
        }
        $sid = (int)$me['session_id'];
        $this->db->beginTransaction();
        try {
            $this->assignSeatTokens($sid);
            $handSize = (int)$this->cfg['hand_size'];
            $players = $this->db->query('SELECT id FROM session_players WHERE session_id = ' . $sid)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($players as $ppid) {
                $cards = $this->db->prepare('SELECT card_id FROM player_cards WHERE player_id = ? ORDER BY card_id');
                $cards->execute([(int)$ppid]);
                $ids = $cards->fetchAll(PDO::FETCH_COLUMN);
                if (count($ids) <= $handSize) {
                    continue;
                }
                shuffle($ids);
                $drop = array_slice($ids, $handSize);
                $del = $this->db->prepare('DELETE FROM player_cards WHERE player_id = ? AND card_id = ?');
                foreach ($drop as $cid) {
                    $del->execute([(int)$ppid, (int)$cid]);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->stateFor($pid, $secret);
    }

    private function sessionTarget(int $sid, int $humans): int
    {
        $s = $this->session($sid);
        $raw = isset($s['target_players']) ? (int)$s['target_players'] : 0;
        if ($raw >= 2) {
            return min((int)$this->cfg['max_players'], max($raw, $humans));
        }
        return min((int)$this->cfg['max_players'], Bots::sandboxTarget($humans));
    }

    private function trimBotsToTarget(int $sid, int $target): void
    {
        $total = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid)->fetchColumn();
        $extra = $total - $target;
        if ($extra <= 0) {
            return;
        }
        $bots = $this->db->query(
            'SELECT id FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY id DESC'
        )->fetchAll(PDO::FETCH_COLUMN);
        $del = $this->db->prepare('DELETE FROM session_players WHERE id = ? AND is_bot = 1');
        foreach ($bots as $bid) {
            if ($extra <= 0) {
                break;
            }
            $del->execute([(int)$bid]);
            $extra--;
        }
    }

    private function fillSandboxBots(int $sid): void
    {
        $humans = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 0')->fetchColumn();
        $total = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid)->fetchColumn();
        $target = $this->sessionTarget($sid, $humans);
        $this->trimBotsToTarget($sid, $target);
        $this->assignBotCast($sid);
        $total = (int)$this->db->query('SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid)->fetchColumn();
        $need = $target - $total;
        if ($need <= 0) {
            return;
        }
        $used = $this->db->query(
            'SELECT name FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1'
        )->fetchAll(PDO::FETCH_COLUMN);
        $picks = Bots::pickFree($used ?: [], $need);
        foreach ($picks as $i => $ch) {
            $drink = ($i % 3 === 0) ? 'steklyshki' : 'blue';
            $this->addPlayer($sid, $ch['name'], $drink, false, true, $ch['type'], $ch['key']);
        }
    }

    /** Старым «Бот · …» и безымянным — персонажи с карты сокровищ. */
    private function assignBotCast(int $sid): void
    {
        $bots = $this->db->query(
            'SELECT id, name, bot_type, bot_key FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY id'
        )->fetchAll();
        if (!$bots) {
            return;
        }
        $kept = [];
        $need = [];
        $fillKey = $this->db->prepare(
            'UPDATE session_players SET bot_key = ?, bot_type = ? WHERE id = ? AND is_bot = 1'
        );
        foreach ($bots as $bot) {
            $cast = Bots::byName((string)$bot['name']);
            if ($cast) {
                $kept[] = $bot['name'];
                if (trim((string)($bot['bot_key'] ?? '')) === '') {
                    $fillKey->execute([$cast['key'], $cast['type'], (int)$bot['id']]);
                }
            } else {
                $need[] = $bot;
            }
        }
        if (!$need) {
            return;
        }
        $picks = Bots::pickFree($kept, count($need));
        $upd = $this->db->prepare(
            'UPDATE session_players SET name = ?, bot_type = ?, bot_key = ? WHERE id = ? AND is_bot = 1'
        );
        foreach ($need as $i => $bot) {
            $ch = $picks[$i] ?? null;
            if (!$ch) {
                break;
            }
            $upd->execute([$ch['name'], $ch['type'], $ch['key'], (int)$bot['id']]);
        }
    }

    /**
     * @return array{name:?string,token:?int,action:?string,player_id?:int,phase?:string}|null
     */
    private function runBots(int $sid, int $limit = 10, bool $step = false): ?array
    {
        if ($this->runningBots) {
            return null;
        }
        // Авто-режим: один бот за раз, с «думает» и паузой — живой стол.
        if (!$step) {
            return $this->runBotsPaced($sid);
        }
        $this->runningBots = true;
        $last = null;
        try {
            $s = $this->session($sid);
            if ($s['status'] !== 'playing') {
                return null;
            }
            $restock = $this->waveBotRestockEmptyHands($sid, 1);
            if ($restock) {
                return $restock;
            }
            $acted = 0;
            for ($pass = 0; $pass < 2; $pass++) {
                $bots = $this->db->query('SELECT * FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY token')->fetchAll();
                foreach ($bots as $bot) {
                    if ($acted >= $limit) {
                        break 2;
                    }
                    $s = $this->session($sid);
                    if ($s['status'] !== 'playing') {
                        return $last;
                    }
                    $r = $this->currentRound($s);
                    if (!$this->botCanPrimaryAct($bot, $r)) {
                        continue;
                    }
                    $before = $this->db->query(
                        'SELECT laid, bet_done, loans_this_round, voucher_buys_this_round, p2p_given_this_round,
                                card_sold_this_round, card_bought_this_round, bank_card_this_round,
                                team_id, deposited, balance
                         FROM session_players WHERE id = ' . (int)$bot['id']
                    )->fetch();
                    $action = $this->botAct($s, $r, $bot, true);
                    $after = $this->db->query(
                        'SELECT laid, bet_done, loans_this_round, voucher_buys_this_round, p2p_given_this_round,
                                card_sold_this_round, card_bought_this_round, bank_card_this_round,
                                team_id, deposited, balance
                         FROM session_players WHERE id = ' . (int)$bot['id']
                    )->fetch();
                    if ($before && $after && $before != $after) {
                        $acted++;
                        $last = [
                            'name' => $bot['name'],
                            'token' => (int)$bot['token'],
                            'action' => $action,
                            'player_id' => (int)$bot['id'],
                            'phase' => 'acted',
                        ];
                        break 2;
                    }
                }
            }
        } finally {
            $this->runningBots = false;
        }
        return $last;
    }

    /** Колонки темпа ботов — без рестарта катки. */
    private function ensureBotsPaceSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $cols = [
            'bots_focus_id' => 'INT UNSIGNED NULL',
            'bots_focus_phase' => 'VARCHAR(16) NULL',
            'bots_focus_action' => 'VARCHAR(32) NULL',
            'bots_focus_until' => 'DATETIME NULL',
            'bots_last_act_at' => 'DATETIME NULL',
            'bots_next_at' => 'DATETIME NULL',
        ];
        foreach ($cols as $name => $ddl) {
            $exists = $this->db->query('SHOW COLUMNS FROM game_sessions LIKE ' . $this->db->quote($name))->fetch();
            if (!$exists) {
                $this->db->exec("ALTER TABLE game_sessions ADD COLUMN `$name` $ddl");
            }
        }
        $done = true;
    }

    /**
     * Авто-боты: строго 1 ход за раз. Время только через MySQL NOW() + FOR UPDATE.
     * @return array{name:?string,token:?int,action:?string,player_id?:int,phase?:string}|null
     */
    private function runBotsPaced(int $sid): ?array
    {
        $this->ensureBotsPaceSchema();
        if ($this->runningBots) {
            $this->botSpotlight = $this->readBotSpotlight($sid);
            return $this->botSpotlight;
        }
        $this->runningBots = true;
        $gap = max(3, (int)($this->cfg['bot_act_gap_seconds'] ?? 5));
        $think = max(1, (int)($this->cfg['bot_think_seconds'] ?? 2));
        try {
            $this->db->beginTransaction();
            $s = $this->db->query(
                'SELECT * FROM game_sessions WHERE id = ' . $sid . ' FOR UPDATE'
            )->fetch(PDO::FETCH_ASSOC);
            if (!$s || ($s['status'] ?? '') !== 'playing') {
                $this->db->commit();
                return null;
            }

            $focusId = isset($s['bots_focus_id']) ? (int)$s['bots_focus_id'] : 0;
            $focusPhase = (string)($s['bots_focus_phase'] ?? '');
            $ready = (int)$this->db->query(
                'SELECT IF(bots_next_at IS NULL OR bots_next_at <= NOW(), 1, 0)
                 FROM game_sessions WHERE id = ' . $sid
            )->fetchColumn();

            // Ещё рано — только подсветка.
            if (!$ready) {
                $this->db->commit();
                $this->botSpotlight = $this->readBotSpotlight($sid);
                return $this->botSpotlight;
            }

            // Думал → один ход → пауза gap сек.
            if ($focusPhase === 'thinking' && $focusId > 0) {
                $bot = $this->db->query(
                    'SELECT * FROM session_players WHERE id = ' . $focusId . ' AND session_id = ' . $sid . ' AND is_bot = 1'
                )->fetch(PDO::FETCH_ASSOC);
                $action = 'pass';
                if ($bot) {
                    $r = $this->currentRound($s);
                    // step=true: только выкладка/ставка, без побочного рынка в том же тике.
                    $action = $this->botAct($s, $r, $bot, true) ?: 'pass';
                }
                $this->db->prepare(
                    "UPDATE game_sessions
                     SET bots_focus_phase = 'acted',
                         bots_focus_action = ?,
                         bots_last_act_at = NOW(),
                         bots_next_at = DATE_ADD(NOW(), INTERVAL {$gap} SECOND),
                         bots_focus_until = NULL
                     WHERE id = ?"
                )->execute([$action, $sid]);
                $this->db->commit();
                $this->botSpotlight = $this->spotlightFromPlayerId($focusId, 'acted', $action);
                return $this->botSpotlight;
            }

            $r = $this->currentRound($s);
            $next = $this->pickNextBotForPace($sid, $r);
            if (!$next) {
                // Некому ходить по фазе — тихий ресток максимум 1, тоже с паузой.
                $restock = $this->waveBotRestockEmptyHands($sid, 1);
                if ($restock) {
                    $pid = (int)($restock['player_id'] ?? 0);
                    $this->db->prepare(
                        "UPDATE game_sessions
                         SET bots_focus_id = ?, bots_focus_phase = 'acted', bots_focus_action = ?,
                             bots_last_act_at = NOW(),
                             bots_next_at = DATE_ADD(NOW(), INTERVAL {$gap} SECOND)
                         WHERE id = ?"
                    )->execute([$pid ?: null, (string)($restock['action'] ?? 'buy'), $sid]);
                    $this->db->commit();
                    $this->botSpotlight = [
                        'player_id' => $pid,
                        'name' => $restock['name'] ?? null,
                        'token' => $restock['token'] ?? null,
                        'action' => $restock['action'] ?? 'buy',
                        'phase' => 'acted',
                    ];
                    return $this->botSpotlight;
                }
                $this->db->prepare(
                    'UPDATE game_sessions
                     SET bots_focus_id = NULL, bots_focus_phase = NULL, bots_focus_action = NULL,
                         bots_focus_until = NULL, bots_next_at = NULL
                     WHERE id = ?'
                )->execute([$sid]);
                $this->db->commit();
                $this->botSpotlight = null;
                return null;
            }

            // Новый бот: только «думает», ход на следующем тике после think сек.
            $this->db->prepare(
                "UPDATE game_sessions
                 SET bots_focus_id = ?, bots_focus_phase = 'thinking', bots_focus_action = NULL,
                     bots_focus_until = DATE_ADD(NOW(), INTERVAL {$think} SECOND),
                     bots_next_at = DATE_ADD(NOW(), INTERVAL {$think} SECOND)
                 WHERE id = ?"
            )->execute([(int)$next['id'], $sid]);
            $this->db->commit();
            $this->botSpotlight = $this->spotlightFromPlayerId((int)$next['id'], 'thinking', null);
            return $this->botSpotlight;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            $this->runningBots = false;
        }
    }

    /** @return array<string,mixed>|null */
    private function pickNextBotForPace(int $sid, array $r): ?array
    {
        $bots = $this->db->query(
            'SELECT * FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY token'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bots as $bot) {
            if ($this->botCanPrimaryAct($bot, $r)) {
                return $bot;
            }
        }
        return null;
    }

    /** @return array{player_id:int,name:?string,token:?int,action:?string,phase:string}|null */
    private function spotlightFromPlayerId(int $pid, string $phase, ?string $action): ?array
    {
        if ($pid < 1) {
            return null;
        }
        $p = $this->db->query('SELECT id, name, token FROM session_players WHERE id = ' . $pid)->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return null;
        }
        return [
            'player_id' => (int)$p['id'],
            'name' => (string)$p['name'],
            'token' => (int)$p['token'],
            'action' => $action,
            'phase' => $phase,
        ];
    }

    /** @return array{player_id:int,name:?string,token:?int,action:?string,phase:string}|null */
    private function readBotSpotlight(int $sid): ?array
    {
        $this->ensureBotsPaceSchema();
        $s = $this->session($sid);
        $focusId = isset($s['bots_focus_id']) ? (int)$s['bots_focus_id'] : 0;
        $phase = (string)($s['bots_focus_phase'] ?? '');
        if ($focusId < 1 || ($phase !== 'thinking' && $phase !== 'acted')) {
            return null;
        }
        return $this->spotlightFromPlayerId(
            $focusId,
            $phase,
            isset($s['bots_focus_action']) ? (string)$s['bots_focus_action'] : null
        );
    }

    /**
     * Боты с пустой рукой и bal>3 покупают открытые лоты (до $limit покупок за вызов).
     * @return array{name:string,token:int,action:string}|null
     */
    private function waveBotRestockEmptyHands(int $sid, int $limit = 20): ?array
    {
        $flags = $this->flags($sid);
        if (empty($flags['card_market']) || $limit < 1) {
            return null;
        }
        $s = $this->session($sid);
        if ($s['status'] !== 'playing') {
            return null;
        }
        $open = (int)$this->db->query(
            'SELECT COUNT(*) FROM card_auctions WHERE session_id = ' . $sid . ' AND status = "open"'
        )->fetchColumn();
        if ($open < 1) {
            return null;
        }
        $bots = $this->db->query(
            'SELECT * FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY token'
        )->fetchAll(PDO::FETCH_ASSOC);
        $last = null;
        $n = 0;
        foreach ($bots as $bot) {
            if ($n >= $limit) {
                break;
            }
            if ($this->botBuyAuctionIfEmptyHand($s, $bot)) {
                $n++;
                $last = [
                    'player_id' => (int)$bot['id'],
                    'name' => (string)$bot['name'],
                    'token' => (int)$bot['token'],
                    'action' => 'auction_buy',
                ];
                $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . (int)$bot['id'])->fetch() ?: $bot;
                $s = $this->session($sid);
            }
        }
        return $last;
    }

    private function botCanPrimaryAct(array $bot, array $r): bool
    {
        if ($r['phase'] === 'lay') {
            return $this->canLay($bot, $r) && !(int)$bot['laid'];
        }
        if ($r['phase'] === 'bet') {
            return $this->canBet($bot, $r) && !(int)$bot['bet_done'];
        }
        return false;
    }

    private function botAct(array $s, array $r, array $bot, bool $step = false): ?string
    {
        $prof = Bots::profile((string)($bot['bot_type'] ?? 'cautious'));
        $pid = (int)$bot['id'];
        $roundNo = (int)$s['current_round'];
        $flags = $this->flags((int)$s['id']);

        if ($r['phase'] === 'settle' || $s['status'] !== 'playing') {
            return null;
        }

        // К ставкам целимся в 3 монеты: займ / вексель / продажа / аукцион.
        if ((int)$bot['balance'] < 3) {
            $bot = $this->botEnsureBetStack($s, $bot, $flags, 3);
        }

        // Пустая рука — купить чужой лот с витрины (волна в runBots тоже).
        if (!empty($flags['card_market']) && $this->botBuyAuctionIfEmptyHand($s, $bot)) {
            $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
        }

        if (!$step) {
            if ($flags['teams']) {
                $this->botTeams($s, $bot, $prof);
                $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
            }

            $blanks = (int)$this->db->query('SELECT COUNT(*) FROM vouchers WHERE player_id = ' . $pid . ' AND status = "blank"')->fetchColumn();
            if ($blanks === 0 && (int)$bot['voucher_buys_this_round'] === 0 && (int)$bot['balance'] >= 3 && $this->chance($prof['voucher'] * 0.35)) {
                try {
                    $this->buyVoucher($pid, $bot['secret']);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                } catch (Throwable) {
                }
            }

            if ($flags['p2p_loan'] && (int)$bot['p2p_given_this_round'] === 0 && (int)$bot['balance'] >= 3 && $this->chance($prof['p2p'])) {
                $mate = $this->botMate((int)$s['id'], $pid, (int)($bot['team_id'] ?? 0));
                if ($mate) {
                    try {
                        $this->p2pLoan($pid, $bot['secret'], (int)$mate);
                    } catch (Throwable) {
                    }
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                }
            }
            if (
                $flags['deposit']
                && (int)($bot['deposits_this_round'] ?? 0) === 0
                && (int)$bot['balance'] >= 8
                && $this->chance($prof['deposit'])
            ) {
                try {
                    $this->deposit($pid, $bot['secret']);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                } catch (Throwable) {
                }
            }
            if ($flags['card_bank'] && (int)$bot['bank_card_this_round'] === 0 && (int)$bot['balance'] >= 3 && $this->chance($prof['bank_card'])) {
                try {
                    $this->buyBankCard($pid, $bot['secret']);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                } catch (Throwable) {
                }
            }
        }

        $s = $this->session((int)$s['id']);
        if ($s['status'] !== 'playing') {
            return null;
        }
        $r = $this->currentRound($s);

        // Витрина только вне ставок: иначе paced-тик уходит в list_card вместо закрытия ставки.
        if ($r['phase'] !== 'bet') {
            $this->botMaybeListMarkets($s, $bot, $prof, $flags);
            $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
            $s = $this->session((int)$s['id']);
            if ($s['status'] !== 'playing') {
                return null;
            }
            $r = $this->currentRound($s);
        }

        if ($r['phase'] === 'lay' && $this->canLay($bot, $r) && !(int)$bot['laid']) {
            $cardId = null;
            if ($step || $this->chance($prof['lay'])) {
                $cardId = $this->pickHandCard($pid);
            }
            try {
                $this->lay($pid, $bot['secret'], $cardId);
                return $cardId ? 'lay' : 'pass';
            } catch (Throwable) {
            }
            return null;
        }

        if ($r['phase'] === 'bet' && $this->canBet($bot, $r) && !(int)$bot['bet_done']) {
            return $this->botBetAct($s, $r, $bot, $prof, $flags, $step);
        }
        return null;
    }

    /**
     * Ставка бота. В paced (step) — один тик = полная ставка до bet_done
     * (иначе при bet_split бот залипает на 1/3 и пас запрещён).
     */
    private function botBetAct(array $s, array $r, array $bot, array $prof, array $flags, bool $step): ?string
    {
        $pid = (int)$bot['id'];
        $rid = (int)$r['id'];
        $cap = max(1, (int)$flags['bet_total_cap']);
        $slotCap = max(1, (int)$flags['bet_max_per_slot']);
        $loyalty = (float)($prof['team_loyalty'] ?? 0.75);
        $follow = (float)$prof['follow_pile'];

        $wantHeavy = $cap >= 3
            && $slotCap >= 3
            && $this->botTeamHasWhite($bot);
        if ($wantHeavy && (int)$bot['balance'] < 3) {
            $bot = $this->botEnsureBetStack($s, $bot, $flags, 3);
        }

        $didBet = false;
        if ((int)$bot['balance'] >= 1 && ($step || $this->chance($prof['bet']))) {
            // paced: дожимаем лимит в одном тике (до 3 попыток на разные слоты).
            $tries = $step ? 3 : 1;
            for ($i = 0; $i < $tries; $i++) {
                $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                if ((int)$bot['bet_done'] || (int)$bot['balance'] < 1) {
                    break;
                }
                $already = $this->betTotal($rid, $pid);
                $left = $cap - $already;
                if ($left < 1) {
                    break;
                }
                $slot = $this->pickBetSlot($rid, $pid, $follow, $loyalty);
                if ($slot === null) {
                    break;
                }
                $amt = 1;
                if ($step) {
                    // Закрываем ход целиком — иначе снова попадём в очередь с bet_done=0.
                    $amt = min($left, $slotCap, (int)$bot['balance']);
                    if ($wantHeavy) {
                        $amt = min($amt, 3);
                    }
                } elseif ($wantHeavy && (int)$bot['balance'] >= 3) {
                    $amt = min(3, $left, $slotCap, (int)$bot['balance']);
                } elseif (!empty($flags['bet_split']) && (int)$bot['balance'] >= 2 && $this->chance(0.45)) {
                    $amt = min(2, $left, $slotCap, (int)$bot['balance']);
                }
                try {
                    $this->bet($pid, (string)$bot['secret'], $slot, $amt);
                    $didBet = true;
                } catch (Throwable) {
                    break;
                }
                if (!$step) {
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    if (!empty($flags['bet_split']) && !(int)$bot['bet_done'] && (int)$bot['balance'] >= 1 && $this->chance(0.4)) {
                        $slot2 = $this->pickBetSlot($rid, $pid, $follow, $loyalty);
                        if ($slot2 !== null) {
                            try {
                                $this->bet($pid, (string)$bot['secret'], $slot2, 1);
                            } catch (Throwable) {
                            }
                        }
                    }
                    break;
                }
            }
        }

        $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
        if ((int)$bot['bet_done']) {
            return $didBet ? 'bet' : 'ready';
        }
        // Частичная ставка: пас запрещён — только «готов».
        if ($this->betTotal($rid, $pid) > 0) {
            try {
                $this->ready($pid, (string)$bot['secret']);
                return $didBet ? 'bet' : 'ready';
            } catch (Throwable) {
            }
            return $didBet ? 'bet' : null;
        }
        try {
            $this->passBet($pid, (string)$bot['secret']);
            return 'pass';
        } catch (Throwable) {
        }
        return $didBet ? 'bet' : null;
    }

    /**
     * Волна команд: боты после людей — отвечают на инвайты, добивают набор, лидеры собирают свои.
     * Без монет — вексель + займ в банке.
     */
    private function waveBotTeams(int $sid): ?array
    {
        $s = $this->session($sid);
        $flags = $this->flags($sid);
        if (empty($flags['teams']) || $s['status'] !== 'playing') {
            return null;
        }
        $before = $this->teamWaveFingerprint($sid);
        $bots = $this->db->query(
            'SELECT * FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1 ORDER BY token'
        )->fetchAll();

        // 1) Свободные — ответить на приглашения (с пополнением).
        foreach ($bots as $bot) {
            if (!empty($bot['team_id'])) {
                continue;
            }
            $type = (string)($bot['bot_type'] ?? 'cautious');
            $prof = Bots::profile($type);
            $inv = $this->db->prepare(
                'SELECT i.team_id FROM team_invites i JOIN teams t ON t.id = i.team_id
                 WHERE i.player_id = ? AND i.status = "pending" AND t.status = "forming" LIMIT 1'
            );
            $inv->execute([(int)$bot['id']]);
            $tid = $inv->fetchColumn();
            if ($tid) {
                $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_member_fee']);
                $this->botAnswerTeamInvite($bot, (int)$tid);
            }
        }

        // 2) Капитаны-боты в наборе — допригласить / завершить.
        $forming = $this->db->query(
            'SELECT t.* FROM teams t
             JOIN session_players sp ON sp.id = t.captain_id
             WHERE t.session_id = ' . $sid . ' AND t.status = "forming" AND sp.is_bot = 1'
        )->fetchAll();
        foreach ($forming as $t) {
            $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . (int)$t['captain_id'])->fetch();
            if (!$bot) {
                continue;
            }
            $prof = Bots::profile((string)($bot['bot_type'] ?? 'cautious'));
            $this->botTeams($s, $bot, $prof);
        }

        // 3) Лидеры / командные без команды — свой набор.
        $bots = $this->db->query(
            'SELECT * FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1
             AND (team_id IS NULL OR team_id = 0) ORDER BY token'
        )->fetchAll();
        foreach ($bots as $bot) {
            $type = (string)($bot['bot_type'] ?? 'cautious');
            if (Bots::refusesTeams($type)) {
                continue;
            }
            $prof = Bots::profile($type);
            $createP = (float)($prof['team_create'] ?? 0);
            if (Bots::isCaptainType($type)) {
                $createP = max($createP, 0.92);
            } elseif (Bots::normalizeType($type) === 'crew') {
                $createP = max($createP, 0.55);
            }
            if (!$this->chance($createP)) {
                continue;
            }
            $free = (int)$this->db->query(
                'SELECT COUNT(*) FROM session_players WHERE session_id = ' . $sid
                . ' AND id <> ' . (int)$bot['id'] . ' AND (team_id IS NULL OR team_id = 0)'
            )->fetchColumn();
            if ($free < 2) {
                continue;
            }
            $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_captain_fee']);
            $this->botTeams($s, $bot, $prof);
        }

        // Ещё раз добить формирующиеся после новых инвайтов.
        $forming = $this->db->query(
            'SELECT t.* FROM teams t
             JOIN session_players sp ON sp.id = t.captain_id
             WHERE t.session_id = ' . $sid . ' AND t.status = "forming" AND sp.is_bot = 1'
        )->fetchAll();
        foreach ($forming as $t) {
            $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . (int)$t['captain_id'])->fetch();
            if ($bot) {
                $this->botTeams($s, $bot, Bots::profile((string)($bot['bot_type'] ?? 'cautious')));
            }
        }

        $after = $this->teamWaveFingerprint($sid);
        if ($before === $after) {
            return null;
        }
        return ['name' => 'Боты', 'token' => 0, 'action' => 'teams'];
    }

    private function teamWaveFingerprint(int $sid): string
    {
        $teams = (string)$this->db->query(
            'SELECT GROUP_CONCAT(CONCAT(id, ":", status, ":", captain_id) ORDER BY id) FROM teams WHERE session_id = ' . $sid
        )->fetchColumn();
        $mem = (string)$this->db->query(
            'SELECT GROUP_CONCAT(CONCAT(id, ":", IFNULL(team_id,0), ":", balance) ORDER BY id)
             FROM session_players WHERE session_id = ' . $sid . ' AND is_bot = 1'
        )->fetchColumn();
        $inv = (string)$this->db->query(
            'SELECT GROUP_CONCAT(CONCAT(i.team_id, ":", i.player_id, ":", i.status) ORDER BY i.id)
             FROM team_invites i JOIN teams t ON t.id = i.team_id WHERE t.session_id = ' . $sid
        )->fetchColumn();
        return $teams . '|' . $mem . '|' . $inv;
    }

    /** @return array<int,int> player_id => суммарный долг (вексель банка + p2p) */
    private function sessionDebtsByPlayer(int $sid): array
    {
        $out = [];
        $vd = $this->db->prepare(
            'SELECT v.player_id, COALESCE(SUM(v.loaned_amount), 0) AS d
             FROM vouchers v
             JOIN session_players sp ON sp.id = v.player_id
             WHERE sp.session_id = ? AND v.loaned_amount > 0
             GROUP BY v.player_id'
        );
        $vd->execute([$sid]);
        foreach ($vd->fetchAll() as $row) {
            $out[(int)$row['player_id']] = (int)$row['d'];
        }
        $pd = $this->db->prepare(
            'SELECT borrower_id, COALESCE(SUM(amount), 0) AS d
             FROM p2p_debts WHERE session_id = ? AND amount > 0
             GROUP BY borrower_id'
        );
        $pd->execute([$sid]);
        foreach ($pd->fetchAll() as $row) {
            $id = (int)$row['borrower_id'];
            $out[$id] = (int)($out[$id] ?? 0) + (int)$row['d'];
        }
        return $out;
    }

    /** В команде есть хотя бы один белый — иначе тяжёлую ставку копить бессмысленно. */
    private function botTeamHasWhite(array $bot): bool
    {
        $tid = (int)($bot['team_id'] ?? 0);
        if ($tid <= 0) {
            return false;
        }
        $n = (int)$this->db->query(
            'SELECT COUNT(*) FROM session_players WHERE team_id = ' . $tid . ' AND token % 2 = 0'
        )->fetchColumn();

        return $n > 0;
    }

    /** Цель к ставкам: need монет (займ → купить вексель+займ → продать карту → аукцион). */
    private function botEnsureBetStack(array $s, array $bot, array $flags, int $need = 3): array
    {
        $pid = (int)$bot['id'];
        $need = max(1, $need);
        for ($i = 0; $i < 5 && (int)$bot['balance'] < $need; $i++) {
            $balBefore = (int)$bot['balance'];
            $blanks = (int)$this->db->query(
                'SELECT COUNT(*) FROM vouchers WHERE player_id = ' . $pid . ' AND status = "blank"'
            )->fetchColumn();

            if (!empty($flags['loan_bank']) && (int)$bot['loans_this_round'] === 0 && $blanks > 0) {
                try {
                    $this->loan($pid, (string)$bot['secret'], max(1, (int)$s['loan_limit']));
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    continue;
                } catch (Throwable) {
                }
            }

            if (
                $blanks === 0
                && !empty($flags['loan_bank'])
                && (int)$bot['loans_this_round'] === 0
                && (int)$bot['voucher_buys_this_round'] === 0
                && (int)$bot['balance'] >= (int)$this->cfg['voucher_bank_price']
            ) {
                try {
                    $this->buyVoucher($pid, (string)$bot['secret']);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    $this->loan($pid, (string)$bot['secret'], max(1, (int)$s['loan_limit']));
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    continue;
                } catch (Throwable) {
                }
            }

            // Монеты добываем картами (витрина / сокомандник). Вексель на аукцион
            // денег не даёт — его вешаем редко отдельно (botMaybeListMarkets).
            if (!empty($flags['card_market']) && (int)$bot['card_sold_this_round'] < self::CARD_MARKET_MAX) {
                $bot = $this->botRaiseBetFunds($s, $bot, $flags, true);
            }

            if ((int)$bot['balance'] <= $balBefore) {
                break;
            }
        }
        return $bot;
    }

    /**
     * Живая витрина: карты охотнее, вексель — только лишний бланк и с малым шансом.
     * Вексель за (лимит−1) пугает людей; карты интереснее смотреть и брать.
     */
    private function botMaybeListMarkets(array $s, array $bot, array $prof, array $flags): void
    {
        $pid = (int)$bot['id'];
        $sid = (int)$s['id'];

        if (!empty($flags['card_market']) && (int)$bot['card_sold_this_round'] < self::CARD_MARKET_MAX) {
            $sellP = (float)($prof['auction_sell'] ?? 0.5);
            // В руке оставляем запас на выкладку: не сливаем последнюю карту стороны.
            $handN = (int)$this->db->query(
                'SELECT COUNT(*) FROM player_cards WHERE player_id = ' . $pid
            )->fetchColumn();
            if ($handN >= 2 && $this->chance($sellP)) {
                $cardId = $this->pickHandCard($pid);
                if ($cardId && $this->listCardAuction($sid, $pid, $cardId, (int)$s['current_round'])) {
                    $this->db->prepare(
                        'UPDATE session_players SET card_sold_this_round = card_sold_this_round + 1 WHERE id = ?'
                    )->execute([$pid]);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                }
            }
        }

        if (
            empty($flags['voucher_sell'])
            || (int)($bot['voucher_sold_this_round'] ?? 0) > 0
        ) {
            return;
        }
        $blanks = (int)$this->db->query(
            'SELECT COUNT(*) FROM vouchers WHERE player_id = ' . $pid . ' AND status = "blank"'
        )->fetchColumn();
        // Лишний бланк: свой основной на займ не трогаем (нужно ≥2), либо уже брал займ в туре.
        $spare = $blanks >= 2 || ($blanks >= 1 && (int)$bot['loans_this_round'] > 0);
        $listP = (float)($prof['voucher_auction'] ?? 0.1);
        if ($spare && $this->chance($listP)) {
            try {
                $this->listVoucherAuction($pid, (string)$bot['secret']);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Добыть монету картой: сокомандник → любой покупатель → аукцион (даже если сокомандники бедны).
     * @param bool $forceList выставлять лот и при bal≥1, пока не набрали стек
     */
    private function botRaiseBetFunds(array $s, array $bot, array $flags, bool $forceList = false): array
    {
        $pid = (int)$bot['id'];
        if (!$forceList && (int)$bot['balance'] >= 1) {
            return $bot;
        }
        if (empty($flags['card_market']) || (int)$bot['card_sold_this_round'] >= self::CARD_MARKET_MAX) {
            return $bot;
        }
        $cardId = $this->pickHandCard($pid);
        if (!$cardId) {
            return $bot;
        }
        $teamId = (int)($bot['team_id'] ?? 0);
        $sid = (int)$s['id'];
        $buyerSql = 'SELECT * FROM session_players
             WHERE session_id = ' . $sid . ' AND id <> ' . $pid
            . ' AND balance >= 1 AND IFNULL(card_bought_this_round,0) = 0';
        if ($teamId > 0) {
            $buyerSql .= ' ORDER BY (team_id = ' . $teamId . ') DESC, balance DESC, token ASC LIMIT 8';
        } else {
            $buyerSql .= ' ORDER BY balance DESC, token ASC LIMIT 8';
        }
        $buyers = $this->db->query($buyerSql)->fetchAll();
        foreach ($buyers as $buyer) {
            $dup = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
            $dup->execute([(int)$buyer['id'], $cardId]);
            if ($dup->fetch()) {
                continue;
            }
            try {
                $this->sellCard($pid, (string)$bot['secret'], (int)$buyer['id'], $cardId);
                return $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
            } catch (Throwable) {
            }
        }
        // Сокомандники/стол не купили — не стесняемся, вешаем на аукцион.
        if ($this->listCardAuction($sid, $pid, $cardId, (int)$s['current_round'])) {
            $this->db->prepare('UPDATE session_players SET card_sold_this_round = card_sold_this_round + 1 WHERE id = ?')->execute([$pid]);
        }
        return $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
    }

    /** @return bool true если лот реально создан */
    private function listCardAuction(int $sid, int $sellerId, int $cardId, int $roundNo): bool
    {
        $this->ensureCardMarketSchema();
        $exists = $this->db->prepare(
            'SELECT id FROM card_auctions WHERE session_id = ? AND seller_id = ? AND card_id = ? AND status = "open"'
        );
        $exists->execute([$sid, $sellerId, $cardId]);
        if ($exists->fetch()) {
            return false;
        }
        $has = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
        $has->execute([$sellerId, $cardId]);
        if (!$has->fetch()) {
            throw new RuntimeException('Этой карты нет в руке');
        }
        // Убираем из руки сразу — иначе можно заиграть карту, пока лот висит.
        $this->db->prepare('DELETE FROM player_cards WHERE player_id = ? AND card_id = ?')->execute([$sellerId, $cardId]);
        $this->db->prepare(
            'INSERT INTO card_auctions (session_id, seller_id, card_id, price, status, round_number)
             VALUES (?,?,?,1,"open",?)'
        )->execute([$sid, $sellerId, $cardId, $roundNo]);
        $rid = null;
        try {
            $srow = $this->session($sid);
            $r = $this->currentRound($srow);
            $rid = $r ? (int)$r['id'] : null;
        } catch (Throwable) {
        }
        $price = (int)($this->cfg['card_trade_price'] ?? 1);
        $this->tx($sid, $rid, $sellerId, 'list_card_auction', $price, false, 'card ' . $cardId . ' round ' . $roundNo);
        return true;
    }

    /** Вернуть карты с непроданных лотов продавцам. */
    private function returnUnsoldAuctionCards(int $sid): void
    {
        $this->ensureCardMarketSchema();
        $lots = $this->db->prepare(
            'SELECT id, seller_id, card_id FROM card_auctions WHERE session_id = ? AND status = "open"'
        );
        $lots->execute([$sid]);
        $ins = $this->db->prepare('INSERT IGNORE INTO player_cards (player_id, card_id) VALUES (?,?)');
        foreach ($lots->fetchAll() as $lot) {
            $ins->execute([(int)$lot['seller_id'], (int)$lot['card_id']]);
        }
    }

    /**
     * Бот с пустой рукой и балансом >3 покупает чужой открытый лот (1 за тур).
     * В команде — сначала лоты сокомандников; иначе / дальше — самые старые лоты (дольше на витрине).
     */
    private function botBuyAuctionIfEmptyHand(array $s, array $bot): bool
    {
        $pid = (int)$bot['id'];
        if ((int)($bot['card_bought_this_round'] ?? 0) >= 1) {
            return false;
        }
        if ((int)$bot['balance'] <= 3) {
            return false;
        }
        $hand = (int)$this->db->query(
            'SELECT COUNT(*) FROM player_cards WHERE player_id = ' . $pid
        )->fetchColumn();
        if ($hand > 0) {
            return false;
        }
        $this->ensureCardMarketSchema();
        $sid = (int)$s['id'];
        $teamId = (int)($bot['team_id'] ?? 0);
        // Сокомандник DESC, затем возраст лота (меньший id = дольше висит).
        $lots = $this->db->query(
            'SELECT a.* FROM card_auctions a
             WHERE a.session_id = ' . $sid . ' AND a.status = "open" AND a.seller_id <> ' . $pid . '
             ORDER BY '
            . ($teamId > 0
                ? '(SELECT IFNULL(sp.team_id,0) FROM session_players sp WHERE sp.id = a.seller_id) = ' . $teamId . ' DESC, '
                : '')
            . 'a.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lots as $lot) {
            $price = (int)$lot['price'];
            if ((int)$bot['balance'] < $price) {
                continue;
            }
            $cardId = (int)$lot['card_id'];
            $dup = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
            $dup->execute([$pid, $cardId]);
            if ($dup->fetch()) {
                continue;
            }
            try {
                $this->buyAuction($pid, (string)$bot['secret'], (int)$lot['id']);
                return true;
            } catch (Throwable) {
            }
        }
        return false;
    }

    /**
     * После выставления лота человеком: бот-сокомандник с макс. балансом
     * (при равенстве — случайный) сразу покупает, если есть монета и лимит покупки.
     */
    private function teammateBotSnatchLot(int $sid, int $sellerId): void
    {
        $seller = $this->db->query('SELECT id, team_id FROM session_players WHERE id = ' . $sellerId)->fetch();
        if (!$seller) {
            return;
        }
        $teamId = (int)($seller['team_id'] ?? 0);
        if ($teamId <= 0) {
            return;
        }
        $lot = $this->db->prepare(
            'SELECT * FROM card_auctions WHERE session_id = ? AND seller_id = ? AND status = "open" ORDER BY id DESC LIMIT 1'
        );
        $lot->execute([$sid, $sellerId]);
        $lot = $lot->fetch();
        if (!$lot) {
            return;
        }
        $price = (int)$lot['price'];
        $cardId = (int)$lot['card_id'];
        // С T9: автопокупка только если у бота строго больше 3 монет (и одну карту за тур).
        $roundNo = (int)$this->session($sid)['current_round'];
        $balSql = $roundNo >= 9
            ? ' AND balance > 3 AND balance >= ' . $price
            : ' AND balance >= ' . $price;
        $cands = $this->db->query(
            'SELECT * FROM session_players
             WHERE session_id = ' . $sid . ' AND team_id = ' . $teamId . ' AND id <> ' . $sellerId
            . ' AND is_bot = 1' . $balSql . ' AND IFNULL(card_bought_this_round,0) = 0'
        )->fetchAll();
        if (!$cands) {
            return;
        }
        $eligible = [];
        foreach ($cands as $c) {
            $dup = $this->db->prepare('SELECT 1 FROM player_cards WHERE player_id = ? AND card_id = ?');
            $dup->execute([(int)$c['id'], $cardId]);
            if (!$dup->fetch()) {
                $eligible[] = $c;
            }
        }
        if (!$eligible) {
            return;
        }
        $maxBal = 0;
        foreach ($eligible as $c) {
            $maxBal = max($maxBal, (int)$c['balance']);
        }
        $top = array_values(array_filter($eligible, static fn(array $c): bool => (int)$c['balance'] === $maxBal));
        $buyer = $top[array_rand($top)];
        try {
            $this->buyAuction((int)$buyer['id'], (string)$buyer['secret'], (int)$lot['id']);
        } catch (Throwable) {
        }
    }

    private function ensureCardMarketSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $col = $this->db->query("SHOW COLUMNS FROM session_players LIKE 'card_bought_this_round'")->fetch();
        if (!$col) {
            $this->db->exec(
                'ALTER TABLE session_players ADD COLUMN card_bought_this_round TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER card_sold_this_round'
            );
        }
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS card_auctions (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              session_id INT UNSIGNED NOT NULL,
              seller_id INT UNSIGNED NOT NULL,
              card_id INT UNSIGNED NOT NULL,
              price TINYINT UNSIGNED NOT NULL DEFAULT 1,
              status ENUM("open","sold","expired","cancelled") NOT NULL DEFAULT "open",
              round_number TINYINT UNSIGNED NOT NULL DEFAULT 1,
              KEY idx_ca_session (session_id, status),
              CONSTRAINT fk_ca_session FOREIGN KEY (session_id) REFERENCES game_sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $done = true;
    }

    /** Вексель + займ, чтобы набрать need монеток (для входа / завершения команды). */
    private function botEnsureFunds(array $s, array $bot, int $need): array
    {
        $pid = (int)$bot['id'];
        $need = max(1, $need);
        $flags = $this->flags((int)$s['id']);
        if ((int)$bot['balance'] >= $need) {
            return $bot;
        }
        if (empty($flags['loan_bank'])) {
            return $bot;
        }
        $blanks = (int)$this->db->query(
            'SELECT COUNT(*) FROM vouchers WHERE player_id = ' . $pid . ' AND status = "blank"'
        )->fetchColumn();
        $price = (int)$this->cfg['voucher_bank_price'];
        if ($blanks === 0 && (int)$bot['voucher_buys_this_round'] === 0) {
            if ((int)$bot['balance'] >= $price) {
                try {
                    $this->buyVoucher($pid, (string)$bot['secret']);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    $blanks = (int)$this->db->query(
                        'SELECT COUNT(*) FROM vouchers WHERE player_id = ' . $pid . ' AND status = "blank"'
                    )->fetchColumn();
                } catch (Throwable) {
                }
            } elseif ((int)$bot['loans_this_round'] === 0) {
                // Нет монеты на вексель — выдаём вексель, займ сразу покроет вход в команду.
                try {
                    $this->db->prepare(
                        'INSERT INTO vouchers (player_id, status, loan_limit, loaned_amount) VALUES (?, "blank", ?, 0)'
                    )->execute([$pid, (int)$s['loan_limit']]);
                    $this->db->prepare('UPDATE session_players SET voucher_buys_this_round = 1 WHERE id = ?')->execute([$pid]);
                    $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
                    $blanks = 1;
                } catch (Throwable) {
                }
            }
        }
        // Займ всегда на весь текущий лимит (3, позже 5) — иначе после взноса нечем ставить.
        if ($blanks > 0 && (int)$bot['loans_this_round'] === 0 && (int)$bot['balance'] < $need) {
            $take = max(1, (int)$s['loan_limit']);
            try {
                $this->loan($pid, (string)$bot['secret'], $take);
                $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch() ?: $bot;
            } catch (Throwable) {
            }
        }
        return $bot;
    }

    private function botTeams(array $s, array $bot, array $prof): void
    {
        $pid = (int)$bot['id'];
        $sid = (int)$s['id'];
        $type = (string)($bot['bot_type'] ?? 'cautious');
        $mine = $this->db->prepare('SELECT * FROM teams WHERE session_id = ? AND captain_id = ? AND status = "forming"');
        $mine->execute([$sid, $pid]);
        $forming = $mine->fetch();
        if ($forming) {
            $acc = (int)$this->db->query('SELECT COUNT(*) FROM team_invites WHERE team_id = ' . (int)$forming['id'] . ' AND status = "accepted"')->fetchColumn();
            if ($acc >= 2) {
                $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_captain_fee']);
                try {
                    $this->finalizeTeam($pid, $bot['secret']);
                } catch (Throwable) {
                }
            } else {
                $free = $this->db->query(
                    'SELECT id FROM session_players WHERE session_id = ' . $sid
                    . ' AND id <> ' . $pid . ' AND (team_id IS NULL OR team_id = 0) ORDER BY is_bot DESC, id LIMIT 4'
                )->fetchAll(PDO::FETCH_COLUMN);
                foreach ($free as $fid) {
                    try {
                        $this->inviteTeam($pid, $bot['secret'], (int)$fid);
                    } catch (Throwable) {
                    }
                    $acc = (int)$this->db->query(
                        'SELECT COUNT(*) FROM team_invites WHERE team_id = ' . (int)$forming['id'] . ' AND status = "accepted"'
                    )->fetchColumn();
                    if ($acc >= 2) {
                        break;
                    }
                }
                $acc = (int)$this->db->query(
                    'SELECT COUNT(*) FROM team_invites WHERE team_id = ' . (int)$forming['id'] . ' AND status = "accepted"'
                )->fetchColumn();
                if ($acc >= 2) {
                    $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_captain_fee']);
                    try {
                        $this->finalizeTeam($pid, $bot['secret']);
                    } catch (Throwable) {
                    }
                }
            }
            return;
        }
        if (!$bot['team_id']) {
            $inv = $this->db->prepare(
                'SELECT i.team_id FROM team_invites i JOIN teams t ON t.id = i.team_id
                 WHERE i.player_id = ? AND i.status = "pending" AND t.status = "forming" LIMIT 1'
            );
            $inv->execute([$pid]);
            $tid = $inv->fetchColumn();
            if ($tid) {
                $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_member_fee']);
                $this->botAnswerTeamInvite($bot, (int)$tid);
                return;
            }
        }
        if (!empty($bot['team_id']) || Bots::refusesTeams($type)) {
            return;
        }
        $createP = (float)($prof['team_create'] ?? 0);
        if (Bots::isCaptainType($type)) {
            $createP = max($createP, 0.92);
        }
        if (!$this->chance($createP)) {
            return;
        }
        $free = $this->db->query(
            'SELECT id FROM session_players WHERE session_id = ' . $sid
            . ' AND id <> ' . $pid . ' AND (team_id IS NULL OR team_id = 0) ORDER BY is_bot DESC, id LIMIT 4'
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count($free) < 2) {
            return;
        }
        $bot = $this->botEnsureFunds($s, $bot, (int)$this->cfg['team_captain_fee']);
        try {
            $this->createTeam($pid, $bot['secret'], 'Бот-звено ' . $bot['token']);
            $bot = $this->db->query('SELECT * FROM session_players WHERE id = ' . $pid)->fetch();
            $tid = (int)($bot['team_id'] ?? 0);
            if ($tid) {
                $this->inviteTeam($pid, $bot['secret'], (int)$free[0]);
                $this->inviteTeam($pid, $bot['secret'], (int)$free[1]);
            }
        } catch (Throwable) {
        }
    }

    private function botAnswerTeamInvite(array $bot, int $teamId): void
    {
        $type = (string)($bot['bot_type'] ?? 'cautious');
        $prof = Bots::profile($type);
        $memFee = (int)$this->cfg['team_member_fee'];
        $pid = (int)$bot['id'];
        $s = $this->session((int)$bot['session_id']);
        $bot = $this->botEnsureFunds($s, $bot, $memFee);
        $broke = (int)$bot['balance'] < $memFee;
        // Капитан / палубный / маклер почти всегда входят, если есть монета.
        $joinP = (float)($prof['team_join'] ?? 0);
        if (Bots::likesJoin($type)) {
            $joinP = max($joinP, 0.85);
        }
        $refuse = $broke || Bots::refusesTeams($type) || !$this->chance($joinP);
        try {
            if ($refuse) {
                $this->declineTeam($pid, (string)$bot['secret'], $teamId);
            } else {
                $this->acceptTeam($pid, (string)$bot['secret'], $teamId);
            }
        } catch (Throwable) {
        }
    }

    private function botMate(int $sid, int $pid, int $teamId): ?int
    {
        if ($teamId) {
            $q = $this->db->prepare('SELECT id FROM session_players WHERE session_id = ? AND team_id = ? AND id <> ? ORDER BY RAND() LIMIT 1');
            $q->execute([$sid, $teamId, $pid]);
            $id = $q->fetchColumn();
            if ($id) {
                return (int)$id;
            }
        }
        $q = $this->db->prepare('SELECT id FROM session_players WHERE session_id = ? AND id <> ? ORDER BY RAND() LIMIT 1');
        $q->execute([$sid, $pid]);
        $id = $q->fetchColumn();
        return $id ? (int)$id : null;
    }

    private function pickHandCard(int $pid): ?int
    {
        $q = $this->db->prepare('SELECT card_id FROM player_cards WHERE player_id = ? ORDER BY RAND() LIMIT 1');
        $q->execute([$pid]);
        $id = $q->fetchColumn();
        return $id ? (int)$id : null;
    }

    /** Карта из руки продавца, которой ещё нет у покупателя (иначе любая). */
    private function pickHandCardForBuyer(int $sellerId, int $buyerId): ?int
    {
        $q = $this->db->prepare(
            'SELECT pc.card_id FROM player_cards pc
             WHERE pc.player_id = ?
               AND NOT EXISTS (
                 SELECT 1 FROM player_cards b WHERE b.player_id = ? AND b.card_id = pc.card_id
               )
             ORDER BY RAND() LIMIT 1'
        );
        $q->execute([$sellerId, $buyerId]);
        $id = $q->fetchColumn();
        if ($id) {
            return (int)$id;
        }
        return $this->pickHandCard($sellerId);
    }

    /**
     * Выбор слота ставки.
     * @param float $teamLoyalty 1.0 / 0.75 / 0.5 — шанс поставить на карту своей команды
     */
    private function pickBetSlot(int $rid, int $pid, float $followPile, float $teamLoyalty = 0.75): ?int
    {
        $slots = $this->db->prepare('SELECT slot_num, pile, player_id FROM board_slots WHERE round_id = ? AND player_id <> ?');
        $slots->execute([$rid, $pid]);
        $slots = $slots->fetchAll(PDO::FETCH_ASSOC);
        if (!$slots) {
            return null;
        }
        $pickAmong = static function (array $pool, float $follow) : int {
            $max = 0;
            foreach ($pool as $s) {
                $max = max($max, (int)$s['pile']);
            }
            $p = $max >= 2 ? $follow : ($follow * 0.2);
            if ($max > 0 && (random_int(1, 1000) / 1000) <= $p) {
                $tops = array_values(array_filter($pool, static fn($s) => (int)$s['pile'] === $max));
                return (int)$tops[random_int(0, count($tops) - 1)]['slot_num'];
            }
            return (int)$pool[random_int(0, count($pool) - 1)]['slot_num'];
        };

        $teamId = (int)$this->db->query('SELECT IFNULL(team_id,0) FROM session_players WHERE id = ' . $pid)->fetchColumn();
        if ($teamId > 0) {
            $mateIds = $this->db->prepare('SELECT id FROM session_players WHERE team_id = ? AND id <> ?');
            $mateIds->execute([$teamId, $pid]);
            $mates = array_map('intval', $mateIds->fetchAll(PDO::FETCH_COLUMN));
            $mateSlots = array_values(array_filter(
                $slots,
                static fn($s) => in_array((int)$s['player_id'], $mates, true)
            ));
            $otherSlots = array_values(array_filter(
                $slots,
                static fn($s) => !in_array((int)$s['player_id'], $mates, true)
            ));
            // Приверженность фракции (100/75/50); иначе своеволие — ставка мимо своих.
            if ($mateSlots) {
                if ($this->chance($teamLoyalty) || !$otherSlots) {
                    return $pickAmong($mateSlots, $followPile);
                }
                return $pickAmong($otherSlots, $followPile);
            }
        }
        return $pickAmong($slots, $followPile);
    }

    private function chance(float $p): bool
    {
        return (random_int(1, 1000) / 1000) <= $p;
    }

    private function uniqueCode(): string
    {
        do {
            $code = '';
            $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            for ($i = 0; $i < 6; $i++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $q = $this->db->prepare('SELECT 1 FROM game_sessions WHERE code = ?');
            $q->execute([$code]);
        } while ($q->fetch());
        return $code;
    }

    private function auth(int $pid, string $secret): array
    {
        $q = $this->db->prepare('SELECT * FROM session_players WHERE id = ? AND secret = ?');
        $q->execute([$pid, $secret]);
        $row = $q->fetch();
        if (!$row) {
            throw new RuntimeException('Сессия игрока недействительна');
        }
        return $row;
    }

    private function session(int $id): array
    {
        $q = $this->db->prepare('SELECT * FROM game_sessions WHERE id = ?');
        $q->execute([$id]);
        return $q->fetch() ?: throw new RuntimeException('Нет катки');
    }

    private function sessionByCode(string $code): ?array
    {
        $q = $this->db->prepare('SELECT * FROM game_sessions WHERE code = ?');
        $q->execute([strtoupper(trim($code))]);
        return $q->fetch() ?: null;
    }

    private function currentRound(array $s): array
    {
        $q = $this->db->prepare('SELECT * FROM rounds WHERE session_id = ? AND number = ?');
        $q->execute([$s['id'], $s['current_round']]);
        return $q->fetch() ?: throw new RuntimeException('Нет текущего тура');
    }

    /**
     * Публичный снимок тура: фаза, подпись, дедлайн, секунды до конца.
     * @param array<string,mixed> $round
     * @param array<string,mixed>|null $ruleCard
     * @return array<string,mixed>
     */
    private function roundPublic(array $round, ?array $ruleCard, int $maxRounds): array
    {
        $phase = (string)$round['phase'];
        $phaseLabel = match ($phase) {
            'lay' => 'Выкладка карт',
            'bet' => 'Сделки / ставки',
            'settle' => 'Итог тура',
            'rule', 'situation' => 'Правило тура',
            default => $phase,
        };
        $endsAt = null;
        if ($phase === 'lay' && !empty($round['lay_ends_at'])) {
            $endsAt = (string)$round['lay_ends_at'];
        } elseif ($phase === 'bet' && !empty($round['bet_ends_at'])) {
            $endsAt = (string)$round['bet_ends_at'];
        } elseif ($phase === 'settle' && !empty($round['settle_ends_at'])) {
            $endsAt = (string)$round['settle_ends_at'];
        }
        $left = null;
        if ($endsAt) {
            $left = max(0, strtotime($endsAt) - time());
        }
        return [
            'number' => (int)$round['number'],
            'max_rounds' => $maxRounds,
            'phase' => $phase,
            'phase_label' => $phaseLabel,
            'laying_side' => $round['laying_side'],
            'betting_side' => $round['betting_side'],
            'rule_code' => $round['rule_code'],
            'rule_title' => $ruleCard['title'] ?? null,
            'rule_body' => $ruleCard['body'] ?? null,
            'lay_ends_at' => $round['lay_ends_at'],
            'bet_ends_at' => $round['bet_ends_at'],
            'settle_ends_at' => $round['settle_ends_at'] ?? null,
            'ends_at' => $endsAt,
            'seconds_left' => $left,
            'extend_options' => [60, 180, 300, 600],
        ];
    }

    private function isSide(array $me, string $side): bool
    {
        $white = ((int)$me['token'] % 2 === 0);
        return $side === 'white' ? $white : !$white;
    }

    private function canBet(array $me, array $r): bool
    {
        $flags = $this->flags((int)$me['session_id']);
        if (!empty($flags['all_can_bet'])) {
            return true;
        }
        return $this->isSide($me, $r['betting_side']);
    }

    private function canLay(array $me, array $r): bool
    {
        $flags = $this->flags((int)$me['session_id']);
        if (!empty($flags['all_can_lay'])) {
            return true;
        }
        return $this->isSide($me, $r['laying_side']);
    }

    private function sidePlayers(int $sid, string $side): int
    {
        $mod = $side === 'white' ? '= 0' : '= 1';
        return (int)$this->db->query("SELECT COUNT(*) FROM session_players WHERE session_id = $sid AND token % 2 $mod")->fetchColumn();
    }

    private function flags(int $sid): array
    {
        $s = $this->session($sid);
        $codes = $this->db->prepare('SELECT rule_code FROM session_rules WHERE session_id = ?');
        $codes->execute([$sid]);
        return Rules::flagsFromCodes($codes->fetchAll(PDO::FETCH_COLUMN), (int)$s['loan_limit']);
    }

    private function activeRules(int $sid): array
    {
        $q = $this->db->prepare('SELECT rule_code, round_number FROM session_rules WHERE session_id = ? ORDER BY round_number');
        $q->execute([$sid]);
        $out = [];
        foreach ($q->fetchAll() as $row) {
            $card = Rules::card($row['rule_code']);
            $out[] = [
                'id' => $row['rule_code'],
                'from_round' => (int)$row['round_number'],
                'title' => $card['title'] ?? $row['rule_code'],
                'body' => $card['body'] ?? '',
            ];
        }
        return $out;
    }

    private function betTotal(int $rid, int $pid): int
    {
        $q = $this->db->prepare('SELECT COALESCE(SUM(amount),0) FROM bets WHERE round_id = ? AND player_id = ?');
        $q->execute([$rid, $pid]);
        return (int)$q->fetchColumn();
    }

    private function betOnSlot(int $rid, int $pid, int $slot): int
    {
        $q = $this->db->prepare('SELECT COALESCE(SUM(amount),0) FROM bets WHERE round_id = ? AND player_id = ? AND slot_num = ?');
        $q->execute([$rid, $pid, $slot]);
        return (int)$q->fetchColumn();
    }

    private function thisPlayingRound(array $s): array
    {
        if ($s['status'] !== 'playing') {
            throw new RuntimeException('Недоступно');
        }
        $r = $this->currentRound($s);
        if ($r['phase'] === 'settle') {
            throw new RuntimeException('Сделки закрыты');
        }
        return $r;
    }

    private function enterRedeem(int $sid): void
    {
        $s = $this->session($sid);
        if ($s['status'] === 'redeem' || $s['status'] === 'finished') {
            return;
        }
        // Конец катки: непроданные лоты возвращаем в руки.
        $this->returnUnsoldAuctionCards($sid);
        $this->db->prepare('UPDATE card_auctions SET status = "expired" WHERE session_id = ? AND status = "open"')->execute([$sid]);
        $this->ensureVoucherAuctionSchema();
        $this->db->prepare('UPDATE voucher_auctions SET status = "expired" WHERE session_id = ? AND status = "open"')->execute([$sid]);
        $this->ensureDepositSchema();
        $per = (int)$this->cfg['deposit_out'];
        $ps = $this->db->query(
            'SELECT id, deposited FROM session_players WHERE session_id = ' . $sid . ' AND deposited > 0'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($ps as $row) {
            $units = (int)$row['deposited'];
            $out = $units * $per;
            $this->db->prepare('UPDATE session_players SET balance = balance + ?, deposited = 0 WHERE id = ?')
                ->execute([$out, (int)$row['id']]);
            $this->tx($sid, null, (int)$row['id'], 'deposit_payout', $out, false, 'вклад 5→6 ×' . $units);
        }
        $this->db->prepare('UPDATE game_sessions SET status = "redeem" WHERE id = ?')->execute([$sid]);
        // Боты сразу гасят векселя (люди — кнопкой на экране выкупа).
        try {
            $this->botsRedeemVouchers($sid);
        } catch (Throwable) {
            // не блокируем конец катки
        }
        try {
            $this->writeCommuniqueLog($sid);
        } catch (Throwable) {
            // лог не должен ломать конец катки
        }
        try {
            BotStats::recordSession($this->db, $sid);
        } catch (Throwable) {
            // рейтинг ботов — побочный эффект
        }
    }

    /** Коммюнике катки + файлы в data/logs (для скачивания и завтрашнего разбора). */
    public function communiqueFor(int $pid, string $secret): array
    {
        $me = $this->auth($pid, $secret);
        $sid = (int)$me['session_id'];
        $report = $this->buildCommunique($sid);
        $files = $this->writeCommuniqueLog($sid, $report);
        return [
            'communique' => $report,
            'markdown' => Communique::toMarkdown($report),
            'excel_xml' => Communique::toExcelXml($report),
            'files' => [
                'basename' => $files['basename'] ?? null,
                'rel_json' => isset($files['basename']) ? 'data/logs/' . $files['basename'] . '.json' : null,
                'rel_md' => isset($files['basename']) ? 'data/logs/' . $files['basename'] . '.md' : null,
                'rel_xls' => isset($files['basename']) ? 'data/logs/' . $files['basename'] . '.xls' : null,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function buildCommunique(int $sid): array
    {
        $s = $this->session($sid);
        return Communique::build($this->db, $s, $this->cfg);
    }

    /**
     * @param array<string,mixed>|null $report
     * @return array{json:string,md:string,dir:string,basename:string}
     */
    private function writeCommuniqueLog(int $sid, ?array $report = null): array
    {
        $report ??= $this->buildCommunique($sid);
        return Communique::persist($report, dirname(__DIR__));
    }

    /** deposited = число активных вкладов; deposits_this_round — лимит «раз в тур». */
    private function ensureDepositSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $col = $this->db->query("SHOW COLUMNS FROM session_players LIKE 'deposits_this_round'")->fetch();
        $freshCol = false;
        if (!$col) {
            $this->db->exec(
                'ALTER TABLE session_players ADD COLUMN deposits_this_round TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER deposited'
            );
            $freshCol = true;
        }
        $meta = $this->db->query("SHOW COLUMNS FROM session_players LIKE 'deposited'")->fetch(PDO::FETCH_ASSOC);
        if ($meta && stripos((string)($meta['Type'] ?? ''), 'tinyint(1)') !== false) {
            $this->db->exec('ALTER TABLE session_players MODIFY deposited TINYINT UNSIGNED NOT NULL DEFAULT 0');
        }
        // Старый смысл deposited=2 («выплачен») → 0 единиц. Делаем при первом появлении колонки тура.
        if ($freshCol) {
            $this->db->exec('UPDATE session_players SET deposited = 0 WHERE deposited = 2');
        }
        $done = true;
    }

    private function randomCardNotInHand(int $pid): int
    {
        $me = $this->db->prepare('SELECT session_id FROM session_players WHERE id = ?');
        $me->execute([$pid]);
        $sid = (int)$me->fetchColumn();
        $s = $this->session($sid);
        $pack = $this->packId((string)($s['pack_id'] ?? 'ink-yard'));
        $q = $this->db->prepare('SELECT id FROM association_cards WHERE pack_id = ? AND id NOT IN (SELECT card_id FROM player_cards WHERE player_id = ?) ORDER BY RAND() LIMIT 1');
        $q->execute([$pack, $pid]);
        $id = $q->fetchColumn();
        if (!$id) {
            $q = $this->db->prepare('SELECT id FROM association_cards WHERE id NOT IN (SELECT card_id FROM player_cards WHERE player_id = ?) ORDER BY RAND() LIMIT 1');
            $q->execute([$pid]);
            $id = $q->fetchColumn();
        }
        if (!$id) {
            throw new RuntimeException('В банке не осталось новых карт');
        }
        return (int)$id;
    }

    private function packId(string $pack): string
    {
        $allowed = ['ink-yard', 'blue-dossier', 'balcony-tales'];
        return in_array($pack, $allowed, true) ? $pack : 'ink-yard';
    }

    private function tx(int $sid, ?int $rid, ?int $pid, string $type, int $amount, bool $spend, ?string $meta): void
    {
        $this->db->prepare('INSERT INTO transactions (session_id, round_id, player_id, type, amount, spend, meta) VALUES (?,?,?,?,?,?,?)')
            ->execute([$sid, $rid, $pid, $type, $amount, $spend ? 1 : 0, $meta]);
    }

    private function cleanName(string $n): string
    {
        $n = trim($n);
        if ($n === '' || mb_strlen($n) > 80) {
            throw new RuntimeException('Имя 1–80 символов');
        }
        return $n;
    }

    public function setDrink(int $pid, string $secret, string $drink): array
    {
        $me = $this->auth($pid, $secret);
        $tag = $this->drink($drink);
        $this->db->prepare('UPDATE session_players SET drink_tag = ? WHERE id = ?')->execute([$tag, $pid]);
        return $this->stateFor($pid, $secret);
    }

    private function drink(string $d): string
    {
        return $d === 'blue' ? 'blue' : 'steklyshki';
    }
}
