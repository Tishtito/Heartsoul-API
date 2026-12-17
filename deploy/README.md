# Deploying HeartSoul to the VPS (staging)

> **Production** (theheartsoul.co.ke, cPanel, deployed from `main`) works differently, over FTP and a cron job: see [cpanel/README.md](cpanel/README.md).

Pushing to the **`dev`** branch of either repo deploys automatically. GitHub Actions signs in to the server as **`tito`** and deploys into `~/heartsoul` (`/home/tito/heartsoul`). The files in this folder are the server config and the scripts GitHub Actions runs.

| Domain | App | Repo | Served from |
| --- | --- | --- | --- |
| api.heartsoul.codepasstech.top | Laravel API | Heartsoul-API | `/home/tito/heartsoul/backend/current/public` |
| admin.heartsoul.codepasstech.top | Admin app | Heartsoul (frontend) | `/home/tito/heartsoul/frontend/admin/current` |
| portal.heartsoul.codepasstech.top | Teacher portal | Heartsoul (frontend) | `/home/tito/heartsoul/frontend/portal/current` |
| heartsoul.codepasstech.top | Website | Heartsoul (frontend) | `/home/tito/heartsoul/frontend/web/current` |

```
/home/tito/heartsoul/
├── backend/            releases/<timestamp-sha>/   current -> releases/…   shared/.env   shared/storage/
├── frontend/
│   ├── admin/          releases/…   current
│   ├── portal/         releases/…   current
│   └── web/            releases/…   current
└── backups/            daily database dumps (30 days)
```

## How a deploy works

1. GitHub Actions runs the tests (or the typecheck) and builds the code. Composer `vendor/` and the Vite `dist/` folders are built in CI, so the server needs no Node, no Composer and no access to GitHub.
2. The build is rsynced to `releases/<timestamp-sha>/`.
3. For the API, `deploy/activate-api.sh` runs on the server. It:
   - links `shared/.env` and `shared/storage` into the release
   - migrates the database and caches config and routes
   - switches the `current` symlink
   - reloads PHP-FPM and restarts the queue worker
4. A health check calls `https://api…/up` or each site's address. The last 5 releases are kept on the server.

**Rollback** (on the server, as `tito`):
```bash
bash ~/heartsoul/backend/current/deploy/rollback.sh admin   # or api | portal | web
```
For the API, a rollback does **not** undo database migrations.

---

## One-time server setup

These steps assume Ubuntu 22.04/24.04 and a server that already runs nginx for other sites. Nothing here changes the other sites. Run them as `tito`, who needs sudo rights. `~/heartsoul/backend` and `~/heartsoul/frontend` already exist.

> **`tito`'s shell is fish.** The commands below are bash. Type `bash` first, paste the commands, and `exit` back to fish when done.
> GitHub Actions also signs in through fish. Make sure `~/.config/fish/config.fish` prints nothing for non-interactive sessions (wrap any `echo` in `if status is-interactive … end`), or rsync will fail with "protocol version mismatch".

Copy this folder to the server first. From your machine, in `backend/`:
```bash
scp -r deploy tito@102.212.246.251:~/heartsoul-deploy
```

### 1. Folders and permissions
```bash
mkdir -p ~/heartsoul/backend/{releases,shared/storage/logs} ~/heartsoul/frontend/{admin,portal,web}/releases ~/heartsoul/backups
chmod 700 ~/heartsoul/backups

# nginx (www-data) must be able to pass through /home/tito to reach the sites.
# o+x lets it reach known paths but NOT list the folders.
chmod o+x /home/tito /home/tito/heartsoul
chmod 755 ~/heartsoul/backend ~/heartsoul/frontend
```

