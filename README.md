# HeartSoul Attendance – API (Laravel)

REST API for the school attendance system and the website contact form.
Used by three frontends in `../frontend`: the admin app, the teacher portal and the company website.

## Requirements

- PHP 8.2+ with `pdo_mysql`, `mbstring`, `fileinfo`, `gd` (and `pdo_sqlite` to run tests)
- Composer 2
- MySQL 8

## First-time setup

1. Create a database and a user for the app. Don't use MySQL `root`: on Debian/Kali/Ubuntu it only allows `sudo mysql` logins, which gives "Access denied" errors.
   ```sql
   -- sudo mysql
   CREATE DATABASE heart_soul CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'heart_soul'@'localhost' IDENTIFIED BY 'your-password';
   CREATE USER 'heart_soul'@'127.0.0.1' IDENTIFIED BY 'your-password';
   GRANT ALL PRIVILEGES ON heart_soul.* TO 'heart_soul'@'localhost';
   GRANT ALL PRIVILEGES ON heart_soul.* TO 'heart_soul'@'127.0.0.1';
   ```
2. Create `.env` and set the database login. Keep `DB_HOST=127.0.0.1`: `localhost` makes PHP look for a socket file and can fail with "No such file or directory".
   ```bash
   cp .env.example .env     # then set DB_DATABASE, DB_USERNAME, DB_PASSWORD
   ```
3. Install and set up everything in one go:
   ```bash
   composer setup           # composer install, APP_KEY (if empty), migrate --seed, storage:link
   ```

## Running it locally

```bash
composer dev
```

This starts four processes in one terminal, each with its own label and colour. Ctrl+C stops all of them.

| Label | Command | What it does |
| --- | --- | --- |
| `server` | `php artisan serve` | The API on http://127.0.0.1:8000 (the frontends' default `VITE_API_URL`) |
| `queue` | `php artisan queue:listen --tries=1` | Runs queued jobs; picks up code changes without a restart |
| `logs` | `php artisan pail` | Live log output: errors, `Log::info()`, mail sent with `MAIL_MAILER=log` |
| `schedule` | `php artisan schedule:work` | Runs scheduled tasks every minute |

It needs Node (`npx` fetches `concurrently` on first run). Other commands:

| Command | What it does |
| --- | --- |
| `composer fresh` | Drops every table and rebuilds the local database with the sample data below |
| `composer test` | Runs the test suite (in-memory SQLite, your database is not touched) |

With `APP_ENV=local` the seeder also adds sample data:

| App | Login | Password |
| --- | --- | --- |
| Admin app (Super Admin) | `SUPER_ADMIN_EMAIL` from `.env` (admin@theheartsoul.co.ke) | `SUPER_ADMIN_PASSWORD` (asked to change at first login) |
| Admin app (Admin of "School A") | schooladmin@example.com | Password@123 |
| Teacher portal | teacher@example.com | Password@123 |
| Admin app (Karen Campus of "Kianda School" only) | karenadmin@example.com | Password@123 |
| Teacher portal (Karen Campus) | karenteacher@example.com | Password@123 |

Run the tests with `php artisan test`.

## Email (website contact form)

Messages are saved in `contact_messages` and emailed to `CONTACT_EMAIL` (info@theheartsoul.co.ke).
`MAIL_MAILER=log` writes emails to `storage/logs/laravel.log` during development; set the SMTP details of the
mail provider for production.

## How it is organised

| Area | Where |
| --- | --- |
| Routes (all under `/api`) | `routes/api.php` |
| Roles: super_admin, admin, teacher | `app/Enums/UserRole.php`, `role:` middleware, gates in `AppServiceProvider` |
| Admins only reach their assigned schools | `User::manageableSchoolIds()`, gate `manage-school` |
| School days, holidays, back-fill limit | `app/Services/SchoolCalendar.php` |
| Report figures | `app/Services/AttendanceReport.php` (rate = present ÷ days recorded; excused counts against it) |
| Bulk upload (CSV) | `app/Http/Controllers/Api/ImportController.php` |
| Audit trail | `audit_logs` table, `AuditLog::record()` |

### Main endpoints

| Method and path | Who | Purpose |
| --- | --- | --- |
| `POST /auth/login` `{login, password, app: admin\|portal}` | all | Email or phone + password, returns a bearer token |
| `GET /schools`, `POST /schools`, `PUT /schools/{id}` | admins | School profiles (dashboard cards include today's rate) |
| `GET /schools/{id}/today` | admins | Today's register status per class |
| `GET/POST /schools/{id}/classes`, `PUT /classes/{id}` | admins | Classes and class teachers |
| `GET/POST /schools/{id}/teachers`, `PUT /teachers/{id}` | admins | Teachers (new accounts get a temporary password) |
| `GET/POST /schools/{id}/learners`, `PUT /learners/{id}` | admins | Learners and guardians |
| `GET /imports/templates/{learners\|teachers}` | admins | CSV template |
| `POST /schools/{id}/imports/{type}` `file, dry_run` | admins | Check, then import |
| `GET /my/classes` | teacher | My classes and today's status |
| `GET/PUT /classes/{id}/register?date=` | teacher | Open / save the day's register |
| `POST /classes/{id}/register/sign` | teacher | Sign and lock |
| `POST /registers/{id}/unlock` `{reason}` | admins | Reopen a signed register |
| `GET /reports/classes/{id}?from&to[&format=csv]` | admins, class teacher | Weekly / monthly class report |
| `GET /reports/schools/{id}?from&to[&format=csv]` | admins | School summary |
| `GET /reports/schools/{id}/frequent-absence` | admins | Learners below the threshold |
| `POST /contact` | public | Website contact form |
| `GET /website` | public | Website content (site, home, services, about, testimonials, team, contact), active hero slides and team members |
| `PUT /website/{site\|home\|services\|about\|testimonials\|team\|contact}` | super admin | Replace one section of website content |
| `GET/POST /website/slides`, `PUT/DELETE /website/slides/{id}`, `POST /website/slides/order` `{ids}` | super admin | Hero slideshow photos (jpg/png/webp, max 5 MB) |
| `GET/POST /website/team-members`, `PUT/DELETE /website/team-members/{id}`, `POST /website/team-members/order` `{ids}` | super admin | People on the Team page |
| `POST/DELETE /website/team-members/{id}/photo` | super admin | A team member's photo (jpg/png/webp, max 5 MB) |

Website content shape, limits and defaults: `frontend/docs/website-api.md` (`SiteContent::DEFAULTS` holds the starting copy).
Slide and team photos live on the `public` disk, so `php artisan storage:link` must have been run on the server.

## Still to do

- Excel (.xlsx) upload and PDF report export (CSV works today and opens in Excel)
- Forgotten-password email/OTP (admins can reset passwords today)
- Background queue for very large imports
