# Деплой UFGium на Beget (ufgium.ru)

## Что уже в коде
- Аккаунты: email/пароль + VK ID OAuth (`app/Auth.php`)
- Секреты: `app/config.local.php` (не в git; образец — `config.local.php.example`)
- Репозиторий: `https://github.com/Mys9ys/ufgium.git`

## Ошибка `Access denied for user 'root'@'localhost' (using password: NO)`

Сайт ещё читает **локальный** дефолт из `config.php` (root без пароля).  
На Beget нужен файл **`app/config.local.php`** с реальной БД из панели. Без него VK/почта не заработают.

## 1. Beget: сайт и БД
1. Домен **ufgium.ru** → сайт в панели Beget, корень = каталог сайта (куда клонируем репо).
2. PHP **8.1+** (лучше 8.2/8.3).
3. **MySQL → Создать БД** + пользователя, привязать пользователя к БД (все права). Запомни: host (часто `localhost`), имя БД, логин, пароль.
4. Включи HTTPS (Let's Encrypt в панели).

## 2. Git на сервере
В SSH Beget (или «Git» в панели):

```bash
cd ~/ufgium.ru   # или путь к document root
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
        'app_url' => 'https://ufgium.ru',
        'vk_app_id' => 12345678,           // ID приложения VK
        'vk_secure_key' => 'секретный_ключ',
    ],
];
```

### Миграция таблиц
После сохранения `config.local.php`:

```bash
php scripts/migrate.php
# или в браузере (ключ = migrate_key из config.local.php):
# https://ufgium.ru/scripts/migrate.php?key=ВАШ_КЛЮЧ
```

Скрипт накатит `sql/schema.sql` + `users` / `user_id`.  
Карты/ситуации: если счётчики пустые — залей дамп с локалки или прогони `install.php` там, где есть права на seed (на Beget обычно только миграция схемы).

## 4. Приложение VK ID (вход на сайте)
Новые приложения из кабинета VK ID **не работают** через старый `oauth.vk.com` (будет `Security Error`).  
У нас вход идёт через `https://id.vk.ru/authorize` + PKCE.

1. [id.vk.ru](https://id.vk.ru/about/business/go/) → приложение платформы **Web**.
2. Базовый домен: `ufgium.ru`.
3. Доверенный redirect URL: `https://ufgium.ru/api/auth/vk/callback` (точно так).
4. В `config.local.php`:
   - `vk_app_id` — ID приложения
   - `vk_service_token` — **сервисный** ключ доступа (не «защищённый»)
5. Scope: email (если нужно).

Без `vk_app_id` кнопка VK не откроет OAuth (email/пароль всё равно работают).

## 5. Проверка с телефона
1. `https://ufgium.ru/` — экран входа.
2. Создай аккаунт email **или** «Войти через VK».
3. Создай катку → открой join-ссылку во втором браузере / инкогнито → войди другим аккаунтом → «За стол».

## 6. Обновления через git

```bash
cd ~/ufgium.ru
git pull origin main
```

`config.local.php` не перезапишется (в `.gitignore`).

## Локально
- Dev БД как раньше в `config.php`.
- Для проверки VK OAuth нужен публичный HTTPS (или туннель) + тот же redirect в кабинете VK.
