-- Subtext migration 005: tighten student/teacher write boundaries and make schedule writes idempotent.
-- Apply after 001-004. Safe to run more than once.

-- Profile self-update policies previously allowed users to change protected fields
-- (including teacher role and student coins / lesson balance). Profile writes are
-- server-managed until explicit, column-scoped profile editing is introduced.
drop policy if exists "teacher profile self update" on public.teacher_profiles;
drop policy if exists "student profile self update" on public.student_profiles;
revoke update on public.teacher_profiles from anon, authenticated;
revoke update on public.student_profiles from anon, authenticated;

-- A student may submit homework only for an active enrolment with the same
-- student + teacher + course tuple. Submission state and review fields are
-- controlled by the teacher/backend, not by the student payload.
drop policy if exists "homework student submit" on public.homework_submissions;
create policy "homework student submit enrolled" on public.homework_submissions
  for insert to authenticated
  with check (
    student_id = public.current_student_profile_id()
    and status = 'На проверке'
    and reviewed_at is null
    and teacher_feedback is null
    and exists (
      select 1
      from public.enrollments e
      where e.student_id = public.current_student_profile_id()
        and e.teacher_id = homework_submissions.teacher_id
        and e.course_id = homework_submissions.course_id
        and e.status = 'active'
    )
  );

-- Support messages must be routed to a teacher who actually teaches this
-- student. This prevents a client from writing messages into another tenant.
drop policy if exists "support student ask" on public.support_messages;
create policy "support student ask enrolled" on public.support_messages
  for insert to authenticated
  with check (
    student_id = public.current_student_profile_id()
    and answer is null
    and answered_at is null
    and exists (
      select 1
      from public.enrollments e
      where e.student_id = public.current_student_profile_id()
        and e.teacher_id = support_messages.teacher_id
        and e.status = 'active'
    )
  );

-- Students only need to update read_at. Prevent changing the recipient or
-- redirecting a recipient row to a different notification.
revoke update on public.notification_recipients from anon, authenticated;
grant update (read_at) on public.notification_recipients to authenticated;

-- RPC booking inserts a schedule row with ON CONFLICT DO NOTHING. This unique
-- index makes retries safe and prevents duplicate schedule entries per source.
create unique index if not exists schedule_entries_source_unique_idx
  on public.schedule_entries(enrollment_id, source, source_id)
  where source_id is not null;
