<?php

declare(strict_types=1);

require_once __DIR__ . '/Db.php';

/**
 * Аккаунты сайта: email/пароль и VK ID.
 * Сессия PHP cookie — личность; session_players.secret — место за столом.
 */
final class Auth
{
    private PDO $db;
    private array $cfg;

    public function __construct(?PDO $pdo = null)
    {
        $this->db = $pdo ?? Db::pdo();
        $all = require __DIR__ . '/config.php';
        $this->cfg = $all['app'] ?? [];
        $this->ensureSchema();
        $this->bootSession();
    }

    private function bootSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        session_name('ufgium_sess');
        session_set_cookie_params([
            'lifetime' => 60 * 60 * 24 * 30,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public function ensureSchema(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS users (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              email VARCHAR(190) NULL,
              password_hash VARCHAR(255) NULL,
              vk_id BIGINT UNSIGNED NULL,
              display_name VARCHAR(80) NOT NULL DEFAULT "",
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              last_login_at DATETIME NULL,
              UNIQUE KEY uq_users_email (email),
              UNIQUE KEY uq_users_vk (vk_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $col = $this->db->query("SHOW COLUMNS FROM session_players LIKE 'user_id'")->fetch();
        if (!$col) {
            $this->db->exec(
                'ALTER TABLE session_players
                 ADD COLUMN user_id INT UNSIGNED NULL AFTER session_id,
                 ADD KEY idx_sp_user (user_id)'
            );
        }
        $done = true;
    }

    /** @return array{id:int,email:?string,vk_id:?int,display_name:string}|null */
    public function user(): ?array
    {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid < 1) {
            return null;
        }
        $q = $this->db->prepare(
            'SELECT id, email, vk_id, display_name FROM users WHERE id = ? LIMIT 1'
        );
        $q->execute([$uid]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            unset($_SESSION['user_id']);
            return null;
        }
        return [
            'id' => (int)$row['id'],
            'email' => $row['email'] !== null ? (string)$row['email'] : null,
            'vk_id' => $row['vk_id'] !== null ? (int)$row['vk_id'] : null,
            'display_name' => (string)$row['display_name'],
        ];
    }

    public function requireUser(): array
    {
        $u = $this->user();
        if (!$u) {
            throw new RuntimeException('Нужно войти в аккаунт');
        }
        return $u;
    }

    /** @return array{user:array} */
    public function me(): array
    {
        $u = $this->user();
        return [
            'user' => $u,
            'vk_enabled' => $this->vkConfigured(),
        ];
    }

    public function register(string $email, string $password, string $displayName): array
    {
        $email = $this->normalizeEmail($email);
        $displayName = $this->cleanName($displayName);
        if ($email === '') {
            throw new RuntimeException('Укажи email');
        }
        if (strlen($password) < 6) {
            throw new RuntimeException('Пароль от 6 символов');
        }
        if ($displayName === '') {
            throw new RuntimeException('Как тебя звать?');
        }
        $exists = $this->db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $exists->execute([$email]);
        if ($exists->fetch()) {
            throw new RuntimeException('Этот email уже зарегистрирован');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->prepare(
            'INSERT INTO users (email, password_hash, display_name, last_login_at) VALUES (?,?,?,NOW())'
        )->execute([$email, $hash, $displayName]);
        $id = (int)$this->db->lastInsertId();
        $this->loginSession($id);
        return $this->me();
    }

    public function login(string $email, string $password): array
    {
        $email = $this->normalizeEmail($email);
        if ($email === '' || $password === '') {
            throw new RuntimeException('Email и пароль обязательны');
        }
        $q = $this->db->prepare(
            'SELECT id, password_hash FROM users WHERE email = ? LIMIT 1'
        );
        $q->execute([$email]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['password_hash']) || !password_verify($password, (string)$row['password_hash'])) {
            throw new RuntimeException('Неверный email или пароль');
        }
        $id = (int)$row['id'];
        $this->db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$id]);
        $this->loginSession($id);
        return $this->me();
    }

    public function logout(): array
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
        $this->bootSession();
        return ['user' => null, 'vk_enabled' => $this->vkConfigured()];
    }

    public function vkConfigured(): bool
    {
        $id = (int)($this->cfg['vk_app_id'] ?? 0);
        $secret = (string)($this->cfg['vk_secure_key'] ?? '');
        return $id > 0 && $secret !== '' && $secret !== 'CHANGE_ME';
    }

    public function vkStartRedirect(): void
    {
        if (!$this->vkConfigured()) {
            throw new RuntimeException('VK ID не настроен (vk_app_id / vk_secure_key)');
        }
        $state = bin2hex(random_bytes(16));
        $_SESSION['vk_oauth_state'] = $state;
        $params = http_build_query([
            'client_id' => (int)$this->cfg['vk_app_id'],
            'display' => 'page',
            'redirect_uri' => $this->vkRedirectUri(),
            'scope' => 'email',
            'response_type' => 'code',
            'v' => '5.199',
            'state' => $state,
        ]);
        header('Location: https://oauth.vk.com/authorize?' . $params);
        exit;
    }