The deploy needs one sudo command, with no password prompt (GitHub Actions can't type a password):
```bash
echo 'tito ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm' | sudo tee /etc/sudoers.d/heartsoul-deploy
sudo chmod 440 /etc/sudoers.d/heartsoul-deploy && sudo visudo -cf /etc/sudoers.d/heartsoul-deploy
```

### 2. SSH key for GitHub Actions
Use a **new key just for deploys**, not your personal one. On **your own machine**:
```bash
ssh-keygen -t ed25519 -N "" -C "github-actions-heartsoul" -f ~/.ssh/heartsoul_deploy
ssh-keyscan -p 22 102.212.246.251        # output = SSH_KNOWN_HOSTS secret (change 22 if your SSH port differs)
cat ~/.ssh/heartsoul_deploy.pub          # copy this line
```
On the **server** (as `tito`):
```bash
mkdir -p -m 700 ~/.ssh
echo 'PASTE_THE_.pub_LINE_HERE' >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
```
Check it works from your machine (after step 3): `ssh -i ~/.ssh/heartsoul_deploy tito@102.212.246.251 'echo ok && php8.4 -v && rsync --version | head -1'`.

### 3. PHP 8.4, rsync and Supervisor
`composer.lock` needs **PHP ≥ 8.4.1**. If another PHP version is already installed, it stays and keeps serving the other sites.
```bash
sudo add-apt-repository -y ppa:ondrej/php && sudo apt update
sudo apt install -y rsync supervisor php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml \
  php8.4-zip php8.4-gd php8.4-curl php8.4-intl php8.4-bcmath php8.4-opcache
sudo cp ~/heartsoul-deploy/php-fpm/heartsoul.conf /etc/php/8.4/fpm/pool.d/heartsoul.conf
sudo systemctl restart php8.4-fpm
ls -l /run/php/php8.4-fpm-heartsoul.sock   # must exist
```
The HeartSoul PHP pool runs as `tito`, so it can write to `~/heartsoul/backend/shared/storage`. The deploy scripts, cron and queue worker call `php8.4` directly, so the server's default `php` CLI (used by other sites) doesn't matter.

### 4. MySQL database
```bash
sudo mysql
```
```sql
CREATE DATABASE heartsoul_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'heartsoul'@'localhost' IDENTIFIED BY 'A_STRONG_PASSWORD';
CREATE USER 'heartsoul'@'127.0.0.1' IDENTIFIED BY 'A_STRONG_PASSWORD';
GRANT ALL PRIVILEGES ON heartsoul_staging.* TO 'heartsoul'@'localhost';
GRANT ALL PRIVILEGES ON heartsoul_staging.* TO 'heartsoul'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 5. The API's `.env`
```bash
cp ~/heartsoul-deploy/env.staging.example ~/heartsoul/backend/shared/.env
nano ~/heartsoul/backend/shared/.env        # fill every CHANGE_ME
chmod 600 ~/heartsoul/backend/shared/.env
```
Make `APP_KEY` on any machine with PHP: `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`

### 6. nginx sites
```bash
sudo cp ~/heartsoul-deploy/nginx/api.heartsoul.codepasstech.top.conf /etc/nginx/sites-available/
for pair in admin:admin.heartsoul.codepasstech.top portal:portal.heartsoul.codepasstech.top web:heartsoul.codepasstech.top; do
  app=${pair%%:*}; domain=${pair#*:}
  sed -e "s/__APP__/$app/g" -e "s/__DOMAIN__/$domain/g" ~/heartsoul-deploy/nginx/spa.conf.template \
    | sudo tee /etc/nginx/sites-available/$domain.conf > /dev/null
done
for d in api.heartsoul admin.heartsoul portal.heartsoul heartsoul; do
  sudo ln -sf /etc/nginx/sites-available/$d.codepasstech.top.conf /etc/nginx/sites-enabled/
done
sudo nginx -t && sudo systemctl reload nginx
```

### 7. HTTPS (Let's Encrypt)
The three "DNS only" names:
```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx --redirect -d api.heartsoul.codepasstech.top -d admin.heartsoul.codepasstech.top -d portal.heartsoul.codepasstech.top
```

`heartsoul.codepasstech.top` is **proxied by Cloudflare**, so Let's Encrypt can't always reach the server directly. Pick one of these:

- **A (simplest, renews on its own):** use the Cloudflare DNS check.
  1. Create a Cloudflare API token with *Zone → DNS → Edit* for codepasstech.top.
  2. Run:
     ```bash
     sudo apt install -y python3-certbot-dns-cloudflare
     echo 'dns_cloudflare_api_token = YOUR_TOKEN' | sudo tee /root/.cloudflare.ini && sudo chmod 600 /root/.cloudflare.ini
     sudo certbot certonly --dns-cloudflare --dns-cloudflare-credentials /root/.cloudflare.ini -d heartsoul.codepasstech.top
     sudo certbot install --nginx --redirect --cert-name heartsoul.codepasstech.top
     ```
- **B:** in Cloudflare, switch the record to *DNS only* for a minute and run `sudo certbot --nginx --redirect -d heartsoul.codepasstech.top`. Then turn the proxy back on. Renewals then also need the Cloudflare page rule "Always Use HTTPS" to be off for `/.well-known/acme-challenge/*`.

Then in Cloudflare → SSL/TLS, set the mode to **Full (strict)** so the proxied site doesn't loop between HTTP and HTTPS.

### 8. Queue worker and cron
```bash
sudo cp ~/heartsoul-deploy/supervisor/heartsoul-queue.conf /etc/supervisor/conf.d/
sudo cp ~/heartsoul-deploy/cron/heartsoul /etc/cron.d/heartsoul && sudo chmod 644 /etc/cron.d/heartsoul
```
Start the worker **after** the first API deploy (step 10), once `current` exists:
```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status heartsoul-queue:*
```

### 9. GitHub settings (both repos)
In each repo, open **Settings → Environments → New environment** and name it `staging`. Add these secrets:

| Secret | Value |
| --- | --- |
| `SSH_HOST` | `102.212.246.251` |
| `SSH_PORT` | `22` (or your SSH port) |
| `SSH_USER` | `tito` |
| `SSH_PRIVATE_KEY` | contents of `~/.ssh/heartsoul_deploy` (the private key) |
| `SSH_KNOWN_HOSTS` | the `ssh-keyscan` output from step 2 |

Add one variable, in the **frontend repo only**: `VITE_API_URL` = `https://api.heartsoul.codepasstech.top/api`.

You can also add a protection rule on the `staging` environment, limiting deployment branches to `dev`.

### 10. First deploy
1. Push the backend's `dev` branch: `git checkout -b dev && git push -u origin dev`. Wait for **Deploy API (staging)** to go green.
2. On the server, create the Super Admin, curricula and grades **once**:
   ```bash
   cd ~/heartsoul/backend/current && php8.4 artisan db:seed --force
   ```
3. Start the queue worker (step 8).
4. Push the frontend's `dev` branch. Wait for **Deploy frontends (staging)** to go green.
5. Open https://admin.heartsoul.codepasstech.top and sign in with `SUPER_ADMIN_EMAIL` / `SUPER_ADMIN_PASSWORD`. You'll be asked to change the password.

## Checks
- `curl -I https://api.heartsoul.codepasstech.top/up` → `200`
- Refresh https://admin.heartsoul.codepasstech.top/settings. It should load the page, not show a 404.
- A **403 Forbidden** on every site usually means nginx can't get into `/home/tito`. Re-run the `chmod o+x` line in step 1.
- The browser console shows no CORS errors. If it does, check `CORS_ALLOWED_ORIGINS` in `shared/.env`, then run `php8.4 artisan optimize` in `~/heartsoul/backend/current`.
- The website contact form sends an email to `CONTACT_EMAIL`.
- Backups: `ls ~/heartsoul/backups` the day after setup.

## Logs
- Laravel: `~/heartsoul/backend/shared/storage/logs/laravel-*.log`
- Queue: `~/heartsoul/backend/shared/storage/logs/queue.log`
- PHP errors: `~/heartsoul/backend/shared/storage/logs/php-error.log`
- nginx: `/var/log/nginx/heartsoul-*.log`
