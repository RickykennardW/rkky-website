-- Verification READ ONLY. No fixture writes or account creation.
begin read only;
set local statement_timeout='15s';
DO $verify$
declare item record; signature text;
begin
 if not exists(select 1 from campus_private.https_transition_state where id and status='applied') then raise exception 'Transition is not applied'; end if;
 if not exists(select 1 from pg_attribute where attrelid='public.bookings'::regclass and attname='required_facilities' and atttypid='jsonb'::regtype and attnotnull and not attisdropped) then raise exception 'Required JSONB NOT NULL column missing'; end if;
 if not exists(select 1 from pg_attrdef d join pg_attribute a on a.attrelid=d.adrelid and a.attnum=d.adnum
   where a.attrelid='public.bookings'::regclass and a.attname='required_facilities' and pg_get_expr(d.adbin,d.adrelid)='''[]''::jsonb') then raise exception 'Unexpected required_facilities default'; end if;
 if not exists(select 1 from pg_constraint where conrelid='public.bookings'::regclass and conname='bookings_required_facilities_check' and contype='c' and convalidated) then raise exception 'Validated facilities constraint missing'; end if;
 if not exists(select 1 from pg_trigger where tgrelid='public.bookings'::regclass and tgname='booking_required_facilities' and tgfoid='campus_private.require_booking_facilities()'::regprocedure
   and tgenabled in ('O','A') and (tgtype & 1)=1 and (tgtype & 2)=2 and (tgtype & 4)=4 and (tgtype & 16)=16) then raise exception 'Facilities validation trigger missing'; end if;
 for item in select c.oid,c.relname,c.relrowsecurity from pg_class c where c.oid in (
  'public.profiles'::regclass,'public.rooms'::regclass,'public.room_facilities'::regclass,'public.equipment'::regclass,
  'public.bookings'::regclass,'public.booking_equipment'::regclass,'public.equipment_loans'::regclass,
  'campus_private.users'::regclass,'campus_private.notifications'::regclass,'campus_private.auth_notifications'::regclass,'campus_private.https_transition_state'::regclass)
 loop
  if not item.relrowsecurity or has_any_column_privilege('anon',item.oid,'SELECT,INSERT,UPDATE') or has_table_privilege('anon',item.oid,'DELETE,TRUNCATE') then raise exception 'RLS/anon regression on %',item.relname; end if;
 end loop;
 if has_any_column_privilege('authenticated','public.profiles','INSERT,UPDATE') then raise exception 'Profile role escalation access found'; end if;
 foreach signature in array array[
  'public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])',
  'public.list_notifications(integer,integer)','public.mark_notifications_read()'
 ] loop
  if not exists(select 1 from pg_proc where oid=to_regprocedure(signature) and prosecdef and proconfig @> array['search_path=""'])
     or has_function_privilege('anon',signature,'EXECUTE') or not has_function_privilege('authenticated',signature,'EXECUTE') then
    raise exception 'Unexpected RPC security: %',signature;
  end if;
 end loop;
 foreach signature in array array['campus_private.require_booking_facilities()','campus_private.booking_notification()','campus_private.pickup_notification()'] loop
  if has_function_privilege('anon',signature,'EXECUTE') or has_function_privilege('authenticated',signature,'EXECUTE') or has_function_privilege('service_role',signature,'EXECUTE') then
   raise exception 'Private trigger helper exposed: %',signature;
  end if;
 end loop;
 if not exists(select 1 from pg_trigger where tgrelid='auth.users'::regclass and tgname='campus_profile_after_auth' and tgenabled in ('O','A')) then raise exception 'Profile trigger inactive'; end if;
 -- Reactivation postconditions: do not accept status=applied with disabled notifications.
 if not exists(select 1 from pg_trigger where tgrelid='public.bookings'::regclass and tgname='notify_booking_status'
     and tgenabled='O' and tgfoid='campus_private.booking_notification()'::regprocedure)
    or not exists(select 1 from pg_trigger where tgrelid='public.equipment_loans'::regclass and tgname='notify_equipment_pickup'
     and tgenabled='O' and tgfoid='campus_private.pickup_notification()'::regprocedure) then
   raise exception 'Applied transition requires both active notification triggers';
 end if;
 foreach signature in array array[
  'public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])',
  'public.list_notifications(integer,integer)','public.mark_notifications_read()'
 ] loop
  if exists(select 1 from pg_proc p cross join lateral aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a
     where p.oid=to_regprocedure(signature) and a.grantee<>p.proowner
       and (a.grantee<>'authenticated'::regrole::oid or a.privilege_type<>'EXECUTE' or a.is_grantable)) then
    raise exception 'RPC has access beyond authenticated/owner: %',signature;
  end if;
 end loop;
 if not exists(select 1 from pg_proc where oid='campus_private.sync_profile()'::regprocedure and md5(replace(prosrc,E'\r\n',E'\n'))='2db8ef0af11b926e5d018171d65e5b1d' and prosecdef=true and proconfig @> array['search_path=""']) then raise exception 'Transition function drift: campus_private.sync_profile'; end if;
 if not exists(select 1 from pg_proc where oid='campus_private.room_free(uuid,timestamptz,timestamptz)'::regprocedure and md5(replace(prosrc,E'\r\n',E'\n'))='d2bd49d947fc119e6836211fa4e5b631' and prosecdef=false and proconfig @> array['search_path=""']) then raise exception 'Transition function drift: campus_private.room_free'; end if;
 if not exists(select 1 from pg_proc where oid='public.room_schedule(uuid,timestamptz,timestamptz)'::regprocedure and md5(replace(prosrc,E'\r\n',E'\n'))='6a71565150bef2d9b26ecbf6745e7224' and prosecdef=true and proconfig @> array['search_path=""']) then raise exception 'Transition function drift: public.room_schedule'; end if;
end;
$verify$;
select 'verification_passed' result;
select p.oid::regprocedure signature,p.prosecdef,p.proconfig,p.proacl from pg_proc p
 where p.oid in ('campus_private.room_free(uuid,timestamptz,timestamptz)'::regprocedure,'public.room_schedule(uuid,timestamptz,timestamptz)'::regprocedure,
 'public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])'::regprocedure);
commit;
