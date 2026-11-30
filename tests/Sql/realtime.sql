-- Same isolated fixture created by run_isolated.py. Roll back fixture changes.
begin;
select test_support.assert_true(not has_table_privilege('anon','public.campusspace_status_signal','SELECT'), 'no anonymous signal');
select test_support.assert_true(has_table_privilege('authenticated','public.campusspace_status_signal','SELECT')
 and not has_table_privilege('authenticated','public.campusspace_status_signal','UPDATE'), 'user can only read signal');
update public.campusspace_status_signal set changed_at='2000-01-01';
update public.rooms set location=location where id=(select id from public.rooms limit 1);
select test_support.assert_true((select changed_at>'2000-01-01' from public.campusspace_status_signal),'room change advances signal');
update public.campusspace_status_signal set changed_at='2000-01-01';
update public.bookings set title=title where id=(select id from public.bookings limit 1);
select test_support.assert_true((select changed_at>'2000-01-01' from public.campusspace_status_signal),'booking change advances signal');
insert into public.bookings(id,user_id,title,description,participants,committee,starts_at,ends_at,status)
 select gen_random_uuid(),user_id,'Signal test','Submission receipt test',1,0,now()+interval '8 days',now()+interval '9 days','pending' from public.bookings limit 1;
select test_support.assert_true(exists(select 1 from campus_private.auth_notifications where data->>'title'='Signal test'), 'submitted receipt delivered');
update public.equipment_loans set returned_at=null,returned_by=null,missing=0,damaged=0 where returned_at is not null;
update public.equipment_loans set returned_at=now()+interval '1 day',returned_by=picked_up_by where returned_at is null;
select test_support.assert_true(exists(select 1 from campus_private.auth_notifications where data->>'message'='Pengembalian peralatan tercatat.'),'return receipt delivered');
rollback;
