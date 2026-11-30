-- NON-DESTRUCTIVE COMPATIBILITY ROLLBACK, MANUAL REVIEW/APPROVAL REQUIRED.
-- Stop traffic from the refactored application first. No data, columns or tables are removed.
-- Restores only original function definitions, which preserves their original ownership/ACLs.
-- Keeps facility integrity checks and all inbox data; disables new notification production.
-- New HTTP RPCs become unavailable. This does NOT restore Laravel password accounts.
begin;
set local lock_timeout='5s';
set local statement_timeout='30s';
select pg_advisory_xact_lock(832150425::bigint);
lock table public.bookings,public.equipment_loans in share row exclusive mode;
DO $rollback$
declare item record;
begin
 if not exists(select 1 from campus_private.https_transition_state where id and status='applied') then raise exception 'Expected applied transition; rollback refused'; end if;
 if (select count(*) from campus_private.https_transition_state s cross join lateral jsonb_object_keys(s.original_functions) k where s.id) <> 3 then raise exception 'Incomplete rollback snapshot'; end if;
 for item in select f.key,f.value from campus_private.https_transition_state s cross join lateral jsonb_each_text(s.original_functions) f where s.id loop
   execute item.value;
 end loop;
end;
$rollback$;
alter table public.bookings disable trigger notify_booking_status;
alter table public.equipment_loans disable trigger notify_equipment_pickup;
revoke all on function public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[]),
 public.list_notifications(integer,integer),public.mark_notifications_read() from public,anon,authenticated,service_role;
update campus_private.https_transition_state set status='rolled_back',rolled_back_at=now() where id;
notify pgrst,'reload schema';
commit;
