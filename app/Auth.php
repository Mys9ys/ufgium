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
        return (int)($this->cfg['vk_app_id'] ?? 0) > 0;
    }

    public function vkStartRedirect(): void
    {
        if (!$this->vkConfigured()) {
            throw new RuntimeException('VK ID не настроен (vk_app_id)');
        }
        // state ≥ 32 символов; PKCE обязателен для приложений из кабинета VK ID.
        $state = bin2hex(random_bytes(16));
        $verifier = $this->vkPkceVerifier();
        $challenge = $this->vkPkceChallenge($verifier);
        $_SESSION['vk_oauth_state'] = $state;
        $_SESSION['vk_code_verifier'] = $verifier;
        $params = http_build_query([
            'response_type' => 'code',
            'client_id' => (int)$this->cfg['vk_app_id'],
            'redirect_uri' => $this->vkRedirectUri(),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'email',
        ]);
        header('Location: https://id.vk.ru/authorize?' . $params);
        exit;
    }

    /**
     * Callback после VK ID.
     * Query: code, state, device_id — или payload={json}.
     *
     * @param array<string,string> $query
     */
    public function vkCallback(array $query): void
    {
        $appUrl = rtrim((string)($this->cfg['app_url'] ?? ''), '/');
        if ($appUrl === '') {
            $appUrl = $this->requestOrigin();
        }
        $fail = static function (string $msg) use ($appUrl): void {
            header('Location: ' . $appUrl . '/?auth_error=' . rawurlencode($msg));
            exit;
        };

        if (!empty($query['payload'])) {
            $payload = json_decode(urldecode($query['payload']), true);
            if (is_array($payload)) {
                foreach (['code', 'state', 'device_id', 'type', 'error'] as $k) {
                    if (isset($payload[$k]) && !isset($query[$k])) {
                        $query[$k] = (string)$payload[$k];
                    }
                }
            }
        }

        if (!empty($query['error'])) {
            $fail('Вход через VK отменён');
        }
        $code = isset($query['code']) ? (string)$query['code'] : '';
        $state = isset($query['state']) ? (string)$query['state'] : '';
        $deviceId = isset($query['device_id']) ? (string)$query['device_id'] : '';
        if ($code === '') {
            $fail('Нет кода VK');
        }
        $expect = (string)($_SESSION['vk_oauth_state'] ?? '');
        $verifier = (string)($_SESSION['vk_code_verifier'] ?? '');
        unset($_SESSION['vk_oauth_state'], $_SESSION['vk_code_verifier']);
        if ($expect === '' || $verifier === '' || !hash_equals($expect, $state)) {
            $fail('Сессия VK устарела — попробуй ещё раз');
        }
        if ($deviceId === '') {
            $fail('VK не вернул device_id');
        }
        try {
            $token = $this->vkExchangeCode($code, $verifier, $deviceId, $state);
            $vkId = (int)($token['user_id'] ?? 0);
            $access = (string)($token['access_token'] ?? '');
            if ($vkId < 1 || $access === '') {
                throw new RuntimeException('VK не вернул user_id/token');
            }
            $profile = $this->vkFetchUser($access);
            $email = null;
            if (!empty($token['email'])) {
                $email = $this->normalizeEmail((string)$token['email']);
            } elseif (!empty($profile['email'])) {
                $email = $this->normalizeEmail((string)$profile['email']);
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
    private function vkExchangeCode(string $code, string $verifier, string $deviceId, string $state): array
    {
        $fields = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => (string)(int)$this->cfg['vk_app_id'],
            'device_id' => $deviceId,
            'redirect_uri' => $this->vkRedirectUri(),
            'state' => $state,
        ];
        // Конфиденциальные приложения VK ID: сервисный ключ (не «защищённый»).
        $service = (string)($this->cfg['vk_service_token'] ?? '');
        if ($service === '' || $service === 'CHANGE_ME') {
            $service = (string)($this->cfg['vk_secure_key'] ?? '');
        }
        if ($service !== '' && $service !== 'CHANGE_ME') {
            $fields['service_token'] = $service;
        }
        $raw = $this->httpPost('https://id.vk.ru/oauth2/auth', $fields);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['access_token'])) {
            $msg = is_array($data) ? (string)($data['error_description'] ?? $data['error'] ?? $raw) : $raw;
            throw new RuntimeException('VK token: ' . $msg);
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function vkFetchUser(string $accessToken): array
    {
        $raw = $this->httpPost('https://id.vk.ru/oauth2/user_info', [
            'access_token' => $accessToken,
            'client_id' => (string)(int)$this->cfg['vk_app_id'],
        ]);
        $data = json_decode($raw, true);
        $u = is_array($data) ? ($data['user'] ?? null) : null;
        return is_array($u) ? $u : [];
    }

    private function vkPkceVerifier(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_';
        $out = '';
        for ($i = 0; $i < 64; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    private function vkPkceChallenge(string $verifier): string
    {
        $hash = hash('sha256', $verifier, true);
        return rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
    }

    /** @param array<string,string> $fields */
    private function httpPost(string $url, array $fields): string
    {
        $body = http_build_query($fields);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($resp === false) {
                throw new RuntimeException('HTTP: ' . $err);
            }
            return (string)$resp;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => 15,
            ],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            throw new RuntimeException('HTTP POST к VK не удался');
        }
        return $resp;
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
