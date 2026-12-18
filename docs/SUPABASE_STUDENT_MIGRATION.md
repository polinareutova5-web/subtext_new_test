# Subtext student-cabinet migration

## Scope
The first migration moves the **student cabinet** from the Google Apps Script/Sheets API to Supabase. The teacher cabinet remains on its current Sheets integration until a later phase. Do not delete or repurpose the current Apps Script deployment during the transition.

## Spreadsheet structures inspected

### Main workbook
- `Лист1`: `userId`, `username`, `lessons_remaining`, `coins`, `joined`, `lesson_link`, `schedule`, `subject`, `аватар`.
- `Прогресс`: `userId`, `course`, `progress`, `level`, `schoolRank`, `schoolTopText`; the supplied workbook has an extra unnamed seventh column in some rows.
- `Поддержка`: date, user ID, question, answer.
- `Уведомления`: ID, date, audience/user ID, title, text, status, sound, readBy.
- `Доступ`: legacy teacher login/password/course/access. This is intentionally **not** imported as plaintext credentials; teacher accounts must be provisioned through Supabase Auth.
- `База данных учеников`: private CRM/leads list, not used by the current student cabinet.
- `Бухгалтерия`: private financial planning sheet, not used by the student cabinet.

### English workbook
- `Уроки`: `num`, `link`, `hwLink`, `ssigned_ids` (the header is misspelled in the supplied file; the Apps Script currently reads column D by position). Empty columns E-H include teacher-side notes and must not be interpreted as structured fields without review.
- `ДЗ`: `userId`, `username`, `text`, `submittedAt`, `lessonNum`, `status`, `fileName`, `fileUrl`, `fileId`, `course`.
- `Материалы`: title, URL, category/sort.
- `Магазин`: image, title/description, price.
- `Слоты`: ID, date, time, status, user ID, username, contact, booking date.
- `Группы`: ID, date, time, title, capacity, booked count, user IDs, usernames.
- `Ачивки`: comma-separated student IDs, title, icon.
- `Заказы`: date, user ID, name, item, price, status.
- `Ответы на форму (1)`: legacy Google Form homework archive. Keep as an archive; avoid importing duplicate submissions until deduplicated.

## Data model
The SQL migration creates a single shared subject catalog and tenant-scoped records:
- `teacher_profiles`, `student_profiles`
- `course_catalog`, `teacher_courses`, `teacher_students`, `enrollments`
- `course_progress`, `lessons`, `lesson_assignments`, `materials`
- `individual_slots`, `group_slots`, `group_bookings`
- `homework_submissions`
- `shop_items`, `achievements`, `student_achievements`, `shop_orders`
- `notifications`, `notification_recipients`, `support_messages`
- `student_leads` for the private CRM list (not student-facing)

The catalog is seeded with existing keys: `english`, `english2`, `french`, `french2`, `spanish`, `physics`, `math`, `biology`, `chemistry`. The Spanish key is canonicalized as `spanish`; legacy `español` should be normalized to `spanish` in the API adapter. Adding another subject requires a catalog row, not new columns or a new schema.

## Important migration decisions
1. One database for all teachers; every teaching record carries a `teacher_id`.
2. One student can have enrollments in multiple subjects and with different teachers.
3. Teacher login credentials from the `Доступ` sheet must not be copied as plaintext or reused as student identities.
4. The old student login only asks for a legacy ID. A raw ID is not strong authentication. Before switching production traffic, choose a safe student sign-in method (PIN/password, one-time code, or pre-provisioned Supabase Auth identity). RLS is not safely usable with an unauthenticated ID-only browser request.
5. The migration is additive. Keep Google Sheets/Apps Script running as rollback until all student features have passed acceptance tests.
6. Homework files can remain in Google Drive initially. Store metadata and URL in Supabase; moving binaries to Supabase Storage is a separate optional step.
7. Do not import the `Бухгалтерия` sheet into student-facing tables. Import the CRM sheet only into the private `student_leads` table with teacher/admin-only access.

## Compatibility requirements for the student API
The replacement API must preserve the existing response shape consumed by `subtext.js`: `user`, `lessons`, `materials`, `shop`, `achievements`; and actions for checking the student, slots, group slots, booking, homework submission, notifications/read state, support, and purchases. The current browser code should be adapted only after the replacement endpoints and authentication flow are ready.

## Import sequence
1. Create the Supabase project and apply `supabase/migrations/001_initial_schema.sql`.
2. Provision the owner/teacher Auth account(s), then create matching `teacher_profiles`.
3. Import students from `Лист1`; retain the original ID in `legacy_id`.
4. Create teacher/student relationships and enrollments from the `subject` column. Normalize aliases such as `español` to `spanish`.
5. Import per-course progress from `Прогресс`.
6. Import English course lessons, materials, slots, groups, homework, shop items, achievements and orders. Convert comma-separated assignment/achievement IDs to relation rows.
7. Validate counts and representative records before changing the student site API URL.

## Not yet done
- No spreadsheet rows have been imported.
- No Supabase project credentials have been added.
- No student authentication flow has been selected or deployed.
- No production front-end traffic has been switched.


> Historical Supabase design. Superseded by docs/REG_RU_PHP_MYSQL_MIGRATION_PLAN.md and backend/README.md. The current MySQL model uses student_courses and course-scoped content, while teacher_courses stores teacher permissions separately. No student-to-teacher ownership is guessed.
