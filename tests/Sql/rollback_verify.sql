DO $safety$
begin
 if current_database() not like 'campusspace_sql_%' or inet_server_addr() <> '127.0.0.1'::inet or inet_server_port() <> 55439 then
  raise exception 'Isolated SQL tests require a task-created campusspace_sql_* database on 127.0.0.1:55439';
 end if;
end;
$safety$;
-- ISOLATED fixture verification after compatibility rollback.
DO $$
declare item record;
begin
 if not exists(select 1 from campus_private.https_transition_state where id and status='rolled_back') then raise exception 'Rollback state missing'; end if;
 for item in select f.key,f.value from campus_private.https_transition_state s cross join lateral jsonb_each_text(s.original_functions) f where s.id loop
   if pg_get_functiondef(to_regprocedure(item.key)) <> item.value then raise exception 'Original function not restored: %',item.key; end if;
 end loop;
 if exists(select 1 from pg_trigger where tgname in ('notify_booking_status','notify_equipment_pickup') and tgenabled<>'D') then raise exception 'Notification trigger still active'; end if;
 if has_function_privilege('authenticated','public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])','EXECUTE') then raise exception 'New wrapper still exposed'; end if;
 if (select count(*) from public.profiles)<>3 or (select count(*) from campus_private.auth_notifications)<4
   or (select count(*) from public.bookings)<2 or (select count(*) from public.equipment_loans)<>1 then raise exception 'Rollback unexpectedly removed data'; end if;
 if not exists(select 1 from pg_constraint where conrelid='public.bookings'::regclass and conname='bookings_required_facilities_check' and convalidated) then raise exception 'Preserved facility integrity missing'; end if;
end; $$;
select 'rollback_verified_without_data_loss' result;
