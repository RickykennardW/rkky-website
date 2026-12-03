-- Reject new pending requests that overlap pending or approved slots, including buffer.
begin;
set local lock_timeout = '5s';
set local statement_timeout = '30s';
create function campus_private.reject_pending_room_conflict() returns trigger
language plpgsql set search_path = '' as $$
begin
  if new.room_id is not null and new.status = 'pending' and exists (
    select 1 from public.bookings b
    where b.room_id = new.room_id and b.id <> new.id
      and b.status in ('pending', 'approved')
      and new.starts_at < b.ends_at + interval '30 minutes'
      and new.ends_at > b.starts_at - interval '30 minutes'
  ) then raise exception 'app_room_conflict'; end if;
  return new;
end;
$$;
revoke all on function campus_private.reject_pending_room_conflict() from public, anon, authenticated;
create trigger reject_pending_room_conflict before insert or update of room_id, starts_at, ends_at
on public.bookings for each row execute function campus_private.reject_pending_room_conflict();
commit;
