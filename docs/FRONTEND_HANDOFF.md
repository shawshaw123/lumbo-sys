# Frontend Handoff: Connecting the Pages to the Real Backend

For: Mark (resident portal) and Christian (staff console / admin screens).
Backend status: all increments are done: accounts, residents, households, document types, requests, document generation
and release, reports, announcements, the audit trail viewer, and backup and restore. Every mock function now has a real endpoint.

Your pages don't need a redesign. Most of the work is replacing the `localStorage` mock in
`public/assets/js/api.js` with calls to the endpoints below, and renaming some fields.

---

## 1. Run it

```
copy config\config.sample.php config\config.php
php tools/install.php --demo          (add --fresh to wipe and start over)
php -S localhost:8000 -t public tools/devserver.php
```

Open http://localhost:8000. Demo accounts, all with the password `Password123!`:

| Username | Role | Use it to test |
|---|---|---|
| `maria` | Resident (verified) | submitting requests |
| `juan` | Resident (**unverified**) | the "not yet verified" message |
| `secretary` | Personnel | queue, verification, resident records |
| `captain` | Official | read-only views |
| `admin` | Administrator | accounts, document types |

Full setup details: `docs/SETUP.md`.

---

## 2. Ground rules

**Base URL.** All endpoints are under `/api` on the same site as the pages. Use `const API_BASE_URL = "/api";`
(not `/api/v1`), and no `.php` in paths: `/api/login`, not `/auth/login.php`.

**Session = cookie.** The server keeps the session in an HttpOnly cookie. JavaScript cannot and should not read it.
- Delete the `localStorage` session (`getSession`, `setSession`, `touchSession`, `clearSession`).
- To know who is logged in, call `GET /api/me`. It returns the user, or **401** when nobody is logged in.
- Same-origin `fetch` sends the cookie automatically. Keep `credentials: "same-origin"` (the default) or `"include"`.

**JSON vs. form data.**
- Most endpoints take JSON: `Content-Type: application/json`, body `JSON.stringify(data)`.
- **Endpoints that upload files take `FormData`**: `POST /api/register`, `POST /api/requests`,
  `POST /api/requests/{id}/attachments`, `POST /api/requests/{id}/resubmit`.
  Do **not** set `Content-Type` yourself for FormData; the browser adds it with the boundary.

**Errors.** Every error has the same shape:

```json
{ "error": "pending_duplicate", "message": "You already have a Barangay Clearance request in progress (BL-2026-000014, Under Review).", "fields": { "purpose": "This field is required." } }
```

- `message` is written for residents, so you can show it as-is.
- `error` is a stable code to switch on (listed per endpoint below).
- `fields` (on 422) maps form field names to messages. Show each one under its input.
- Some errors add extra keys, e.g. `existing_reference_number` or `duplicates`.

**Status codes you must handle everywhere:**

| Code | Meaning | What the page should do |
|---|---|---|
| 401 `no_session` | not logged in, or idle for 20 minutes | go to `index.html?reason=timeout` |
| 403 `role_not_allowed` | the page called an endpoint of another role. **The server has already logged the user out** (manuscript requirement) | go to `index.html?reason=denied` |
| 422 | validation | show `fields` next to the inputs |
| 500 | server error | show `message`; nothing was saved |

Because of the 403 rule, **only call endpoints that belong to the current role.** For example, a resident page
must not call `/api/residents`.

**Data format.**
- Field names are `snake_case` and match the database (`reference_number`, `date_submitted`).
- IDs are numbers. Money (`fee`) is a number, e.g. `50` or `0`.
- Dates and times are ISO 8601 with the Philippine offset: `"2026-12-08T15:04:05+08:00"`. `new Date(value)` works.
  Plain dates (`birth_date`, `due_date`) are `"YYYY-MM-DD"`.
- Lists come wrapped: `{ "items": [...], "page": 1, "per_page": 25, "total": 42 }`. Add `?page=2&per_page=50` for more (max 100).

**Roles.** The server uses `"Resident"`, `"Personnel"`, `"Official"`, `"Administrator"`. Your code uses
`resident / personnel / official / admin`. The simplest fix is one conversion right after `/me` or `/login`:

```js
const ROLE_KEY = { Resident: "resident", Personnel: "personnel", Official: "official", Administrator: "admin" };
const roleKey = ROLE_KEY[me.role];   // then ROLE_HOME[roleKey] and getNavLinksForRole(roleKey) keep working
```

