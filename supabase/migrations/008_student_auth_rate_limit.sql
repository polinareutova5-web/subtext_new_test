-- Subtext migration 008: durable rate limiting for student ID/password login.
create table if not exists public.student_auth_rate_limits (
  key_hash text primary key,
  window_started_at timestamptz not null default now(),
  attempts integer not null default 0,
  blocked_until timestamptz
);

alter table public.student_auth_rate_limits enable row level security;
revoke all on public.student_auth_rate_limits from anon, authenticated;
grant all on public.student_auth_rate_limits to service_role;

create or replace function public.consume_student_auth_attempt(p_key_hash text)
returns boolean
language plpgsql
security definer
set search_path = public
as $$
declare
  v_row public.student_auth_rate_limits%rowtype;
begin
  if auth.role() <> 'service_role' then
    raise exception 'Service role required';
  end if;

  insert into public.student_auth_rate_limits(key_hash, window_started_at, attempts, blocked_until)
  values (p_key_hash, now(), 1, null)
  on conflict (key_hash) do update
    set window_started_at = case
          when public.student_auth_rate_limits.window_started_at < now() - interval '15 minutes' then now()
          else public.student_auth_rate_limits.window_started_at
        end,
        attempts = case
          when public.student_auth_rate_limits.window_started_at < now() - interval '15 minutes' then 1
          else public.student_auth_rate_limits.attempts + 1
        end,
        blocked_until = case
          when public.student_auth_rate_limits.window_started_at < now() - interval '15 minutes' then null
          when public.student_auth_rate_limits.attempts + 1 > 8 then now() + interval '15 minutes'
          else public.student_auth_rate_limits.blocked_until
        end
  returning * into v_row;

  return v_row.attempts <= 8 and (v_row.blocked_until is null or v_row.blocked_until <= now());
end;
$$;

revoke all on function public.consume_student_auth_attempt(text) from public, anon, authenticated;
grant execute on function public.consume_student_auth_attempt(text) to service_role;
