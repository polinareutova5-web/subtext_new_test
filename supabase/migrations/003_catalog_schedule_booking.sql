-- Subtext migration 003: seed the subject catalogue and make bookings concurrency-safe.
-- Safe to apply after migrations 001 and 002.

insert into public.course_catalog(code, name, sort_order, is_active) values
  ('english', 'Английский', 10, true),
  ('english2', 'Английский 2', 20, true),
  ('physics', 'Физика', 30, true),
  ('math', 'Математика', 40, true),
  ('biology', 'Биология', 50, true),
  ('chemistry', 'Химия', 60, true),
  ('french', 'Французский', 70, true),
  ('french2', 'Французский 2', 80, true),
  ('spanish', 'Испанский', 90, true)
on conflict (code) do update
set name = excluded.name, sort_order = excluded.sort_order;

-- A student can have a distinct schedule for each teacher+subject enrolment.
-- Keep the original free-form schedule string in student_profiles for legacy display
-- until it is migrated into individual rows.
create table if not exists public.schedule_entries (
  id uuid primary key default gen_random_uuid(),
  enrollment_id uuid not null references public.enrollments(id) on delete cascade,
  starts_at timestamptz not null,
  title text,
  description text,
  source text not null default 'manual' check (source in ('manual','individual_slot','group_slot','legacy')),
  source_id uuid,
  created_at timestamptz not null default now()
);

create index if not exists schedule_entries_enrollment_starts_idx
  on public.schedule_entries(enrollment_id, starts_at);

alter table public.schedule_entries enable row level security;
drop policy if exists "schedule teacher own" on public.schedule_entries;
create policy "schedule teacher own" on public.schedule_entries
  for all to authenticated
  using (exists (
    select 1 from public.enrollments e
    where e.id = enrollment_id and e.teacher_id = public.current_teacher_profile_id()
  ))
  with check (exists (
    select 1 from public.enrollments e
    where e.id = enrollment_id and e.teacher_id = public.current_teacher_profile_id()
  ));
drop policy if exists "schedule student own read" on public.schedule_entries;
create policy "schedule student own read" on public.schedule_entries
  for select to authenticated
  using (exists (
    select 1 from public.enrollments e
    where e.id = enrollment_id and e.student_id = public.current_student_profile_id()
  ));

-- Atomic individual booking. A slot can only be booked once, even under concurrent requests.
create or replace function public.student_book_individual_slot(p_slot_id uuid)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_student_id uuid;
  v_slot public.individual_slots%rowtype;
  v_enrollment_id uuid;
begin
  v_student_id := public.current_student_profile_id();
  if v_student_id is null then
    raise exception 'Student authentication required';
  end if;

  select s.* into v_slot
  from public.individual_slots s
  where s.id = p_slot_id
    and s.status = 'available'
    and exists (
      select 1 from public.enrollments e
      where e.student_id = v_student_id
        and e.teacher_id = s.teacher_id
        and e.course_id = s.course_id
        and e.status = 'active'
    )
  for update;

  if not found then
    raise exception 'Slot is no longer available';
  end if;

  update public.individual_slots
  set status = 'booked', booked_by_student_id = v_student_id, booked_at = now()
  where id = p_slot_id;

  select e.id into v_enrollment_id
  from public.enrollments e
  where e.student_id = v_student_id
    and e.teacher_id = v_slot.teacher_id
    and e.course_id = v_slot.course_id
    and e.status = 'active'
  limit 1;

  insert into public.schedule_entries(enrollment_id, starts_at, title, source, source_id)
  values (v_enrollment_id, v_slot.starts_at, 'Индивидуальное занятие', 'individual_slot', v_slot.id)
  on conflict do nothing;

  return jsonb_build_object('success', true);
end;
$$;

-- Atomic group booking. Row locking protects capacity and duplicate booking checks.
create or replace function public.student_book_group_slot(p_slot_id uuid)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_student_id uuid;
  v_slot public.group_slots%rowtype;
  v_enrollment_id uuid;
  v_count integer;
begin
  v_student_id := public.current_student_profile_id();
  if v_student_id is null then
    raise exception 'Student authentication required';
  end if;

  select s.* into v_slot
  from public.group_slots s
  where s.id = p_slot_id
    and s.status = 'open'
    and exists (
      select 1 from public.enrollments e
      where e.student_id = v_student_id
        and e.teacher_id = s.teacher_id
        and e.course_id = s.course_id
        and e.status = 'active'
    )
  for update;

  if not found then
    raise exception 'Group lesson is not available';
  end if;

  if exists (
    select 1 from public.group_bookings b
    where b.group_slot_id = p_slot_id and b.student_id = v_student_id
  ) then
    raise exception 'You are already booked for this group lesson';
  end if;

  select count(*) into v_count
  from public.group_bookings b
  where b.group_slot_id = p_slot_id;

  if v_count >= v_slot.capacity then
    raise exception 'No places left';
  end if;

  insert into public.group_bookings(group_slot_id, student_id)
  values (p_slot_id, v_student_id);

  select e.id into v_enrollment_id
  from public.enrollments e
  where e.student_id = v_student_id
    and e.teacher_id = v_slot.teacher_id
    and e.course_id = v_slot.course_id
    and e.status = 'active'
  limit 1;

  insert into public.schedule_entries(enrollment_id, starts_at, title, source, source_id)
  values (v_enrollment_id, v_slot.starts_at, v_slot.title, 'group_slot', v_slot.id)
  on conflict do nothing;

  return jsonb_build_object('success', true, 'bookedCount', v_count + 1, 'capacity', v_slot.capacity);
end;
$$;

revoke all on function public.student_book_individual_slot(uuid) from public;
revoke all on function public.student_book_group_slot(uuid) from public;
grant execute on function public.student_book_individual_slot(uuid) to authenticated;
grant execute on function public.student_book_group_slot(uuid) to authenticated;

-- Prevent direct client writes to booking tables; bookings must go through the atomic RPCs.
drop policy if exists "individual slots student book" on public.individual_slots;
drop policy if exists "group bookings student own" on public.group_bookings;
