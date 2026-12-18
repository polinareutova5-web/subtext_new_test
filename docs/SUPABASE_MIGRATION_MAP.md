# Subtext — migration from Google Sheets to Supabase

This document is based on the uploaded workbooks `Subtext_new.xlsx` and `Subtext_english.xlsx` and the current `main` branch.

## Current source layout

### Main workbook

| Sheet | Role in migration |
|---|---|
| `Лист1` | Student profiles: legacy ID, display name, remaining lessons, coins, joined date, lesson link, schedule text, subject codes, avatar |
| `Прогресс` | Per-student/per-subject progress, level and school rank |
| `Поддержка` | Student support messages and teacher answers |
| `Уведомления` | Notifications, including global notifications and per-student read state |
| `Доступ` | Teacher accounts and their subject permissions; migrate teacher identity/subjects only, never plaintext passwords |
| `База данных учеников` | Private business notebook, explicitly not used by the website; keep outside the student-facing schema |
| `Бухгалтерия` | Private finance workbook; keep outside the student-facing schema |

### English workbook

| Sheet | Role in migration |
|---|---|
| `Уроки` | Lesson number, lesson URL, homework URL and student assignments |
| `ДЗ` | New file-based homework submissions |
| `Материалы` | Learning resources with category/sort label |
| `Магазин` | Item image, item title/description and price |
| `Слоты` | Individual lesson slots and bookings |
| `Группы` | Group lesson slots and bookings |
| `Ачивки` | Achievement catalogue and comma-separated student IDs |
| `Заказы` | Shop orders and their statuses |
| `Ответы на форму (1)` | Legacy Google Form homework archive; keep source provenance when imported |

## Important findings to account for

1. The student sheet contains several subjects in one cell (for example `english2,french2`). One student can therefore have multiple enrolments.
2. Subject identifiers are not fully normalized: Spanish appears as `español` in the old system, while the initial Supabase catalog uses `spanish`. Migration 002 adds aliases so both resolve to one canonical subject.
3. The English lesson sheet spells the assignment column `ssigned_ids` (missing the initial “a”). The importer must accept both `ssigned_ids` and `assigned_ids`.
4. Lesson assignment IDs may contain one or more student IDs. They must become rows in `lesson_assignments`, not a comma-separated field in the final database.
5. Achievement rows also contain comma-separated student IDs. These must become one `student_achievements` row per awarded student.
6. The old `Лист1` includes lesson link and schedule text. Migration 002 adds legacy-compatible columns so these values are not lost while the calendar/booking model is normalized.
7. The individual slot status used by the old UI is `free`; the new database uses `available`. The API adapter must translate between these values.
8. The Google Form archive is separate from the newer `ДЗ` sheet. Keep both, with a source field, so historical homework is not mixed up with current submissions.
9. The teacher workbook contains six access records, and some subjects are assigned to more than one teacher. The student workbook does not identify the responsible teacher for each student/subject. This relationship cannot be inferred safely from the subject alone; it needs a teacher-to-student mapping before final enrolments are written.
10. Teacher passwords are present in plaintext in the `Доступ` sheet. They must not be copied into Supabase or committed to GitHub. Teachers should receive new Supabase Auth invitations/password resets during the teacher-cabinet phase.

## Target model

- `teacher_profiles`: teacher/admin/owner identities.
- `student_profiles`: one profile per legacy student ID.
- `course_catalog` + `course_aliases`: central subject catalogue; subjects can be added without schema changes.
- `teacher_courses`: subjects each teacher offers.
- `enrollments`: the relation joining a student, teacher and subject.
- `course_progress`: progress/level/rank per enrolment.
- `lessons` + `lesson_assignments`: lessons and their assigned students.
- `materials`, `individual_slots`, `group_slots`, `group_bookings`.
- `homework_submissions`: file submissions, preserving Drive file links initially.
- `shop_items`, `shop_orders`, `achievements`, `student_achievements`.
- `notifications`, `notification_recipients`, `support_messages`.
- `student_leads`: private teacher-side lead notebook, never exposed to students.
- `legacy_import_staging`: private import staging area to make workbook ingestion repeatable and auditable.

## Rollout sequence

1. Create a Supabase project and apply migrations in order: `001_initial_schema.sql`, then `002_legacy_compatibility.sql`.
2. Import workbook rows into `legacy_import_staging` first. Do not write final enrolments until teacher/student ownership is confirmed.
3. Resolve each student+subject to the responsible teacher. Where a subject is offered by multiple teachers, do not guess.
4. Transform staging rows into normalized records and verify row counts and foreign-key relationships.
5. Implement the student API as a server-side Supabase Edge Function. Keep the Supabase service-role key server-side only.
6. Keep the existing Google Apps Script API active until the Edge Function passes the same student-cabinet checks.
7. Switch `index.html` and `subtext.js` to the new API only after the Supabase project URL, public key, schema and imported data are configured and verified.
8. Migrate teacher authentication/cabinet separately. Do not carry over the old plaintext password mechanism.

## Student-cabinet parity checklist

- [ ] Student ID lookup / sign-in
- [ ] Student profile, avatar, coins and remaining lessons
- [ ] Multiple courses and course tabs
- [ ] Per-course progress, level and school rank
- [ ] Lessons and student-specific lesson assignments
- [ ] Materials and category filters
- [ ] Individual slot listing and atomic booking
- [ ] Group slot listing and capacity-safe booking
- [ ] File-based homework upload (10 MB limit) and Drive/Storage metadata
- [ ] Homework history
- [ ] Notifications and per-student read state
- [ ] Support chat
- [ ] Shop items and order creation
- [ ] Achievements

## Why the live front end is not switched yet

The repository currently has no Supabase project URL or public key configured, and the uploaded workbook does not specify which teacher owns each student+subject enrolment where teacher subject permissions overlap. Switching the production student cabinet before those two facts are resolved would either break login/data loading or assign students to the wrong teacher. The existing Google Sheets API therefore remains the live fallback during this preparation stage.


> Historical document: this map describes the abandoned Supabase migration design. The current target and corrected course-based model are documented in docs/REG_RU_PHP_MYSQL_MIGRATION_PLAN.md. Use scripts/export_legacy_workbooks_jsonl.py and backend/bin/import_legacy_jsonl.php for the PHP/MySQL staging path. Teacher passwords are never exported; the Доступ sheet is sanitized to login/name/course/access metadata only.
