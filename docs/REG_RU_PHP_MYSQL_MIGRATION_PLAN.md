# Subtext: migration to PHP + MySQL on REG.RU

Status: architecture and source audit; no production cutover.
Target selected by the project owner: PHP REST API + MySQL on REG.RU.
The current production website and Google Apps Script deployment must remain untouched until parity and acceptance tests pass.

## 1. Repository findings (main)

- The student login page (`index.html`) currently targets a Supabase Edge Function and contains placeholder project configuration. It is not a deployable production configuration.
- The student cabinet (`subtext.js`) currently calls the Supabase `student-api`, refreshes Supabase sessions, and sends authenticated write requests.
- The teacher cabinet (`teacher.html`, `teacher-login.html`) still calls Google Apps Script.
- The legacy Apps Script source is present as `222.js`. It contains both student actions and teacher spreadsheet-management actions.
- The repository contains Supabase migrations 001–008 and two Edge Functions. These are useful as a record of the existing data model and business rules, but they are not the selected target architecture and must not be applied as a substitute for the REG.RU MySQL implementation.
- `supabase-client-config.js` contains placeholders. The current student Supabase path therefore cannot be treated as production-ready.
- Existing documentation records a staging dry-run of 752 non-empty rows across the explicitly allowed workbook sheets. Those counts are source/staging counts, not proof of import into a live database.

## 2. Existing feature surface to preserve

### Student cabinet
- Student sign-in and session handling.
- Student profile, avatar, course list, lesson balance and coins.
- Per-course progress, level and school rank.
- Lessons and student-specific lesson assignments.
- Course materials and filters.
- Individual slot calendar and booking.
- Group slots and capacity-limited booking.
- Homework submission, attachment metadata and homework history.
- Notifications and per-student read state.
- Support conversation.
- Shop catalogue, purchase/order creation and achievements.

### Teacher cabinet
- Teacher sign-in, role/access checks and logout.
- Select data source/type and course.
- List available sheets and load sheet data.
- Edit cells and save batches of changes.
- Add/delete rows and columns.
- Teacher-facing student data, homework and support queues.
- Schedule/slot, group, lesson, material, shop, achievement and order management, to the extent currently exposed by the Apps Script workbook operations.

### Platform and owner data
- Teacher profiles, roles and subject permissions.
- Student-to-teacher-to-course relationships.
- Private student leads/CRM.
- Accounting/financial information, if the owner confirms it is in scope for the new platform.
- Notifications and operational records.

## 3. Security and data-integrity requirements

1. Never migrate plaintext teacher passwords from the `Доступ` sheet. Create new password hashes and require password resets/invitations.
2. Do not place database credentials, application secrets, or privileged API keys in browser JavaScript or the Git repository.
3. Do not accept a student ID alone as authorization for private student data or write actions. Every request must be authenticated and scoped to the authenticated account.
4. Enforce roles and teacher/student/course ownership on the PHP server for every endpoint. Hiding controls in HTML is not authorization.
5. Use prepared SQL statements, CSRF protection where cookie sessions are used, secure HttpOnly/SameSite cookies, rate limits for login, and server-side validation.
6. Store uploaded homework files outside executable web directories; validate size/type and generate non-guessable names. Keep access private and serve downloads through authorization checks.
7. Booking and purchases must be transactional. A slot/group capacity check and reservation must happen atomically to prevent double booking or overselling.
8. Keep audit information for sensitive teacher edits, role changes, bookings, purchases, and financial records.
9. Keep the CRM and accounting domains private and separate from student-facing API responses.
10. Do not place real student records, passwords, tokens, or database dumps in Git.

## 4. Proposed target architecture

- Existing HTML/CSS/JS pages remain the presentation layer initially.
- A same-origin PHP REST API handles authentication, authorization, validation, and business logic.
- MySQL is the single source of truth.
- PHP configuration and secrets live outside the public document root or in hosting-provided environment configuration.
- Database access uses PDO with prepared statements and explicit transactions.
- API responses preserve the existing student-cabinet contract where practical, so the visual interface requires the smallest safe change.
- Teacher pages will be moved from direct Apps Script calls to authenticated PHP endpoints. The spreadsheet-grid UI can remain while its data adapter is replaced.
- Google Sheets/Apps Script remains a read-only/rollback reference during staged migration, then is retired only after sign-off.

