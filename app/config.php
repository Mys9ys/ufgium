<?php

declare(strict_types=1);

$base = [
    'db' => [
        'host' => '127.0.1.16',
        'port' => 3306,
        'name' => 'ufgium',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name' => 'UFGium',
        /** Публичный URL сайта (Beget). Нужен для VK redirect. */
        'app_url' => 'http://ufgium.loc',
        'vk_app_id' => 0,
        'vk_secure_key' => '',
        'max_players' => 24,
        'max_rounds' => 10,
        'start_token' => 14,
        'token_max' => 99,
        /** Подсказка для доната: выбрать конкретный номер (руб.). Логика оплаты — позже. */
        'token_buy_rub' => 7000,
        'start_gold' => 1,
        'hand_size' => 6,
        'loan_limit' => 3,
        'loan_limit_t2_rule' => 5,
        /** Выкладка карт: 5 минут. */
        'lay_seconds' => 300,
        /** Ставки / сделки: 7 минут. */
        'bet_seconds' => 420,
        /** Итог тура (подтверждение): 5 минут, потом автопереход. */
        'settle_seconds' => 300,
        /** Пауза между ходами ботов (сек) — строго по одному. */
        'bot_act_gap_seconds' => 5,
        /** Облачко «думает» перед ходом (сек). */
        'bot_think_seconds' => 2,
        'voucher_bank_price' => 1,
        /** Fallback; в игре цена = loan_limit − 1 (см. base_voucher_bank_shop). */
        'voucher_sell_price' => 2,
        'card_bank_price' => 1,
        'card_trade_price' => 1,
        'p2p_loan_amount' => 1,
        'deposit_in' => 5,
        'deposit_out' => 6,
        'team_captain_fee' => 2,
        'team_member_fee' => 1,
        'debt_rub_per_coin' => 100,
    ],
];

$localPath = __DIR__ . '/config.local.php';
if (is_file($localPath)) {
    $local = require $localPath;
    if (is_array($local)) {
        if (!empty($local['db']) && is_array($local['db'])) {
            $base['db'] = array_merge($base['db'], $local['db']);
        }
        if (!empty($local['app']) && is_array($local['app'])) {
            $base['app'] = array_merge($base['app'], $local['app']);
        }
    }
}

return $base;
