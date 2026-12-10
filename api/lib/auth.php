<?php
// Вход по паролю → токен сессии (заголовок, не cookie: сайт и API на разных адресах). Port of src/auth.ts.
declare(strict_types=1);
defined('GL') || exit;

const SESSION_DAYS = 180;
const MAX_FAILURES = 5;
const WINDOW_SECONDS = 15 * 60;
const LOCK_SECONDS = 15 * 60;

function safe_equal(string $a, string $b): bool
{
    return hash_equals(hash('sha256', $a), hash('sha256', $b));
}

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function stored_secret(PDO $db, string $key, callable $make): string
{
    $existing = get_setting($db, $key);
    if ($existing) return $existing;
    $value = $make();
    set_setting($db, $key, $value);
    return $value;
}

class Auth
{
    private string $password;
    private string $secret;
    private string $passwordTag;

    public function __construct(private PDO $db, array $config)
    {
        $this->password = (string) ($config['APP_PASSWORD'] ?? '');
        $this->secret = stored_secret($db, 'sessionSecret', fn() => bin2hex(random_bytes(32)));
        // Binding the signature to the password logs everyone out when APP_PASSWORD changes.
        $this->passwordTag = hash('sha256', 'greatlinks:' . $this->password);
    }

    public function passwordConfigured(): bool { return $this->password !== ''; }

    private function sign(int $expires): string
    {
        return b64url(hash_hmac('sha256', "session.$expires.{$this->passwordTag}", $this->secret, true));
    }

    private function isLocked(string $ip, float $now): bool
    {
        $rows = db_all($this->db, 'SELECT at FROM login_attempts WHERE ip = ? AND at >= ? ORDER BY at DESC', [$ip, gl_iso($now - WINDOW_SECONDS - LOCK_SECONDS)]);
        $failures = array_map(fn($r) => strtotime($r['at']), $rows);
        if (count($failures) < MAX_FAILURES) return false;
        $latest = $failures[0];
        if ($now - $latest >= LOCK_SECONDS) return false;
        return count(array_filter($failures, fn($t) => $latest - $t < WINDOW_SECONDS)) >= MAX_FAILURES;
    }

    /** ['ok' => true, 'token' => …] or ['ok' => false, 'reason' => bad|locked|unconfigured] */
    public function login(string $given, string $ip): array
    {
        if ($this->password === '') return ['ok' => false, 'reason' => 'unconfigured'];
        $now = microtime(true);
        if ($this->isLocked($ip, $now)) return ['ok' => false, 'reason' => 'locked'];
        if (!safe_equal($given, $this->password)) {
            db_run($this->db, 'INSERT INTO login_attempts (ip, at) VALUES (?, ?)', [$ip, gl_iso($now)]);
            db_run($this->db, 'DELETE FROM login_attempts WHERE at < ?', [gl_iso($now - 86400)]);
            return ['ok' => false, 'reason' => 'bad'];
        }
        db_run($this->db, 'DELETE FROM login_attempts WHERE ip = ?', [$ip]);
        $expires = (int) floor($now * 1000) + SESSION_DAYS * 86400 * 1000;
        return ['ok' => true, 'token' => $expires . '.' . $this->sign($expires)];
    }

    public function verifySession(?string $token): bool
    {
        if ($this->password === '' || !$token) return false;
        $dot = strpos($token, '.');
        if ($dot === false) return false;
        $expiresRaw = substr($token, 0, $dot);
        if (!ctype_digit($expiresRaw)) return false;
        $expires = (int) $expiresRaw;
        if ($expires <= microtime(true) * 1000) return false;
        return safe_equal(substr($token, $dot + 1), $this->sign($expires));
    }

    public function captureToken(): string
    {
        return stored_secret($this->db, 'captureToken', fn() => b64url(random_bytes(32)));
    }

    public function rotateCaptureToken(): string
    {
        $token = b64url(random_bytes(32));
        set_setting($this->db, 'captureToken', $token);
        return $token;
    }

    public function verifyCaptureToken(?string $token): bool
    {
        if (!$token) return false;
        $current = get_setting($this->db, 'captureToken');
        return $current !== null && $current !== '' && safe_equal($token, $current);
    }
}
