<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function require_auth(PDO $pdo): array
{
    $user = current_user($pdo);
    if (!$user) {
        json_response(['error' => 'Authentication required.'], 401);
    }
    return $user;
}

function require_post_csrf(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $input = read_json_input();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? null);
    if (!verify_csrf(is_string($token) ? $token : null)) {
        json_response(['error' => 'Invalid CSRF token.'], 403);
    }
    return $input;
}

function touch_presence(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare('UPDATE users SET last_seen_at = ? WHERE id = ?');
    $stmt->execute([time(), $userId]);
}

function fetch_channels(PDO $pdo): array
{
    return $pdo->query('SELECT id, name, description FROM channels ORDER BY id ASC')->fetchAll();
}

function fetch_online_users(PDO $pdo): array
{
    $cutoff = time() - 120;
    $stmt = $pdo->prepare('SELECT id, username, last_seen_at FROM users WHERE last_seen_at >= ? ORDER BY username ASC');
    $stmt->execute([$cutoff]);
    return $stmt->fetchAll();
}

try {
    $pdo = get_db();
    $action = (string) ($_GET['action'] ?? '');

    switch ($action) {
        case 'register':
            $input = require_post_csrf();
            $username = trim((string) ($input['username'] ?? ''));
            $password = (string) ($input['password'] ?? '');

            if (!preg_match('/^[a-zA-Z0-9_-]{3,24}$/', $username)) {
                json_response(['error' => 'Username must be 3-24 characters (letters, numbers, _ or -).'], 422);
            }
            if (strlen($password) < 6) {
                json_response(['error' => 'Password must be at least 6 characters.'], 422);
            }

            $exists = $pdo->prepare('SELECT id FROM users WHERE username = ?');
            $exists->execute([$username]);
            if ($exists->fetch()) {
                json_response(['error' => 'Username is already taken.'], 409);
            }

            $now = time();
            $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, last_seen_at, created_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $now, $now]);

            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $pdo->lastInsertId();
            json_response([
                'user' => ['id' => $_SESSION['user_id'], 'username' => $username],
                'csrf_token' => csrf_token(),
            ], 201);

        case 'login':
            $input = require_post_csrf();
            $username = trim((string) ($input['username'] ?? ''));
            $password = (string) ($input['password'] ?? '');

            $stmt = $pdo->prepare('SELECT id, username, password_hash FROM users WHERE username = ?');
            $stmt->execute([$username]);
            $row = $stmt->fetch();

            if (!$row || !password_verify($password, $row['password_hash'])) {
                json_response(['error' => 'Invalid username or password.'], 401);
            }

            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $row['id'];
            touch_presence($pdo, (int) $row['id']);

            json_response([
                'user' => ['id' => (int) $row['id'], 'username' => $row['username']],
                'csrf_token' => csrf_token(),
            ]);

        case 'logout':
            require_post_csrf();
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            json_response(['ok' => true]);

        case 'bootstrap':
            $user = require_auth($pdo);
            touch_presence($pdo, (int) $user['id']);
            json_response([
                'user' => ['id' => (int) $user['id'], 'username' => $user['username']],
                'channels' => fetch_channels($pdo),
                'online_users' => fetch_online_users($pdo),
                'version' => app_git_version(),
            ]);

        case 'messages':
            $user = require_auth($pdo);
            touch_presence($pdo, (int) $user['id']);

            $channelId = (int) ($_GET['channel_id'] ?? 1);
            $sinceId = max(0, (int) ($_GET['since_id'] ?? 0));

            if ($sinceId > 0) {
                $stmt = $pdo->prepare(
                    'SELECT m.id, m.channel_id, m.user_id, u.username, m.body, m.created_at
                     FROM messages m
                     JOIN users u ON u.id = m.user_id
                     WHERE m.channel_id = ? AND m.id > ?
                     ORDER BY m.id ASC
                     LIMIT 100'
                );
                $stmt->execute([$channelId, $sinceId]);
                $rows = $stmt->fetchAll();
            } else {
                $stmt = $pdo->prepare(
                    'SELECT * FROM (
                        SELECT m.id, m.channel_id, m.user_id, u.username, m.body, m.created_at
                        FROM messages m
                        JOIN users u ON u.id = m.user_id
                        WHERE m.channel_id = ?
                        ORDER BY m.id DESC
                        LIMIT 100
                    ) sub ORDER BY id ASC'
                );
                $stmt->execute([$channelId]);
                $rows = $stmt->fetchAll();
            }

            json_response([
                'messages' => $rows,
                'online_users' => fetch_online_users($pdo),
            ]);

        case 'send':
            $user = require_auth($pdo);
            $input = require_post_csrf();

            $channelId = (int) ($input['channel_id'] ?? 0);
            $body = trim((string) ($input['body'] ?? ''));

            if ($body === '' || mb_strlen($body) > 2000) {
                json_response(['error' => 'Message must be between 1 and 2000 characters.'], 422);
            }

            $chk = $pdo->prepare('SELECT id FROM channels WHERE id = ?');
            $chk->execute([$channelId]);
            if (!$chk->fetch()) {
                json_response(['error' => 'Channel not found.'], 404);
            }

            $now = time();
            $stmt = $pdo->prepare('INSERT INTO messages (channel_id, user_id, body, created_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$channelId, (int) $user['id'], $body, $now]);
            touch_presence($pdo, (int) $user['id']);

            json_response([
                'message' => [
                    'id' => (int) $pdo->lastInsertId(),
                    'channel_id' => $channelId,
                    'user_id' => (int) $user['id'],
                    'username' => $user['username'],
                    'body' => $body,
                    'created_at' => $now,
                ],
            ], 201);

        case 'create_channel':
            $user = require_auth($pdo);
            $input = require_post_csrf();

            $name = strtolower(trim((string) ($input['name'] ?? '')));
            $desc = trim((string) ($input['description'] ?? ''));

            if (!preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $name)) {
                json_response(['error' => 'Channel name must be 2-32 chars (lowercase letters, numbers, -).'], 422);
            }
            if (mb_strlen($desc) > 120) {
                json_response(['error' => 'Description max 120 characters.'], 422);
            }

            $chk = $pdo->prepare('SELECT id FROM channels WHERE name = ?');
            $chk->execute([$name]);
            if ($chk->fetch()) {
                json_response(['error' => 'Channel already exists.'], 409);
            }

            $stmt = $pdo->prepare('INSERT INTO channels (name, description, created_at) VALUES (?, ?, ?)');
            $stmt->execute([$name, $desc, time()]);
            touch_presence($pdo, (int) $user['id']);

            json_response([
                'channel' => [
                    'id' => (int) $pdo->lastInsertId(),
                    'name' => $name,
                    'description' => $desc,
                ],
            ], 201);

        case 'delete_message':
            $user = require_auth($pdo);
            $input = require_post_csrf();
            $msgId = (int) ($input['id'] ?? 0);

            $stmt = $pdo->prepare('DELETE FROM messages WHERE id = ? AND user_id = ?');
            $stmt->execute([$msgId, (int) $user['id']]);
            if ($stmt->rowCount() === 0) {
                json_response(['error' => 'Message not found or permission denied.'], 404);
            }
            json_response(['deleted_id' => $msgId]);

        default:
            json_response(['error' => 'Unknown action.'], 404);
    }
} catch (Throwable $e) {
    json_response(['error' => 'Internal server error.'], 500);
}
