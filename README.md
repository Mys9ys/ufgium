# UFGium

Приложение под симбиозные игры **«Департамент странных синих дел»** (DSSD).  
Квиз/настолка с электронным гроссбухом: **браузер + VK Mini Apps** (один веб-клиент).

## Сейчас
Прод: **https://ufgium.ru/** · локально: `http://ufgium.loc/` или `http://127.0.0.1:8088/` (PHP 8.3 + MariaDB).

Стек сознательно узкий: веб-UI + PHP API. Аккаунты: **VK ID** + email/пароль ([`docs/17-deploy-beget.md`](docs/17-deploy-beget.md)). Mini App позже подхватит тот же `vk_id` ([`docs/16-vk-mini-app.md`](docs/16-vk-mini-app.md)).

### Playtest
```bash
php scripts/smoke_bot_bets.php          # быстрый smoke ставок ботов
php scripts/start_live24.php            # живой стол 24 → data/logs/live24-latest.json
php scripts/live24_host_loop.php        # агент-хост для live24
```

## Документы
- [`docs/01-ufg1-rules.md`](docs/01-ufg1-rules.md) — сводка правил
- [`docs/10-round-state-machine.md`](docs/10-round-state-machine.md) — фазы тура
- [`docs/12-rules-master-table.md`](docs/12-rules-master-table.md) — таблица правил
- [`docs/13-architecture.md`](docs/13-architecture.md) — архитектура
- [`docs/14-mvp.md`](docs/14-mvp.md) — срез MVP
- [`docs/16-vk-mini-app.md`](docs/16-vk-mini-app.md) — VK Mini Apps
- [`data/rules.json`](data/rules.json) — каталог правил для кода

## Референсы
`refs/ufg1/` — реквизит, застолье, Excel первой партии.
