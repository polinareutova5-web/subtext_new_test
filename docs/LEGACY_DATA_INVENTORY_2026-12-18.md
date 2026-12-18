# Legacy workbook inventory — 2026-12-18

This inventory was prepared from the supplied main workbook and English course workbook. It contains aggregate counts only; no student names, IDs, passwords, or private contact details are included.

## Source files

- Subtext_new (6).xlsx
- Subtext_english (2).xlsx

The three available copies of the main workbook were byte-identical. One copy was used for inspection. The allowlisted migration export contains 752 source rows; the six rows from Доступ are excluded entirely.

## Main workbook

| Sheet | Non-empty data rows |
|---|---:|
| Лист1 | 44 |
| Доступ | 6 |
| Прогресс | 38 |
| Поддержка | 4 |
| Уведомления | 1 |

Student roster checks:
- 44 non-empty student rows and 44 unique student IDs.
- 47 student-to-course memberships across the roster.
- 3 students have more than one course.
- 1 student row has a missing display name; the importer uses a neutral fallback rather than inventing a name.
- 38 progress rows; all referenced student IDs exist in the current roster.
- No duplicate student/course progress keys were found.
- No unknown subject codes were found among the current roster's course values.
- 6 teacher access records exist in the source workbook, but the entire Доступ sheet is excluded from export and import, as specified. Teacher identities and course permissions will be handled in the separate teacher phase; no legacy password is reused.

## English course workbook

| Sheet | Non-empty data rows |
|---|---:|
| Уроки | 453 |
| ДЗ | 21 |
| Материалы | 22 |
| Магазин | 14 |
| Слоты | 43 |
| Группы | 1 |
| Ачивки | 7 |
| Заказы | 3 |
| Ответы на форму (1) | 101 |

Data checks:
- All 21 current homework rows reference student IDs in the current roster.
- The 43 individual slots include 30 marked booked and 13 marked free. Five booked rows have no student ID; those bookings must retain their original status/contact metadata without inventing a student.
- The single group row has capacity 2 and two recorded bookings.
- The historical Google Form archive contains 101 rows and 21 distinct raw student IDs. Seventy-two rows (covering 16 distinct IDs) do not match the current roster; 29 rows have IDs that do match. The importer therefore preserves all 101 archive rows in a separate legacy archive table and only creates a live student homework record when a reliable current student match exists, after content/time-window deduplication.
- 26 student-award references are present across the achievement rows.

## Import decisions

1. Keep the current student roster and course membership as the authoritative student identity source.
2. Keep teacher course permissions separate from student course enrolment. Never infer a specific teacher/student pair from a course name.
3. Import course-specific English materials, lessons, slots, shop, achievements and orders from the supplied English workbook.
4. Preserve historical Google Form homework rows even when their old IDs cannot be matched; do not create phantom student accounts for them.
5. Preserve booked slots that have no student ID as booked legacy records, without assigning them to a guessed student.
6. Exclude CRM and accounting sheets from this student-cabinet migration phase.
7. Exclude plaintext teacher passwords. Teacher accounts must be provisioned with new credentials during the teacher-authentication phase.

## Remaining source coverage

The supplied course workbook is English. Other course workbooks referenced by the legacy Apps Script are not included in the supplied files currently available to the migration workspace. Their student-facing course data must be exported and staged before those subjects can be cut over. The main student roster can be migrated independently, but a production cutover for a subject is blocked until its course workbook data has been imported and verified.