Suggested project layout (to be confirmed against the actual REG.RU hosting plan and document root):

```text
public/
  index.html
  lk.html
  teacher-login.html
  teacher.html
  assets/
  api/                 # public PHP front controller / routes only
app/
  Config/
  Controllers/
  Middleware/
  Services/
  Repositories/
  Validation/
  Security/
database/
  migrations/
  seeds/
storage/
  homework/            # outside public web root
  logs/
tests/
```

## 5. Data model to design for MySQL

The schema should be normalized and support multiple teachers and multiple subjects per student. Candidate entities:

- `users` / role-specific profiles (or separate `student_profiles` and `teacher_profiles`)
- `course_catalog`, `course_aliases`, `teacher_courses`
- `teacher_students`, `enrollments`
- `course_progress`
- `lessons`, `lesson_assignments`, `materials`
- `individual_slots`, `group_slots`, `group_bookings`, `schedule_entries`
- `homework_submissions`, `homework_files`
- `shop_items`, `shop_orders`, `achievements`, `student_achievements`
- `notifications`, `notification_recipients`, `support_messages`
- `student_leads`
- `audit_log`

The final schema must be derived from the actual workbook columns and the Apps Script behavior, not copied mechanically from PostgreSQL migrations. MySQL data types, indexes, foreign keys, unique constraints, transaction boundaries, and authorization rules must be reviewed explicitly.

## 6. Data migration rules already identified

- Preserve original student IDs as legacy identifiers and enforce uniqueness.
- Normalize course aliases consistently; map `español` to the canonical Spanish course key.
- Support the misspelled English lesson assignment header `ssigned_ids` as well as `assigned_ids` during import.
- Convert comma-separated lesson assignment and achievement student IDs into relation rows.
- Convert the legacy free-slot status to the target available status through an explicit mapping.
- Preserve the Google Form homework archive as historical data and deduplicate before combining it with current homework submissions.
- Preserve legacy schedule text and lesson links until their meaning is mapped to normalized schedule records.
- Do not infer teacher ownership when multiple teachers can teach the same subject. Require an explicit approved student/teacher/course mapping.
- Exclude plaintext credentials from import. Keep CRM and accounting data in private, separately permissioned tables only if explicitly in scope.

## 7. Staged delivery and acceptance gates

### Phase A — complete source inventory
- Trace every student and teacher UI action to its current API/Apps Script handler.
- Record request parameters, response shapes, source sheets/columns, permissions, and side effects.
- Identify all external services and file-storage dependencies.
- Reconcile repository files with the current hosted site and deployed Apps Script version.

Gate: no feature is marked covered until its current behavior and data source are documented.

### Phase B — REG.RU environment verification
- Confirm hosting plan, PHP version, MySQL version/availability, database limits, HTTPS, document root, cron availability, and upload limits.
- Confirm whether the account supports environment variables or protected configuration files outside the web root.

Gate: deployable structure matches the actual hosting environment; no credentials are committed.

### Phase C — schema and import tooling
- Create versioned MySQL migrations and a repeatable, dry-run-capable importer.
- Import to staging first; produce row counts, rejected-row reports, duplicate reports, and relationship-integrity checks.
- Resolve teacher/student/course ownership before final enrollment creation.

Gate: source, staged, and normalized counts reconcile, with every exception explained.

### Phase D — PHP API and authentication
- Implement authentication, sessions, role middleware, student/teacher scoping, validation, and audit logging.
- Implement endpoints in feature groups while preserving existing response contracts.
- Add transactional booking and purchase operations.

Gate: automated tests cover authorization boundaries and concurrent booking/purchase cases.

### Phase E — interface adapters and parity
- Replace the student Supabase adapter with the PHP API only in the migration copy after backend tests pass.
- Replace teacher Apps Script calls with PHP endpoints.
- Test all features against imported staging data and representative student/teacher accounts.

Gate: student and teacher feature parity checklist passes; no new student write is stranded where the teacher cannot see it.

### Phase F — controlled launch and rollback
- Back up existing site and data.
- Pilot with test accounts, then a small approved group.
- Compare reads and writes during the pilot.
- Keep the old Apps Script deployment available for rollback until acceptance.
- Switch production only with explicit owner approval after test evidence is reviewed.

