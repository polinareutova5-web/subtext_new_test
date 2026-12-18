-- Subtext migration 006: atomic shop purchases and private homework storage.
-- Apply after migrations 001-005.

create or replace function public.student_purchase_shop_item(p_item_id uuid)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_student_id uuid;
  v_student public.student_profiles%rowtype;
  v_item public.shop_items%rowtype;
  v_enrollment public.enrollments%rowtype;
begin
  v_student_id := public.current_student_profile_id();
  if v_student_id is null then
    raise exception 'Student authentication required';
  end if;

  select * into v_student
  from public.student_profiles
  where id = v_student_id and is_active = true
  for update;

  if not found then raise exception 'Student account is inactive'; end if;

  select * into v_item
  from public.shop_items
  where id = p_item_id and is_active = true
  for update;

  if not found then raise exception 'Shop item is unavailable'; end if;

  select * into v_enrollment
  from public.enrollments
  where student_id = v_student_id
    and teacher_id = v_item.teacher_id
    and course_id = v_item.course_id
    and status = 'active'
  limit 1;

  if not found then raise exception 'This item is not available for your course'; end if;
  if v_student.coins < v_item.price then raise exception 'Not enough coins'; end if;

  update public.student_profiles
  set coins = coins - v_item.price, updated_at = now()
  where id = v_student_id;

  insert into public.shop_orders(teacher_id, student_id, course_id, item_id, item_title, price, status)
  values (v_item.teacher_id, v_student_id, v_item.course_id, v_item.id, v_item.title, v_item.price, 'Новый');

  return jsonb_build_object('success', true, 'coins', v_student.coins - v_item.price);
end;
$$;

revoke all on function public.student_purchase_shop_item(uuid) from public;
grant execute on function public.student_purchase_shop_item(uuid) to authenticated;

-- The Edge Function writes files with the server-side service role after checking
-- the student's session and enforcing the 10 MiB limit.
insert into storage.buckets(id, name, public, file_size_limit)
values ('homework-submissions', 'homework-submissions', false, 10485760)
on conflict (id) do update set public = false, file_size_limit = 10485760;
