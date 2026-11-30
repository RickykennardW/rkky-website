-- Preflight READ ONLY. No credentials, identity emails or row payloads are returned.
-- Run before migration; a drift/collision raises an exception and must be reviewed.
begin read only;
set local statement_timeout = '15s';
-- BEGIN GUARDS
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
-- END GUARDS

select 'auth.users' relation,count(*) row_count from auth.users
union all select 'public.profiles',count(*) from public.profiles
union all select 'campus_private.users',count(*) from campus_private.users
union all select 'public.rooms',count(*) from public.rooms
union all select 'public.equipment',count(*) from public.equipment
union all select 'public.bookings',count(*) from public.bookings
union all select 'public.booking_equipment',count(*) from public.booking_equipment
union all select 'public.equipment_loans',count(*) from public.equipment_loans
union all select 'campus_private.notifications',count(*) from campus_private.notifications;

-- Compare these definitions with the repository before approval; no live-source parity is assumed.
select p.oid::regprocedure signature, p.prosecdef security_definer,p.proconfig,p.proacl,
 pg_get_userbyid(p.proowner) owner,pg_get_functiondef(p.oid) definition
from pg_proc p join pg_namespace n on n.oid=p.pronamespace
where n.nspname in ('public','campus_private') and p.proname in
 ('sync_profile','is_admin','room_free','room_schedule','check_booking','create_booking','review_booking','save_room','save_equipment','record_pickup','record_return','cancel_booking','complete_room_booking');
select c.conname,pg_get_constraintdef(c.oid) definition from pg_constraint c where c.conrelid='public.bookings'::regclass;
select pg_get_triggerdef(oid) definition,tgenabled from pg_trigger where not tgisinternal and tgrelid in ('public.bookings'::regclass,'auth.users'::regclass);
commit;