## 8. Immediate blockers / information needed later

- Exact REG.RU hosting plan and available PHP/MySQL versions are not yet confirmed.
- Current live hosting files and deployed Apps Script version must be compared with this repository; repository contents alone do not prove they are identical.
- The teacher-to-student-to-course ownership map needs approval where subjects overlap.
- The intended scope of CRM and accounting migration needs confirmation before importing those private datasets.
- No MySQL database has been provisioned or populated by this repository work.

## 9. Current safety boundary

No production URL, DNS, hosting files, Apps Script deployment, live database, or student records have been changed by this plan. Do not deploy the current placeholder Supabase student configuration as a production replacement. The next implementation step is to finish the endpoint/field-level inventory, then create the MySQL schema and PHP API against a staging environment.


## 10. Additional legacy authorization findings (source review)

The Apps Script source `222.js` exposes several migration-critical behaviors that must not be copied as-is:

- `teacherLogin` compares the submitted password directly with the plaintext value in the `Доступ` sheet.
- The returned teacher token is only a Base64-encoded login plus timestamp; it is not a signed, expiring session credential.
- Teacher spreadsheet operations accept an `access` value supplied by the browser. The restricted-sheet check trusts that value, including `full`. The PHP replacement must resolve role and permissions from the authenticated server-side session/database, never from a request parameter.
- The teacher login page sends the password in a GET query string. This can expose credentials in browser history, proxy/server logs, and monitoring systems. The replacement must use POST over HTTPS and must never log passwords.
- Legacy student routes resolve a student using the supplied `userId`; the replacement must derive the student identity from the authenticated session, not trust a caller-supplied ID.
- Legacy shop purchase deducts coins and appends an order as separate spreadsheet operations. The MySQL implementation must update the balance and create the order in one transaction, with row locking or an equivalent concurrency-safe check.
- Legacy individual/group booking uses a script-wide lock. In MySQL, use transactions and row-level locking/unique constraints so simultaneous requests cannot book one slot twice or exceed group capacity.
- Notification read state has per-user behavior for broadcast notifications. Preserve a recipient-level read record rather than turning a broadcast into one global read flag.
- Homework uploads currently accept PDF, DOC/DOCX, PPT/PPTX, JPG/PNG and cap files at 10 MiB. Preserve or intentionally revise this contract; validate actual file content server-side, not only filename extension.
- Teacher grid editing permits row/column insertion/deletion and arbitrary cell updates. The PHP API must whitelist editable tables/columns and validate row/column targets; never translate arbitrary browser-provided table or column names directly into SQL identifiers.

These are findings from static source inspection, not a live exploit test. They are treated as design constraints for the replacement API.


## 10. Owner-approved delivery scope (2026-12-18)

The owner has confirmed the following priorities. These supersede the earlier broad sequencing wherever it conflicts:

1. **Student cabinet first.** Preserve the current student-facing visual design, page structure, navigation, and interaction behavior as closely as possible. Treat the existing `index.html`, `lk.html`, and `subtext.js` as the visual/behavioral reference. Do not redesign the student UI as part of the backend migration.
2. **Teacher cabinet later.** Do not rebuild the teacher UI or migrate its spreadsheet editing workflow in this phase. Keep the existing teacher-facing workflow operating while its security is hardened in a compatible way where feasible. Teacher-cabinet redesign/migration is a separate later phase.
3. **One shared MySQL database.** Student-facing records and teacher-owned source data live in the same normalized database, but the student API exposes only the authenticated student's own records and content for active enrolments.
4. **Passwords for all students.** Every student receives an individual account. Provision a one-time temporary password securely; force a password change on first sign-in. Never store or commit plaintext temporary passwords. Store only PHP `password_hash()` output. Provide a secure reset/invitation procedure rather than sending permanent passwords in messages.
5. **Teacher security.** Strengthen teacher authentication (password hashing, server-side sessions, rate limiting, secure cookies, role/subject authorization and audit trail) without forcing a teacher-interface rebuild in the student phase. Never migrate plaintext teacher passwords from the legacy access sheet.
6. **No production cutover before parity.** The current website, Apps Script deployment, and existing data remain untouched during implementation. The new student cabinet runs in a separate staging location until the visual and functional acceptance checklist passes.

