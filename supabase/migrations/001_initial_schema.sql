-- Subtext: initial multi-tenant student-cabinet schema
-- Apply in Supabase SQL Editor. This migration creates structure only; it does not import spreadsheet rows.
create extension if not exists pgcrypto;

create table if not exists public.teacher_profiles (
  id uuid primary key default gen_random_uuid(),
  auth_user_id uuid unique references auth.users(id) on delete cascade,
  display_name text not null,
  legacy_login text unique,
  role text not null default 'teacher' check (role in ('teacher','admin','owner')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.student_profiles (
  id uuid primary key default gen_random_uuid(),
  auth_user_id uuid unique references auth.users(id) on delete set null,
  legacy_id text not null unique,
  display_name text not null,
  avatar_url text,
  joined_at date,
  lessons_remaining integer,
  coins integer not null default 0,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.course_catalog (
  id uuid primary key default gen_random_uuid(),
  code text not null unique,
  name text not null,
  sort_order integer not null default 100,
  is_active boolean not null default true,
  created_at timestamptz not null default now()
);

create table if not exists public.teacher_courses (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  display_name text,
  is_active boolean not null default true,
  created_at timestamptz not null default now(),
  unique (teacher_id, course_id)
);

create table if not exists public.teacher_students (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  status text not null default 'active',
  created_at timestamptz not null default now(),
  unique (teacher_id, student_id)
);

-- An enrolment joins one student, one teacher and one subject.
create table if not exists public.enrollments (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  teacher_course_id uuid references public.teacher_courses(id) on delete set null,
  status text not null default 'active',
  started_at date,
  created_at timestamptz not null default now(),
  unique (teacher_id, student_id, course_id)
);

create table if not exists public.course_progress (
  id uuid primary key default gen_random_uuid(),
  enrollment_id uuid not null unique references public.enrollments(id) on delete cascade,
  progress numeric(5,2) not null default 0 check (progress between 0 and 100),
  level text,
  school_rank integer,
  school_top_text text,
  updated_at timestamptz not null default now()
);

create table if not exists public.lessons (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  lesson_number text not null,
  title text,
  lesson_url text,
  homework_url text,
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table if not exists public.lesson_assignments (
  lesson_id uuid not null references public.lessons(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  created_at timestamptz not null default now(),
  primary key (lesson_id, student_id)
);

create table if not exists public.materials (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  title text not null,
  url text not null,
  category text,
  sort_order integer not null default 100,
  created_at timestamptz not null default now()
);

create table if not exists public.individual_slots (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  starts_at timestamptz not null,
  status text not null default 'available',
  booked_by_student_id uuid references public.student_profiles(id) on delete set null,
  booked_at timestamptz,
  contact text,
  created_at timestamptz not null default now(),
  check (status in ('available','booked','cancelled','completed'))
);

create table if not exists public.group_slots (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  starts_at timestamptz not null,
  title text not null,
  capacity integer not null default 2 check (capacity > 0),
  status text not null default 'open',
  created_at timestamptz not null default now()
);

create table if not exists public.group_bookings (
  group_slot_id uuid not null references public.group_slots(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  booked_at timestamptz not null default now(),
  primary key (group_slot_id, student_id)
);

create table if not exists public.homework_submissions (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  lesson_number text not null,
  comment text,
  file_name text,
  file_url text,
  storage_path text,
  status text not null default 'На проверке',
  submitted_at timestamptz not null default now(),
  reviewed_at timestamptz,
  teacher_feedback text
);

create table if not exists public.shop_items (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  image_url text,
  title text not null,
  description text,
  price integer not null default 0 check (price >= 0),
  is_active boolean not null default true,
  created_at timestamptz not null default now()
);

create table if not exists public.achievements (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  title text not null,
  image_url text,
  description text,
  created_at timestamptz not null default now()
);

create table if not exists public.student_achievements (
  achievement_id uuid not null references public.achievements(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  awarded_at timestamptz not null default now(),
  primary key (achievement_id, student_id)
);

create table if not exists public.shop_orders (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  course_id uuid not null references public.course_catalog(id),
  item_id uuid references public.shop_items(id) on delete set null,
  item_title text not null,
  price integer not null default 0,
  status text not null default 'Новый',
  created_at timestamptz not null default now()
);

create table if not exists public.notifications (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  course_id uuid references public.course_catalog(id) on delete set null,
  title text not null,
  body text not null,
  sound boolean not null default true,
  created_at timestamptz not null default now()
);

create table if not exists public.notification_recipients (
  notification_id uuid not null references public.notifications(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  read_at timestamptz,
  primary key (notification_id, student_id)
);

create table if not exists public.support_messages (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid not null references public.teacher_profiles(id) on delete cascade,
  student_id uuid not null references public.student_profiles(id) on delete cascade,
  question text not null,
  answer text,
  created_at timestamptz not null default now(),
  answered_at timestamptz
);

-- Private business notebook from the spreadsheet. It is intentionally not exposed to students.
create table if not exists public.student_leads (
  id uuid primary key default gen_random_uuid(),
  teacher_id uuid references public.teacher_profiles(id) on delete set null,
  student_name text not null,
  subject_text text,
  contact text,
  platform_student_id text,
  trial_lesson text,
  source text,
  lead_date text,
  status text,
  notes text,
  created_at timestamptz not null default now()
);

create index if not exists idx_enrollments_student on public.enrollments(student_id);
create index if not exists idx_enrollments_teacher_course on public.enrollments(teacher_id, course_id);
create index if not exists idx_lessons_teacher_course on public.lessons(teacher_id, course_id);
create index if not exists idx_slots_teacher_starts on public.individual_slots(teacher_id, starts_at);
create index if not exists idx_homework_student_submitted on public.homework_submissions(student_id, submitted_at desc);
create index if not exists idx_notifications_teacher_created on public.notifications(teacher_id, created_at desc);

-- Catalog keys preserve existing Apps Script/frontend identifiers. Other subjects can be added without schema changes.
insert into public.course_catalog (code, name, sort_order) values
  ('english', 'Английский', 10),
  ('english2', 'Английский 2', 11),
  ('french', 'Французский', 20),
  ('french2', 'Французский 2', 21),
  ('spanish', 'Испанский', 30),
  ('physics', 'Физика', 40),
  ('math', 'Математика', 50),
  ('biology', 'Биология', 60),
  ('chemistry', 'Химия', 70)
on conflict (code) do update set name = excluded.name, sort_order = excluded.sort_order;

-- Helper functions for tenant-scoped policies.
create or replace function public.current_teacher_profile_id()
returns uuid language sql stable security definer set search_path = public
as $$ select id from public.teacher_profiles where auth_user_id = auth.uid() limit 1 $$;

create or replace function public.current_student_profile_id()
returns uuid language sql stable security definer set search_path = public
as $$ select id from public.student_profiles where auth_user_id = auth.uid() limit 1 $$;

alter table public.teacher_profiles enable row level security;
alter table public.student_profiles enable row level security;
alter table public.course_catalog enable row level security;
alter table public.teacher_courses enable row level security;
alter table public.teacher_students enable row level security;
alter table public.enrollments enable row level security;
alter table public.course_progress enable row level security;
alter table public.lessons enable row level security;
alter table public.lesson_assignments enable row level security;
alter table public.materials enable row level security;
alter table public.individual_slots enable row level security;
alter table public.group_slots enable row level security;
alter table public.group_bookings enable row level security;
alter table public.homework_submissions enable row level security;
alter table public.shop_items enable row level security;
alter table public.achievements enable row level security;
alter table public.student_achievements enable row level security;
alter table public.shop_orders enable row level security;
alter table public.notifications enable row level security;
alter table public.notification_recipients enable row level security;
alter table public.support_messages enable row level security;
alter table public.student_leads enable row level security;

-- Course catalog is a public list of available subject types; tenant-specific activation lives in teacher_courses.
create policy "course catalog readable" on public.course_catalog for select to authenticated using (true);

-- Teacher-owned records: a teacher only sees rows belonging to their profile.
create policy "teacher profile self read" on public.teacher_profiles for select to authenticated
using (auth_user_id = auth.uid() or id = public.current_teacher_profile_id());
create policy "teacher profile self update" on public.teacher_profiles for update to authenticated
using (auth_user_id = auth.uid()) with check (auth_user_id = auth.uid());

create policy "student profile self read" on public.student_profiles for select to authenticated
using (auth_user_id = auth.uid() or id = public.current_student_profile_id());
create policy "student profile self update" on public.student_profiles for update to authenticated
using (auth_user_id = auth.uid()) with check (auth_user_id = auth.uid());

create policy "teacher courses own" on public.teacher_courses for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "teacher students own" on public.teacher_students for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "enrollments teacher own" on public.enrollments for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "enrollments student read own" on public.enrollments for select to authenticated
using (student_id = public.current_student_profile_id());

create policy "progress teacher own" on public.course_progress for all to authenticated
using (exists (select 1 from public.enrollments e where e.id = enrollment_id and e.teacher_id = public.current_teacher_profile_id()))
with check (exists (select 1 from public.enrollments e where e.id = enrollment_id and e.teacher_id = public.current_teacher_profile_id()));
create policy "progress student read own" on public.course_progress for select to authenticated
using (exists (select 1 from public.enrollments e where e.id = enrollment_id and e.student_id = public.current_student_profile_id()));

create policy "lessons teacher own" on public.lessons for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "lessons student read assigned" on public.lessons for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = lessons.teacher_id and e.course_id = lessons.course_id and e.student_id = public.current_student_profile_id())
  and (not exists (select 1 from public.lesson_assignments a where a.lesson_id = lessons.id)
       or exists (select 1 from public.lesson_assignments a where a.lesson_id = lessons.id and a.student_id = public.current_student_profile_id())));
create policy "lesson assignments teacher own" on public.lesson_assignments for all to authenticated
using (exists (select 1 from public.lessons l where l.id = lesson_id and l.teacher_id = public.current_teacher_profile_id()))
with check (exists (select 1 from public.lessons l where l.id = lesson_id and l.teacher_id = public.current_teacher_profile_id()));

create policy "materials teacher own" on public.materials for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "materials student enrolled read" on public.materials for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = materials.teacher_id and e.course_id = materials.course_id and e.student_id = public.current_student_profile_id()));

create policy "individual slots teacher own" on public.individual_slots for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "individual slots student read" on public.individual_slots for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = individual_slots.teacher_id and e.course_id = individual_slots.course_id and e.student_id = public.current_student_profile_id()));
create policy "individual slots student book" on public.individual_slots for update to authenticated
using (status = 'available' and exists (select 1 from public.enrollments e where e.teacher_id = individual_slots.teacher_id and e.course_id = individual_slots.course_id and e.student_id = public.current_student_profile_id()))
with check (booked_by_student_id = public.current_student_profile_id());

create policy "group slots teacher own" on public.group_slots for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "group slots student read" on public.group_slots for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = group_slots.teacher_id and e.course_id = group_slots.course_id and e.student_id = public.current_student_profile_id()));
create policy "group bookings teacher read" on public.group_bookings for select to authenticated
using (exists (select 1 from public.group_slots s where s.id = group_slot_id and s.teacher_id = public.current_teacher_profile_id()));
create policy "group bookings student own" on public.group_bookings for all to authenticated
using (student_id = public.current_student_profile_id())
with check (student_id = public.current_student_profile_id());

