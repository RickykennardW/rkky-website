begin read only;
set local statement_timeout='15s';
do $check$
begin
 if not exists(select 1 from campus_private.https_transition_state where status='applied')
    or to_regclass('public.campusspace_status_signal') is not null
    or not exists(select 1 from pg_publication where pubname='supabase_realtime' and not puballtables and pubupdate)
 then raise exception 'Requires applied HTTPS transition, unused signal name and explicit UPDATE publication'; end if;
end;
$check$;
rollback;
