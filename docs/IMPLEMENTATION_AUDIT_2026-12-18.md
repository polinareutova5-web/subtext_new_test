# Subtext migration implementation audit — 2026-12-18

## Scope checked

- Current `main` branch migrations 001–005.
- `supabase/functions/student-auth/index.ts`.
- `scripts/stage_legacy_workbooks.py`.
- The two workbooks supplied for this migration.
- Existing migration and password-authentication documentation.

This is a source-code and workbook audit. It is not a live Supabase penetration test: no Supabase project has been connected and no migration has been applied to a remote database.

## Changes made

### 1. Importer no longer truncates trailing workbook columns

The previous importer opened Excel files with `read_only=True`. In the supplied workbooks, some rows contain values under blank header cells and beyond the apparent header width. The read-only iterator returned a shorter header tuple, so the importer could silently discard those later values.

The importer now opens the workbook in normal mode so that the full worksheet column width is available. Blank header cells are retained as generated keys such as `_column_7`; values are not silently dropped.

Regression tests were added in `scripts/test_stage_legacy_workbooks.py` for:
- values stored beneath blank trailing headers;
- excluding sheets outside the explicit allowlist;
- Excel date and NaN conversion.

The equivalent regression cases were run locally: 3 passed.

### 2. Workbook staging dry-run

The supplied workbooks contain **752 non-empty data rows** on the allowlisted sheets:

| Workbook / sheet | Rows |
|---|---:|
| Main — Лист1 | 44 |
| Main — Поддержка | 4 |
| Main — Уведомления | 1 |
| Main — Прогресс | 38 |
| English — Уроки | 453 |
| English — ДЗ | 21 |
| English — Материалы | 22 |
| English — Магазин | 14 |
| English — Слоты | 43 |
| English — Группы | 1 |
| English — Ачивки | 7 |
| English — Заказы | 3 |
| English — Ответы на форму (1) | 101 |
| **Total** | **752** |

The following sheets remain excluded by the importer's allowlist:
- `Доступ` — includes plaintext teacher passwords;
- `База данных учеников` — private business notebook;
- `Бухгалтерия` — private financial workbook.

The dry-run counts describe source rows only. They do not mean the records have been uploaded or normalized into production tables.

### 3. SQL write-boundary hardening

Migration `005_student_write_hardening.sql` was added:

- removes profile self-update policies that could let a student change protected fields such as coins or lesson balance, or let a teacher change their own role;
- restricts student homework inserts to an active matching student/teacher/course enrolment and prevents students from setting review fields;
- restricts support messages to teachers who have an active enrolment with that student;
- limits student updates to notification recipient rows to the `read_at` column.

Migration 004 already provides the unique schedule-source index used by booking RPC retries; migration 005 does not create a duplicate index.

## Findings that still block production rollout

### Authentication

The Edge Function currently:
- uses Supabase Auth for password verification and returns session tokens;
- keeps the service-role key server-side;
- returns the same login error for unknown IDs and incorrect passwords;
- supports owner-controlled password provisioning through a server-side admin token.

Still required before launch:
1. Implement mandatory temporary-password change on first login in the frontend and enforce it in the authenticated API, not only as a UI prompt.
2. Add durable rate limiting / abuse monitoring for login and password provisioning.
3. Restrict CORS to the production website origin(s) when those origins are finalized.
4. Test token refresh, logout/session expiry and password reset end to end.

### Database and booking

The booking RPCs in migration 003 lock the target slot/group row and verify an active matching enrolment. Direct student booking write policies are removed, so booking must go through the RPCs.

Still required:
- apply migrations 001–005 to a disposable Supabase project;
- run concurrent booking tests against PostgreSQL;
- test RLS with at least two students and two teachers;
- verify grants and function execution rights using real `anon`, `authenticated` and service-role sessions;
- confirm the Supabase project defaults and default table grants match the assumptions in the migrations.

### Data normalization

The staging importer intentionally preserves raw source rows. It does not yet create final student, teacher, course, lesson, booking, notification or homework records.

Before final import:
- approve the teacher-to-student-to-course ownership map;
- split comma-separated lesson and achievement student IDs into relation rows;
- support both `ssigned_ids` and `assigned_ids` during transformation;
- map `español` to `spanish` and `free` to `available`;
- preserve the Google Form archive as historical homework with source provenance;
- reconcile legacy schedule strings and lesson links;
- validate all foreign keys and compare source/staging/final row counts.

## Current safe state

- The live student frontend has not been switched.
- `subtext.js` still uses the Google Apps Script API.
- The teacher cabinet remains on Google Apps Script.
- No live Supabase data has been modified by this work.
- The two Excel workbooks have only been inspected locally; no credentials or private business sheets were committed.


## Student frontend Supabase cutover preparation

After the source audit, the student-facing code was changed on `main`:

- `index.html` now uses ID + password against `student-auth`; the legacy Apps Script URL was removed.
- First-login temporary password replacement is implemented in the login flow and enforced by `student-api` using `student_profiles.must_change_password`.
- `subtext.js` now sends authenticated requests to `student-api`, refreshes expired sessions, and uses POST for write actions.
- `lk.html` loads the public Supabase config before the student application script.
- `student-api` implements the existing cabinet response shape and student actions for dashboard data, support, notifications, slots, bookings, homework uploads, and shop purchases.
- Migrations 006–008 add atomic purchases, private homework storage, first-login password enforcement, and database-backed login rate limiting.
- A static boundary check was added at `scripts/check_student_supabase_cutover.py`.

The teacher pages intentionally retain their existing Apps Script connection.

## Important integration blocker

The teacher cabinet still reads support messages and homework from Google Sheets. New student submissions are now designed to be stored in Supabase. Therefore the old teacher cabinet will not automatically see new support messages or homework submitted through the new student API. Before enabling students on the new frontend, the teacher-side support/homework view must be migrated or a controlled synchronization bridge must be built. This is not solved by the student frontend cutover itself.

## Deployment status

The repository contains the new implementation, but the public Supabase project URL/key are still placeholders in `supabase-client-config.js`. Migrations 001–008 have not been applied to a live project, Edge Functions have not been deployed, and the new frontend has not been runtime-tested against real imported records. No live hosting was switched by these commits.


## Superseded by the REG.RU PHP + MySQL plan

This document records an earlier Supabase migration investigation. It is retained as historical evidence only. The selected target is PHP + MySQL on REG.RU; do not apply Supabase migrations or deploy the Supabase Edge Functions as the new production backend.

A later trace of 222.js corrected the data model: course workbooks are shared by subject, student access is represented by the subject list, and the legacy Apps Script does not resolve a teacher for each student/course. The MySQL target therefore uses student_courses and course-scoped content. Teacher course permissions are separate. No teacher/student pair should be inferred from subject names.

The earlier paragraph titled “Student frontend Supabase cutover preparation” describes an abandoned Supabase approach and is not the current rollout plan. The current student HTML/JS must remain unchanged until the PHP staging API and teacher-workflow compatibility bridge pass acceptance tests.