---

## 3. A drop-in request helper

Replace `httpJson` in `api.js` with this. It handles JSON and FormData, and the 401/403 redirects.

```js
class ApiError extends Error {
  constructor(status, body) {
    super(body.message || "Request failed.");
    this.status = status;
    this.code = body.error;
    this.fields = body.fields || {};
    this.body = body;
  }
}

async function api(path, { method = "GET", json, form, redirectOn401 = true } = {}) {
  const options = { method, headers: { Accept: "application/json" }, credentials: "same-origin" };
  if (json !== undefined) {
    options.headers["Content-Type"] = "application/json";
    options.body = JSON.stringify(json);
  } else if (form !== undefined) {
    options.body = form;                       // FormData: let the browser set Content-Type
  }

  let res;
  try {
    res = await fetch(`/api${path}`, options);
  } catch {
    throw new ApiError(0, { error: "network", message: "Cannot reach the barangay server. Check your connection and try again." });
  }

  const body = await res.json().catch(() => ({}));
  if (res.ok) return body;

  if (res.status === 401 && redirectOn401) window.location.href = "index.html?reason=timeout";
  if (res.status === 403 && body.error === "role_not_allowed") window.location.href = "index.html?reason=denied";
  throw new ApiError(res.status, body);
}

// Who is logged in? Returns null instead of redirecting (use on the log-in page).
async function getMe() {
  try { return await api("/me", { redirectOn401: false }); }
  catch (e) { if (e.status === 401) return null; throw e; }
}
```

Page guard (replaces the `localStorage` check in `app.js`):

```js
async function requireRole(allowedRoleKey) {
  const me = await api("/me");                               // 401 redirects to log-in
  if (ROLE_KEY[me.role] !== allowedRoleKey) {
    window.location.href = ROLE_HOME[ROLE_KEY[me.role]];     // send them to their own home page
    return null;
  }
  return me;
}
```

The 20-minute warning timer in `app.js` can stay as a UI nicety. The server enforces the real timeout.

---

## 4. Mock function → real endpoint

| `LumboAPI` mock function | Real call | Notes |
|---|---|---|
| `login(email, password)` | `POST /api/login` `{username, password}` | **username, not email** |
| `quickLoginRole(role)` | remove | or prefill the demo usernames on the log-in form |
| `register(payload)` | `POST /api/register` (FormData) | more fields, see §5 |
| `logout()` | `POST /api/logout` | |
| `getCurrentUser()` / `getSession()` | `GET /api/me` | |
| `touchSession()` / `clearSession()` | remove | the server tracks activity |
| `updateProfile(updates)` | `PATCH /api/me/profile` | |
| — | `POST /api/me/password` | new: change password |
| `getDocumentTypes()` | `GET /api/document-types` | |
| `saveDocumentType(dt)` | `POST /api/document-types` or `PATCH /api/document-types/{id}` | admin |
| `getMyRequests()` | `GET /api/requests` | as a resident: own requests only |
| `getAllRequests()` | `GET /api/requests` | as staff: the queue |
| `createRequest({...})` | `POST /api/requests` (FormData) | real files now |
| `resubmitRequest(ref, {...})` | `POST /api/requests/{request_id}/resubmit` | uses the numeric id |
| `updateRequestByStaff(ref, {...})` | `PATCH /api/requests/{id}/status` and `PATCH /api/requests/{id}/urgent` | split in two |
| `getAllUsers()` | `GET /api/users` | admin |
| `createStaffOrUser(payload)` | `POST /api/users` | admin sets a temporary password |
| `toggleUserLockOrActive(id, "toggleActive")` | `PATCH /api/users/{id}` `{account_status}` | |
| `toggleUserLockOrActive(id, "resetPassword"/"unlock")` | `POST /api/users/{id}/reset-password` | a reset also unlocks |
| `addAuditLog(...)` | remove | the server writes the audit log itself |
| `getAnnouncements()` | `GET /api/announcements` | public, no log-in needed |
| `postAnnouncement(a)` | `POST /api/announcements` | Personnel, Administrator |
| `withdrawAnnouncement(id)` | `PATCH /api/announcements/{id}` `{ "is_published": false }` | kept on record, just hidden |
| `getAuditLogs()` | `GET /api/audit` | Administrator only; filters in §5 |
| — | `GET /api/reports/...` | new: the four reports, see §5 |
| — | `POST /api/backup`, `GET /api/backups`, `POST /api/restore` | new: admin backup screen |