create policy "homework teacher own" on public.homework_submissions for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "homework student own" on public.homework_submissions for select to authenticated
using (student_id = public.current_student_profile_id());
create policy "homework student submit" on public.homework_submissions for insert to authenticated
with check (student_id = public.current_student_profile_id());

create policy "shop items teacher own" on public.shop_items for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "shop items student read" on public.shop_items for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = shop_items.teacher_id and e.course_id = shop_items.course_id and e.student_id = public.current_student_profile_id()));
create policy "achievements teacher own" on public.achievements for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "achievements student read" on public.achievements for select to authenticated
using (exists (select 1 from public.enrollments e where e.teacher_id = achievements.teacher_id and e.course_id = achievements.course_id and e.student_id = public.current_student_profile_id()));
create policy "student achievements teacher own" on public.student_achievements for all to authenticated
using (exists (select 1 from public.achievements a where a.id = achievement_id and a.teacher_id = public.current_teacher_profile_id()))
with check (exists (select 1 from public.achievements a where a.id = achievement_id and a.teacher_id = public.current_teacher_profile_id()));
create policy "student achievements student read" on public.student_achievements for select to authenticated
using (student_id = public.current_student_profile_id());

create policy "orders teacher own" on public.shop_orders for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "orders student own" on public.shop_orders for select to authenticated
using (student_id = public.current_student_profile_id());
create policy "notifications teacher own" on public.notifications for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "notification recipients teacher own" on public.notification_recipients for all to authenticated
using (exists (select 1 from public.notifications n where n.id = notification_id and n.teacher_id = public.current_teacher_profile_id()))
with check (exists (select 1 from public.notifications n where n.id = notification_id and n.teacher_id = public.current_teacher_profile_id()));
create policy "notification recipients student own" on public.notification_recipients for select to authenticated
using (student_id = public.current_student_profile_id());
create policy "notification recipients student mark read" on public.notification_recipients for update to authenticated
using (student_id = public.current_student_profile_id())
with check (student_id = public.current_student_profile_id());

create policy "support teacher own" on public.support_messages for all to authenticated
using (teacher_id = public.current_teacher_profile_id())
with check (teacher_id = public.current_teacher_profile_id());
create policy "support student own" on public.support_messages for select to authenticated
using (student_id = public.current_student_profile_id());
create policy "support student ask" on public.support_messages for insert to authenticated
with check (student_id = public.current_student_profile_id());

create policy "leads teacher own" on public.student_leads for all to authenticated
using (teacher_id = public.current_teacher_profile_id() or exists (select 1 from public.teacher_profiles t where t.auth_user_id = auth.uid() and t.role in ('owner','admin')))
with check (teacher_id = public.current_teacher_profile_id() or exists (select 1 from public.teacher_profiles t where t.auth_user_id = auth.uid() and t.role in ('owner','admin')));

-- IMPORTANT: students need a real authenticated identity before student-facing RLS policies can work.
-- Do not expose a service_role key in browser code or trust a raw legacy_id as authentication.
