DO $safety$
begin
 if current_database() not like 'campusspace_sql_%' or inet_server_addr() <> '127.0.0.1'::inet or inet_server_port() <> 55439 then
  raise exception 'Isolated SQL tests require a task-created campusspace_sql_* database on 127.0.0.1:55439';
 end if;
end;
$safety$;
-- ISOLATED DATABASE TESTS ONLY: synthetic fixtures, no shared URLs or credentials.
create schema test_support;
grant usage on schema test_support to anon,authenticated;
create function test_support.assert_true(ok boolean,label text) returns void language plpgsql as $$
begin if ok is distinct from true then raise exception 'ASSERTION FAILED: %',label; end if; end; $$;
create function test_support.expect_error(statement text,expected text) returns void language plpgsql as $$
begin
 begin execute statement;
 exception when others then
   if SQLSTATE=expected or position(expected in SQLERRM)>0 then return; end if;
   raise exception 'Unexpected error [%] %, expected %',SQLSTATE,SQLERRM,expected;
 end;
 raise exception 'Expected failure did not occur: %',expected;
end; $$;
create table test_support.ids(name text primary key,id uuid);
grant select,insert on test_support.ids to authenticated;

insert into auth.users(id,email,raw_user_meta_data) values
 ('10000000-0000-4000-8000-000000000001','student-a@example.test','{"full_name":"Student A","role":"admin"}'),
 ('10000000-0000-4000-8000-000000000002','student-b@example.test','{"full_name":"Student B","role":"admin"}'),
 ('10000000-0000-4000-8000-000000000003','admin@example.test','{"full_name":"Administrator","role":"admin"}');
select test_support.assert_true((select bool_and(role='student') from public.profiles),'signup metadata cannot grant admin');
-- Explicit authorized administrative action, not registration metadata.
update public.profiles set role='admin' where id='10000000-0000-4000-8000-000000000003';
update auth.users set email='admin-updated@example.test' where id='10000000-0000-4000-8000-000000000003';
select test_support.assert_true((select role='admin' from public.profiles where id='10000000-0000-4000-8000-000000000003'),'email sync preserves administrative role');
insert into public.rooms(id,name,location,description,capacity,chairs,tables_count,active,layout) values
 ('20000000-0000-4000-8000-000000000001','SQL Room','Campus','Isolated fixture',40,40,4,true,'{}');
insert into public.room_facilities values ('20000000-0000-4000-8000-000000000001','Projector');
insert into public.equipment(id,name,category,description,total_quantity) values
 ('30000000-0000-4000-8000-000000000001','SQL Equipment','Audio','Isolated fixture',2);

set role anon;
select test_support.expect_error('select * from public.rooms','42501');
select test_support.expect_error($q$select public.create_booking_with_facilities(null,'aa','aa',1,0,now()+interval '1 day',now()+interval '2 days','[]',null,'{}')$q$,'42501');
reset role;
set role authenticated;
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
select test_support.assert_true((select count(*)=1 from public.rooms),'authenticated catalog rooms readable');
select test_support.assert_true((select count(*)=1 from public.room_facilities),'authenticated facilities readable');
select test_support.assert_true((select count(*)=1 from public.equipment),'authenticated equipment readable');
select test_support.assert_true((select count(*)=1 from public.profiles),'profile RLS shows only own identity');
select test_support.expect_error($q$update public.profiles set role='admin'$q$,'42501');
select test_support.expect_error($q$select public.review_booking('40000000-0000-4000-8000-000000000001',true,null)$q$,'app_admin');
select test_support.expect_error($q$select public.save_equipment(null,'Item','Audio','Description',1,0,'available')$q$,'app_admin');
select test_support.expect_error($q$select public.save_room(null,'Room','Campus','Description',10,10,1,true,null,'{}','{}')$q$,'app_admin');
select test_support.expect_error($q$select public.record_pickup('40000000-0000-4000-8000-000000000001')$q$,'app_admin');

