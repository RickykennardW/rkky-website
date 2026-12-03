-- Existing approved slot is 09:00-10:00; the new request needs 30 minutes gap.
select test_support.expect_error($q$insert into public.bookings(user_id,room_id,title,description,participants,committee,starts_at,ends_at)
values ('10000000-0000-4000-8000-000000000001','20000000-0000-4000-8000-000000000001','Overlap','Fixture request',5,0,'2030-12-08 10:15+07','2030-12-08 11:15+07')$q$,'app_room_conflict');
insert into public.bookings(user_id,room_id,title,description,participants,committee,starts_at,ends_at)
values ('10000000-0000-4000-8000-000000000001','20000000-0000-4000-8000-000000000001','Allowed after buffer','Fixture request',5,0,'2030-12-08 10:30+07','2030-12-08 11:30+07');
select test_support.expect_error($q$insert into public.bookings(user_id,room_id,title,description,participants,committee,starts_at,ends_at)
values ('10000000-0000-4000-8000-000000000002','20000000-0000-4000-8000-000000000001','Pending overlap','Fixture request',5,0,'2030-12-08 11:00+07','2030-12-08 12:00+07')$q$,'app_room_conflict');
select test_support.assert_true((select count(*) from public.bookings where title in ('Overlap','Pending overlap'))=0,'rejected requests created no rows');
