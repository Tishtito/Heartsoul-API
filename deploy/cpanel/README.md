# Deploying HeartSoul to production (cPanel, no SSH)

Pushing to **`main`** in either repo deploys to production. Staging on the VPS (`dev`) is unchanged: see [../README.md](../README.md).

| Domain | App | Repo | Live folder |
| --- | --- | --- | --- |
| api.theheartsoul.co.ke | Laravel API | Heartsoul-API | `~/heartsoul/api/current/public` |
| admin.theheartsoul.co.ke | Admin app | Heartsoul | `~/heartsoul/admin/current` |
| portal.theheartsoul.co.ke | Teacher portal | Heartsoul | `~/heartsoul/portal/current` |
| theheartsoul.co.ke | Website | Heartsoul | `~/heartsoul/web/current` |

`~` is `/home/jvyhippe`.

## How a deploy works

The host gives us FTP but no SSH, so the work on the server is done by a cron job:

1. GitHub Actions tests and builds everything. Composer `vendor/` and the Vite `dist/` folders are built in CI.
2. It uploads each app as one `.tar.gz` over FTPS (TLS, certificate checked) into `~/heartsoul/incoming/`, then a small `.ready` file holding the archive's checksum.
3. **`deploy-runner.sh`** runs every minute from cron. For each `.ready` file it checks the checksum, unpacks the release into `releases/<timestamp-sha>/` and switches the `current` link. For the API it first links `shared/.env` and `shared/storage`, migrates and caches. If any step fails, the live release is left alone.
4. The runner writes `incoming/status/<name>.log` and `.result`. The workflow downloads them, prints the server log in the Actions run, and fails if the deploy failed. Then it checks the sites answer.

The last 5 releases are kept. After each API deploy the runner also updates itself from `deploy/cpanel/deploy-runner.sh`.

```
~/heartsoul/
├── api/        releases/…  current  shared/.env  shared/storage/
├── admin/      releases/…  current
├── portal/     releases/…  current
├── web/        releases/…  current
├── incoming/   FTP drop folder (+ status/)   ← the deploy FTP account sees only this
├── bin/        deploy-runner.sh
├── logs/
└── docroot-backups/   the folders cPanel first created for each domain, moved aside on the first deploy
```
The domain folders (`~/public_html`, `~/admin.theheartsoul.co.ke`, …) become links to the live release on the first deploy of each app.

## Rollback and seeding

In GitHub: **Actions → Deploy API (production) / Deploy frontends (production) → Run workflow**, on `main`:
- `rollback`: goes back one release, or to the release you type (e.g. `20261217093000-abc1234`; the names are in earlier run logs). For the API a rollback does **not** undo database migrations.
- `seed` (API only): runs `php artisan db:seed --force`. It creates the levels, grades, current academic year and first Super Admin, and is safe to repeat.

---

## One-time setup

### 1. DNS (Cloudflare)
Add A records pointing to the **websites IP 102.203.116.3** (cPanel itself is on .2; the sites are not): `@`, `www`, `api`, `admin`, `portal`. Leave them **DNS only** (grey cloud) until step 2 has issued certificates. After that you can turn on the proxy with SSL mode **Full (strict)**.

### 2. Domains and SSL (cPanel)
- **Domains → Create A New Domain**: `api.theheartsoul.co.ke`, document root `api.theheartsoul.co.ke` (the default).
- **SSL/TLS Status → Run AutoSSL** once DNS resolves, then switch on **Force HTTPS Redirect** for every domain on the Domains page.

### 3. PHP 8.5
In **MultiPHP Manager** (or **Select PHP Version**), set `api.theheartsoul.co.ke` to PHP 8.5 (8.4 also works; the dependencies need 8.4.1+).
MultiPHP stores this as an `AddHandler` line in the domain folder's `.htaccess`, which the deploy replaces with a link to the release. So the workflow writes that line into each release's `public/.htaccess` itself, using the `PHP_HANDLER` variable of the production environment (default `ea-php85`). If you change the version in MultiPHP, change `PHP_HANDLER` to match. Make sure these extensions are on: `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `dom`, `ctype`, `fileinfo`, `bcmath`, `intl`, `gd`, `zip`, `curl`.
The runner looks for a PHP 8.4.1+ command line in the usual cPanel and CloudLinux places. If the deploy log says it can't find one, create `~/heartsoul/config.sh` containing `PHP_BIN=/path/to/php`.

### 4. Database
**MySQL Databases**: create database `heartsoul` and user `heartsoul` (cPanel makes them `jvyhippe_heartsoul`), then add the user to the database with **All Privileges**.

### 5. Runner and `.env` (File Manager)
1. Create the folders `heartsoul/bin`, `heartsoul/logs` and `heartsoul/api/shared`. `logs` must exist before the cron jobs run: cron opens the log file before it starts the script, so without the folder the script never runs, and you get no error.
2. Upload `deploy/cpanel/deploy-runner.sh` from this repo into `heartsoul/bin/`.
3. In `heartsoul/api/shared`, create `.env` from [env.production.example](env.production.example). Fill in every `CHANGE_ME` and set its permissions to **600**. (To see dotfiles: File Manager → Settings → Show Hidden Files.)

### 6. FTP account for GitHub Actions
**FTP Accounts → Add FTP Account**:
- Log in: `deploy`. cPanel makes the full username `deploy@theheartsoul.co.ke`.
- Password: a long generated one.
- Directory: `heartsoul/incoming`. This is important: the account can then only reach the drop folder, not `.env` or the code.

### 7. Cron jobs
**Cron Jobs → Add New Cron Job**, Common Settings **Once Per Minute**, two jobs:
```
/bin/bash /home/jvyhippe/heartsoul/bin/deploy-runner.sh >> /home/jvyhippe/heartsoul/logs/deploy.log 2>&1
/bin/bash /home/jvyhippe/heartsoul/bin/deploy-runner.sh worker > /home/jvyhippe/heartsoul/logs/worker.log 2>&1
```
The first applies deploys. The second runs the Laravel scheduler and works through the queue (invitation emails); on this host it takes the place of supervisor.

### 8. GitHub (both repos: Heartsoul-API and Heartsoul)
**Settings → Environments → New environment `production`**:
- Deployment branches: **Selected branches → `main`**. Optionally add yourself as a **Required reviewer**, so every production deploy waits for your approval.
- Secrets: `FTP_HOST` = `das127.truehost.cloud` (the server name its TLS certificate is issued for; the bare IP fails the certificate check), `FTP_USER` = `deploy@theheartsoul.co.ke`, `FTP_PASSWORD`.
- Variable (Heartsoul repo only): `VITE_API_URL` = `https://api.theheartsoul.co.ke/api`.

### 9. First deploy
1. Merge `dev` into `main` in **Heartsoul-API**. Watch the run: the server log appears under "Wait for the server".
2. Run the API workflow with **action = seed** to create the Super Admin.
3. Merge `dev` into `main` in **Heartsoul**.

## Troubleshooting
- **"No result after 300s"**: the cron job isn't running. Check step 7 and `~/heartsoul/logs/deploy.log`. The upload is still waiting in `incoming/` and goes out as soon as cron runs.
- **The server log in the Actions run** shows exactly which step failed (migration, missing `.env`, PHP not found).
- **Logs on the server:** `~/heartsoul/logs/`, `~/heartsoul/api/shared/storage/logs/` and `~/heartsoul/incoming/status/`. Read them in File Manager.
- **403 or 404 on a whole domain after the first deploy**: the host doesn't follow a linked document root. Tell me, and the runner can copy each release into the domain folder instead.
