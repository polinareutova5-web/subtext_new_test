-- Subtext migration 007: require students to replace temporary passwords.
alter table public.student_profiles
  add column if not exists must_change_password boolean not null default true;
