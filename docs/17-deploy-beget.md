# Деплой UFGium на Beget (mytaskb.ru)

## Что уже в коде
- Аккаунты: email/пароль + VK ID OAuth (`app/Auth.php`)
- Секреты: `app/config.local.php` (не в git; образец — `config.local.php.example`)
- Репозиторий: `https://github.com/Mys9ys/ufgium.git`

## 1. Beget: сайт и БД
1. Домен **mytaskb.ru** → сайт в панели Beget, корень = каталог сайта (куда клонируем репо).
2. PHP **8.1+** (лучше 8.2/8.3).
3. Создай MySQL БД + пользователя, запомни host/name/user/pass.
4. Включи HTTPS (Let's Encrypt в панели).

## 2. Git на сервере
В SSH Beget (или «Git» в панели):

```bash
cd ~/mytaskb.ru   # или путь к document root
git clone https://github.com/Mys9ys/ufgium.git .
# если каталог не пустой:
# git init && git remote add origin https://github.com/Mys9ys/ufgium.git && git pull origin main
```

Document root должен отдавать `index.php`, `api/`, `assets/`.  
`.htaccess` уже проксирует `/api/...` → `api/index.php?r=...`.

## 3. config.local.php на сервере

```bash
cp app/config.local.php.example app/config.local.php
nano app/config.local.php
```

Заполни:

```php
return [
    'db' => [
        'host' => 'localhost',      // или хост из панели Beget
        'port' => 3306,
        'name' => 'ИМЯ_БД',
        'user' => 'ЮЗЕР_БД',
        'pass' => 'ПАРОЛЬ_БД',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'app_url' => 'https://mytaskb.ru',
        'vk_app_id' => 12345678,           // ID приложения VK
        'vk_secure_key' => 'секретный_ключ',
    ],
];
```

Таблицы: либо импорт `sql/schema.sql`, либо первый заход на сайт — `Auth`/`BotStats` допишут недостающие колонки.  
Карты/ситуации: если пусто — прогони локальный `install.php` логику или залей дамп с dev.

## 4. Приложение VK (вход на сайте)
1. [dev.vk.com](https://dev.vk.com) → создать приложение → тип **Веб-сайт**.
2. Базовый домен: `mytaskb.ru`.
3. Trusted redirect URI: `https://mytaskb.ru/api/auth/vk/callback`
4. Скопируй **ID** и **Защищённый ключ** в `config.local.php`.
5. Права: достаточно базовых + email (если просишь).

Без `vk_app_id` кнопка «Войти через VK» на сервере не откроет OAuth (email/пароль всё равно работают).

## 5. Проверка с телефона
1. `https://mytaskb.ru/` — экран входа.
2. Создай аккаунт email **или** «Войти через VK».
3. Создай катку → открой join-ссылку во втором браузере / инкогнито → войди другим аккаунтом → «За стол».

## 6. Обновления через git

```bash
cd ~/mytaskb.ru
git pull origin main
```

`config.local.php` не перезапишется (в `.gitignore`).

## Локально
- Dev БД как раньше в `config.php`.
- Для проверки VK OAuth нужен публичный HTTPS (или туннель) + тот же redirect в кабинете VK.
