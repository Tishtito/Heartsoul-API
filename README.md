# HeartSoul Attendance – API (Laravel)

REST API for the school attendance system and the website contact form.
Used by three frontends in `../frontend`: the admin app, the teacher portal and the company website.

## Requirements

- PHP 8.2+ with `pdo_mysql`, `mbstring`, `fileinfo`, `gd` (and `pdo_sqlite` to run tests)
- Composer 2
- MySQL 8

## First-time setup

```bash
composer install                     # installs Laravel 12, Sanctum and creates .env
cp .env.example .env                 # only if composer did not create it
php artisan key:generate
```

Create the database, then set `DB_*` in `.env`:

```sql
CREATE DATABASE heart_soul CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

```bash
php artisan migrate --seed           # tables, curricula, CBC/Cambridge grades, first Super Admin
php artisan storage:link             # school logos
php artisan serve                    # http://localhost:8000
```

With `APP_ENV=local` the seeder also adds sample data:

| App | Login | Password |
| --- | --- | --- |
| Admin app (Super Admin) | `SUPER_ADMIN_EMAIL` from `.env` (admin@theheartsoul.co.ke) | `SUPER_ADMIN_PASSWORD` (asked to change at first login) |
| Admin app (Admin of "School A") | schooladmin@example.com | Password@123 |
| Teacher portal | teacher@example.com | Password@123 |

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

## Still to do

- Excel (.xlsx) upload and PDF report export (CSV works today and opens in Excel)
- Forgotten-password email/OTP (admins can reset passwords today)
- Background queue for very large imports
