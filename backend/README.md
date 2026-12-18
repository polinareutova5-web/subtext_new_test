# PHP + MySQL backend (student-cabinet phase)

This folder contains the first implementation of the replacement backend. It is staging code only: it has not been deployed and does not replace the live Google Apps Script/Supabase configuration.

## Current scope

- Student ID + individual password authentication.
- Forced password change on first login.
- Opaque server-side sessions stored as token hashes.
- Student-only API responses scoped to the authenticated student's active enrolments.
- Cabinet payload, notifications, support, slots, group bookings, homework submission and shop purchase actions.
- Teacher cabinet redesign is deliberately deferred. Student-to-course access and teacher-to-course permissions are stored separately; no teacher/student pairing is guessed from a subject.

## Requirements

- PHP 8.2+ (the supplied REG.RU specification lists PHP 8.2.36).
- Percona Server / MySQL 8.0.16+ (the supplied REG.RU specification lists Percona 8.0.25).
- PHP extensions: mysqli, mbstring and zip. The code uses mysqli, matching the confirmed REG.RU extension set. ZIP is required for DOCX/PPTX content validation; enable it on the hosting PHP runtime.
- MySQL 8.0.16+ with InnoDB and CHECK constraint support.
- HTTPS enabled for all sign-in and cabinet traffic.
- Homework storage directory outside the public document root.

## Deployment layout

Configure the website's document root to backend/public/ for the staging copy. The existing production site's document root must not be changed during this phase.

The only public API entry point is /api/index.php. The included .htaccess disables directory listing and redirects HTTP to HTTPS.

Keep backend/app/, backend/config.local.php, backend/.env, SQL dumps, logs and homework files outside the public document root. Do not upload the database migration folder into a publicly browsable directory.

## Configuration

Copy config.local.example.php to config.local.php and fill it in, keeping it outside the public document root, or set the same values as process environment variables. config.local.php is ignored by Git. The PHP bootstrap does not parse .env files.

Required values:
- APP_KEY: at least 32 random bytes; keep private and stable.
- DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD.
- HOMEWORK_STORAGE_PATH: private writable folder outside public/.

Never commit real secrets. Use a dedicated least-privilege MySQL application account, not the database owner account.

## Database setup

Create an empty staging database and apply database/mysql/001_schema.sql.

Do not run this against a live database. The schema creates the student cabinet's normalized course-based records, teacher course permissions, authentication/session tables, import staging and audit log. It intentionally does not create real student or teacher accounts.

## Student account provisioning

Do not import passwords from the legacy Google Sheets Доступ sheet. Students will receive individual random temporary passwords, represented in the database only by PHP password hashes, and must set their own password on first login. The CLI provisioning utility creates individual random temporary passwords for every active student without an account, stores only password hashes in MySQL, and writes a one-time export to an absolute path outside the public web root with restrictive file permissions. Distribute it securely and delete it immediately after delivery; never commit it.

## API contract

All requests use same-origin /api/index.php.

- POST { action: "login", id, password } — creates an HttpOnly session cookie.
- POST { action: "change_password", password } — changes the password and rotates the session.
- POST { action: "logout" } — revokes the current session.
- GET ?action=get_cabinet — current student's cabinet payload.
- GET/POST ?action=... — notification, support, slot, booking, homework and shop actions.

The authenticated student ID is always resolved from the session. A browser-supplied userId is never used to authorize access.

## Current implementation limits

- No database has been provisioned or populated.
- No legacy workbook importer has been run against MySQL. Student courses are derived from the student's subject list; teacher access is a separate relation.
- The current student HTML/JS still points at the existing adapter and must not be switched to this backend until the teacher-workflow compatibility bridge and student parity tests are complete.
- Teacher-side record creation/editing endpoints are not part of this phase.
- Homework file storage requires a private writable path and the PHP ZIP extension for DOCX/PPTX content validation. Support email delivery requires PHP mail() to be enabled and SUPPORT_EMAIL_TO / SUPPORT_EMAIL_FROM configured.
- Password reset / invitation delivery and one-time temporary password distribution must be completed before the production cutover.

## Verification gates before cutover

1. Apply schema to a disposable staging MySQL database.
2. Provision synthetic test accounts only.
3. Verify login, first-login password change, logout, session expiry and rate limiting.
4. Verify student A cannot read or mutate student B's profile, homework, notifications, support, slots or orders.
5. Verify concurrent bookings cannot double-book an individual slot or exceed group capacity.
6. Verify coin deduction and order creation are atomic.
7. Verify all student-cabinet sections against representative imported staging records.
8. Compare screenshots and interactions with the current production cabinet; no intentional visual redesign.
9. Test on the actual REG.RU hosting plan before production deployment.


## Workbook migration tools

1. Export only the approved sheets to a private JSONL file (the access sheet is sanitized: password column B is omitted):
   `python scripts/export_legacy_workbooks_jsonl.py --main /private/Subtext_main.xlsx --course /private/Subtext_english.xlsx --batch-id 2026-12-18 --output /private/subtext-export.jsonl`
2. Run a dry-run report:
   `php backend/bin/import_legacy_jsonl.php /private/subtext-export.jsonl english`
3. Apply only to the staging database after reviewing the dry-run counts:
   `php backend/bin/import_legacy_jsonl.php /private/subtext-export.jsonl english --apply`
4. Provision student accounts after the normalized student profiles have been imported:
   `php backend/bin/provision_student_accounts.php /private/student-initial-passwords.csv`

The exporter allowlists student, progress, support, notification and course-operation sheets. It never exports the CRM notebook or accounting sheet. For the teacher access sheet, it exports only legacy login, display name, subject permissions and access level; it never includes the plaintext password column. The importer stores raw allowlisted rows in private staging and transforms the known fields into MySQL relations. It is designed to be re-runnable using legacy row keys.

Do not commit the private JSONL export or the temporary-password CSV. Keep them outside the repository and public document root, transfer credentials through a controlled channel, then securely delete the temporary export. Do not use production data until the staging importer has been validated and the old teacher workflow bridge is ready.
