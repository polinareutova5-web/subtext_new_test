# Student cabinet feature parity checklist

Scope: preserve the existing student cabinet's appearance and user-visible behavior. The student UI is not redesigned in this migration. Teacher UI redesign is deferred; teacher workflow continuity remains a production cutover gate.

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
- [~] Contest page is copied unchanged in staging but still uses its legacy Apps Script endpoint; migrate or bridge it before retiring Google Apps Script.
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
- [x] Preserve Google Form archive rows, including rows whose old student IDs no longer match.
- [x] One support conversation per student message; support recipients can be associated with teachers by shared course permissions.
- [~] Configure and verify support email delivery on REG.RU.
- [ ] Implement the teacher compatibility bridge so current teachers can see and review new homework/support messages during the student cutover.
- [ ] Verify teacher feedback and homework history display in the student cabinet.

## Notifications

- [x] Per-student notification recipient/read state.
- [x] Targeted and global notification import model.
- [~] Reconcile all legacy notifications and their read states.
- [ ] Verify sound and read-state behavior in the existing student UI.

## Production readiness gates

- [ ] REG.RU staging database and PHP runtime configured from the confirmed hosting specification.
- [ ] All required course workbooks imported and reconciled.
- [ ] Teacher compatibility bridge tested for homework, support, bookings, orders, shop, materials and lesson changes.
- [ ] Frontend API adapter switched only in the staging copy; visual regression tests pass.
- [ ] Security, authorization, concurrency, upload and backup/restore tests pass.
- [ ] Owner acceptance and explicit production cutover approval.

No production website, DNS, live database or deployed Apps Script was changed during this implementation phase.
