-- MANUAL REACTIVATION ONLY. Do not rerun migration 001 or remove its guards.
-- Source reference: verified pre-transition backup SHA-256:
-- e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7
-- Metadata fingerprints were derived from that actual restored backup + current 001/003.
-- All textual aggregate ordering uses COLLATE "C": Linux en_US and Windows C
-- must produce the same fingerprint. Expected fingerprints are UNCHANGED.
-- These are drift fingerprints, not credentials. Unexpected structure must be reviewed.
-- No tables/data are recreated/deleted; no RLS is disabled; no snapshot is replaced.
begin;
set local lock_timeout='5s';
set local statement_timeout='30s';
set local search_path=pg_catalog,public;
select pg_advisory_xact_lock(832150425::bigint);

DO $presence$
begin
 if to_regclass('campus_private.https_transition_state') is null
    or to_regclass('campus_private.auth_notifications') is null then
   raise exception 'Reactivation requires the existing transition and inbox objects; install/repair only after review';
 end if;
end;
$presence$;
lock table public.bookings,public.equipment_loans,campus_private.https_transition_state in share row exclusive mode;

DO $reactivate$
declare
 v_snapshot jsonb;
 v_applied_at timestamptz;
 v_rolled_back_at timestamptz;
 v_shape text;
 v_changed integer;
 item record;
 signature text;
begin
 if (select count(*) from campus_private.https_transition_state) <> 1 then
   raise exception 'Expected exactly one transition state row';
 end if;
 select original_functions,applied_at,rolled_back_at into v_snapshot,v_applied_at,v_rolled_back_at
 from campus_private.https_transition_state where id is true and status='rolled_back' for update;
 if not found then raise exception 'Reactivation requires transition status rolled_back'; end if;
 if v_applied_at is null or v_rolled_back_at is null or v_rolled_back_at < v_applied_at then
   raise exception 'Rollback audit timestamps are missing or inconsistent';
 end if;
 if jsonb_typeof(v_snapshot) is distinct from 'object' then raise exception 'Original function snapshot must be an object'; end if;
 if (select count(*) from jsonb_object_keys(v_snapshot)) <> 3 then raise exception 'Original function snapshot must contain exactly three definitions'; end if;
 if (select count(distinct to_regprocedure(k)::oid) from jsonb_object_keys(v_snapshot) k
     where to_regprocedure(k) in ('campus_private.sync_profile()'::regprocedure,
       'campus_private.room_free(uuid,timestamptz,timestamptz)'::regprocedure,
       'public.room_schedule(uuid,timestamptz,timestamptz)'::regprocedure)) <> 3 then
   raise exception 'Unexpected identities in original function snapshot';
 end if;
 for item in select key,value from jsonb_each_text(v_snapshot) loop
   if replace(pg_get_functiondef(to_regprocedure(item.key)),E'\r\n',E'\n')
      is distinct from replace(item.value,E'\r\n',E'\n') then
     raise exception 'Function does not match the completed rollback snapshot: %',item.key;
   end if;
 end loop;
 if not exists(select 1 from pg_trigger where tgrelid='public.bookings'::regclass
      and tgname='notify_booking_status' and tgenabled='D' and not tgisinternal
      and tgfoid='campus_private.booking_notification()'::regprocedure)
    or not exists(select 1 from pg_trigger where tgrelid='public.equipment_loans'::regclass
      and tgname='notify_equipment_pickup' and tgenabled='D' and not tgisinternal
      and tgfoid='campus_private.pickup_notification()'::regprocedure) then
   raise exception 'Expected both notification triggers disabled by rollback';
 end if;
 foreach signature in array array[
  'public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[])',
  'public.list_notifications(integer,integer)','public.mark_notifications_read()'
 ] loop
   if to_regprocedure(signature) is null then raise exception 'Missing retained RPC: %',signature; end if;
   if exists(select 1 from pg_proc p cross join lateral aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a
      where p.oid=to_regprocedure(signature) and a.grantee<>p.proowner) then
     raise exception 'Retained RPC has unexpected access in rolled_back state: %',signature;
   end if;
 end loop;

 -- Full canonical schema check: columns/defaults, constraints, indexes, policies/RLS,
 -- enum values, function definitions/owners/ACLs, trigger state and default grants.
