-- Subtext migration 002: preserve legacy spreadsheet fields and prepare a safe import.
-- Apply after 001_initial_schema.sql. No live data is copied by this migration.

-- Values that currently live on the main "Лист1" sheet.
alter table public.student_profiles
  add column if not exists legacy_lesson_link text,
  add column if not exists legacy_schedule_text text,
  add column if not exists legacy_joined_text text;

-- Keep the old teacher access level, but never import the plaintext password column.
alter table public.teacher_profiles
  add column if not exists legacy_access_level text;

-- Stable source row identifiers make imports repeatable and prevent duplicates.
alter table public.lessons add column if not exists legacy_id text;
alter table public.materials add column if not exists legacy_id text;
alter table public.individual_slots add column if not exists legacy_id text;
alter table public.group_slots
  add column if not exists legacy_id text,
  add column if not exists legacy_booked_count integer;
alter table public.homework_submissions
  add column if not exists legacy_id text,
  add column if not exists legacy_source text;
alter table public.shop_items add column if not exists legacy_id text;
alter table public.achievements add column if not exists legacy_id text;
alter table public.shop_orders add column if not exists legacy_id text;
alter table public.notifications add column if not exists legacy_id text;
alter table public.support_messages add column if not exists legacy_id text;

create unique index if not exists lessons_teacher_legacy_id_uidx
  on public.lessons(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists materials_teacher_legacy_id_uidx
  on public.materials(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists individual_slots_teacher_legacy_id_uidx
  on public.individual_slots(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists group_slots_teacher_legacy_id_uidx
  on public.group_slots(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists homework_teacher_legacy_id_uidx
  on public.homework_submissions(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists shop_items_teacher_legacy_id_uidx
  on public.shop_items(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists achievements_teacher_legacy_id_uidx
  on public.achievements(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists shop_orders_teacher_legacy_id_uidx
  on public.shop_orders(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists notifications_teacher_legacy_id_uidx
  on public.notifications(teacher_id, legacy_id) where legacy_id is not null;
create unique index if not exists support_teacher_legacy_id_uidx
  on public.support_messages(teacher_id, legacy_id) where legacy_id is not null;

-- Subject codes used in the old sheets are retained as aliases to canonical catalog rows.
create table if not exists public.course_aliases (
  alias text primary key,
  course_id uuid not null references public.course_catalog(id) on delete cascade,
  created_at timestamptz not null default now()
);

insert into public.course_aliases(alias, course_id)
select alias, c.id
from public.course_catalog c
cross join lateral unnest(
  case c.code
    when 'spanish' then array['español','spanish','испанский','испанский язык']
    when 'english' then array['английский','англ','английский язык']
    when 'english2' then array['english 2','english_2','english-2','английский 2']
    when 'french' then array['французский','французский язык']
    when 'french2' then array['french 2','french_2','french-2','французский 2']
    when 'physics' then array['физика']
    when 'math' then array['математика']
    when 'biology' then array['биология']
    when 'chemistry' then array['химия']
    else array[]::text[]
  end
) as aliases(alias)
on conflict (alias) do update set course_id = excluded.course_id;

alter table public.course_aliases enable row level security;
drop policy if exists "course aliases readable" on public.course_aliases;
create policy "course aliases readable" on public.course_aliases
  for select to authenticated using (true);

-- Import staging is private: only the service role importer can write/read it.
-- It deliberately has no client-facing RLS policies.
create table if not exists public.legacy_import_staging (
  id bigint generated always as identity primary key,
  batch_id text not null,
  source_file text not null,
  sheet_name text not null,
  source_row integer not null,
  payload jsonb not null,
  imported_at timestamptz not null default now(),
  processed_at timestamptz,
  processing_note text,
  unique(batch_id, source_file, sheet_name, source_row)
);
alter table public.legacy_import_staging enable row level security;

create index if not exists legacy_import_staging_batch_idx
  on public.legacy_import_staging(batch_id, sheet_name, source_row);

-- "База данных учеников" and "Бухгалтерия" are private working sheets, not student-cabinet data.
-- They are intentionally not included in the student-platform import.
-- The "Доступ" password column is intentionally excluded; teacher credentials must be re-issued
-- through Supabase Auth rather than copied as plaintext.
