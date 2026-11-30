-- Read-only DBA review. Output contains aggregate counts and function source only.
-- Do not export identity emails, password hashes, tokens or raw notification payloads.
begin read only;
set local statement_timeout='10s';
select (select count(*) from auth.users) auth_users,
 (select count(*) from public.profiles) profiles,
 (select count(*) from public.profiles p join auth.users u on p.id=u.id) matched_users,
 (select count(*) from campus_private.users) legacy_users,
 (select count(*) from campus_private.notifications) legacy_notifications;
select count(*) duplicate_email_groups from (
 select lower(email) from public.profiles group by lower(email) having count(*)>1
) duplicates;
select n.nspname,p.proname,pg_get_function_identity_arguments(p.oid) signature,
 p.prosecdef security_definer,p.proconfig,
 has_function_privilege('anon',p.oid,'execute') anon_execute,
 has_function_privilege('authenticated',p.oid,'execute') authenticated_execute,
 pg_get_functiondef(p.oid) definition
from pg_proc p join pg_namespace n on n.oid=p.pronamespace
where n.nspname in ('public','campus_private') and p.proname in
 ('resource_availability','room_schedule','create_booking','cancel_booking','review_booking','save_room','save_equipment','record_pickup','record_return','complete_room_booking','rls_auto_enable','sync_profile');
select n.nspname,c.relname,c.relrowsecurity,
 has_table_privilege('anon',c.oid,'select') anon_select,
 has_table_privilege('authenticated',c.oid,'select') authenticated_select
from pg_class c join pg_namespace n on n.oid=c.relnamespace
where c.relkind='r' and n.nspname in ('public','campus_private')
 and c.relname in ('profiles','rooms','room_facilities','equipment','bookings','booking_equipment','equipment_loans','users','notifications','migrations');
select evtname,evtenabled,evtfoid::regprocedure from pg_event_trigger;
rollback;
