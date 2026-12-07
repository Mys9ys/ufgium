<?php

declare(strict_types=1);

/**
 * Каст и таланты ботов.
 * Источник пула: data/bots-cast-draft-c50.json (синхронизировано в CAST).
 * Шкала: 100% / 75% / 50%. Зрителей нет.
 */
final class Bots
{
    /** @var array<string, array<string, mixed>> */
    public const TYPES = [
        'captain' => [
            'name' => 'Капитан',
            'lay' => 1.00,
            'bet' => 1.00,
            'loan' => 0.75,
            /** Покупка векселя у банка (редко — бумаги пугают). */
            'voucher' => 0.25,
            /** Выставить свой вексель на витрину (ещё реже карт). */
            'voucher_auction' => 0.15,
            'follow_pile' => 0.75,
            'p2p' => 0.50,
            'deposit' => 0.50,
            'bank_card' => 0.50,
            /** Карты на витрине — основной товар. */
            'auction_sell' => 0.75,
            'auction_buy' => 0.50,
            'team_create' => 0.85,
            'team_join' => 0.40,
            /** Приверженность команде (ставки на своих). 1 − это своеволие. */
            'team_loyalty' => 1.00,
        ],
        'crew' => [
            'name' => 'Палубный',
            'lay' => 0.75,
            'bet' => 0.75,
            'loan' => 0.50,
            'voucher' => 0.25,
            'voucher_auction' => 0.10,
            'follow_pile' => 0.75,
            'p2p' => 0.50,
            'deposit' => 0.50,
            'bank_card' => 0.50,
            'auction_sell' => 0.65,
            'auction_buy' => 0.50,
            'team_create' => 0.15,
            'team_join' => 0.90,
            'team_loyalty' => 0.75,
        ],
        'broker' => [
            'name' => 'Маклер',
            'lay' => 0.75,
            'bet' => 0.75,
            'loan' => 1.00,
            'voucher' => 0.50,
            'voucher_auction' => 0.25,
            'follow_pile' => 0.75,
            'p2p' => 0.75,
            'deposit' => 0.75,
            'bank_card' => 0.75,
            'auction_sell' => 0.90,
            'auction_buy' => 0.85,
            'team_create' => 0.25,
            'team_join' => 0.50,
            'team_loyalty' => 0.50,
        ],
        'cautious' => [
            'name' => 'Осторожный',
            'lay' => 0.50,
            'bet' => 0.50,
            'loan' => 0.50,
            'voucher' => 0.15,
            'voucher_auction' => 0.05,
            'follow_pile' => 0.50,
            'p2p' => 0.50,
            'deposit' => 0.50,
            'bank_card' => 0.50,
            'auction_sell' => 0.40,
            'auction_buy' => 0.40,
            'team_create' => 0.05,
            'team_join' => 0.25,
            'team_loyalty' => 0.75,
        ],
        'grinder' => [
            'name' => 'Добытчик',
            'lay' => 1.00,
            'bet' => 1.00,
            'loan' => 0.75,
            'voucher' => 0.25,
            'voucher_auction' => 0.10,
            'follow_pile' => 0.75,
            'p2p' => 0.50,
            'deposit' => 0.50,
            'bank_card' => 0.75,
            'auction_sell' => 0.85,
            'auction_buy' => 0.75,
            'team_create' => 0.00,
            'team_join' => 0.05,
            'team_loyalty' => 0.50,
        ],
    ];

    /** Старые id → новые (если в БД остались прошлые катки). */
    private const LEGACY = [
        'bot_shy' => 'cautious',
        'bot_solo_active' => 'grinder',
        'bot_leader' => 'captain',
        'bot_team_mid' => 'crew',
        'bot_team_active' => 'crew',
        'bot_spectator' => 'cautious',
        'bot_schemer' => 'broker',
    ];