-- Canonical metadata only. Explicit C collation makes array order locale-independent.
-- No row data or credentials. Caller fixes search_path.
select md5(shape.value::text) into v_shape
from (select jsonb_build_object(
 'schemas',(select jsonb_agg(jsonb_build_object('name',n.nspname,'owner',pg_get_userbyid(n.nspowner),'acl',
  (select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(n.nspacl,acldefault('n',n.nspowner))) a)) order by n.nspname COLLATE "C")
  from pg_namespace n where n.nspname in ('public','campus_private')),
 'relations',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'name',c.relname,'kind',c.relkind,'owner',pg_get_userbyid(c.relowner),'rls',c.relrowsecurity,'force_rls',c.relforcerowsecurity,
  'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(c.relacl,acldefault(case when c.relkind='S' then 's'::"char" else 'r'::"char" end,c.relowner))) a),
  'columns',(select jsonb_agg(jsonb_build_object('name',a.attname,'type',format_type(a.atttypid,a.atttypmod),'not_null',a.attnotnull,'default',pg_get_expr(d.adbin,d.adrelid),'identity',a.attidentity,'generated',a.attgenerated,'acl',a.attacl::text) order by a.attnum) from pg_attribute a left join pg_attrdef d on d.adrelid=a.attrelid and d.adnum=a.attnum where a.attrelid=c.oid and a.attnum>0 and not a.attisdropped)) order by n.nspname COLLATE "C",c.relname COLLATE "C")
  from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private') and c.relkind in ('r','p','S','v','m','f')),
 'types',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'name',t.typname,'owner',pg_get_userbyid(t.typowner),'labels',(select jsonb_agg(e.enumlabel order by e.enumsortorder) from pg_enum e where e.enumtypid=t.oid)) order by n.nspname COLLATE "C",t.typname COLLATE "C") from pg_type t join pg_namespace n on n.oid=t.typnamespace where n.nspname in ('public','campus_private') and t.typtype='e'),
 'functions',(select jsonb_agg(jsonb_build_object('identity',p.oid::regprocedure::text,'owner',pg_get_userbyid(p.proowner),'definition',replace(pg_get_functiondef(p.oid),E'\r\n',E'\n'),
  'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a)) order by p.oid::regprocedure::text COLLATE "C")
  from pg_proc p join pg_namespace n on n.oid=p.pronamespace where n.nspname in ('public','campus_private') and p.prokind in ('f','p')),
 'constraints',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,k.conname,pg_get_constraintdef(k.oid),k.convalidated) order by n.nspname COLLATE "C",c.relname COLLATE "C",k.conname COLLATE "C") from pg_constraint k join pg_class c on c.oid=k.conrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'indexes',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,pg_get_indexdef(c.oid),i.indisvalid,i.indisready) order by n.nspname COLLATE "C",c.relname COLLATE "C") from pg_index i join pg_class c on c.oid=i.indexrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'policies',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'table',c.relname,'name',p.polname,'command',p.polcmd,'permissive',p.polpermissive,'roles',(select jsonb_agg(case when r=0 then 'PUBLIC' else pg_get_userbyid(r)::text end order by r::regrole::text COLLATE "C") from unnest(p.polroles) r),'using',pg_get_expr(p.polqual,p.polrelid),'check',pg_get_expr(p.polwithcheck,p.polrelid)) order by n.nspname COLLATE "C",c.relname COLLATE "C",p.polname COLLATE "C") from pg_policy p join pg_class c on c.oid=p.polrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'triggers',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,t.tgname,t.tgenabled,pg_get_triggerdef(t.oid,true)) order by n.nspname COLLATE "C",c.relname COLLATE "C",t.tgname COLLATE "C") from pg_trigger t join pg_class c on c.oid=t.tgrelid join pg_namespace n on n.oid=c.relnamespace where not t.tgisinternal and (n.nspname in ('public','campus_private') or (n.nspname='auth' and c.relname='users' and t.tgname='campus_profile_after_auth'))),
 'event_triggers',(select jsonb_agg(jsonb_build_array(e.evtname,e.evtevent,e.evtenabled,e.evttags,pg_get_userbyid(e.evtowner),p.oid::regprocedure::text) order by e.evtname COLLATE "C") from pg_event_trigger e join pg_proc p on p.oid=e.evtfoid join pg_namespace n on n.oid=p.pronamespace where n.nspname in ('public','campus_private')),
 'defaults',(select jsonb_agg(jsonb_build_object('owner',pg_get_userbyid(d.defaclrole),'schema',n.nspname,'type',d.defaclobjtype,'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(d.defaclacl) a)) order by d.defaclrole::regrole::text COLLATE "C",n.nspname COLLATE "C",d.defaclobjtype) from pg_default_acl d left join pg_namespace n on n.oid=d.defaclnamespace where d.defaclnamespace=0 or n.nspname in ('public','campus_private'))
) as value) shape;
 if v_shape <> '6756cdc87c77201d29372edfb32aea4b' then
   raise exception 'Rolled-back structure drift detected; review instead of overwriting objects';
 end if;

 -- Exact three definitions from current 001. CREATE OR REPLACE preserves OID/owner/ACL.
 execute $definition$
create or replace function campus_private.sync_profile() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  insert into public.profiles(id,full_name,email,role)
  values(new.id,coalesce(nullif(left(btrim(new.raw_user_meta_data->>'full_name'),100),''),'Campus member'),coalesce(new.email,''),'student')
  on conflict(id) do update set email=excluded.email;
  return new;
end;
$$;
$definition$;

 execute $definition$
create or replace function campus_private.room_free(p_room uuid, p_start timestamptz, p_end timestamptz) returns boolean
language sql stable set search_path = '' as $$
    select not exists (
        select 1 from public.bookings b
        where b.room_id = p_room and b.status = 'approved'
            and p_start < b.ends_at and p_end > b.starts_at
    );
$$;
$definition$;

 execute $definition$
create or replace function public.room_schedule(p_room uuid, p_start timestamptz, p_end timestamptz)
returns table(starts_at timestamptz, ends_at timestamptz)
language plpgsql stable security definer set search_path = '' as $$
begin
    if auth.uid() is null then raise exception 'app_auth'; end if;
    if p_start is null or p_end is null or not isfinite(p_start) or not isfinite(p_end)
        or p_end <= p_start or p_end-p_start > interval '31 days' then raise exception 'app_dates'; end if;
    return query select b.starts_at, b.ends_at from public.bookings b
    where b.room_id = p_room and (b.status = 'approved' or (b.status = 'completed' and b.ends_at <= now()))
        and b.starts_at < p_end and b.ends_at > p_start order by b.starts_at;
end;
$$;
$definition$;

 alter table public.bookings enable trigger notify_booking_status;
 alter table public.equipment_loans enable trigger notify_equipment_pickup;
 revoke all on function public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[]),
   public.list_notifications(integer,integer),public.mark_notifications_read() from public,anon,authenticated,service_role;
 grant execute on function public.create_booking_with_facilities(uuid,text,text,integer,integer,timestamptz,timestamptz,jsonb,jsonb,text[]),
   public.list_notifications(integer,integer),public.mark_notifications_read() to authenticated;

 -- Before changing status, require the exact metadata produced by current 001.
