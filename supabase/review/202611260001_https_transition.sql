-- REVIEWED CANDIDATE: manual execution only after preflight and approval.
-- Handles the NOT-YET-APPLIED 2026_11_13 facilities migration in this transaction.
-- Never run this together with the Laravel facilities migration. No account import is needed.
begin;
set local lock_timeout = '5s';
set local statement_timeout = '30s';
select pg_advisory_xact_lock(832150425::bigint);
lock table public.bookings, public.equipment_loans in share row exclusive mode;
DO $preflight$
declare item record; signature text;
begin
  if current_setting('server_version_num')::integer < 150000 then raise exception 'PostgreSQL 15+ required'; end if;
  foreach signature in array array[
    'campus_private.sync_profile()', 'campus_private.is_admin()',
    'campus_private.room_free(uuid,timestamp with time zone,timestamp with time zone)',
    'campus_private.check_booking(uuid)',
    'public.resource_availability(timestamp with time zone,timestamp with time zone)',
    'public.room_schedule(uuid,timestamp with time zone,timestamp with time zone)',
    'public.create_booking(uuid,text,text,integer,integer,timestamp with time zone,timestamp with time zone,jsonb,jsonb)',
    'public.cancel_booking(uuid)', 'public.review_booking(uuid,boolean,text)',
    'public.save_room(uuid,text,text,text,integer,integer,integer,boolean,text,jsonb,text[])',
    'public.save_equipment(uuid,text,text,text,integer,integer,public.equipment_status)',
    'public.record_pickup(uuid)', 'public.record_return(uuid,jsonb,text)', 'public.complete_room_booking(uuid)'
  ] loop
    if to_regprocedure(signature) is null then raise exception 'Missing required function: %',signature; end if;
    if signature like 'public.%' or signature in ('campus_private.sync_profile()','campus_private.is_admin()') then
      if not exists(select 1 from pg_proc where oid=to_regprocedure(signature) and prosecdef and proconfig @> array['search_path=""'])
         or has_function_privilege('anon',signature,'EXECUTE') then
        raise exception 'Unexpected baseline function security: %',signature;
      end if;
    end if;
    if signature like 'public.%' and not has_function_privilege('authenticated',signature,'EXECUTE') then
      raise exception 'Authenticated RPC grant missing: %',signature;
    end if;
  end loop;
  for item in select n.nspname,c.relname,c.oid,c.relrowsecurity from pg_class c join pg_namespace n on n.oid=c.relnamespace
    where (n.nspname='public' and c.relname in ('profiles','rooms','room_facilities','equipment','bookings','booking_equipment','equipment_loans'))
       or (n.nspname='campus_private' and c.relname in ('users','notifications'))
  loop
    if not item.relrowsecurity then raise exception 'RLS required: %.%',item.nspname,item.relname; end if;
    if has_any_column_privilege('authenticated',item.oid,'INSERT,UPDATE') or has_table_privilege('authenticated',item.oid,'DELETE,TRUNCATE') then
      raise exception 'Unexpected direct authenticated writes: %.%',item.nspname,item.relname;
    end if;
    if has_any_column_privilege('anon',item.oid,'SELECT,INSERT,UPDATE,REFERENCES') or has_table_privilege('anon',item.oid,'DELETE,TRUNCATE') then
      raise exception 'Unexpected anon table access: %.%',item.nspname,item.relname;
    end if;
  end loop;
  if (select count(*) from pg_class where oid in ('public.profiles'::regclass,'public.rooms'::regclass,'public.room_facilities'::regclass,'public.equipment'::regclass,'public.bookings'::regclass,'public.booking_equipment'::regclass,'public.equipment_loans'::regclass,'campus_private.users'::regclass,'campus_private.notifications'::regclass)) <> 9 then
    raise exception 'Missing required tables';
  end if;
  if has_any_column_privilege('authenticated','public.profiles','INSERT,UPDATE') or has_table_privilege('authenticated','public.profiles','DELETE,TRUNCATE') then
    raise exception 'Profiles must not be writable by authenticated users';
  end if;
  if not exists(select 1 from pg_trigger where tgrelid='auth.users'::regclass and tgname='campus_profile_after_auth'
      and tgfoid='campus_private.sync_profile()'::regprocedure and tgenabled in ('O','A') and not tgisinternal
      and (tgtype & 1)=1 and (tgtype & 2)=0 and (tgtype & 4)=4 and (tgtype & 16)=16) then
    raise exception 'Expected active AFTER INSERT/UPDATE profile trigger not found';
  end if;
  if exists(select 1 from pg_attribute where attrelid='public.bookings'::regclass and attname='required_facilities' and not attisdropped)
     or to_regclass('campus_private.https_transition_state') is not null
     or to_regclass('campus_private.auth_notifications') is not null
     or to_regprocedure('campus_private.require_booking_facilities()') is not null
     or to_regprocedure('public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])') is not null
     or to_regprocedure('public.list_notifications(integer,integer)') is not null
     or to_regprocedure('public.mark_notifications_read()') is not null then
    raise exception 'Transition/facility objects already exist: review partial application; do not overwrite';
  end if;
  for item in select * from (values
    ('id','uuid'),('notifiable_id','uuid'),('notifiable_type','character varying'),('data','text'),
    ('created_at','timestamp with time zone'),('updated_at','timestamp with time zone'),('read_at','timestamp with time zone')
  ) expected(name,kind) loop
    if not exists(select 1 from pg_attribute where attrelid='campus_private.notifications'::regclass and attname=item.name
        and not attisdropped and format_type(atttypid,null)=item.kind) then
      raise exception 'Unexpected notifications column type: %',item.name;
    end if;
  end loop;
  for item in select data from campus_private.notifications loop
    begin
      perform item.data::jsonb;
    exception when invalid_text_representation then
      raise exception 'Legacy notification contains invalid JSON; review privately before migration';
    end;
  end loop;
