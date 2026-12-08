# Backend Plan — Barangay Lumbo Information & Document Request System (BIDIS)

Source of truth: `Barangay final final final.pdf` (Ch. 2: Tables 2.2, 2.4, 2.5, 2.9; Listings 2.1–2.7).
Status: Increments 0–3 done on the `backend` branch (PR #3 into `main`). Frontend guide: docs/FRONTEND_HANDOFF.md.

## 0. Decisions (2026-12-08)

- `public/` is the web root; Mark's pages moved there unchanged. `config/ core/ api/ storage/ sql/` sit outside it.
- Announcements keep Mark's extra fields: `summary`, `category`, `is_pinned` columns added.
- **Rejected is final** (state diagram, Fig. 2.17). Only Returned requests can be resubmitted. FR-13 wording to be aligned.
- All backend work lands on the long-lived `backend` branch; Mark merges it into `main` and pulls `main` into his branch.
- Dev database is XAMPP's MariaDB 10.4; schema kept compatible with MySQL 8.0. Every connection forces strict SQL mode.
- Error shape for every endpoint: `{ "error": "code", "message": "plain text", "fields": {..} }`.

## 1. Stack (per manuscript Table 2.1)

PHP 8 (plain, no framework) · Apache 2.4 · MySQL 8.0 InnoDB · XAMPP · phpMyAdmin.
Frontend talks to `/api/...` with JSON; file uploads use `multipart/form-data`.
Auth = PHP session cookie (no JWT). Passwords = `password_hash` / `password_verify` (bcrypt).

## 2. Repo layout (Listing 2.1, adapted)

```
lumbo-sys/
  config/  config.sample.php      (committed)  config.php (gitignored)
  core/    db.php auth.php audit.php response.php validate.php router.php upload.php
  api/     index.php  (front controller; .htaccess rewrites /api/* here)
           auth.php requests.php residents.php households.php documents.php
           doctypes.php reports.php announcements.php users.php audit.php backup.php
  public/  ← Apache DocumentRoot. Mark's current *.html + assets/ move here.
           api/ → alias to ../api/index.php
  templates/  clearance.html residency.html indigency.html barangay_id.html business.html
  storage/ uploads/  backups/  logs/        (outside web root, gitignored)
  sql/     schema.sql  seed.sql
  docs/    BACKEND_PLAN.md  FRONTEND_HANDOFF.md
```

Dev setup: `php -S localhost:8000 -t public tools/devserver.php`, or an XAMPP vhost `lumbo.test` → `public/`.
`public/api/index.php` forwards to `api/index.php`. Root `.htaccess` denies everything as a fallback if the repo sits in htdocs.

## 3. Core layer (every endpoint goes through this)

| File | Job |
|---|---|
| `db.php` | PDO singleton, `ERRMODE_EXCEPTION`, `EMULATE_PREPARES=false`, utf8mb4 |
| `response.php` | `json_response($code, $body)`; uniform error shape `{error, message, fields?}` |
| `auth.php` | `login()`, `logout()`, `current_user()`, `require_role([...])` (20-min idle, deny → audit `ACCESS_DENIED` + destroy session) |
| `audit.php` | `audit($accountId, $action, $table, $recordId, $details=null)` |
| `validate.php` | server-side field rules (11-digit mobile, enums, dates ≤ today, lengths) → 422 with `fields` |
| `upload.php` | finfo MIME check (JPG/PNG/PDF), 5 MB, random stored name, move to `storage/uploads` |
| `router.php` | method + path pattern → handler, e.g. `PATCH /requests/{id}/status` |
| error handler | `set_exception_handler` → `storage/logs/error.log` with page + action (NFR-12), 500 JSON |

## 4. Database — the nine tables (Table 2.2) + proposed gap fixes

household · resident · user_account · document_type · document_request · request_attachment ·
document_issuance · announcement · audit_log. Built exactly per data dictionary, plus:

| Gap in the manuscript | Proposed fix (still nine tables) |
|---|---|
| Registration ID file has no home (attachments need a `request_id`) | `resident.id_file_path`, `resident.id_file_type` |
| Can't tell which attachment is the ID photo | `request_attachment.requirement` VARCHAR(60) (e.g. `valid_id`, `photo`) |
| Required attachments per doc type only exist as a PHP constant | `document_type.requirements` JSON + `requires_photo` TINYINT |
| Staff accounts have no resident → no display name | `user_account.display_name` VARCHAR(120) |
| Audit entry has no description; failed login for unknown username has no record | `audit_log.details` VARCHAR(255) NULL; `record_id` NULL allowed |
| Control number prefix per doc | `document_type.control_prefix` VARCHAR(10) (BC, CR, CI, BID, BUS) |
| Announcement category/pinned/summary used by Mark's UI | added `summary`, `category`, `is_pinned` |

Status history (Table 2.9 promises it) is derived from `audit_log` rows `STATUS_*` for the request.
Account lock = 5+ `FAILED_LOGIN` audit rows since the account's last LOGIN / REGISTER / CREATE_USER / RESET_PASSWORD / CHANGE_PASSWORD row → 423 (Listing 2.3). Counted by audit-log order, not timestamps, so same-second events count correctly. Admin password reset unlocks.

## 5. API surface

Table 2.9 lists 16 endpoints; the FRs need more. ✱ = not in Table 2.9.

**Auth / self**
- `POST /api/register` (multipart) — Public
- `POST /api/login` · `POST /api/logout`✱ · `GET /api/me`✱ · `POST /api/me/password`✱ (change own password)
- `PATCH /api/me/profile`✱ — contact/email/address; name or birth-date change ⇒ `verification_status = Unverified` (FR-03)

**Document types**
- `GET /api/document-types`✱ (residents see only offered) · `POST/PATCH /api/document-types/{id}`✱ — Admin (FR-43)

**Requests**
- `GET /api/requests` — resident: own only; staff: queue, filters status/type/date, urgent first, `near_due` flag (FR-14/15)
- `POST /api/requests` (multipart) — Resident · `GET /api/requests/{reference}`
- `POST /api/requests/{id}/attachments` · `GET /api/attachments/{id}`✱ (streams file; owner or Personnel)
- `PATCH /api/requests/{id}/status` — Personnel; enforces Listing 2.5 transitions
- `PATCH /api/requests/{id}/urgent`✱ — reason required (FR-16)
- `POST /api/requests/{id}/resubmit`✱ — owner, Returned → Submitted

**Residents & households**
- `GET /api/residents`✱ search name/purok/contact/reference (FR-23) · `POST /api/residents`✱ walk-in (FR-22)
- `GET /api/residents/{id}/duplicates`✱ (FR-25) · `POST /api/residents/{id}/verify` · `POST /api/residents/merge`
- `GET/POST/PATCH /api/households`✱ (FR-27)

**Documents**
- `POST /api/documents/{request_id}/generate` → HTML + control no., status For Printing
- `GET /api/documents/{issuance_id}`✱ re-render/reprint, same control no.
- `POST /api/documents/{issuance_id}/release`

**Reports** (Personnel, Official, Admin; CSV export via `?format=csv`, FR-39)
- `GET /api/reports/summary` · `/transactions`✱ · `/purok`✱ · `/awaiting-signature`✱

**Announcements**
- `GET /api/announcements` (residents: published only) · `POST` · `PATCH /api/announcements/{id}`✱ (publish/withdraw)

**Admin**
- `GET/POST /api/users` · `PATCH /api/users/{id}`✱ (role, Active/Inactive) · `POST /api/users/{id}/reset-password`✱
- `GET /api/audit` (filters user/action/date/record) · `POST /api/backup` · `POST /api/restore`✱

## 6. Business rules to enforce server-side

- Status machine: Submitted→Under Review→{Approved, Returned, Rejected}; Approved→For Printing (only via generate)
  →Ready for Pickup→Released (only via release). Returned→Submitted (resubmit). Released/Rejected final.
  Remarks required for Returned/Rejected. 409 if already released, 422 otherwise.
- Submit: account Active + resident Verified; type offered (410); no pending same type (409); purpose; required attachments (422/413/415). One transaction. Ref `BL-YYYY-NNNNNN`.
- Generate: request Approved, resident Verified, no prior issuance. Values HTML-escaped. Photo for Barangay ID served via app.
- Role scopes: resident sees only own; official read-only; audit view Admin only.
- Every write → audit row. Every failed login and denied access → audit row.

## 6b. Increment 2 notes

- Due date = date submitted + processing days, counting Monday–Friday only (holidays not excluded). `is_near_due` = due today or next working day.
- Approving requires `requirements_checked: true` and a Verified resident; For Printing only via generate, Released only via release (Increment 3).
- Status history comes from audit_log rows (SUBMIT_REQUEST, RESUBMIT_REQUEST, STATUS_*, later GENERATE_DOCUMENT / RELEASE_DOCUMENT).
- Replaced attachments are deleted from disk only after the transaction commits.
- Attachments are visible to the owning resident and Personnel only (Table 2.7); officials and admins see request data without files.

## 6c. Increment 3 notes

- Templates in `templates/`: HTML with `{{PLACEHOLDERS}}`. A body template is wrapped in `_certificate_layout.html`; a template starting with `<!DOCTYPE` (the Barangay ID card) is a full page.
- Signatory names, city and province come from `config.barangay` (update when officials change).
- Control number `<PREFIX>-<YEAR>-<request id>` (Listing 2.6). The document is re-rendered from the current record on each view, with the control number and issue date fixed; reprints keep the number.
- The print page is served with a strict Content-Security-Policy (inline styles and data: images only).
- Business Certification has no business-name/address columns; the template prints the request's purpose as the business description. Fix later with a details column if the barangay needs separate fields.

## 6d. Increment 4 notes

- Reports count from what happened in the period: received = submitted in the period, released = released in the period, returned/rejected = audit events in the period. Average processing time is submission to release, in calendar days.
- CSV exports start with a UTF-8 BOM (so Excel shows ñ correctly), and cells starting with `= + - @` are prefixed with `'` to block formula injection.
- Announcements are never deleted, only withdrawn (`is_published = 0`).
- Backups are `mysqldump` files in `storage/backups`, named `bidis-YYYYMMDD-HHMMSS-<label>.sql`. The DB password goes in a temporary option file, never on the command line. A restore checks the file (dump header and all nine tables) and saves a `pre-restore` backup first.
- `tools/backup.php` is the scheduled daily backup (Windows Task Scheduler). It keeps the newest `backups.keep_daily` (30) daily files.
- Uploaded files (`storage/uploads`) are not in the SQL dump: the external-drive copy must include that folder too.

## 7. Build order (matches manuscript increments)

| # | Increment | Backend deliverables |
|---|---|---|
| 0 ✅ | Foundation | layout, config, core/*, router, error log, `schema.sql` + `seed.sql`, vhost notes |
| 1 ✅ | Accounts & residents | register, login/lock, logout, me, profile, users admin, residents search/verify/walk-in, households, duplicates/merge |
| 2 ✅ | Core transaction | doc types, submit + attachments, queue, detail + history, status, urgent, resubmit, attachment download |
| 3 ✅ | Documents | 5 templates, generate, preview/reprint, release |
| 4 ✅ | Reports & rest | 4 reports + CSV, announcements, audit viewer, backup/restore |
| 5 (started) | Handoff | `FRONTEND_HANDOFF.md`: endpoint contracts, payload field names, error codes, migration from `api.js` mock |

Testing: a `tests/` folder of plain PHP scripts hitting a test DB, mapped to TC-01…TC-16 (Table 2.12).