**Field renames** in request objects:

| Mock | Real |
|---|---|
| `refNumber` | `reference_number` (and `request_id`, use this in URLs) |
| `docTypeId` (`"barangay_clearance"`) | `document_type_id` (number) |
| `docTypeName` | `document_name` |
| `submittedAt` / `updatedAt` | `date_submitted` / `date_processed` |
| `staffNote` | `remarks` |
| `urgent` | `is_urgent` (+ `urgency_reason`, staff only) |
| `files` | `attachments` (details endpoint only) |
| `residentName` | `resident_name` (staff only) |
| `processingDays`, `isOffered` | `processing_days`, `is_offered` |
| `releasedTo`, `releasedAt` | `received_by` (staff), `date_released` |

User objects: names live under `me.resident` for residents (`me.resident.first_name`); every account also has
`display_name` for the navbar.

---

## 5. Endpoint reference

### Accounts

**`POST /api/register`** · public · FormData

| Field | Rules |
|---|---|
| `first_name`, `last_name` | required, max 60 |
| `middle_name` | optional, max 60 |
| `suffix` | optional, max 10 (Jr., III) |
| `sex` | `Male` or `Female` |
| `birth_date` | `YYYY-MM-DD`, not in the future |
| `civil_status` | `Single`, `Married`, `Widowed`, `Separated` |
| `contact_number` | 11-digit mobile starting 09. Dashes and spaces are fine (`0917-555-0192`) |
| `email` | optional |
| `purok` | required, max 50 (your dropdown values are fine) |
| `street_address` | required, max 150 (house no. and street; the purok is a separate field) |
| `id_type`, `id_number` | required, max 50 (e.g. "PhilSys National ID") |
| `username` | 4–50 letters, digits, `.` `_` `-` |
| `password` | 8–72 characters with a letter and a digit |
| `privacy_consent` | must be `true`: a Data Privacy Act consent checkbox |
| `id_file` | JPG, PNG or PDF, max 5 MB |

201 → same object as `/me`, and the user is **logged in**. The account is usable, but the resident is
`Unverified` until personnel check the ID, so **they cannot submit requests yet**. Show that on the dashboard.
Errors: 409 `duplicate_username`, 413 `file_too_large`, 415 `unsupported_file_type`, 422.

New inputs needed on the registration form: sex, civil status, suffix, ID type, ID number, username, privacy consent.

**`POST /api/login`** · `{ "username": "maria", "password": "Password123!" }`
200 → `/me` object. Errors: 401 `invalid_credentials`, 423 `account_locked` (5 failed tries; only the admin can unlock),
423 `account_inactive`. The server does not reveal how many attempts are left.

**`GET /api/me`**

```json
{
  "account_id": 4, "username": "maria", "display_name": "Maria S. Dela Cruz",
  "role": "Resident", "account_status": "Active", "last_login": "2026-12-08T09:15:00+08:00",
  "resident": {
    "resident_id": 1, "household_id": 1, "first_name": "Maria", "middle_name": "Santos", "last_name": "Dela Cruz",
    "suffix": null, "full_name": "Maria Santos Dela Cruz", "sex": "Female", "birth_date": "1996-05-14",
    "civil_status": "Single", "contact_number": "09175550192", "email": "maria.delacruz@example.com",
    "purok": "Purok 3 - Mabuhay", "street_address": "142 Acacia St.", "verification_status": "Verified",
    "created_at": "...", "id_type": "PhilSys National ID", "id_number": "1234-5678-9012-3456", "has_id_file": true
  }
}
```

`resident` is `null` for staff accounts.

**`PATCH /api/me/profile`** · Resident · any of: `first_name, middle_name, last_name, suffix, birth_date, civil_status,
contact_number, email, purok, street_address`. Returns the `/me` object plus `verification_reset`.
**Changing a name or the birth date sets the record back to Unverified** (FR-03). When `verification_reset` is
`true`, tell the resident they must be verified again before requesting documents.

**`POST /api/me/password`** · `{ current_password, new_password }` · 422 `fields.current_password` if wrong.

**`POST /api/logout`** · always 200.

### Document types

**`GET /api/document-types`** · public (no log-in needed)

