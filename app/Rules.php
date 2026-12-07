<?php

declare(strict_types=1);

final class Rules
{
    /**
     * Карточки на тур (строка или список — несколько сразу).
     * T1–T2 пусто; T3 команды + вексель/займ у банка;
     * T4 чёрный рынок + дружеский кредит;
     * T5 общий стол + докупка карты у банка;
     * T6 кредитное послабление + вклад 5→6; T7 тяжёлая ставка; T8 дробление;
     * T9 инкогнито стенда; T11 открытый стол (все кладут + все ставят, инкогнито).
     * Догонка = часть дробного пыла (отдельной карты нет).
     */
    public const DRAW = [
        3 => ['rule_teams_of_3', 'rule_loan_bank_r3'],
        4 => ['rule_card_market', 'rule_p2p_loan'],
        5 => ['rule_all_can_bet', 'rule_buy_cards_bank'],
        6 => ['rule_loan_limit_5', 'rule_deposit_5_6'],
        7 => 'rule_bet_3_one',
        8 => 'rule_bet_split',
        9 => 'rule_hide_owners',
        11 => 'rule_open_table',
    ];

    public static function catalog(): array
    {
        static $c = null;
        if ($c !== null) {
            return $c;
        }
        $path = dirname(__DIR__) . '/data/rules.json';
        $json = json_decode((string)file_get_contents($path), true);
        $c = [];
        foreach ($json['cards'] ?? [] as $card) {
            $c[$card['id']] = $card;
        }
        return $c;
    }

    public static function card(string $id): ?array
    {
        return self::catalog()[$id] ?? null;
    }

    /** @return list<string> */
    public static function forRound(int $num): array
    {
        $v = self::DRAW[$num] ?? null;
        if ($v === null) {
            return [];
        }
        return is_array($v) ? array_values($v) : [$v];
    }

    public static function primaryForRound(int $num): ?string
    {
        $all = self::forRound($num);
        return $all[0] ?? null;
    }

    public static function emptyFlags(): array
    {
        return [
            'bet_split' => false,
            'bet_max_per_slot' => 1,
            'bet_total_cap' => 1,
            'p2p_loan' => false,
            'p2p_loan_max' => 1,
            'teams' => false,
            'card_market' => false,
            'card_bank' => false,
            'deposit' => false,
            'voucher_sell' => true,
            /** Продажа векселя банку: лимит займа − 1 (при 3 → 2, при 5 → 4). */
            'voucher_sell_price' => 2,
            'loan_bank' => false,
            'loan_limit' => 3,
            'hide_owners' => false,
            /** Скрывать, кто поставил (анонимные кружки). open_table; в UI — туры 11–12. */
            'hide_betters' => false,
            'open_table' => false,
            'all_can_bet' => false,
            'all_can_lay' => false,
            'layer_can_vote' => false,
        ];
    }

    public static function flagsFromCodes(array $codes, int $sessionLoanLimit): array
    {
        $f = self::emptyFlags();
        $f['loan_limit'] = $sessionLoanLimit;
        $f['voucher_sell'] = true;
        $f['voucher_sell_price'] = max(1, $sessionLoanLimit - 1);
        foreach ($codes as $code) {
            $card = self::card($code);
            $flags = $card['flags'] ?? [];
            if ($code === 'rule_loan_bank_r3') {
                $f['loan_bank'] = true;
            }
            if ($code === 'rule_loan_limit_5') {
                $f['loan_limit'] = (int)($flags['new_loan_limit'] ?? 5);
                $f['voucher_sell_price'] = max(1, $f['loan_limit'] - 1);
            }
            if ($code === 'rule_bet_3_one') {
                // Три на одну карту, без дробления по слотам.
                $f['bet_max_per_slot'] = (int)($flags['bet_max_per_slot'] ?? 3);
                $f['bet_total_cap'] = (int)($flags['bet_total_cap'] ?? 3);
            }
            if ($code === 'rule_bet_split') {
                $f['bet_split'] = true;
                $f['bet_max_per_slot'] = (int)($flags['bet_max_per_slot'] ?? 3);
                $f['bet_total_cap'] = (int)($flags['bet_total_cap'] ?? 3);
            }
            if ($code === 'rule_p2p_loan') {
                $f['p2p_loan'] = true;
                $f['p2p_loan_max'] = (int)($flags['p2p_loan_max'] ?? 1);
            }
            if ($code === 'rule_teams_of_3') {
                $f['teams'] = true;
            }
            if ($code === 'rule_card_market') {
                $f['card_market'] = true;
            }
            if ($code === 'rule_buy_cards_bank') {
                $f['card_bank'] = true;
            }
            if ($code === 'rule_deposit_5_6') {
                $f['deposit'] = true;
            }
            if ($code === 'rule_hide_owners') {
                $f['hide_owners'] = true;
            }
            if ($code === 'rule_all_can_bet') {
                $f['all_can_bet'] = true;
                $f['layer_can_vote'] = true;
            }
            if ($code === 'rule_open_table') {
                $f['all_can_lay'] = true;
                $f['all_can_bet'] = true;
                $f['layer_can_vote'] = true;
                $f['hide_owners'] = true;
                $f['open_table'] = true;
                $f['hide_betters'] = true;
            }
            if ($code === 'rule_layer_can_vote') {
                $f['layer_can_vote'] = true;
            }
        }
        return $f;
    }
}