## 11. Student-cabinet acceptance baseline

The student API must preserve the response contract expected by the current frontend and support:

- Login by existing student ID plus individual password; first-login password change.
- Profile, avatar, lesson balance, coins, active subjects, progress, level and rank.
- Course switching without changing the visual design.
- Assigned lessons, homework links and materials.
- Schedule/calendar and next-lesson summary.
- Individual slot list and race-safe booking.
- Group slot list and capacity-safe booking.
- Homework text and file submission, with private file storage and the current 10 MiB size limit unless the hosting environment requires a safer lower cap.
- Homework submission history/status where the current UI supports it.
- Notifications, per-student read state and existing sound behavior.
- Support message history and sending.
- Shop catalogue, atomic purchase/coin deduction and order creation.
- Achievements.

Any change to visible wording, colors, layout, navigation, or interaction requires a concrete compatibility reason; otherwise preserve the current behavior.

## 12. Authentication decisions

- Student passwords are never derived from legacy IDs and are never stored in plaintext.
- Temporary credentials are generated with a cryptographically secure random generator and shown only through a controlled provisioning process; they are not written to Git or import logs.
- Require a strong first-login password (minimum 10 characters; longer passphrases accepted).
- Store passwords using PHP `password_hash()` with `PASSWORD_DEFAULT`; verify using `password_verify()` and rehash when needed.
- Use opaque random session tokens; store only SHA-256 token hashes in MySQL. Browser uses secure, HttpOnly, SameSite cookies rather than localStorage/sessionStorage bearer tokens.
- Rotate session IDs on login/password change; expire and revoke sessions on logout, password change, and administrative reset.
- Rate-limit login by normalized account identifier and source address, use generic authentication errors, and record security events without recording passwords or raw session tokens.
- Teacher accounts receive the same or stronger controls in their later migration. Existing teacher UI is not redesigned now.


## 13. Source-of-truth correction from the legacy Apps Script

A closer trace of 222.js confirms that the live legacy model is **course-based**, not teacher/student based:

- COURSE_TABLES maps each subject to one shared course workbook.
- A student's subject list is read from the subject field in the main student sheet.
- Lessons, materials, shop items, achievements, individual slots and group slots are read from the corresponding course workbook.
- Lesson assignment IDs determine whether a lesson is visible to a student.
- Student support messages are stored once in the shared support sheet.
- Notifications can target one or more student IDs or a global audience; per-student read state is tracked separately.
- The old student API does not resolve a teacher for each student+subject pair.

Therefore, the MySQL target schema uses student_courses (student ↔ course) and course-scoped content tables. teacher_courses separately records which teacher may access which course in the later teacher phase. No teacher/student relationship is guessed from subject names. This supersedes the earlier draft references to teacher-owned enrollments for student-facing content.

The import must materialize notification recipient rows for each targeted student; global notifications receive one recipient row per active student at import time. Group booking capacity is enforced transactionally. Support messages are stored once, matching the legacy behavior. The entire Доступ sheet is excluded from the student import; teacher profiles and course permissions will be provisioned in the separate teacher-security phase from an approved source, without reusing legacy plaintext passwords.

## 14. Teacher workflow continuity gate

The existing teacher cabinet remains on its current Google Apps Script UI during this phase. However, once student writes move to MySQL, the old teacher UI must still be able to see new homework, bookings, support messages and shop orders and must be able to make the teacher-side updates students expect (homework review/feedback, slot availability, group management, shop/order status, lesson/material/achievement changes).

A production student cutover is blocked until a compatibility bridge is implemented and tested. The bridge may keep the current teacher UI intact while routing its data operations to MySQL, or mirror/synchronize the necessary records with explicit conflict rules. Google Sheets may be used temporarily as a compatibility mirror, but MySQL remains the authoritative source after cutover. No silent one-way divergence is acceptable.


## 15. Confirmed REG.RU environment from the project specification

The current project specification records the target hosting environment as:

- PHP 8.2.36
- Percona Server for MySQL 8.0.25
- Apache 2.4.37
- MySQL charset/collation: utf8mb4 / utf8mb4_unicode_ci
- phpMyAdmin 5.2.1
- Confirmed PHP extensions: mysqli, curl, mbstring

