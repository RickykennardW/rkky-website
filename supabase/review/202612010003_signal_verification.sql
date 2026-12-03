-- READ ONLY post-install verification. Does not replace signed-user WebSocket tests.
begin read only;
set local statement_timeout='15s';
do $verify$
declare target regclass; signature text;
begin
 if not exists(select 1 from campus_private.https_transition_state where id and status='applied') then
  raise exception 'HTTPS transition is not applied';
 end if;
 if to_regclass('public.campusspace_status_signal') is null then raise exception 'Signal table is missing'; end if;
 if not exists(select 1 from pg_class where oid='public.campusspace_status_signal'::regclass and relrowsecurity and relreplident='d') then
  raise exception 'Signal RLS or replica identity is unexpected';
 end if;
 if (select count(*) from pg_attribute where attrelid='public.campusspace_status_signal'::regclass and attnum>0 and not attisdropped)<>2
    or not exists(select 1 from pg_attribute where attrelid='public.campusspace_status_signal'::regclass and attname='singleton' and atttypid='boolean'::regtype and attnotnull)
    or not exists(select 1 from pg_attribute where attrelid='public.campusspace_status_signal'::regclass and attname='changed_at' and atttypid='timestamptz'::regtype and attnotnull)
    or not exists(select 1 from pg_constraint where conrelid='public.campusspace_status_signal'::regclass and contype='p' and pg_get_constraintdef(oid)='PRIMARY KEY (singleton)')
    or not exists(select 1 from pg_constraint where conrelid='public.campusspace_status_signal'::regclass and contype='c' and convalidated and pg_get_constraintdef(oid)='CHECK (singleton)') then
  raise exception 'Signal must contain only the timestamp and constrained singleton';
 end if;
 if (select count(*) from public.campusspace_status_signal)<>1
    or not exists(select 1 from public.campusspace_status_signal where singleton and changed_at is not null) then
  raise exception 'Exactly one initialized signal row is required';
 end if;
 if not has_table_privilege('authenticated','public.campusspace_status_signal','SELECT')
    or has_any_column_privilege('authenticated','public.campusspace_status_signal','INSERT,UPDATE,REFERENCES')
    or has_table_privilege('authenticated','public.campusspace_status_signal','DELETE,TRUNCATE,TRIGGER')
    or has_any_column_privilege('anon','public.campusspace_status_signal','SELECT,INSERT,UPDATE,REFERENCES')
    or has_table_privilege('anon','public.campusspace_status_signal','DELETE,TRUNCATE,TRIGGER') then
  raise exception 'Signal grants must allow authenticated SELECT only';
 end if;
 if exists(select 1 from pg_class c cross join lateral aclexplode(coalesce(c.relacl,acldefault('r',c.relowner))) a
    where c.oid='public.campusspace_status_signal'::regclass and a.grantee<>c.relowner
    and (a.grantee<>'authenticated'::regrole::oid or a.privilege_type<>'SELECT' or a.is_grantable)) then
  raise exception 'Unexpected signal table grant';
 end if;
 if (select count(*) from pg_policy where polrelid='public.campusspace_status_signal'::regclass)<>1
    or not exists(select 1 from pg_policy where polrelid='public.campusspace_status_signal'::regclass
      and polname='read_status_signal' and polcmd='r' and polpermissive
      and polroles=array['authenticated'::regrole::oid] and pg_get_expr(polqual,polrelid)='true' and polwithcheck is null) then
  raise exception 'Unexpected signal SELECT policy';
 end if;
 if not exists(select 1 from pg_publication where pubname='supabase_realtime' and not puballtables and pubupdate)
    or not exists(select 1 from pg_publication_tables where pubname='supabase_realtime' and schemaname='public' and tablename='campusspace_status_signal') then
  raise exception 'Signal UPDATE publication missing';
 end if;
 foreach target in array array['public.rooms'::regclass,'public.bookings'::regclass,'public.equipment'::regclass,
   'public.booking_equipment'::regclass,'public.equipment_loans'::regclass,'campus_private.auth_notifications'::regclass] loop
  if not exists(select 1 from pg_trigger where tgrelid=target and tgname='campusspace_signal_change'
      and tgfoid='campus_private.signal_campus_status_change()'::regprocedure and tgenabled='O' and tgtype=28) then
   raise exception 'Signal trigger missing or altered on %',target;
  end if;
 end loop;
 if not exists(select 1 from pg_trigger where tgrelid='public.bookings'::regclass and tgname='notify_booking_submitted'
      and tgfoid='campus_private.notify_booking_submitted()'::regprocedure and tgenabled='O' and tgtype=5)
    or not exists(select 1 from pg_trigger where tgrelid='public.equipment_loans'::regclass and tgname='notify_equipment_returned'
      and tgfoid='campus_private.notify_equipment_returned()'::regprocedure and tgenabled='O' and tgtype=16
      and tgoldtable='old_loans' and tgnewtable='new_loans') then
  raise exception 'Notification receipt triggers missing or altered';
 end if;
 foreach signature in array array['campus_private.signal_campus_status_change()',
    'campus_private.notify_booking_submitted()','campus_private.notify_equipment_returned()'] loop
  if not exists(select 1 from pg_proc where oid=to_regprocedure(signature) and prosecdef and proconfig @> array['search_path=""'])
    or exists(select 1 from pg_proc p cross join lateral aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a
      where p.oid=to_regprocedure(signature) and a.grantee<>p.proowner) then
   raise exception 'Unexpected trigger helper security: %',signature;
  end if;
 end loop;
end;
$verify$;
select 'Signal schema, RLS, grants, triggers and publication verified' as result;
rollback;
