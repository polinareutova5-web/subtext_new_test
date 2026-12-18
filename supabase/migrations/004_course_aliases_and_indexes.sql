-- Subtext migration 004: complete subject aliases and idempotent schedule events.

insert into public.course_aliases(alias, course_id)
select aliases.alias, c.id
from public.course_catalog c
cross join lateral unnest(
  case c.code
    when 'english' then array['английский','англ','английский язык']
    when 'english2' then array['english 2','english_2','english-2','английский 2']
    when 'physics' then array['физика']
    when 'math' then array['математика','maths']
    when 'biology' then array['биология']
    when 'chemistry' then array['химия']
    when 'french' then array['французский','французский язык']
    when 'french2' then array['french 2','french_2','french-2','французский 2']
    when 'spanish' then array['español','spanish','испанский','испанский язык']
    else array[]::text[]
  end
) as aliases(alias)
on conflict (alias) do update set course_id = excluded.course_id;

-- Makes reprocessing a booking idempotent when the API retries after a timeout.
create unique index if not exists schedule_entries_source_uidx
  on public.schedule_entries(enrollment_id, source, source_id)
  where source_id is not null;

-- Useful lookup indexes for multi-subject student cabinets.
create index if not exists enrollments_student_status_idx
  on public.enrollments(student_id, status);
create index if not exists enrollments_teacher_course_idx
  on public.enrollments(teacher_id, course_id, status);
create index if not exists lessons_teacher_course_idx
  on public.lessons(teacher_id, course_id);
create index if not exists homework_student_course_submitted_idx
  on public.homework_submissions(student_id, course_id, submitted_at desc);
create index if not exists individual_slots_teacher_course_starts_idx
  on public.individual_slots(teacher_id, course_id, starts_at);
create index if not exists group_slots_teacher_course_starts_idx
  on public.group_slots(teacher_id, course_id, starts_at);
