# Obsidian Chat (`chat-php`)

Simple, responsive multi-user PHP + SQLite chat app styled with **Obsidian Linear** (`https://uiq.myame.id/styles/obsidian-linear`), built for testing Git-based deployments in **VitoDeploy**.

## Features
- Multi-user registration & login (`password_hash` + secure session cookies)
- Multiple channels (`#general`, `#dev-ops`, `#random` seeded automatically + create new channels)
- Incremental 2s polling, online user presence (120s window), delete own messages
- Responsive layout with mobile drawer (`<768px`) and Dark/Light theme toggle
- Short Git commit badge in the sidebar footer to verify each VitoDeploy release

## VitoDeploy Setup
1. **Create Site** in VitoDeploy:
   - **Type**: `PHP`
   - **Repository**: `git@github.com:mya-svg/chat-php.git` (`main`)
   - **Web Directory**: `/public`
   - **PHP Version**: `8.3` or `8.4` (requires `pdo_sqlite`)
2. **Deployment Script** (persist SQLite database across releases):
   ```bash
   mkdir -p /home/<user>/shared/chat-php/storage
   cd $RELEASE_PATH
   rm -rf storage
   ln -sfn /home/<user>/shared/chat-php/storage storage
   ```
3. Enable **Auto Deploy** in VitoDeploy and push a commit to `main` to verify zero-downtime deployment.