    /**
     * 50 постоянных персонажей (стиль C).
     * @var list<array{key:string,name:string,bio:string,type:string}>
     */
    public const CAST = [
        ['key' => 'wet_seal', 'name' => 'Мокрая Печать', 'bio' => 'маклер · витрина и займы', 'type' => 'broker'],
        ['key' => 'quiet_lift', 'name' => 'Тихий Лифт', 'bio' => 'осторожный · пол активности', 'type' => 'cautious'],
        ['key' => 'rusty_token', 'name' => 'Ржавый Жетон', 'bio' => 'маклер · крутит лоты', 'type' => 'broker'],
        ['key' => 'chipped_tray', 'name' => 'Сколотый Лоток', 'bio' => 'маклер · всегда что-то продаёт', 'type' => 'broker'],
        ['key' => 'crooked_stamp', 'name' => 'Кривой Штамп', 'bio' => 'капитан · тянет набор', 'type' => 'captain'],
        ['key' => 'sleepy_archive', 'name' => 'Сонный Архив', 'bio' => 'осторожный · экономный ход', 'type' => 'cautious'],
        ['key' => 'sticky_label', 'name' => 'Липкий Ярлык', 'bio' => 'палубный · со своими', 'type' => 'crew'],
        ['key' => 'dim_lantern', 'name' => 'Тусклый Фонарь', 'bio' => 'осторожный · без рывков', 'type' => 'cautious'],
        ['key' => 'leaky_envelope', 'name' => 'Дырявый Конверт', 'bio' => 'добытчик · рука любой ценой', 'type' => 'grinder'],
        ['key' => 'foreign_pass', 'name' => 'Чужой Пропуск', 'bio' => 'капитан · зовёт в команду', 'type' => 'captain'],
        ['key' => 'grey_basement', 'name' => 'Серый Подвал', 'bio' => 'осторожный · тихий стол', 'type' => 'cautious'],
        ['key' => 'night_stamp', 'name' => 'Ночной Штемпель', 'bio' => 'капитан · всегда в деле', 'type' => 'captain'],
        ['key' => 'boiled_belt', 'name' => 'Вареный Ремень', 'bio' => 'добытчик · соло', 'type' => 'grinder'],
        ['key' => 'crumpled_form', 'name' => 'Мятый Бланк', 'bio' => 'палубный · входит в звено', 'type' => 'crew'],
        ['key' => 'cold_safe', 'name' => 'Холодный Сейф', 'bio' => 'капитан · тяжёлый голос', 'type' => 'captain'],
        ['key' => 'dusty_order', 'name' => 'Пыльный Ордер', 'bio' => 'маклер · бумага и монеты', 'type' => 'broker'],
        ['key' => 'creaky_box', 'name' => 'Скрипучий Ящик', 'bio' => 'добытчик · не пасует зря', 'type' => 'grinder'],
        ['key' => 'pale_badge', 'name' => 'Бледный Значок', 'bio' => 'маклер · скупка и сбыт', 'type' => 'broker'],
        ['key' => 'narrow_hall', 'name' => 'Узкий Коридор', 'bio' => 'палубный · держится команды', 'type' => 'crew'],
        ['key' => 'deaf_intercom', 'name' => 'Глухой Домофон', 'bio' => 'капитан · собирает троих', 'type' => 'captain'],
        ['key' => 'damp_threshold', 'name' => 'Сырой Порог', 'bio' => 'палубный · на пороге кучи', 'type' => 'crew'],
        ['key' => 'cracked_bolt', 'name' => 'Треснутый Засов', 'bio' => 'добытчик · ломает банк', 'type' => 'grinder'],
        ['key' => 'askew_pocket', 'name' => 'Косой Карман', 'bio' => 'добытчик · карту любой ценой', 'type' => 'grinder'],
        ['key' => 'long_queue', 'name' => 'Длинная Очередь', 'bio' => 'палубный · ждёт своих', 'type' => 'crew'],
        ['key' => 'torn_ticket', 'name' => 'Рваный Талон', 'bio' => 'маклер · лоты с рук', 'type' => 'broker'],
        ['key' => 'fog_copier', 'name' => 'Туманный Копир', 'bio' => 'добытчик · копирует успех', 'type' => 'grinder'],
        ['key' => 'yellow_sticker', 'name' => 'Жёлтый Стикер', 'bio' => 'палубный · яркий в звене', 'type' => 'crew'],
        ['key' => 'heavy_lock', 'name' => 'Тяжёлый Замок', 'bio' => 'капитан · якорь стола', 'type' => 'captain'],
        ['key' => 'dull_protocol', 'name' => 'Скучный Протокол', 'bio' => 'осторожный · по правилам', 'type' => 'cautious'],
        ['key' => 'warm_xerox', 'name' => 'Тёплый Ксерокс', 'bio' => 'капитан · размножает давление', 'type' => 'captain'],
        ['key' => 'broken_shelf', 'name' => 'Ломаный Стеллаж', 'bio' => 'добытчик · всё с полки', 'type' => 'grinder'],
        ['key' => 'sour_kettle', 'name' => 'Кислый Чайник', 'bio' => 'добытчик · кипит на ставках', 'type' => 'grinder'],
        ['key' => 'dry_marker', 'name' => 'Сухой Фломастер', 'bio' => 'добытчик · пишет расход', 'type' => 'grinder'],
        ['key' => 'chilly_screen', 'name' => 'Стылый Экран', 'bio' => 'осторожный · смотрит и считает', 'type' => 'cautious'],
        ['key' => 'stained_desk', 'name' => 'Пятнистый Стол', 'bio' => 'палубный · за общим столом', 'type' => 'crew'],
        ['key' => 'mute_buzzer', 'name' => 'Немой Гудок', 'bio' => 'осторожный · редко орёт', 'type' => 'cautious'],
        ['key' => 'skew_numerator', 'name' => 'Сбитый Нумератор', 'bio' => 'капитан · ведёт счёт', 'type' => 'captain'],
        ['key' => 'empty_stapler', 'name' => 'Пустой Степлер', 'bio' => 'маклер · скрепляет сделки', 'type' => 'broker'],
        ['key' => 'smoky_calendar', 'name' => 'Дымный Календарь', 'bio' => 'маклер · считает туры', 'type' => 'broker'],
        ['key' => 'sharp_stapler_gun', 'name' => 'Резкий Скобкострел', 'bio' => 'капитан · бьёт первым', 'type' => 'captain'],
        ['key' => 'murky_puddle', 'name' => 'Мутная Лужа', 'bio' => 'осторожный · стоит в стороне', 'type' => 'cautious'],
        ['key' => 'raspy_receiver', 'name' => 'Хриплый Приёмник', 'bio' => 'добытчик · ловит сигнал кучи', 'type' => 'grinder'],
        ['key' => 'spare_key', 'name' => 'Лишний Ключ', 'bio' => 'маклер · лишний ход на рынке', 'type' => 'broker'],
        ['key' => 'late_ring', 'name' => 'Поздний Звонок', 'bio' => 'осторожный · входит поздно', 'type' => 'cautious'],
        ['key' => 'thin_cord', 'name' => 'Тонкий Шнур', 'bio' => 'палубный · тянется к своим', 'type' => 'crew'],
        ['key' => 'hard_file', 'name' => 'Жёсткий Файлик', 'bio' => 'капитан · жёсткий набор', 'type' => 'captain'],
        ['key' => 'fresh_inkwell', 'name' => 'Свежий Черниларь', 'bio' => 'палубный · свежая кровь звена', 'type' => 'crew'],
        ['key' => 'round_seal', 'name' => 'Круглая Пломба', 'bio' => 'палубный · закрывает состав', 'type' => 'crew'],
        ['key' => 'whisper_calc', 'name' => 'Шепчущий Калькулятор', 'bio' => 'маклер · считает до ставки', 'type' => 'broker'],
        ['key' => 'stale_punch', 'name' => 'Чёрствый Дырокол', 'bio' => 'осторожный · дырки в плане', 'type' => 'cautious'],
    ];