end;
$preflight$;

-- Store original definitions for a non-destructive compatibility rollback.
-- CREATE OR REPLACE below preserves function OIDs, ownership and ACLs.
create table campus_private.https_transition_state (
  id boolean primary key default true check(id),
  status text not null check(status in ('applied','rolled_back')),
  original_functions jsonb not null,
  applied_at timestamptz not null default now(),
  rolled_back_at timestamptz
);
alter table campus_private.https_transition_state enable row level security;
revoke all on campus_private.https_transition_state from public,anon,authenticated,service_role;
insert into campus_private.https_transition_state(id,status,original_functions)
select true,'applied',jsonb_object_agg(p.oid::regprocedure::text,pg_get_functiondef(p.oid))
from pg_proc p where p.oid in (
 'campus_private.sync_profile()'::regprocedure,
 'campus_private.room_free(uuid,timestamptz,timestamptz)'::regprocedure,
 'public.room_schedule(uuid,timestamptz,timestamptz)'::regprocedure
);

-- All four facilities changes, including the constraint, validation trigger and semantics.
alter table public.bookings add column required_facilities jsonb not null default '[]'::jsonb
    constraint bookings_required_facilities_check check (jsonb_typeof(required_facilities) = 'array' and jsonb_array_length(required_facilities) <= 6);

create function campus_private.require_booking_facilities() returns trigger
language plpgsql set search_path = '' as $$
begin
    if new.status in ('pending', 'approved') and exists (
        select 1 from jsonb_array_elements_text(new.required_facilities) as item(name)
        where not exists (
            select 1 from public.room_facilities f where f.room_id = new.room_id and f.facility = item.name
        )
    ) then
        raise exception 'app_facilities';
    end if;
    return new;
end;
$$;
revoke all on function campus_private.require_booking_facilities() from public, anon, authenticated, service_role;

create trigger booking_required_facilities before insert or update of status, room_id, required_facilities
    on public.bookings for each row execute function campus_private.require_booking_facilities();

create or replace function campus_private.room_free(p_room uuid, p_start timestamptz, p_end timestamptz) returns boolean
language sql stable set search_path = '' as $$
    select not exists (
        select 1 from public.bookings b
        where b.room_id = p_room and b.status = 'approved'
            and p_start < b.ends_at and p_end > b.starts_at
    );
$$;

create or replace function public.room_schedule(p_room uuid, p_start timestamptz, p_end timestamptz)
returns table(starts_at timestamptz, ends_at timestamptz)
language plpgsql stable security definer set search_path = '' as $$
begin
    if auth.uid() is null then raise exception 'app_auth'; end if;
    if p_start is null or p_end is null or not isfinite(p_start) or not isfinite(p_end)
        or p_end <= p_start or p_end-p_start > interval '31 days' then raise exception 'app_dates'; end if;
    return query select b.starts_at, b.ends_at from public.bookings b
    where b.room_id = p_room and (b.status = 'approved' or (b.status = 'completed' and b.ends_at <= now()))
        and b.starts_at < p_end and b.ends_at > p_start order by b.starts_at;
end;
$$;

-- New public registrations always get Student, even if user metadata requests Admin.
-- Only the profile email changes on an existing UUID; an administrative role is preserved.
create or replace function campus_private.sync_profile() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  insert into public.profiles(id,full_name,email,role)
  values(new.id,coalesce(nullif(left(btrim(new.raw_user_meta_data->>'full_name'),100),''),'Campus member'),coalesce(new.email,''),'student')
  on conflict(id) do update set email=excluded.email;
  return new;