    /** Callback после VK: логин и редирект на сайт. */
    public function vkCallback(?string $code, ?string $state, ?string $error = null): void
    {
        $appUrl = rtrim((string)($this->cfg['app_url'] ?? ''), '/');
        if ($appUrl === '') {
            $appUrl = $this->requestOrigin();
        }
        $fail = static function (string $msg) use ($appUrl): void {
            header('Location: ' . $appUrl . '/?auth_error=' . rawurlencode($msg));
            exit;
        };
        if ($error) {
            $fail('Вход через VK отменён');
        }
        if (!$code) {
            $fail('Нет кода VK');
        }
        $expect = (string)($_SESSION['vk_oauth_state'] ?? '');
        unset($_SESSION['vk_oauth_state']);
        if ($expect === '' || !hash_equals($expect, (string)$state)) {
            $fail('Сессия VK устарела — попробуй ещё раз');
        }
        try {
            $token = $this->vkExchangeCode($code);
            $vkId = (int)($token['user_id'] ?? 0);
            if ($vkId < 1) {
                throw new RuntimeException('VK не вернул user_id');
            }
            $profile = $this->vkFetchUser($vkId, (string)$token['access_token']);
            $email = null;
            if (!empty($token['email'])) {
                $email = $this->normalizeEmail((string)$token['email']);
            }
            $name = $this->cleanName(
                trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''))
            );
            if ($name === '') {
                $name = 'Игрок VK';
            }
            $userId = $this->upsertVkUser($vkId, $name, $email);
            $this->loginSession($userId);
        } catch (Throwable $e) {
            $fail($e->getMessage());
        }
        header('Location: ' . $appUrl . '/?auth=vk_ok');
        exit;
    }

    private function upsertVkUser(int $vkId, string $displayName, ?string $email): int
    {
        $q = $this->db->prepare('SELECT id, email, display_name FROM users WHERE vk_id = ? LIMIT 1');
        $q->execute([$vkId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $id = (int)$row['id'];
            $newEmail = $row['email'];
            if ($email && !$newEmail) {
                // Не перетираем чужой email.
                $taken = $this->db->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
                $taken->execute([$email, $id]);
                if (!$taken->fetch()) {
                    $newEmail = $email;
                }
            }
            $this->db->prepare(
                'UPDATE users SET display_name = ?, email = ?, last_login_at = NOW() WHERE id = ?'
            )->execute([
                $displayName !== '' ? $displayName : (string)$row['display_name'],
                $newEmail,
                $id,
            ]);
            return $id;
        }
        if ($email) {
            $byEmail = $this->db->prepare('SELECT id FROM users WHERE email = ? AND vk_id IS NULL LIMIT 1');
            $byEmail->execute([$email]);
            $link = $byEmail->fetch(PDO::FETCH_ASSOC);
            if ($link) {
                $id = (int)$link['id'];
                $this->db->prepare(
                    'UPDATE users SET vk_id = ?, display_name = ?, last_login_at = NOW() WHERE id = ?'
                )->execute([$vkId, $displayName, $id]);
                return $id;
            }
        }
        $this->db->prepare(
            'INSERT INTO users (email, password_hash, vk_id, display_name, last_login_at)
             VALUES (NULL, NULL, ?, ?, NOW())'
        )->execute([$vkId, $displayName]);
        return (int)$this->db->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function vkExchangeCode(string $code): array
    {
        $url = 'https://oauth.vk.com/access_token?' . http_build_query([
            'client_id' => (int)$this->cfg['vk_app_id'],
            'client_secret' => (string)$this->cfg['vk_secure_key'],
            'redirect_uri' => $this->vkRedirectUri(),
            'code' => $code,
        ]);
        $raw = $this->httpGet($url);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['access_token'])) {
            $msg = is_array($data) ? (string)($data['error_description'] ?? $data['error'] ?? 'token error') : 'token error';
            throw new RuntimeException('VK token: ' . $msg);
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function vkFetchUser(int $vkId, string $accessToken): array
    {
        $url = 'https://api.vk.com/method/users.get?' . http_build_query([
            'user_ids' => $vkId,
            'fields' => 'photo_100',
            'access_token' => $accessToken,
            'v' => '5.199',
        ]);
        $raw = $this->httpGet($url);
        $data = json_decode($raw, true);
        $u = $data['response'][0] ?? null;
        return is_array($u) ? $u : [];
    }

    private function httpGet(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                throw new RuntimeException('HTTP: ' . $err);
            }
            return (string)$body;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 15]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new RuntimeException('HTTP запрос к VK не удался');
        }
        return $body;
    }

    private function loginSession(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
    }

    private function vkRedirectUri(): string
    {
        $base = rtrim((string)($this->cfg['app_url'] ?? ''), '/');
        if ($base === '') {
            $base = $this->requestOrigin();
        }
        return $base . '/api/auth/vk/callback';
    }

    private function requestOrigin(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 80);
        }
        return $name;
    }
}