-- Canonical metadata only. Explicit C collation makes array order locale-independent.
-- No row data or credentials. Caller fixes search_path.
select md5(shape.value::text) into v_shape
from (select jsonb_build_object(
 'schemas',(select jsonb_agg(jsonb_build_object('name',n.nspname,'owner',pg_get_userbyid(n.nspowner),'acl',
  (select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(n.nspacl,acldefault('n',n.nspowner))) a)) order by n.nspname COLLATE "C")
  from pg_namespace n where n.nspname in ('public','campus_private')),
 'relations',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'name',c.relname,'kind',c.relkind,'owner',pg_get_userbyid(c.relowner),'rls',c.relrowsecurity,'force_rls',c.relforcerowsecurity,
  'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(c.relacl,acldefault(case when c.relkind='S' then 's'::"char" else 'r'::"char" end,c.relowner))) a),
  'columns',(select jsonb_agg(jsonb_build_object('name',a.attname,'type',format_type(a.atttypid,a.atttypmod),'not_null',a.attnotnull,'default',pg_get_expr(d.adbin,d.adrelid),'identity',a.attidentity,'generated',a.attgenerated,'acl',a.attacl::text) order by a.attnum) from pg_attribute a left join pg_attrdef d on d.adrelid=a.attrelid and d.adnum=a.attnum where a.attrelid=c.oid and a.attnum>0 and not a.attisdropped)) order by n.nspname COLLATE "C",c.relname COLLATE "C")
  from pg_class c join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private') and c.relkind in ('r','p','S','v','m','f')),
 'types',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'name',t.typname,'owner',pg_get_userbyid(t.typowner),'labels',(select jsonb_agg(e.enumlabel order by e.enumsortorder) from pg_enum e where e.enumtypid=t.oid)) order by n.nspname COLLATE "C",t.typname COLLATE "C") from pg_type t join pg_namespace n on n.oid=t.typnamespace where n.nspname in ('public','campus_private') and t.typtype='e'),
 'functions',(select jsonb_agg(jsonb_build_object('identity',p.oid::regprocedure::text,'owner',pg_get_userbyid(p.proowner),'definition',replace(pg_get_functiondef(p.oid),E'\r\n',E'\n'),
  'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a)) order by p.oid::regprocedure::text COLLATE "C")
  from pg_proc p join pg_namespace n on n.oid=p.pronamespace where n.nspname in ('public','campus_private') and p.prokind in ('f','p')),
 'constraints',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,k.conname,pg_get_constraintdef(k.oid),k.convalidated) order by n.nspname COLLATE "C",c.relname COLLATE "C",k.conname COLLATE "C") from pg_constraint k join pg_class c on c.oid=k.conrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'indexes',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,pg_get_indexdef(c.oid),i.indisvalid,i.indisready) order by n.nspname COLLATE "C",c.relname COLLATE "C") from pg_index i join pg_class c on c.oid=i.indexrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'policies',(select jsonb_agg(jsonb_build_object('schema',n.nspname,'table',c.relname,'name',p.polname,'command',p.polcmd,'permissive',p.polpermissive,'roles',(select jsonb_agg(case when r=0 then 'PUBLIC' else pg_get_userbyid(r)::text end order by r::regrole::text COLLATE "C") from unnest(p.polroles) r),'using',pg_get_expr(p.polqual,p.polrelid),'check',pg_get_expr(p.polwithcheck,p.polrelid)) order by n.nspname COLLATE "C",c.relname COLLATE "C",p.polname COLLATE "C") from pg_policy p join pg_class c on c.oid=p.polrelid join pg_namespace n on n.oid=c.relnamespace where n.nspname in ('public','campus_private')),
 'triggers',(select jsonb_agg(jsonb_build_array(n.nspname,c.relname,t.tgname,t.tgenabled,pg_get_triggerdef(t.oid,true)) order by n.nspname COLLATE "C",c.relname COLLATE "C",t.tgname COLLATE "C") from pg_trigger t join pg_class c on c.oid=t.tgrelid join pg_namespace n on n.oid=c.relnamespace where not t.tgisinternal and (n.nspname in ('public','campus_private') or (n.nspname='auth' and c.relname='users' and t.tgname='campus_profile_after_auth'))),
 'event_triggers',(select jsonb_agg(jsonb_build_array(e.evtname,e.evtevent,e.evtenabled,e.evttags,pg_get_userbyid(e.evtowner),p.oid::regprocedure::text) order by e.evtname COLLATE "C") from pg_event_trigger e join pg_proc p on p.oid=e.evtfoid join pg_namespace n on n.oid=p.pronamespace where n.nspname in ('public','campus_private')),
 'defaults',(select jsonb_agg(jsonb_build_object('owner',pg_get_userbyid(d.defaclrole),'schema',n.nspname,'type',d.defaclobjtype,'acl',(select jsonb_agg(jsonb_build_array(pg_get_userbyid(a.grantor),case when a.grantee=0 then 'PUBLIC' else pg_get_userbyid(a.grantee)::text end,a.privilege_type,a.is_grantable) order by a.grantor::regrole::text COLLATE "C",a.grantee::regrole::text COLLATE "C",a.privilege_type COLLATE "C",a.is_grantable) from aclexplode(d.defaclacl) a)) order by d.defaclrole::regrole::text COLLATE "C",n.nspname COLLATE "C",d.defaclobjtype) from pg_default_acl d left join pg_namespace n on n.oid=d.defaclnamespace where d.defaclnamespace=0 or n.nspname in ('public','campus_private'))
) as value) shape;
 if v_shape <> '1bb31e62f6e55ec3d7be85f4bc9c72af' then
   raise exception 'Reactivation postcondition failed; the whole transaction must roll back';
 end if;
 update campus_private.https_transition_state set status='applied'
 where id is true and status='rolled_back' and original_functions=v_snapshot
   and applied_at=v_applied_at and rolled_back_at=v_rolled_back_at;
 get diagnostics v_changed = row_count;
 if v_changed <> 1 then raise exception 'Transition state changed unexpectedly; reactivation aborted'; end if;
 if not exists(select 1 from campus_private.https_transition_state where id is true and status='applied'
    and original_functions=v_snapshot and applied_at=v_applied_at and rolled_back_at=v_rolled_back_at) then
   raise exception 'Original snapshot or audit timestamps changed unexpectedly';
 end if;
end;
$reactivate$;

-- PostgreSQL delivers NOTIFY only after successful COMMIT; failures deliver nothing.
notify pgrst,'reload schema';
commit;
