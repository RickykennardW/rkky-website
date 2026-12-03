-- Phase 4: 30 minute spacing around approved room bookings.
begin;
set local lock_timeout = '5s';
set local statement_timeout = '30s';
do $$ begin
  if to_regprocedure('campus_private.room_free(uuid,timestamptz,timestamptz)') is null
    or to_regprocedure('public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])') is null
  then raise exception 'Expected booking functions unavailable'; end if;
end $$;
create or replace function campus_private.room_free(p_room uuid, p_start timestamptz, p_end timestamptz) returns boolean
language sql stable set search_path = '' as $$
    select not exists (
        select 1 from public.bookings b
        where b.room_id = p_room and b.status = 'approved'
          and p_start < b.ends_at + interval '30 minutes'
          and p_end > b.starts_at - interval '30 minutes'
    );
$$;
commit;
