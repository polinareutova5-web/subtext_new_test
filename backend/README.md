# PHP + MySQL backend (student, teacher and admin workspaces)

This folder contains the replacement PHP + MySQL backend and isolated student/teacher/admin pages. It is staging code only and has not yet been deployed to REG.RU.

## Current scope

- Student ID + individual password authentication.
- Forced password change on first login.
- Opaque server-side sessions stored as token hashes.
- Student-only API responses scoped to the authenticated student's active enrolments.
- Cabinet payload, notifications, support, slots, group bookings, homework submission and shop purchase actions.
- Teacher workspace for student progress, homework review, support replies, schedules, lessons, materials, shop, achievements and orders.
- Shared teacher workspace: every teacher can view all active courses and student cabinets, create and edit student profiles, assign subjects, reset student passwords, and archive/restore student access.
- Owner/admin workspace for creating courses and provisioning teacher accounts; only the owner can create additional administrators.
- Student enrolment is independent of teacher assignment; teachers have global access because this is an explicit platform permission.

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
- APP_KEY: at least 32 random bytes; keep private and stable. Generate on the host with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
- DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD.
- HOMEWORK_STORAGE_PATH: private writable folder outside public/.

Never commit real secrets. Use a dedicated least-privilege MySQL application account, not the database owner account.

## Database setup

Create a new, empty Subtext database. Apply the schema with `php backend/bin/install_database.php` from the project root (SSH), or import `database/mysql/001_schema.sql` through phpMyAdmin if SSH is unavailable.

Do not run this against an existing production database. The schema creates the student cabinet's normalized course-based records, authentication/session tables and audit log. It seeds only the general course catalogue; it creates no real student or teacher accounts and imports no personal records.

## Student accounts

Create student accounts from the teacher cabinet's **Управление учениками** tab. Each new account receives a random one-time password; only its password hash is stored in MySQL. The password is shown once to the teacher creating the account, and the student must choose a permanent password at first sign-in. Teachers can reset a student's password, which revokes existing sessions and issues a new one-time password.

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
- No legacy workbook or Google Sheets data will be imported. The database starts empty apart from the general course catalogue.
- The isolated `backend/public/student/` pages use the PHP API. Repository-root pages remain separate until the REG.RU staging deployment is verified.
- Every teacher can access all active courses and all student cabinets. Teachers can manage student profiles, course enrolments, password resets and account archiving. Platform course creation and teacher-account administration remain owner/admin-only; only the owner can create administrators.
- Homework file storage requires a private writable path. DOCX/PPTX archive structures are validated without requiring the optional PHP ZIP extension. Support email delivery requires PHP mail() to be enabled and SUPPORT_EMAIL_TO / SUPPORT_EMAIL_FROM configured.
- Password reset / invitation delivery and one-time temporary password distribution must be completed before the production cutover.

## Verification gates before cutover

1. Apply schema to a disposable staging MySQL database.
2. Provision synthetic test accounts only.
3. Verify login, first-login password change, logout, session expiry and rate limiting.
4. Verify student A cannot read or mutate student B's profile, homework, notifications, support, slots or orders.
5. Verify concurrent bookings cannot double-book an individual slot or exceed group capacity.
6. Verify coin deduction and order creation are atomic.
7. Verify all student-cabinet sections against synthetic test accounts and newly created empty profiles.
8. Compare screenshots and interactions with the current production cabinet; no intentional visual redesign.
9. Test on the actual REG.RU hosting plan before production deployment.


## Personal data setup (clean start)

No personal data is being migrated from the old Google Sheets or workbooks. Do not run the legacy workbook exporter or importer for the REG.RU installation. Do not copy old student lists, passwords, homework, schedules, support messages, orders, achievements or contest history into the new database.

The fresh schema seeds only the general course catalogue. Create all student and teacher accounts again from the new teacher workspace. The legacy importer and synthetic CI fixture remain in the repository for development tests only; they are not part of the live setup procedure.

## Initial owner and administration

After the schema is applied and the PHP configuration can connect to the database, create the first owner account from the project root:

`php backend/bin/provision_teacher_account.php owner-login "Имя владельца" "*" owner /absolute/private/path/owner-credentials.csv`

Use an absolute path in a private writable directory outside `backend/public/`. The command creates a one-time credential file with restrictive permissions. Sign in at `/student/teacher-login.html` and choose a permanent password.

The **Управление учениками** tab is available to every teacher. It allows teachers to create and edit student profiles, change student IDs/logins, update course enrolments, edit the coin balance and remaining lesson count, reset passwords, and archive or restore accounts. All teachers can see every active course and student cabinet.

The separate **Управление** tab is visible only to owner/admin accounts. It allows them to create course codes and teacher accounts. Only the owner can create administrators. Temporary passwords are shown once in the authenticated teacher page and are never stored in plaintext or written to the audit log. Each new account must change its password at first sign-in.

The student delete action is an archive: it disables sign-in and revokes sessions but preserves lesson history, homework, orders and support records. The account can be restored later. This avoids accidental permanent loss of student history.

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
- Для администратора можно использовать роль `admin` и `*`. Все преподаватели получают доступ ко всем активным предметам и ученикам; роль `teacher` не ограничивает просмотр ученических кабинетов.
- Откройте `/student/teacher-login.html` в тестовом размещении.
- Одноразовый CSV содержит пароль и создаётся вне public-каталога с правами 0600. После безопасной передачи удалите файл.

Не переносите пароли из старого листа `Доступ`. Для каждого преподавателя создаётся новый хешированный пароль. Старый Apps Script больше не требуется новому учительскому кабинету; исходный файл `222.js` пока сохраняется в репозитории только как документация/источник правил до окончания аудита.


## Initial owner and administration

After the schema is applied and the PHP configuration can connect to the database, create the first owner account from the project root:

`php backend/bin/provision_teacher_account.php owner-login "Имя владельца" "*" owner /absolute/private/path/owner-credentials.csv`

Use an absolute path in a private writable directory outside `backend/public/`. The command creates a one-time credential file with restrictive permissions. Sign in at `/student/teacher-login.html` and choose a permanent password.

The **Управление** tab is visible only to owner/admin accounts. It allows an administrator to create course codes, create students and assign one or more subjects, assign another subject to an existing student, and create teacher accounts. Only the owner can create administrator accounts. Temporary passwords are displayed once in the authenticated admin page; only password hashes are stored in MySQL. Every new account must change its password at first sign-in.

Every teacher can see and work with all active courses and student cabinets. Teachers can create/edit/archive/restore students, change their coin balance and lesson count, manage enrolments and reset temporary passwords. Only owner/admin accounts can create courses and teacher accounts; only the owner can create administrators. No old student, teacher or course-operation records are imported.

## Winter Wish Contest

The new contest form and live map use `/api/contest.php`. Historical contest entries are intentionally not migrated; new submissions will be stored in the new database.