```json
{ "items": [ {
  "document_type_id": 4, "document_name": "Barangay ID", "description": "...", "fee": 100, "processing_days": 3,
  "requires_photo": true, "is_offered": true,
  "requirements": [
    { "key": "valid_id", "label": "Valid ID or proof of residency", "mimes": ["image/jpeg","image/png","application/pdf"] },
    { "key": "photo",    "label": "Recent 1x1 or 2x2 ID photo, white background", "mimes": ["image/jpeg","image/png"] }
  ]
} ] }
```

**Build the file inputs from `requirements`** instead of hard-coding them: one `<input type="file">` per requirement,
named `attachments[<key>]`, with `accept` from `mimes`. Then new document types work without changing the page.

Admin only: `?include_unoffered=1` also lists retired types. `POST` creates a type and `PATCH /api/document-types/{id}` edits one;
`{ "is_offered": false }` retires it. Staff responses also include `template_file` and `control_prefix`.

### Requests

**`POST /api/requests`** · Resident · FormData

```js
const form = new FormData();
form.append("document_type_id", type.document_type_id);
form.append("purpose", purpose);
for (const req of type.requirements) {
  form.append(`attachments[${req.key}]`, fileInputs[req.key].files[0]);
}
const created = await api("/requests", { method: "POST", form });
// created.reference_number → "BL-2026-000015"
```

201 → the request (shape below). Errors:

| Code | When | Show |
|---|---|---|
| 403 `account_not_eligible` | resident not verified yet | `message` |
| 410 `document_type_not_offered` | type was retired | `message`, then reload the types |
| 409 `pending_duplicate` | same document already in progress | `message`. `existing_reference_number` can link to it |
| 422 `missing_requirement` | a file is missing | `fields["attachments[photo]"]` etc. under each input |
| 413 / 415 | file too large / wrong type | `fields` |

**`GET /api/requests`**: residents get their own, newest first. Staff get the **queue**: urgent first, then oldest first,
open statuses only by default. Staff filters: `?status=Submitted,Under Review` (or `all`), `?document_type_id=`,
`?date_from=YYYY-MM-DD&date_to=`, `?q=` (reference number or name), `?urgent=1`.

```json
{
  "request_id": 15, "reference_number": "BL-2026-000015", "document_type_id": 1, "document_name": "Barangay Clearance",
  "fee": 50, "processing_days": 1, "purpose": "Employment requirement",
  "status": "Returned",
  "status_description": "Your request needs a correction. Read the remarks, fix it, and send it again.",
  "remarks": "ID photo is blurry.", "is_urgent": false,
  "date_submitted": "2026-12-08T09:15:00+08:00", "date_processed": "2026-12-08T10:02:00+08:00",
  "control_number": null,
  "due_date": "2026-12-09", "is_overdue": false, "is_near_due": true
}
```

Staff also get: `resident_id`, `resident_name`, `purok`, `verification_status`, `urgency_reason`, `processed_by_name`.
Use `is_near_due` / `is_overdue` to highlight rows (FR-15). Show `status_description` to residents (NFR-16).

**`GET /api/requests/{reference_number}`**: the same fields, plus:
- `requirements`: what the document needs
- `history`: `[{ "status": "Submitted", "date_time": "..." }, ...]` for a progress timeline; staff also get `by` and `details`
- `attachments` (resident owner and Personnel only): `[{ "attachment_id", "requirement", "original_filename", "file_type", "uploaded_at", "url" }]`

Open an attachment with `<a href="{url}" target="_blank">` or `<img src="{url}">`. The cookie authorizes it.

**`POST /api/requests/{request_id}/resubmit`** · Resident · FormData (or JSON if no files)
Only while `Returned`. Optional `purpose`, and optional `attachments[<key>]` to replace specific files. Status goes back to `Submitted`.
409 `not_returned` otherwise. **Rejected requests are final**: offer "Submit a new request" instead of "Resubmit".

**`POST /api/requests/{request_id}/attachments`** · Resident · replace files while `Returned`, without resubmitting yet.

**`PATCH /api/requests/{request_id}/status`** · Personnel · `{ status, remarks?, requirements_checked? }`

Which buttons to show, by current status:

| Current status | Buttons (sends `status`) | Notes |
|---|---|---|
| Submitted | **Start review** (`Under Review`) | |
| Under Review | **Approve** (`Approved`), **Return** (`Returned`), **Reject** (`Rejected`) | Approve needs a checkbox "I checked the ID and requirements" → `requirements_checked: true`. Return/Reject need `remarks` |
| Approved | **Generate document** | `POST /api/documents/{request_id}/generate` (below) |
| For Printing | **Mark ready for pickup** (`Ready for Pickup`) | |
| Ready for Pickup | **Record release** | `POST /api/documents/{issuance_id}/release` (below) |
| Returned | none (waiting for the resident) | |
| Released / Rejected | none (final) | |

