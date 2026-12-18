# Student cabinet feature parity checklist

Scope: preserve the existing student cabinet's appearance and user-visible behavior. A separate teacher workspace is being migrated to PHP/MySQL; the old spreadsheet-grid interface is replaced by structured, permission-checked operations.

Legend:
- [x] Backend contract implemented and covered by synthetic CI smoke tests.
- [~] Backend foundation exists, but real workbook parity / frontend adapter / operational bridge is still pending.
- [ ] Not yet implemented or verified.

## Student identity and access

- [x] Individual student accounts with password hashes (no plaintext password storage).
- [x] First login requires a password change.
- [x] Session cookies are HttpOnly, SameSite and Secure under HTTPS.
- [x] CSRF validation for state-changing requests.
- [x] Login throttling and server-side student identity.
- [x] Logout revokes the active session.
- [~] Import all 44 current student profiles and 47 student-course memberships into a real REG.RU staging database.
- [~] Isolated staging copy of the existing login page and cabinet now uses the PHP API/session cookies; root/production-facing pages remain unchanged.
- [ ] Run browser-based visual regression checks on the staging host before any cutover.
- [ ] Test password delivery/reset procedure with real accounts.

## Student cabinet content

- [x] Student profile fields used by the existing cabinet: display name, avatar, coins, remaining lessons, legacy lesson link and legacy schedule text.
- [x] Multiple subjects per student via student_courses.
- [x] Progress, level and school rank per subject.
- [x] Course lessons with student-specific assignment filtering.
- [x] Course materials.
- [x] Shop catalogue and transactional purchase/coin deduction.
- [x] Achievements and student awards.
- [x] Winter Wish Contest public list and submission now use a PHP/MySQL endpoint with consent validation, duplicate-name protection and rate limiting; historical contest entries still need a source export.
- [~] Import and reconcile real English course content.
- [ ] Export/import every other active course workbook referenced by the legacy Apps Script.
- [ ] Compare the rendered student cabinet against the current production UI on desktop and mobile; markup/CSS were copied unchanged, but a browser comparison is still required.

## Calendar and bookings

- [x] Individual slots and status mapping.
- [x] Atomic individual booking with row locking.
- [x] Group slots and legacy booked-count preservation.
- [x] Capacity-safe group booking and duplicate booking rejection.
- [~] Import and reconcile real booked/free slots and historical group bookings.
- [ ] Verify timezone behavior against the current production calendar and teacher schedule.

## Homework and support

- [x] Homework submission records and private storage path design.
- [x] File content validation for PDF, DOC, DOCX, PPT, PPTX, JPG/JPEG and PNG.
- [x] Student homework history displays submission status and teacher feedback from MySQL.
- [x] Preserve Google Form archive rows, including rows whose old student IDs no longer match.
- [x] One support conversation per student message; support recipients can be associated with teachers by shared course permissions.
- [~] Configure and verify support email delivery on REG.RU.
- [x] Initial PHP teacher workspace can view course-scoped students, homework and support; review homework, reply to support, view bookings and download private homework attachments.
- [x] Structured teacher operations now manage lessons, materials, shop items, achievements, per-course progress, individual/group slots and order statuses, with server-side course authorization.
- [~] Verify teacher feedback and homework history display in the student cabinet using imported staging records.

## Notifications

- [x] Per-student notification recipient/read state.
- [x] Targeted and global notification import model.
- [~] Reconcile all legacy notifications and their read states.
- [ ] Verify sound and read-state behavior in the existing student UI.

## Production readiness gates

- [ ] REG.RU staging database and PHP runtime configured from the confirmed hosting specification.
- [ ] All required course workbooks imported and reconciled.
- [~] Teacher workflow coverage: homework review, support replies and read-only booking/content views implemented; remaining structured management operations and order handling still required.
- [ ] Frontend API adapter switched only in the staging copy; visual regression tests pass.
- [ ] Security, authorization, concurrency, upload and backup/restore tests pass.
- [ ] Owner acceptance and explicit production cutover approval.

The new staging student, teacher and contest pages are being prepared under backend/public. No REG.RU files, live database, DNS or external Apps Script deployment have been changed from this repository work.


## Teacher cabinet migration

- [x] Teacher login uses POST, hashed passwords, HttpOnly session cookies, CSRF and login throttling.
- [x] First login requires a new permanent password.
- [x] Teacher permissions are resolved from teacher_courses on the server; the browser cannot submit a trusted access role.
- [x] Teacher account provisioning CLI creates a new account and one-time credential CSV without importing legacy plaintext passwords.
- [x] Course-scoped student list, homework queue/review, support queue/replies, schedule view and content view.
- [x] Private homework downloads are streamed only after teacher/course authorization.
- [~] Teacher account roster and course assignments must be entered from an approved source; the legacy Доступ sheet remains excluded.
- [~] Full editing of lessons, materials, slots, shop, achievements, orders and student progress remains in progress.
