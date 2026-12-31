(() => {
    const boot = window.__APP_BOOT__ || {};
    const state = {
        user: boot.user || null,
        csrfToken: boot.csrfToken || '',
        pollMs: boot.pollMs || 2000,
        channels: [],
        activeChannelId: null,
        lastMessageId: 0,
        authMode: 'login',
        pollTimer: null,
    };

    const el = {
        authView: document.getElementById('auth-view'),
        appView: document.getElementById('app-view'),
        authTabs: document.querySelectorAll('.auth-tab'),
        authForm: document.getElementById('auth-form'),
        authUsername: document.getElementById('auth-username'),
        authPassword: document.getElementById('auth-password'),
        authError: document.getElementById('auth-error'),
        authSubmit: document.getElementById('auth-submit'),
        sidebar: document.getElementById('sidebar'),
        sidebarBackdrop: document.getElementById('sidebar-backdrop'),
        menuToggle: document.getElementById('menu-toggle'),
        themeToggle: document.getElementById('theme-toggle'),
        channelList: document.getElementById('channel-list'),
        onlineList: document.getElementById('online-list'),
        onlineCount: document.getElementById('online-count'),
        currentUsername: document.getElementById('current-username'),
        logoutBtn: document.getElementById('logout-btn'),
        activeChannelName: document.getElementById('active-channel-name'),
        activeChannelDesc: document.getElementById('active-channel-desc'),
        messageList: document.getElementById('message-list'),
        composerForm: document.getElementById('composer-form'),
        composerInput: document.getElementById('composer-input'),
        syncStatus: document.getElementById('sync-status'),
        newChannelBtn: document.getElementById('new-channel-btn'),
        channelModal: document.getElementById('channel-modal'),
        channelModalClose: document.getElementById('channel-modal-close'),
        channelCancel: document.getElementById('channel-cancel'),
        channelForm: document.getElementById('channel-form'),
        channelNameInput: document.getElementById('channel-name-input'),
        channelDescInput: document.getElementById('channel-desc-input'),
        channelError: document.getElementById('channel-error'),
    };

    async function api(action, { method = 'GET', body = null, params = null } = {}) {
        const headers = { 'Accept': 'application/json' };
        if (method === 'POST') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = state.csrfToken;
        }
        const qs = new URLSearchParams({ action, ...(params || {}) });
        const res = await fetch(`/api.php?${qs.toString()}`, {
            method,
            headers,
            body: body ? JSON.stringify(body) : null,
            credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            throw new Error(data.error || `Request failed (${res.status})`);
        }
        return data;
    }

    function setSidebarOpen(open) {
        el.sidebar.classList.toggle('open', open);
        el.sidebarBackdrop.classList.toggle('hidden', !open);
    }

    function formatTime(ts) {
        const d = new Date(ts * 1000);
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function renderChannels() {
        el.channelList.textContent = '';
        for (const ch of state.channels) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `channel-item${ch.id === state.activeChannelId ? ' active' : ''}`;

            const hash = document.createElement('span');
            hash.className = 'channel-item-hash';
            hash.textContent = '#';

            const name = document.createElement('span');
            name.className = 'truncate';
            name.textContent = ch.name;

            btn.append(hash, name);
            btn.addEventListener('click', () => {
                selectChannel(ch.id);
                setSidebarOpen(false);
            });
            el.channelList.appendChild(btn);
        }
    }

    function renderOnlineUsers(users) {
        el.onlineCount.textContent = String(users.length);
        el.onlineList.textContent = '';
        for (const u of users) {
            const li = document.createElement('li');
            li.className = 'online-item';

            const dot = document.createElement('span');
            dot.className = 'status-dot';

            const name = document.createElement('span');
            name.className = 'truncate';
            name.textContent = u.username;

            li.append(dot, name);
            el.onlineList.appendChild(li);
        }
    }

    function buildMessageNode(msg) {
        const row = document.createElement('article');
        const isMine = state.user && Number(msg.user_id) === Number(state.user.id);
        row.className = `msg-row${isMine ? ' mine' : ''}`;
        row.dataset.msgId = String(msg.id);

        const meta = document.createElement('div');
        meta.className = 'msg-meta';

        const authorWrap = document.createElement('div');
        authorWrap.className = 'msg-author-wrap';

        const author = document.createElement('span');
        author.className = 'msg-author truncate';
        author.textContent = msg.username;

        const time = document.createElement('span');
        time.className = 'msg-time';
        time.textContent = formatTime(msg.created_at);

        authorWrap.append(author, time);
        meta.appendChild(authorWrap);

        if (isMine) {
            const del = document.createElement('button');
            del.type = 'button';
            del.className = 'msg-delete';
            del.textContent = 'Delete';
            del.addEventListener('click', () => deleteMessage(msg.id, row));
            meta.appendChild(del);
        }

        const body = document.createElement('p');
        body.className = 'msg-body';
        body.textContent = msg.body;

        row.append(meta, body);
        return row;
    }

    function appendMessages(messages, reset = false) {
        if (reset) {
            el.messageList.textContent = '';
        }
        const empty = el.messageList.querySelector('.empty-state');
        if (empty && messages.length > 0) {
            empty.remove();
        }

        const nearBottom = (el.messageList.scrollHeight - el.messageList.scrollTop - el.messageList.clientHeight) < 80;
        for (const msg of messages) {
            if (document.querySelector(`[data-msg-id="${msg.id}"]`)) {
                continue;
            }
            el.messageList.appendChild(buildMessageNode(msg));
            state.lastMessageId = Math.max(state.lastMessageId, Number(msg.id));
        }

        if (reset && messages.length === 0) {
            const div = document.createElement('div');
            div.className = 'empty-state';
            div.textContent = 'No messages yet. Start the conversation.';
            el.messageList.appendChild(div);
        }

        if (reset || nearBottom) {
            el.messageList.scrollTop = el.messageList.scrollHeight;
        }
    }

    async function selectChannel(channelId) {
        state.activeChannelId = Number(channelId);
        state.lastMessageId = 0;
        const ch = state.channels.find((c) => Number(c.id) === state.activeChannelId);
        if (ch) {
            el.activeChannelName.textContent = ch.name;
            el.activeChannelDesc.textContent = ch.description || '';
        }
        renderChannels();
        await pollMessages(true);
    }

    async function pollMessages(reset = false) {
        if (!state.user || !state.activeChannelId) return;
        try {
            const data = await api('messages', {
                params: {
                    channel_id: String(state.activeChannelId),
                    since_id: String(reset ? 0 : state.lastMessageId),
                },
            });
            appendMessages(data.messages || [], reset);
            renderOnlineUsers(data.online_users || []);
            el.syncStatus.textContent = 'live';
        } catch (err) {
            if (err.message.includes('Authentication')) {
                handleSignedOut();
                return;
            }
            el.syncStatus.textContent = 'retrying';
        }
    }

    async function deleteMessage(id, node) {
        try {
            await api('delete_message', { method: 'POST', body: { id } });
            node.remove();
        } catch (err) {
            alert(err.message);
        }
    }

    function startPolling() {
        stopPolling();
        state.pollTimer = setInterval(() => pollMessages(false), state.pollMs);
    }

    function stopPolling() {
        if (state.pollTimer) {
            clearInterval(state.pollTimer);
            state.pollTimer = null;
        }
    }

    function handleSignedOut() {
        stopPolling();
        state.user = null;
        el.appView.classList.add('hidden');
        el.authView.classList.remove('hidden');
    }

    async function enterWorkspace() {
        el.authView.classList.add('hidden');
        el.appView.classList.remove('hidden');
        el.currentUsername.textContent = state.user.username;

        const data = await api('bootstrap');
        state.channels = data.channels || [];
        renderOnlineUsers(data.online_users || []);
        if (state.channels.length > 0) {
            await selectChannel(state.channels[0].id);
        }
        startPolling();
    }

    // Event bindings
    el.authTabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            state.authMode = tab.dataset.tab;
            el.authTabs.forEach((t) => t.classList.toggle('active', t === tab));
            el.authSubmit.textContent = state.authMode === 'register' ? 'Create account' : 'Sign in';
            el.authPassword.autocomplete = state.authMode === 'register' ? 'new-password' : 'current-password';
            el.authError.classList.add('hidden');
        });
    });

    el.authForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        el.authError.classList.add('hidden');
        el.authSubmit.disabled = true;
        try {
            const data = await api(state.authMode, {
                method: 'POST',
                body: {
                    username: el.authUsername.value.trim(),
                    password: el.authPassword.value,
                },
            });
            state.user = data.user;
            if (data.csrf_token) state.csrfToken = data.csrf_token;
            el.authPassword.value = '';
            await enterWorkspace();
        } catch (err) {
            el.authError.textContent = err.message;
            el.authError.classList.remove('hidden');
        } finally {
            el.authSubmit.disabled = false;
        }
    });

    el.logoutBtn.addEventListener('click', async () => {
        try {
            await api('logout', { method: 'POST', body: {} });
        } finally {
            handleSignedOut();
        }
    });

    el.composerInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            el.composerForm.requestSubmit();
        }
    });

    el.composerForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const text = el.composerInput.value.trim();
        if (!text || !state.activeChannelId) return;
        el.composerInput.value = '';
        try {
            const data = await api('send', {
                method: 'POST',
                body: { channel_id: state.activeChannelId, body: text },
            });
            if (data.message) {
                appendMessages([data.message], false);
                el.messageList.scrollTop = el.messageList.scrollHeight;
            }
        } catch (err) {
            el.composerInput.value = text;
            alert(err.message);
        }
    });

    el.menuToggle.addEventListener('click', () => setSidebarOpen(true));
    el.sidebarBackdrop.addEventListener('click', () => setSidebarOpen(false));
    el.themeToggle.addEventListener('click', () => {
        const isDark = document.documentElement.classList.toggle('dark');
        try { localStorage.setItem('uiq-theme', isDark ? 'dark' : 'light'); } catch (e) {}
    });

    function toggleModal(show) {
        el.channelModal.classList.toggle('hidden', !show);
        el.channelError.classList.add('hidden');
        if (show) el.channelNameInput.focus();
    }

    el.newChannelBtn.addEventListener('click', () => toggleModal(true));
    el.channelModalClose.addEventListener('click', () => toggleModal(false));
    el.channelCancel.addEventListener('click', () => toggleModal(false));

    el.channelForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        el.channelError.classList.add('hidden');
        try {
            const data = await api('create_channel', {
                method: 'POST',
                body: {
                    name: el.channelNameInput.value.trim(),
                    description: el.channelDescInput.value.trim(),
                },
            });
            state.channels.push(data.channel);
            el.channelNameInput.value = '';
            el.channelDescInput.value = '';
            toggleModal(false);
            await selectChannel(data.channel.id);
        } catch (err) {
            el.channelError.textContent = err.message;
            el.channelError.classList.remove('hidden');
        }
    });

    if (state.user) {
        enterWorkspace();
    }
})();
