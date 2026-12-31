<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$pdo = get_db();
$user = current_user($pdo);
$appName = app_env('APP_NAME', 'Obsidian Chat');
$pollMs = max(1000, (int) app_env('POLL_INTERVAL_MS', '2000'));
$bootData = [
    'appName' => $appName,
    'csrfToken' => csrf_token(),
    'pollMs' => $pollMs,
    'version' => app_git_version(),
    'user' => $user ? ['id' => (int) $user['id'], 'username' => $user['username']] : null,
];
?>
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/app.css">
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('uiq-theme');
                var isDark = saved ? saved === 'dark' : true;
                document.documentElement.classList.toggle('dark', isDark);
            } catch (e) {}
        })();
    </script>
</head>
<body>
    <!-- Auth View -->
    <main id="auth-view" class="auth-shell <?= $user ? 'hidden' : '' ?>">
        <div class="auth-card uiq-card">
            <div class="auth-header">
                <div class="brand-row">
                    <span class="brand-dot" aria-hidden="true"></span>
                    <span class="brand-title"><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="mono-pill">v<?= htmlspecialchars($bootData['version'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="auth-subtitle">Multi-user team chat workspace</p>
            </div>

            <div class="auth-tabs" role="tablist">
                <button type="button" class="auth-tab active" data-tab="login">Sign in</button>
                <button type="button" class="auth-tab" data-tab="register">Create account</button>
            </div>

            <form id="auth-form" class="auth-form" autocomplete="on">
                <div class="field">
                    <label for="auth-username">Username</label>
                    <input id="auth-username" name="username" type="text" required minlength="3" maxlength="24" pattern="[a-zA-Z0-9_-]+" placeholder="e.g. yafi-ops" autocomplete="username">
                </div>
                <div class="field">
                    <label for="auth-password">Password</label>
                    <input id="auth-password" name="password" type="password" required minlength="6" placeholder="Minimum 6 characters" autocomplete="current-password">
                </div>
                <p id="auth-error" class="form-error hidden" role="alert"></p>
                <button id="auth-submit" type="submit" class="btn btn-primary uiq-btn">Sign in</button>
            </form>
        </div>
    </main>

    <!-- Chat Workspace -->
    <div id="app-view" class="workspace <?= $user ? '' : 'hidden' ?>">
        <div id="sidebar-backdrop" class="sidebar-backdrop hidden"></div>

        <aside id="sidebar" class="sidebar" aria-label="Workspace navigation">
            <div class="sidebar-header">
                <div class="brand-row min-w-0">
                    <span class="brand-dot" aria-hidden="true"></span>
                    <span class="brand-title truncate"><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <button id="theme-toggle" type="button" class="icon-btn" title="Toggle theme" aria-label="Toggle theme">◐</button>
            </div>

            <div class="sidebar-section">
                <div class="section-head">
                    <span>Channels</span>
                    <button id="new-channel-btn" type="button" class="icon-btn" title="New channel" aria-label="Create channel">+</button>
                </div>
                <nav id="channel-list" class="channel-list"></nav>
            </div>

            <div class="sidebar-section sidebar-online">
                <div class="section-head">
                    <span>Online</span>
                    <span id="online-count" class="mono-pill">0</span>
                </div>
                <ul id="online-list" class="online-list"></ul>
            </div>

            <div class="sidebar-footer">
                <div class="user-badge min-w-0">
                    <span class="status-dot" aria-hidden="true"></span>
                    <span id="current-username" class="truncate"></span>
                    <span id="version-badge" class="mono-pill"><?= htmlspecialchars($bootData['version'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <button id="logout-btn" type="button" class="btn btn-ghost btn-sm">Sign out</button>
            </div>
        </aside>

        <section class="chat-main min-w-0">
            <header class="chat-header">
                <div class="chat-header-left min-w-0">
                    <button id="menu-toggle" type="button" class="icon-btn mobile-only" aria-label="Open channels">☰</button>
                    <div class="min-w-0">
                        <div class="channel-title-row">
                            <span class="channel-hash">#</span>
                            <h1 id="active-channel-name" class="channel-title truncate">general</h1>
                        </div>
                        <p id="active-channel-desc" class="channel-desc truncate"></p>
                    </div>
                </div>
                <span class="mono-pill sync-pill" id="sync-status">live</span>
            </header>

            <div id="message-list" class="message-list" aria-live="polite"></div>

            <form id="composer-form" class="composer">
                <textarea id="composer-input" rows="1" maxlength="2000" placeholder="Write a message... (Enter to send, Shift+Enter for newline)"></textarea>
                <button type="submit" class="btn btn-primary uiq-btn">Send</button>
            </form>
        </section>
    </div>

    <!-- Create Channel Modal -->
    <div id="channel-modal" class="modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="channel-modal-title">
        <div class="modal-card uiq-card">
            <div class="modal-head">
                <h2 id="channel-modal-title">Create channel</h2>
                <button id="channel-modal-close" type="button" class="icon-btn" aria-label="Close">✕</button>
            </div>
            <form id="channel-form" class="auth-form">
                <div class="field">
                    <label for="channel-name-input">Channel name</label>
                    <input id="channel-name-input" type="text" required minlength="2" maxlength="32" pattern="[a-z0-9][a-z0-9-]+" placeholder="e.g. deployments">
                </div>
                <div class="field">
                    <label for="channel-desc-input">Description (optional)</label>
                    <input id="channel-desc-input" type="text" maxlength="120" placeholder="What is this channel about?">
                </div>
                <p id="channel-error" class="form-error hidden" role="alert"></p>
                <div class="modal-actions">
                    <button id="channel-cancel" type="button" class="btn btn-ghost">Cancel</button>
                    <button type="submit" class="btn btn-primary uiq-btn">Create</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        window.__APP_BOOT__ = <?= json_encode($bootData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    </script>
    <script src="/assets/app.js"></script>
</body>
</html>
