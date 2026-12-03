insert into public.bookings(id,user_id,room_id,title,description,participants,committee,starts_at,ends_at,status)
values ('40000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
 '20000000-0000-4000-8000-000000000001','Buffer fixture','Approved calendar fixture',10,0,
 '2030-12-08 09:00+07','2030-12-08 10:00+07','approved');
select test_support.assert_true(not campus_private.room_free('20000000-0000-4000-8000-000000000001','2030-12-08 09:30+07','2030-12-08 10:30+07'),'overlap rejected');
select test_support.assert_true(not campus_private.room_free('20000000-0000-4000-8000-000000000001','2030-12-08 08:45+07','2030-12-08 09:00+07'),'before buffer rejected');
select test_support.assert_true(not campus_private.room_free('20000000-0000-4000-8000-000000000001','2030-12-08 10:00+07','2030-12-08 10:15+07'),'after buffer rejected');
select test_support.assert_true(campus_private.room_free('20000000-0000-4000-8000-000000000001','2030-12-08 08:00+07','2030-12-08 08:30+07'),'before buffer boundary allowed');
select test_support.assert_true(campus_private.room_free('20000000-0000-4000-8000-000000000001','2030-12-08 10:30+07','2030-12-08 11:00+07'),'after buffer boundary allowed');