-- Wrapper creates booking + equipment, then missing facility must roll ALL of it back.
select test_support.expect_error($q$select public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Invalid event','Missing audio',20,0,now()+interval '1 day',now()+interval '25 hours',
 '[{"equipment_id":"30000000-0000-4000-8000-000000000001","quantity":2}]',null,array['Audio system'])$q$,'app_facilities');
select test_support.assert_true((select count(*)=0 from public.bookings),'failed facilities leave no booking');
select test_support.assert_true((select count(*)=0 from public.booking_equipment),'failed facilities leave no equipment items');
select test_support.expect_error($q$select public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Invalid event','Duplicate facilities',20,0,now()+interval '1 day',now()+interval '25 hours','[]',null,array['Projector','Projector'])$q$,'app_facilities');
select test_support.expect_error($q$select public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Invalid event','Null facility',20,0,now()+interval '1 day',now()+interval '25 hours','[]',null,array[null]::text[])$q$,'app_facilities');

insert into test_support.ids select 'booking_a',public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Event A','Valid fixtures',20,0,now()+interval '1 day',now()+interval '25 hours',
 '[{"equipment_id":"30000000-0000-4000-8000-000000000001","quantity":2}]',null,array['Projector']);
insert into test_support.ids select 'booking_b',public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Event B','Pending overlap allowed',20,0,now()+interval '1 day',now()+interval '25 hours','[]',null,array['Projector']);
select test_support.assert_true((select required_facilities='["Projector"]'::jsonb from public.bookings where id=(select id from test_support.ids where name='booking_a')),'facilities persisted');
select test_support.assert_true((public.resource_availability(now()+interval '1 day',now()+interval '25 hours')->'rooms'->>'20000000-0000-4000-8000-000000000001')::boolean,'pending does not reserve room');
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000002',false);
select test_support.assert_true((select count(*)=0 from public.bookings),'RLS hides another student bookings');
select test_support.assert_true((select count(*)=0 from public.booking_equipment),'RLS hides another student equipment items');
select test_support.expect_error($q$select public.cancel_booking((select id from test_support.ids where name='booking_a'))$q$,'app_state');
select test_support.assert_true((public.list_notifications()->>'total')::int=0,'other student inbox empty');
select test_support.expect_error($q$select * from campus_private.notifications$q$,'42501');
select test_support.expect_error($q$select * from campus_private.auth_notifications$q$,'42501');

-- A pending room edit removes Projector. Approval must revalidate via the status trigger.
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000003',false);
select public.save_room('20000000-0000-4000-8000-000000000001','SQL Room','Campus','Fixture',40,40,4,true,null,'{}','{}');
select test_support.expect_error($q$select public.review_booking((select id from test_support.ids where name='booking_a'),true,null)$q$,'app_facilities');
select test_support.assert_true((select status='pending' from public.bookings where id=(select id from test_support.ids where name='booking_a')),'failed approval stays pending');
select public.save_room('20000000-0000-4000-8000-000000000001','SQL Room','Campus','Fixture',40,40,4,true,null,'{}',array['Projector']);
select public.review_booking((select id from test_support.ids where name='booking_a'),true,null);
select test_support.expect_error($q$select public.review_booking((select id from test_support.ids where name='booking_b'),true,null)$q$,'app_room_conflict');
select test_support.expect_error($q$select public.save_room('20000000-0000-4000-8000-000000000001','SQL Room','Campus','Fixture',40,40,4,true,null,'{}','{}')$q$,'app_room_allocated');
select test_support.assert_true((select count(*)=1 from public.room_schedule('20000000-0000-4000-8000-000000000001',now()+interval '1 day',now()+interval '25 hours')),'schedule contains approved occupancy');
select test_support.assert_true(not (public.resource_availability(now()+interval '1 day',now()+interval '25 hours')->'rooms'->>'20000000-0000-4000-8000-000000000001')::boolean,'approved blocks availability');
select test_support.assert_true((public.resource_availability(now()+interval '1 day',now()+interval '25 hours')->'equipment'->>'30000000-0000-4000-8000-000000000001')::int=0,'approved reserves equipment stock');
select test_support.expect_error($q$select public.room_schedule('20000000-0000-4000-8000-000000000001',now(),now()+interval '32 days')$q$,'app_dates');
select public.review_booking((select id from test_support.ids where name='booking_b'),false,'Different time needed');
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
select test_support.assert_true((public.list_notifications()->>'total')::int=2,'owner receives approval and rejection');
select public.mark_notifications_read();
select test_support.assert_true(not exists(select 1 from jsonb_array_elements(public.list_notifications()->'items') n where n->>'read_at' is null),'owner notifications marked read');
select test_support.expect_error('select public.list_notifications(null,15)','app_state');
reset role;
select test_support.assert_true((select count(*)=0 from campus_private.users),'new auth users do not require private accounts');
select test_support.assert_true((select count(*)=0 from campus_private.notifications),'legacy inbox unchanged');

-- Local fixture clock adjustment to exercise pickup/return without waiting a day.
update public.bookings set starts_at=now()-interval '5 minutes',ends_at=now()+interval '1 hour'
 where id=(select id from test_support.ids where name='booking_a');
set role authenticated;
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000003',false);
select public.record_pickup((select id from test_support.ids where name='booking_a'));
select test_support.expect_error($q$select public.record_return((select id from test_support.ids where name='booking_a'),
 '[{"equipment_id":"30000000-0000-4000-8000-000000000001","missing":3,"damaged":0}]',null)$q$,'app_return_counts');
select public.record_return((select id from test_support.ids where name='booking_a'),
 '[{"equipment_id":"30000000-0000-4000-8000-000000000001","missing":0,"damaged":0}]',null);
select test_support.assert_true((select status='completed' from public.bookings where id=(select id from test_support.ids where name='booking_a')),'return completes booking');
select test_support.assert_true((public.resource_availability(now(),now()+interval '30 minutes')->'rooms'->>'20000000-0000-4000-8000-000000000001')::boolean,'early completed booking frees room');
select test_support.assert_true((select count(*)=0 from public.room_schedule('20000000-0000-4000-8000-000000000001',now(),now()+interval '30 minutes')),'early completed future end omitted from schedule');
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
select test_support.assert_true((public.list_notifications()->>'total')::int=4,'pickup and return notifications delivered atomically');
reset role;

-- Database constraint still applies outside RPC, including non-active rows.
select test_support.expect_error($q$update public.bookings set required_facilities='{}' where id=(select id from test_support.ids where name='booking_b')$q$,'23514');
select test_support.expect_error($q$update public.bookings set required_facilities=null where id=(select id from test_support.ids where name='booking_b')$q$,'23502');
select test_support.expect_error($q$update public.bookings set required_facilities='[1,2,3,4,5,6,7]' where id=(select id from test_support.ids where name='booking_b')$q$,'23514');
set role authenticated;
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000002',false);
select test_support.assert_true((select count(*)=0 from public.equipment_loans),'loan RLS hides other owner');
select test_support.assert_true((public.list_notifications()->>'total')::int=0,'other inbox still unchanged');
select public.mark_notifications_read();
select set_config('request.jwt.claim.sub','',false);
select test_support.expect_error($q$select public.create_booking_with_facilities(null,'No auth','No identity',1,0,now()+interval '2 days',now()+interval '49 hours','[]',null,'{}')$q$,'app_auth');
select test_support.expect_error('select public.list_notifications()','app_auth');
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
insert into test_support.ids select 'cancel_own',public.create_booking_with_facilities(
 '20000000-0000-4000-8000-000000000001','Cancel own','Cancellation fixture',10,0,now()+interval '2 days',now()+interval '49 hours','[]',null,array['Projector']);
select public.cancel_booking((select id from test_support.ids where name='cancel_own'));
select test_support.assert_true((select status='cancelled' from public.bookings where id=(select id from test_support.ids where name='cancel_own')),'own pending cancellation succeeds');
reset role;
select test_support.assert_true((select count(*)=2 from campus_private.auth_notifications where read_at is not null),'another student mark-read cannot affect owner inbox');
select 'behavioral_tests_passed' result;

