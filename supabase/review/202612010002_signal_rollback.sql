-- Retire only the new signal. Preserve application rows, inbox and singleton for audit.
begin;
select pg_advisory_xact_lock(832150425);
alter publication supabase_realtime drop table public.campusspace_status_signal;
revoke select on public.campusspace_status_signal from authenticated;
drop policy read_status_signal on public.campusspace_status_signal;
drop trigger notify_equipment_returned on public.equipment_loans;
drop function campus_private.notify_equipment_returned();
drop trigger notify_booking_submitted on public.bookings;
drop function campus_private.notify_booking_submitted();
drop trigger campusspace_signal_change on public.rooms;
drop trigger campusspace_signal_change on public.bookings;
drop trigger campusspace_signal_change on public.equipment;
drop trigger campusspace_signal_change on public.booking_equipment;
drop trigger campusspace_signal_change on public.equipment_loans;
drop trigger campusspace_signal_change on campus_private.auth_notifications;
drop function campus_private.signal_campus_status_change();
commit;
notify pgrst,'reload schema';
