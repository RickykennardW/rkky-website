-- Three approved calendar examples for Classroom A101. No account/role changes.
begin;
set local lock_timeout = '5s';
set local statement_timeout = '30s';
select pg_advisory_xact_lock(832150425::bigint);
do $$
declare
  owner_id uuid;
  room_id uuid;
  example record;
begin
  select id into owner_id from public.profiles where role = 'student' order by created_at, id limit 1;
  select id into room_id from public.rooms where name = 'Classroom A101' and active;
  if owner_id is null or room_id is null then raise exception 'Student or sample room unavailable'; end if;
  for example in select * from (values
    ('Contoh kalender A101-1', '2026-12-08 09:00+07'::timestamptz, '2026-12-08 10:00+07'::timestamptz),
    ('Contoh kalender A101-2', '2026-12-09 13:00+07'::timestamptz, '2026-12-09 14:00+07'::timestamptz),
    ('Contoh kalender A101-3', '2026-12-10 15:00+07'::timestamptz, '2026-12-10 16:00+07'::timestamptz)
  ) as sample(title, starts_at, ends_at) loop
    if not exists(select 1 from public.bookings where title = example.title) then
      if example.starts_at <= now() or not campus_private.room_free(room_id, example.starts_at, example.ends_at) then
        raise exception 'Sample slot unavailable: %', example.title;
      end if;
      insert into public.bookings(user_id, room_id, title, description, participants, committee, starts_at, ends_at, status)
      values(owner_id, room_id, example.title, 'Contoh jadwal untuk demonstrasi kalender CampusSpace.', 15, 0,
        example.starts_at, example.ends_at, 'approved');
    end if;
  end loop;
end $$;
commit;
