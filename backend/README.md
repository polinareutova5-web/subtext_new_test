# PHP + MySQL backend (student, teacher and admin workspaces)

This folder contains the replacement PHP + MySQL backend and isolated student/teacher/admin pages. It is staging code only and has not yet been deployed to REG.RU.

## Current scope

- Student ID + individual password authentication.
- Forced password change on first login.
- Opaque server-side sessions stored as token hashes.
- Student-only API responses scoped to the authenticated student's active enrolments.
- Cabinet payload, notifications, support, slots, group bookings, homework submission and shop purchase actions.
- Teacher workspace for student progress, homework review, support replies, schedules, lessons, materials, shop, achievements and orders.
- Owner/admin workspace for creating courses, adding students, assigning subjects and provisioning teacher accounts with one-time temporary passwords.
- Student enrolment and teacher course permissions remain separate; no teacher/student pairing is guessed from a subject.

## Requirements

- PHP 8.2+ (the supplied REG.RU specification lists PHP 8.2.36).
- Percona Server / MySQL 8.0.16+ (the supplied REG.RU specification lists Percona 8.0.25).
- PHP extensions: mysqli, curl and mbstring, matching the confirmed REG.RU extension set. DOCX/PPTX archive structure is validated in PHP without requiring the optional ZIP extension.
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
- The isolated `backend/public/student/` pages use the PHP API. Repository-root pages remain separate until the REG.RU staging deployment is verified.
- Teacher and admin workspaces are implemented in the isolated staging pages. Regular teachers see only assigned courses; administrators see all active courses. Only the owner can create another administrator. Arbitrary spreadsheet/SQL editing is intentionally not carried forward.
- Homework file storage requires a private writable path. DOCX/PPTX archive structures are validated without requiring the optional PHP ZIP extension. Support email delivery requires PHP mail() to be enabled and SUPPORT_EMAIL_TO / SUPPORT_EMAIL_FROM configured.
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

The exporter allowlists only student, progress, support, notification and course-operation sheets. It excludes the entire Доступ sheet, the private CRM notebook and the accounting sheet. The importer independently rejects any JSONL containing Доступ, База данных учеников or Бухгалтерия. The importer stores raw allowlisted rows in private staging and transforms the known fields into MySQL relations. It is designed to be re-runnable using legacy row keys.

Do not commit the private JSONL export or the temporary-password CSV. Keep them outside the repository and public document root, transfer credentials through a controlled channel, then securely delete the temporary export. Do not use production data until the staging importer has been validated and the old teacher workflow bridge is ready.



## Initial owner and administration

After the schema is applied and the PHP configuration can connect to the database, create the first owner account from the project root:

`php backend/bin/provision_teacher_account.php owner-login "Имя владельца" "*" owner /absolute/private/path/owner-credentials.csv`

Use an absolute path in a private writable directory outside `backend/public/`. The command creates a one-time credential file with restrictive permissions. Sign in at `/student/teacher-login.html` and choose a permanent password.

The **Управление** tab is visible only to owner/admin accounts. It allows an administrator to:
- create additional course codes and display names;
- create a student, assign one or more subjects and issue a one-time password;
- assign another subject to an existing student;
- create teacher accounts and assign their subjects;
- create administrator accounts (owner only).

Temporary passwords are returned once to the authenticated admin page and are not stored in plaintext or written to the audit log. Each new account must change its password at first sign-in. A regular teacher cannot call these endpoints even by crafting API requests.

A regular teacher account can be created from the **Управление** tab after the owner signs in. No existing plaintext passwords from the old access sheet are reused.

## Automated verification

The GitHub Actions workflow is pinned to PHP 8.2.36 and MySQL 8.0.25. It applies the full schema to a disposable database, exercises the mysqli adapter, runs the workbook-exporter tests, imports a synthetic workbook fixture, provisions a temporary student password, and exercises the student API through a local PHP server. The API smoke test covers first-login password change, session/CSRF enforcement, server-derived student identity, profile/progress, lesson/material/shop/achievement data, individual and group bookings, duplicate-booking rejection, purchase balance updates, homework submission, support history, notification read state and logout. It does not use real student records.

For a lost student password, an operator can issue a new one-time credential from the CLI:
`php backend/bin/reset_student_password.php <student-legacy-id> /private/student-reset.csv`
The command revokes all existing sessions, stores only a password hash, requires a password change on next login, and writes a one-time CSV outside the public web root with restrictive permissions.


## Учительский кабинет

- Создание аккаунта с одноразовым паролем:
  `php backend/bin/provision_teacher_account.php <login> "<Имя преподавателя>" english,french teacher /private/teacher-credentials.csv`
- Для владельца с доступом ко всем активным курсам:
  `php backend/bin/provision_teacher_account.php <login> "<Имя владельца>" "*" owner /private/owner-credentials.csv`
- Для администратора можно использовать роль `admin` и `*`. Обычному преподавателю назначаются только реально согласованные коды курсов.
- Откройте `/student/teacher-login.html` в тестовом размещении.
- Одноразовый CSV содержит пароль и создаётся вне public-каталога с правами 0600. После безопасной передачи удалите файл.

Не переносите пароли из старого листа `Доступ`. Для каждого преподавателя создаётся новый хешированный пароль. Старый Apps Script больше не требуется новому учительскому кабинету; исходный файл `222.js` пока сохраняется в репозитории только как документация/источник правил до окончания аудита.


## Initial owner and administration

After the schema is applied and the PHP configuration can connect to the database, create the first owner account from the project root:

`php backend/bin/provision_teacher_account.php owner-login "Имя владельца" "*" owner /absolute/private/path/owner-credentials.csv`

Use an absolute path in a private writable directory outside `backend/public/`. The command creates a one-time credential file with restrictive permissions. Sign in at `/student/teacher-login.html` and choose a permanent password.

The **Управление** tab is visible only to owner/admin accounts. It allows an administrator to create course codes, create students and assign one or more subjects, assign another subject to an existing student, and create teacher accounts. Only the owner can create administrator accounts. Temporary passwords are displayed once in the authenticated admin page; only password hashes are stored in MySQL. Every new account must change its password at first sign-in.

Regular teachers can only see and work with their assigned courses. Administrators can see all active courses. No teacher/student pairing is guessed from a course name. Do not reuse plaintext passwords from the old access sheet.

## Winter Wish Contest

The new contest form and live map use `/api/contest.php`. Historical contest entries are intentionally not migrated; new submissions will be stored in the new database.