The backend is being written for PHP 8.2 and uses mysqli (not PDO) to match the confirmed extension set. The MySQL schema targets MySQL 8.0.16+ and is compatible in principle with Percona 8.0.25. DOCX/PPTX archive structures are validated in PHP without requiring an additional hosting extension. No live hosting connection has been made yet.

The protected configuration can be supplied through process environment variables or backend/config.local.php (outside backend/public and ignored by Git). The public document root for the staging copy should be backend/public/. The production document root must not be changed during development.


## 16. Calendar timezone/display preservation

Legacy slot and group sheets store date and time as separate spreadsheet values and the current student UI formats those values directly. To avoid shifting a lesson when a browser is in a different timezone, the MySQL schema stores both a normalized sortable starts_at value and the original legacy_date_text / legacy_time_text values. Student API calendar responses return the original display strings. New booking-created schedule entries retain the same display values. This preserves the existing visible date/time while keeping a normalized field for sorting and capacity logic.


## 17. Student contest integration

The student UI includes a separate contest page that still calls a legacy Google Apps Script endpoint. It is copied unchanged into the isolated staging UI so its current appearance and behavior are not disturbed. Before Google Apps Script can be retired, the contest data/actions must be inventoried and migrated or bridged to the PHP API. This is a separate student-facing cutover gate; the page must not be treated as migrated merely because the main cabinet uses PHP.


## 18. Updated migration status — 2026-12-18

The owner has authorized migration of both student and teacher workspaces and has confirmed that the original legacy project is preserved separately. The new release remains isolated under `backend/public` so it can be tested as a complete PHP/MySQL deployment before changing the hosting document root.

### Completed in this phase
- New teacher login and session handling through the PHP API; no teacher credentials are sent in URL query parameters or stored in localStorage.
- Teacher accounts are provisioned with new hashed temporary passwords; the legacy plaintext password sheet is not imported.
- Teacher course permissions are resolved from `teacher_courses` on the server, not from browser-supplied `access` fields.
- Teacher dashboard includes course-scoped students, homework review and feedback, support queue and replies, schedule view, and course content overview.
- Homework files can be downloaded through a private authorization-checked endpoint.
- Winter Wish Contest list/submission is being moved from its separate Apps Script URL to a public PHP/MySQL endpoint. The endpoint requires consent, validates text/tree type/map coordinates, prevents duplicate signatures, and rate-limits submissions.
- CI now includes synthetic teacher authorization and contest endpoint tests.

### Still required
- Expand teacher CRUD workflows for lessons, materials, slots, group sessions, shop items, achievements, student progress and orders.
- Export/import historical Winter Wish Contest entries; the corresponding Google Sheet export is not present in the accessible project files.
- Obtain approved teacher names, logins and course assignments. The legacy `Доступ` sheet remains excluded; do not reuse its plaintext passwords.
- Obtain exports for the other course workbooks referenced by the legacy Apps Script. The main student workbook and English course workbook are the only accessible data exports so far.
- Browser-test student and teacher interfaces on the REG.RU staging host.
- Configure the actual database, private homework storage and mail sender on REG.RU.

The legacy Apps Script source `222.js` is retained only as an audit/reference artifact in the repository. The new student, teacher and contest pages under `backend/public` are being detached from Apps Script. Do not delete source/audit artifacts until the new release has passed staging acceptance and the owner confirms the cutover.


## 19. Teacher workspace management controls

The PHP teacher workspace now includes structured, course-scoped operations for:
- reviewing homework and saving feedback;
- replying to support requests;
- adding/editing/deleting lessons and materials;
- adding/editing/archiving shop items;
- adding/editing/deleting achievements;
- updating per-course student progress, level and school rank;
- creating/updating/deleting available individual slots and creating group slots (booked records are protected);
- viewing orders and changing their status;
- downloading private homework files through an authorization-checked endpoint.

The previous arbitrary spreadsheet grid is intentionally not reproduced. The normalized database has typed fields and relations, and every operation checks the teacher's server-side course assignment. Some legacy edge cases (including the precise current teacher roster, group-booking edits, and complete historic data) still require source reconciliation and staging tests.
