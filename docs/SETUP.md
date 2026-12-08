# Developer Setup

Requirements: XAMPP (PHP 8.0+, Apache 2.4, MySQL/MariaDB), Git.
XAMPP ships MariaDB 10.4; the schema also runs on MySQL 8.0 (the manuscript's target).

## 1. Configure

```
copy config\config.sample.php config\config.php
```

Edit `config/config.php` if your MySQL user or password is not XAMPP's default (`root`, empty password).
`config/config.php` is ignored by Git, so never commit real credentials.

## 2. Create the database

Start **MySQL** in the XAMPP Control Panel, then run this from the project folder:

```
php tools/install.php --demo
```

This creates the `bidis` database with the nine tables, the five document types, and demo accounts.
Every demo account's password is `Password123!`:

| Username  | Role          |
|-----------|---------------|
| admin     | Administrator |
| secretary | Personnel     |
| captain   | Official      |
| maria     | Resident (verified) |
| juan      | Resident (unverified) |

To wipe the database and start over: `php tools/install.php --demo --fresh`.

If `php` is not found, use `C:\xampp\php\php.exe`, or add `C:\xampp\php` to your PATH.

## 3. Run the app

### Option A: PHP built-in server (fastest, nothing to configure)

```
php -S localhost:8000 -t public tools/devserver.php
```

Open http://localhost:8000. The API is at http://localhost:8000/api/health.

### Option B: Apache virtual host (matches the barangay server)

1. Add this to `C:\xampp\apache\conf\extra\httpd-vhosts.conf`, using your own clone path:

   ```apache
   <VirtualHost *:80>
       ServerName lumbo.test
       DocumentRoot "D:/path/to/lumbo-sys/public"
       <Directory "D:/path/to/lumbo-sys/public">
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   ```

2. Add `127.0.0.1 lumbo.test` to `C:\Windows\System32\drivers\etc\hosts` (open Notepad as Administrator).
3. Restart Apache and open http://lumbo.test.

Only `public/` is served. `config/`, `core/`, `api/`, `storage/` and `sql/` stay outside the web root, so uploaded IDs and credentials can never be downloaded directly.

## 4. Run the tests

```
php tests/run.php            # all tests
php tests/run.php schema     # only files whose name contains "schema"
```

The tests rebuild a separate `bidis_test` database every run, so they never touch your `bidis` data.

## 5. Daily backup (barangay server)

Backups can be made at any time from the admin screen. For the daily backup (NFR-11), schedule `tools/backup.php`
in Windows Task Scheduler:

1. Task Scheduler → **Create Basic Task** → name "BIDIS daily backup" → **Daily**, at the end of office hours (e.g. 5:30 PM).
2. Action **Start a program**: Program `C:\xampp\php\php.exe`, Arguments `"D:\path\to\lumbo-sys\tools\backup.php"`.
3. Under Properties, tick **Run whether user is logged on or not**.

It writes `storage/backups/bidis-YYYYMMDD-HHMMSS-daily.sql` and keeps the newest 30 (`backups.keep_daily` in config).
MySQL must be running. Test it once by hand: `php tools/backup.php`.

**Copy to the external drive** (Table 2.8) at least weekly: both `storage/backups` **and** `storage/uploads` (uploaded IDs
and photos are files, not database rows, so they are not in the `.sql`).

To restore: admin screen → Backup → choose a backup or upload one from the drive → type RESTORE. The current data is saved
first as a `pre-restore` backup. Copy the matching `storage/uploads` folder back from the drive as well.

Config sections to check on the server: `barangay` (official names printed on documents), `paths.mysqldump` and
`paths.mysql` (XAMPP's are in `C:\xampp\mysql\bin`), `backups.keep_daily`.

## Project layout

```
api/        API endpoints (front controller index.php + routes.php + one file per module)
config/     config.sample.php (committed), config.php (yours, not committed)
core/       shared helpers: db, auth/roles, audit, validation, uploads, router, responses
public/     web root: the HTML pages, assets/, and api/ (forwards to ../api)
sql/        schema.sql (nine tables), seed.sql (document types), demo.sql (demo accounts)
storage/    uploads/, backups/, logs/ (not committed)
templates/  HTML document templates
tests/      plain-PHP tests, run with tests/run.php
tools/      install.php, devserver.php, backup.php (scheduled daily backup)
```