    public static function normalizeType(string $type): string
    {
        if (isset(self::TYPES[$type])) {
            return $type;
        }
        return self::LEGACY[$type] ?? 'cautious';
    }

    public static function rotation(): array
    {
        return ['captain', 'crew', 'broker', 'cautious', 'grinder'];
    }

    public static function sandboxTarget(int $humans): int
    {
        return match (true) {
            $humans <= 0 => 0,
            $humans === 1 => 6,
            $humans === 2 => 12,
            $humans === 3 => 18,
            default => 24,
        };
    }

    public static function profile(string $type): array
    {
        $type = self::normalizeType($type);
        return self::TYPES[$type] ?? self::TYPES['cautious'];
    }

    /** Не рвутся в команду. */
    public static function refusesTeams(string $type): bool
    {
        $type = self::normalizeType($type);
        return in_array($type, ['cautious', 'grinder'], true);
    }

    public static function isCaptainType(string $type): bool
    {
        return self::normalizeType($type) === 'captain';
    }

    /** Типы, которые охотно входят в чужой набор. */
    public static function likesJoin(string $type): bool
    {
        $type = self::normalizeType($type);
        return in_array($type, ['captain', 'crew', 'broker'], true);
    }

    /** Полный каталог для хоста / админа. */
    public static function catalog(): array
    {
        return array_map(static fn(array $c): array => [
            'key' => $c['key'],
            'name' => $c['name'],
            'bio' => $c['bio'],
            'type' => $c['type'],
            'archetype' => self::TYPES[$c['type']]['name'] ?? $c['type'],
        ], self::CAST);
    }

    public static function byKey(string $key): ?array
    {
        foreach (self::CAST as $c) {
            if ($c['key'] === $key) {
                return $c;
            }
        }
        return null;
    }

    public static function byName(string $name): ?array
    {
        foreach (self::CAST as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Следующие N свободных персонажей (имена, ещё не занятые за столом).
     * @param list<string> $usedNames
     * @return list<array{key:string,name:string,bio:string,type:string}>
     */
    public static function pickFree(array $usedNames, int $need): array
    {
        $used = array_fill_keys($usedNames, true);
        $pool = self::CAST;
        shuffle($pool);
        $out = [];
        foreach ($pool as $c) {
            if (isset($used[$c['name']])) {
                continue;
            }
            $out[] = $c;
            if (count($out) >= $need) {
                break;
            }
        }
        $i = 1;
        $rot = self::rotation();
        while (count($out) < $need) {
            $type = $rot[(count($out) + $i) % count($rot)];
            $prof = self::profile($type);
            $name = $prof['name'] . ' · ' . $i;
            if (isset($used[$name])) {
                $i++;
                continue;
            }
            $out[] = [
                'key' => $type . '_' . $i,
                'name' => $name,
                'bio' => 'запасной из архива',
                'type' => $type,
            ];
            $i++;
        }
        return $out;
    }

    public static function tipLine(string $name, ?string $bio, int $balance, bool $isMe = false): string
    {
        $who = $name . ($isMe ? ' · ты' : '');
        if ($bio !== null && $bio !== '') {
            return $who . ' — ' . $bio . "\n" . 'монеты ' . $balance;
        }
        return $who . "\n" . 'монеты ' . $balance;
    }
}
