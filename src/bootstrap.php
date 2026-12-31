<?php
declare(strict_types=1);

/**
 * Application bootstrap: env loading, security headers, session, CSRF, and SQLite PDO.
 */

function load_env_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if ($name !== '' && getenv($name) === false) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
        }
    }
}

function app_env(string $key, string $default = ''): string
{
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
}

function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

function init_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool
{
    $expected = $_SESSION['csrf_token'] ?? '';
    return $expected !== '' && is_string($token) && hash_equals($expected, $token);
}

function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $rootDir = dirname(__DIR__);
    $rawPath = app_env('DB_PATH', '../storage/chat.sqlite');
    $dbPath = str_starts_with($rawPath, '/')
        ? $rawPath
        : $rootDir . DIRECTORY_SEPARATOR . ltrim(str_replace(['../', '..\\'], '', $rawPath), '/\\');

    $dbDir = dirname($dbPath);
    if (!is_dir($dbDir)) {
        mkdir($dbDir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    migrate_db($pdo);
    return $pdo;
}

function migrate_db(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            last_seen_at INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL
        );

        CREATE TABLE IF NOT EXISTS channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            description TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL
        );

        CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            channel_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            body TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (channel_id) REFERENCES channels(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE INDEX IF NOT EXISTS idx_messages_channel_id ON messages(channel_id, id);
    SQL);

    $count = (int) $pdo->query('SELECT COUNT(*) FROM channels')->fetchColumn();
    if ($count === 0) {
        $now = time();
        $stmt = $pdo->prepare('INSERT INTO channels (name, description, created_at) VALUES (?, ?, ?)');
        $defaults = [
            ['general', 'General team chat and announcements'],
            ['dev-ops', 'Deployments, servers, and VitoDeploy updates'],
            ['random', 'Off-topic and quick links'],
        ];
        foreach ($defaults as [$name, $desc]) {
            $stmt->execute([$name, $desc, $now]);
        }
    }
}

function app_git_version(): string
{
    $root = dirname(__DIR__);
    $revFile = $root . '/REVISION';
    if (is_file($revFile)) {
        $rev = trim((string) file_get_contents($revFile));
        if ($rev !== '') {
            return substr($rev, 0, 7);
        }
    }
    $headFile = $root . '/.git/HEAD';
    if (!is_file($headFile)) {
        return 'dev';
    }
    $head = trim((string) file_get_contents($headFile));
    if (str_starts_with($head, 'ref: ')) {
        $refPath = $root . '/.git/' . substr($head, 5);
        if (is_file($refPath)) {
            return substr(trim((string) file_get_contents($refPath)), 0, 7);
        }
    }
    return strlen($head) >= 7 ? substr($head, 0, 7) : 'dev';
}

function current_user(PDO $pdo): ?array
{
    $userId = $_SESSION['user_id'] ?? null;
    if (!is_int($userId) && !ctype_digit((string) $userId)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, username, last_seen_at FROM users WHERE id = ?');
    $stmt->execute([(int) $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

load_env_file(dirname(__DIR__) . '/.env');
send_security_headers();
init_session();