end;
$$;

-- The delegated create_booking acquires the same transaction-scoped lock. A failed
-- facility update rolls back booking, items and trigger side effects together.
create function public.create_booking_with_facilities(
 p_room uuid,p_title text,p_description text,p_participants integer,p_committee integer,
 p_start timestamptz,p_end timestamptz,p_items jsonb,p_planner jsonb,p_facilities text[]
) returns uuid language plpgsql security definer set search_path = '' as $$
declare result uuid; facilities text[] := coalesce(p_facilities,'{}'::text[]);
begin
 if auth.uid() is null then raise exception 'app_auth'; end if;
 if cardinality(facilities)>6 or coalesce(array_ndims(facilities),1)>1
    or (select count(distinct f) from unnest(facilities) f) <> cardinality(facilities) then
   raise exception 'app_facilities';
 end if;
 result := public.create_booking(p_room,p_title,p_description,p_participants,p_committee,p_start,p_end,p_items,p_planner);
 update public.bookings set required_facilities=to_jsonb(facilities) where id=result;
 return result;
end;
$$;
revoke all on function public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[]) from public,anon,authenticated,service_role;
grant execute on function public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[]) to authenticated;

-- Inbox supports new Supabase-only accounts; old rows remain untouched.
create table campus_private.auth_notifications (
 id uuid primary key default gen_random_uuid(),
 user_id uuid not null references public.profiles(id),
 data jsonb not null,
 read_at timestamptz,
 created_at timestamptz not null default now()
);
alter table campus_private.auth_notifications enable row level security;
revoke all on campus_private.auth_notifications from public,anon,authenticated,service_role;
create index auth_notifications_owner on campus_private.auth_notifications(user_id,created_at desc);

create function campus_private.booking_notification() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
 if new.status is distinct from old.status then
   insert into campus_private.auth_notifications(user_id,data)
   values(new.user_id,jsonb_build_object('booking_id',new.id,'title',new.title,'message','Reservation status: '||new.status));
 end if;
 return new;
end;
$$;
revoke all on function campus_private.booking_notification() from public,anon,authenticated,service_role;
create trigger notify_booking_status after update of status on public.bookings
 for each row execute function campus_private.booking_notification();

create function campus_private.pickup_notification() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
 if tg_op='INSERT' then
   insert into campus_private.auth_notifications(user_id,data)
   select b.user_id,jsonb_build_object('booking_id',b.id,'title',b.title,'message','Equipment pickup recorded.')
   from public.bookings b where b.id=new.booking_id;
 end if;
 return new;
end;
$$;
revoke all on function campus_private.pickup_notification() from public,anon,authenticated,service_role;
create trigger notify_equipment_pickup after insert on public.equipment_loans
 for each row execute function campus_private.pickup_notification();

create function public.list_notifications(p_offset integer default 0,p_limit integer default 15) returns jsonb
language plpgsql stable security definer set search_path = '' as $$
declare result jsonb;
begin
 if auth.uid() is null then raise exception 'app_auth'; end if;
 if p_offset is null or p_limit is null or p_offset<0 or p_limit<1 or p_limit>100 then raise exception 'app_state'; end if;
 with inbox as (
  select id,data,read_at,created_at from campus_private.auth_notifications where user_id=auth.uid()
  union all
  select id,data::jsonb,read_at,created_at from campus_private.notifications
   where notifiable_id=auth.uid() and notifiable_type='App\Models\User'
 ), page as (select * from inbox order by created_at desc,id desc limit p_limit offset p_offset)
 select jsonb_build_object('total',(select count(*) from inbox),'items',coalesce((select jsonb_agg(page) from page),'[]'::jsonb)) into result;
 return result;
end;
$$;
create function public.mark_notifications_read() returns void
language plpgsql security definer set search_path = '' as $$
begin
 if auth.uid() is null then raise exception 'app_auth'; end if;
 update campus_private.auth_notifications set read_at=now() where user_id=auth.uid() and read_at is null;
 update campus_private.notifications set read_at=now() where notifiable_id=auth.uid() and notifiable_type='App\Models\User' and read_at is null;
end;
$$;
revoke all on function public.list_notifications(integer,integer),public.mark_notifications_read() from public,anon,authenticated,service_role;
grant execute on function public.list_notifications(integer,integer),public.mark_notifications_read() to authenticated;

-- Transactional cache reload notification is delivered only after COMMIT.
notify pgrst, 'reload schema';
commit;
