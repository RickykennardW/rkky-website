begin;
-- Fail safely if a busy production table cannot be locked promptly.
set local lock_timeout='5s';
set local statement_timeout='60s';
select pg_advisory_xact_lock(832150425);
do $check$
begin
 if not exists(select 1 from campus_private.https_transition_state where status='applied')
    or to_regclass('public.campusspace_status_signal') is not null
    or not exists(select 1 from pg_publication where pubname='supabase_realtime' and not puballtables and pubupdate)
 then raise exception 'Requires applied HTTPS transition, unused signal name and explicit UPDATE publication'; end if;
end;
$check$;
create table public.campusspace_status_signal (
 singleton boolean primary key default true check(singleton),
 changed_at timestamptz not null default clock_timestamp()
);
insert into public.campusspace_status_signal default values;
alter table public.campusspace_status_signal enable row level security;
revoke all on public.campusspace_status_signal from public,anon,authenticated,service_role;
grant select on public.campusspace_status_signal to authenticated;
create policy read_status_signal on public.campusspace_status_signal for select to authenticated using (true);
create function campus_private.signal_campus_status_change() returns trigger
language plpgsql security definer set search_path='' as $func$
begin
 update public.campusspace_status_signal set changed_at=clock_timestamp() where singleton;
 return null;
end;
$func$;
revoke all on function campus_private.signal_campus_status_change() from public,anon,authenticated,service_role;
create trigger campusspace_signal_change after insert or update or delete on public.rooms for each statement execute function campus_private.signal_campus_status_change();
create trigger campusspace_signal_change after insert or update or delete on public.bookings for each statement execute function campus_private.signal_campus_status_change();
create trigger campusspace_signal_change after insert or update or delete on public.equipment for each statement execute function campus_private.signal_campus_status_change();
create trigger campusspace_signal_change after insert or update or delete on public.booking_equipment for each statement execute function campus_private.signal_campus_status_change();
create trigger campusspace_signal_change after insert or update or delete on public.equipment_loans for each statement execute function campus_private.signal_campus_status_change();
create trigger campusspace_signal_change after insert or update or delete on campus_private.auth_notifications for each statement execute function campus_private.signal_campus_status_change();
create function campus_private.notify_booking_submitted() returns trigger
language plpgsql security definer set search_path='' as $func$
begin
 insert into campus_private.auth_notifications(user_id,data)
 values (new.user_id,jsonb_build_object('booking_id',new.id,'title',new.title,'message','Pengajuan peminjaman diterima.'));
 return new;
end;
$func$;
revoke all on function campus_private.notify_booking_submitted() from public,anon,authenticated,service_role;
create trigger notify_booking_submitted after insert on public.bookings for each row execute function campus_private.notify_booking_submitted();
create function campus_private.notify_equipment_returned() returns trigger
language plpgsql security definer set search_path='' as $func$
begin
 insert into campus_private.auth_notifications(user_id,data)
 select distinct b.user_id,jsonb_build_object('booking_id',b.id,'title',b.title,'message','Pengembalian peralatan tercatat.')
 from new_loans n join old_loans o using (booking_id,equipment_id)
 join public.bookings b on b.id=n.booking_id
 where n.returned_at is not null and o.returned_at is null;
 return null;
end;
$func$;
revoke all on function campus_private.notify_equipment_returned() from public,anon,authenticated,service_role;
create trigger notify_equipment_returned after update on public.equipment_loans
 referencing old table as old_loans new table as new_loans
 for each statement execute function campus_private.notify_equipment_returned();
alter publication supabase_realtime add table public.campusspace_status_signal;
commit;
notify pgrst,'reload schema';