Errors: 422 `status_not_allowed` (message names the next step), 422 `remarks_required`, 422 `resident_not_verified`
(verify the resident record first), 409 `already_final`.

**`PATCH /api/requests/{request_id}/urgent`** · Personnel · `{ "is_urgent": true, "urgency_reason": "Hospital bill due today" }`
or `{ "is_urgent": false }`.

### Documents: generate, preview, print, release (staff console)

Staff request objects include `issuance_id` (null until generated), `control_number`, `received_by` and `date_released`.

| Endpoint | Who | Notes |
|---|---|---|
| `POST /api/documents/{request_id}/generate` | Personnel | request must be **Approved** and the resident **Verified**. 201 → `{ issuance_id, control_number, status: "For Printing", html, print_url, ... }` |
| `GET /api/documents/{issuance_id}` | Personnel, Official | same object with `html`, for the preview screen (FR-31) |
| `GET /api/documents/{issuance_id}/print` | Personnel, Official | **a complete printable page**, not JSON. Open it with `window.open(print_url)`; the clerk presses Ctrl+P. Each opening is audited |
| `POST /api/documents/{issuance_id}/release` | Personnel | `{ "received_by": "Maria Dela Cruz" }` (or the authorized representative). Request must be **Ready for Pickup** |

The preview screen (wireframe Fig. 2.16): show `html` inside an `<iframe srcdoc="...">` (it is a full HTML page with its own
styles, so an iframe keeps them from clashing with Bootstrap). Buttons: **Print** (`window.open(print_url)`), **Back to queue**,
and, once printed, **Mark ready for pickup** (`PATCH /status` → `Ready for Pickup`), then **Record release**.

A reprint (printer jammed, Table 2.8) is just opening `print_url` again: **same control number**, never a new one.

Errors: 409 `not_approved`, 409 `already_generated` (open the existing one instead), 422 `resident_not_verified`,
422 `photo_missing` (Barangay ID with no photo: return the request), 422 `template_missing`, 409 `not_ready`, 409 `already_released`.

### Resident records (staff console)

All Personnel. Administrator can read the lists but not change them. Officials get none (they get totals in reports).

| Endpoint | Purpose |
|---|---|
| `GET /api/residents?q=&purok=&status=&household_id=` | search; `q` matches name, contact number, or a request reference |
| `GET /api/residents/{id}` | full record + `household`, `account`, `request_count` |
| `POST /api/residents` | walk-in record (same fields as registration, minus username/password/file). Response includes `possible_duplicates` |
| `PATCH /api/residents/{id}` | correct any field |
| `POST /api/residents/{id}/verify` | `{ "result": "Verified", "id_checked": true }`. **409 `possible_duplicate`** with `duplicates: [...]`: show them and offer **Merge** or **Not the same person** (resend with `confirm_not_duplicate: true`) |
| `GET /api/residents/{id}/duplicates` | matches on 2 of: name, birth date, address |
| `POST /api/residents/merge` | `{ "keep_id": 1, "merge_id": 7 }`. Confirm first (FR-26). 409 `not_mergeable` if both have accounts |
| `GET /api/residents/{id}/id-file` | the ID uploaded at registration (open in a new tab) |

### Households

Personnel (Administrator read-only).
`GET /api/households?purok=&q=`, `GET /api/households/{id}` (with `members`), `POST /api/households`
`{household_number, purok, street_address}`, `PATCH /api/households/{id}` (incl. `head_resident_id`, which must be a member),
`POST /api/households/{id}/members` `{resident_id}`, `DELETE /api/households/{id}/members/{resident_id}`.

### Accounts (admin screen)

| Endpoint | Body |
|---|---|
| `GET /api/users?role=&status=&q=` | each item has `is_locked` |
| `POST /api/users` | `{ username, role, temporary_password, display_name }`. Resident accounts need `resident_id` instead of `display_name` |
| `PATCH /api/users/{id}` | `{ display_name?, role?, account_status: "Active"/"Inactive" }`. Admins cannot change their own role or deactivate themselves (409) |
| `POST /api/users/{id}/reset-password` | `{ temporary_password }`. Also unlocks a locked account |

### Reports (officials' dashboard and staff reports)

