-- Run only on the private restored application database, never production.
begin;
do $guard$
begin
 if current_database() not like 'campusspace_restore_%'
    or inet_server_addr() is distinct from '127.0.0.1'::inet
    or inet_server_port() is distinct from 55441 then
  raise exception 'Requires isolated restored database on loopback port 55441';
 end if;
end;
$guard$;
create schema phase2_test;
grant usage on schema phase2_test to anon,authenticated;
create function phase2_test.assert_true(ok boolean,label text) returns void language plpgsql as $$
begin if ok is distinct from true then raise exception 'ASSERTION FAILED: %',label; end if; end; $$;
create function phase2_test.denied(statement text) returns void language plpgsql as $$
begin
 begin execute statement;
 exception when insufficient_privilege then return;
 end;
 raise exception 'Unauthorized operation unexpectedly succeeded';
end; $$;

insert into auth.users(id,email,raw_user_meta_data) values
 ('a0200000-0000-4000-8000-000000000001','phase2-a@example.test','{"full_name":"Phase2 A"}'),
 ('a0200000-0000-4000-8000-000000000002','phase2-b@example.test','{"full_name":"Phase2 B"}');
insert into public.rooms(id,name,location,description,capacity,chairs,tables_count,active,layout)
 values ('a0200000-0000-4000-8000-000000000003','Phase2 fixture','Local only','Restored-data test',20,20,2,true,'{}');
insert into public.equipment(id,name,category,description,total_quantity)
 values ('a0200000-0000-4000-8000-000000000004','Phase2 fixture','Audio','Local only',2);

set local role anon;
select phase2_test.denied('select * from public.campusspace_status_signal');
select phase2_test.denied('select * from public.rooms');
select phase2_test.denied('select public.list_notifications(0,10)');
reset role;
set local role authenticated;
select set_config('request.jwt.claim.sub','a0200000-0000-4000-8000-000000000001',true);
select phase2_test.assert_true((select count(*)=1 from public.campusspace_status_signal),'authenticated signal read');
select phase2_test.denied('update public.campusspace_status_signal set changed_at=now()');
select phase2_test.denied('delete from public.campusspace_status_signal');
select phase2_test.denied('insert into public.campusspace_status_signal default values');
select phase2_test.denied('select campus_private.signal_campus_status_change()');
select phase2_test.denied('update public.profiles set role=''admin''');
select phase2_test.assert_true((select count(*)=1 from public.profiles),'only own profile visible');
select public.create_booking_with_facilities('a0200000-0000-4000-8000-000000000003','Phase2 booking','Local test',2,0,
 now()+interval '10 days',now()+interval '241 hours','[]',null,'{}');
select phase2_test.assert_true((select count(*)=1 from public.bookings),'only own booking visible');
select phase2_test.assert_true((public.list_notifications(0,10)->>'total')::integer=1,'submission receipt visible to owner');
select set_config('request.jwt.claim.sub','a0200000-0000-4000-8000-000000000002',true);
select phase2_test.assert_true((select count(*)=0 from public.bookings),'other user cannot read booking');
select phase2_test.assert_true((public.list_notifications(0,10)->>'total')::integer=0,'other user cannot read receipt');
select phase2_test.assert_true((select count(*)=1 from public.campusspace_status_signal),'second user reads timestamp only');
reset role;

-- Exercise every installed statement trigger without modifying existing business rows.
do $signals$
declare target text;
begin
 foreach target in array array['public.rooms','public.bookings','public.equipment',
   'public.booking_equipment','public.equipment_loans','campus_private.auth_notifications'] loop
  update public.campusspace_status_signal set changed_at='2000-01-01';
  execute 'delete from '||target||' where false';
  perform phase2_test.assert_true((select changed_at>'2000-01-01' from public.campusspace_status_signal),'statement trigger on '||target);
 end loop;
end;
$signals$;
select phase2_test.denied('set role anon; select * from campus_private.auth_notifications');
rollback;