Personnel, Official and Administrator. Residents get 403. Every report takes `?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD`
(default: first of this month to today; 422 if `date_to` is before `date_from`) and **`&format=csv`** to download a
spreadsheet instead of JSON (FR-39). For a CSV, just point a link at the URL: `<a href="/api/reports/summary?format=csv&...">`;
the session cookie goes along and the browser saves the file.

| Endpoint | Returns |
|---|---|
| `GET /api/reports/summary` | `items[]` per document type: `document_name, received, released, returned, rejected, avg_processing_days, allowed_processing_days`, plus `totals` (FR-35, FR-37) |
| `GET /api/reports/transactions` | `items[]`: every request submitted or released in the period: `reference_number, document_name, resident_name, purok, purpose, status, date_submitted, processed_by_name, date_processed, control_number, generated_by_name, date_released, released_by_name, received_by` (FR-34) |
| `GET /api/reports/purok` | `items[]`: `purok, residents, verified_residents, households`, plus `totals`. Counts only, no names (FR-36). Takes no dates: it is the current count, with `as_of` |
| `GET /api/reports/awaiting-signature` | `awaiting_signature[]` (documents in For Printing, any date) and `released[]` (released in the period, with `released_by_name` and `received_by`) (FR-38) |

A period with no transactions returns zeros, not an error (TC-14): show "No transactions in this period" when `totals.received` is 0.

### Announcements

| Endpoint | Who | Notes |
|---|---|---|
| `GET /api/announcements?page=&per_page=` | anyone (landing page, resident portal) | published only, **pinned first**, then newest |
| `GET /api/announcements?include_unpublished=1` | Personnel, Administrator | also the withdrawn ones, for the manage screen |
| `POST /api/announcements` | Personnel, Administrator | `{ title, content, summary?, category? ("General" by default), is_pinned?, is_published? (true by default) }` → 201 |
| `PATCH /api/announcements/{id}` | Personnel, Administrator | any of the same fields. `{ "is_published": false }` withdraws, `true` republishes |

Each item: `announcement_id, title, summary, content, category, is_pinned, is_published, date_posted, posted_by_name`.
There is no delete: a withdrawn announcement stays on record (FR-47). Show `content` with `textContent`, never `innerHTML`.

### Audit trail (admin screen)

Administrator only (FR-50).

**`GET /api/audit`**, filters all optional: `account_id`, `action` (e.g. `FAILED_LOGIN`, case doesn't matter), `table`,
`record_id`, `reference` (a request's reference number: shows every action on that request, TC-16), `date_from`, `date_to`,
plus `page` / `per_page`. Newest first. Add `format=csv` to download the filtered list.

Each item: `log_id, date_time, account_id, actor` ("Anonymous" for failed log-ins by unknown usernames)`, username, role,
action, table_affected, record_id, reference_number, details, ip_address`.

**`GET /api/audit/actions`** → `{ items: ["ACCESS_DENIED", "APPROVE...", ...] }`: the action names that exist, for the filter dropdown.

### Backup and restore (admin screen)

Administrator only (FR-45).

| Endpoint | Notes |
|---|---|
| `POST /api/backup` | makes a backup now. 201 → `{ name, size_bytes, created_at, label, download_url }`. Can take a few seconds: disable the button and show a spinner |
| `GET /api/backups` | `items[]`, newest first, same fields. `label` is `manual`, `daily` (scheduled), `pre-restore` (automatic safety copy) or `uploaded` |
| `GET /api/backups/{name}` | downloads the `.sql` file (use `download_url` as a link) to copy to the external drive |
| `POST /api/restore` | **replaces all data.** JSON `{ "backup": "<name>", "confirm": "RESTORE" }` for a server backup, or FormData with a `backup_file` field (a `.sql` from the drive) and `confirm=RESTORE` |

Restore screen: make the admin **type RESTORE** in a box (the server checks it; 422 without it), and warn that everything
since that backup is lost. The response is `{ restored_from, safety_backup, logged_out }`. Before restoring, the server saves
the current data as `safety_backup`, so a wrong restore can be undone by restoring that file. If `logged_out` is true,
the admin's account didn't exist in the backup: send them to the log-in page.

Errors: 422 `invalid_backup` (not a backup of this system, or missing tables; the message says which), 404 `backup_not_found`,
500 `backup_failed` / `restore_failed` (show the message; it says what to do).

---

## 6. Questions

Message Ethan. Run `php tests/run.php` after pulling `main` to confirm the backend works on your machine.
