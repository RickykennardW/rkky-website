from pathlib import Path
import subprocess,os,json,hashlib,sys
import argparse,re,uuid
root=Path(__file__).resolve().parents[2]
parser=argparse.ArgumentParser(description='Exercise reactivation ONLY on an existing actual-backup restore on 127.0.0.1:55440; never creates a database or reads .env')
parser.add_argument('--database',required=True)
parser.add_argument('--backup-dir',required=True,type=Path)
parser.add_argument('--pg-bin',type=Path,default=root/'work/pg-isolated/runtime/pgsql/bin')
options=parser.parse_args()
if not re.fullmatch(r'campusspace_restore_[a-z0-9_]+',options.database):raise SystemExit('Expected an isolated campusspace_restore_* database')
backup=options.backup_dir.resolve()
expected_backup='e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7'
if hashlib.sha256((backup/'campusspace-public-campus_private.dump').read_bytes()).hexdigest()!=expected_backup:raise SystemExit('Actual verified backup checksum mismatch')
base=root/'work/reactivation-cycle'/uuid.uuid4().hex;base.mkdir(parents=True)
env={k:v for k,v in os.environ.items() if not k.upper().startswith(('PG','DB_','SUPABASE_'))}
args=[str(options.pg_bin.resolve()/'psql.exe'),'-X','-qAt','-h','127.0.0.1','-p','55440','-U','campusspace_local','-d',options.database,'-v','ON_ERROR_STOP=1']
react=(root/'supabase/review/202611260004_reactivate.sql').read_text(encoding='utf-8-sig');verification=(root/'supabase/review/202611260002_verification.sql').read_text(encoding='utf-8-sig');rollback=(root/'supabase/review/202611260003_rollback.sql').read_text(encoding='utf-8-sig');shapequery=(root/'tests/Sql/reactivation_structure.sql').read_text(encoding='utf-8-sig')
passed=[]
def run(sql,label,expect=None):
 r=subprocess.run(args,input='SET ROLE postgres; SET search_path=pg_catalog,public;\n'+sql,env=env,encoding='utf-8',capture_output=True,timeout=45)
 (base/(label+'.log')).write_text(r.stdout+r.stderr,encoding='utf-8')
 if expect:
  if r.returncode==0 or expect not in r.stderr:raise RuntimeError(label+' did not reject expected condition: '+r.stderr)
 elif r.returncode:raise RuntimeError(label+' failed: '+r.stderr)
 passed.append(label);print(label+' PASS')
 return r.stdout.strip()
def scalar(q):
 r=subprocess.run(args,input='SET ROLE postgres; SET search_path=pg_catalog,public;\n'+q,env=env,encoding='utf-8',capture_output=True,check=True)
 return r.stdout.strip()
# Refuse any non-workspace server and any database that is not a fresh pre-transition restore.
data_dir=Path(scalar("select current_setting('data_directory');")).resolve()
if not data_dir.is_relative_to((root/'work').resolve()):raise SystemExit('Server data directory is outside the isolated workspace')
if scalar("select to_regclass('campus_private.https_transition_state') is null;")!='t':raise SystemExit('Provide an existing PRE-TRANSITION backup restore; this runner will not reset it')
source=json.loads((backup/'inventory.json').read_text(encoding='utf-8'))
for name,count in source['row_counts'].items():
 schema,table=name.split('.')
 if int(scalar('select count(*) from "'+schema+'"."'+table+'";'))!=count:raise SystemExit('Backup clone row counts differ; no test mutations started')
for item in source['functions']:
 definition=scalar("select pg_get_functiondef('"+item['identity'].replace("'","''")+"'::regprocedure);")
 if definition.replace('\r\n','\n').strip()!=item['definition'].replace('\r\n','\n').strip():raise SystemExit('Backup clone function definitions differ; no test mutations started')
expected_rolled_back=re.findall(r"if v_shape <> '([a-f0-9]{32})'",react)[0]
run((root/'supabase/review/202611260001_https_transition.sql').read_text(encoding='utf-8-sig'),'migration_from_actual_backup')
run(verification,'verification_after_migration')
run(rollback,'first_rollback')
# Regression: locale-dependent array ordering must never be treated as schema drift.
if scalar("select exists(select 1 from pg_collation where collname='en-US-x-icu' and collencoding in (-1,6));")=='t':
 c_hash=scalar(shapequery)
 english_hash=scalar(shapequery.replace('COLLATE "C"','COLLATE "en-US-x-icu"'))
 if c_hash==english_hash:raise RuntimeError('English collation did not reproduce the ordering difference')
 run(react.replace('COLLATE "C"','COLLATE "en-US-x-icu"'),'locale_sensitive_guard_reproduced','Rolled-back structure drift')
 if scalar(shapequery)!=c_hash:raise RuntimeError('Rejected locale regression changed metadata')
 passed.append('portable_metadata_ordering')
 print('portable_metadata_ordering PASS')

run(react,'first_reactivation')
run(verification,'first_verification_after_reactivation')
run(react,'repeat_reactivation_rejected','Reactivation requires transition status rolled_back')
run(rollback,'rollback_for_guard_tests')
before=scalar("select md5(original_functions::text)||'|'||applied_at::text||'|'||rolled_back_at::text from campus_private.https_transition_state;")
def expect_guard(prelude,label,message):
 run('BEGIN;\n'+prelude+'\n'+react,label,message)
 assert scalar(shapequery)==expected_rolled_back,label+' leaked a schema change'
 assert scalar("select md5(original_functions::text)||'|'||applied_at::text||'|'||rolled_back_at::text from campus_private.https_transition_state;")==before,label+' changed snapshot/timestamps'
expect_guard("update campus_private.https_transition_state set status='applied';",'wrong_status_rejected','requires transition status rolled_back')
expect_guard("update campus_private.https_transition_state set rolled_back_at=null;",'missing_timestamp_rejected','audit timestamps')
expect_guard("update campus_private.https_transition_state set original_functions='{}';",'missing_snapshot_rejected','exactly three')
expect_guard("alter table public.bookings enable trigger notify_booking_status;",'partial_trigger_state_rejected','both notification triggers disabled')
expect_guard("grant execute on function public.list_notifications(integer,integer) to anon;",'unexpected_rpc_grant_rejected','unexpected access')
expect_guard("alter table public.bookings alter column required_facilities set default '[\"Projector\"]';",'schema_default_drift_rejected','structure drift')
expect_guard("create policy reactivation_guard_test on public.bookings for select to authenticated using(false);",'unexpected_policy_rejected','structure drift')
expect_guard("create or replace function campus_private.sync_profile() returns trigger language plpgsql security definer set search_path='' as $changed$ begin return new; end; $changed$;",'restored_function_drift_rejected','does not match the completed rollback snapshot')
# Fail after DDL/GRANT but before status update: every preceding change must roll back.
late=react.replace(" update campus_private.https_transition_state set status='applied'", " raise exception 'injected late failure';\n update campus_private.https_transition_state set status='applied'")
run(late,'late_failure_is_atomic','injected late failure')
assert scalar(shapequery)==expected_rolled_back
assert scalar("select md5(original_functions::text)||'|'||applied_at::text||'|'||rolled_back_at::text from campus_private.https_transition_state;")==before
run(react,'reactivation_after_guard_tests')
run(verification,'verification_reactivated')
assert scalar("select md5(original_functions::text)||'|'||applied_at::text||'|'||rolled_back_at::text from campus_private.https_transition_state;")==before
# Same SQL feature suite; adapt ONLY its local safety guard to this existing backup clone.
behavior=(root/'tests/Sql/behavior.sql').read_text(encoding='utf-8-sig').replace("current_database() not like 'campusspace_sql_%'", "current_database() not like 'campusspace_restore_%'").replace('inet_server_port() <> 55439','inet_server_port() <> 55440')
run(behavior,'sql_behavior_53_checks')
# Confirm the transaction-scoped advisory lock still prevents double approval after reactivation.
run("""set role authenticated;
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
insert into test_support.ids select 'race_a',public.create_booking_with_facilities('20000000-0000-4000-8000-000000000001','Race A','Concurrency fixture',10,0,now()+interval '3 days',now()+interval '73 hours','[]',null,array['Projector']);
insert into test_support.ids select 'race_b',public.create_booking_with_facilities('20000000-0000-4000-8000-000000000001','Race B','Concurrency fixture',10,0,now()+interval '3 days',now()+interval '73 hours','[]',null,array['Projector']);""",'concurrency_setup')
admin="begin;set local role authenticated;select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000003',true);"
first=admin+"select public.review_booking((select id from test_support.ids where name='race_a'),true,null);\n\\echo HOLDING_LOCK\nselect pg_sleep(1.5);commit;\n"
p1=subprocess.Popen(args,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,encoding='utf-8');p1.stdin.write(first);p1.stdin.close()
while True:
 line=p1.stdout.readline()
 if 'HOLDING_LOCK' in line:break
 if not line:raise RuntimeError('First approval did not acquire the lock')
r2=subprocess.run(args,input=admin+"set local statement_timeout='8s';select public.review_booking((select id from test_support.ids where name='race_b'),true,null);commit;",env=env,encoding='utf-8',capture_output=True,timeout=12)
p1.wait(timeout=12)
if p1.returncode or r2.returncode==0 or 'app_room_conflict' not in r2.stderr:raise RuntimeError('Concurrent approval serialization failed')
run("select test_support.assert_true((select count(*)=1 from public.bookings where id in(select id from test_support.ids where name in('race_a','race_b')) and status='approved'),'only one concurrent approval succeeds');",'concurrent_approval_serialized')
# Data-preserving second rollback/reactivation must remain possible after genuine new registrations/bookings.
business_tables=['public.migrations','public.profiles','public.rooms','public.room_facilities','public.equipment','public.bookings','public.booking_equipment','public.equipment_loans','campus_private.users','campus_private.notifications','campus_private.auth_notifications','auth.users']
fingerprint_parts=[]
for table in business_tables:
 fingerprint_parts.append("'"+table+"',(select coalesce(jsonb_agg(to_jsonb(t) order by to_jsonb(t)::text),'[]'::jsonb) from "+table+" t)")
fingerprint_query="select md5(jsonb_build_object("+','.join(fingerprint_parts)+")::text);"

data_before=scalar(fingerprint_query);original_before=scalar('select md5(original_functions::text) from campus_private.https_transition_state;')
run(rollback,'rollback_with_registered_users_and_bookings')
run(react,'second_reactivation')
run(verification,'second_verification')
assert scalar(fingerprint_query)==data_before,'Rollback/reactivation changed application rows'
assert scalar('select md5(original_functions::text) from campus_private.https_transition_state;')==original_before,'Snapshot changed'
run(react,'second_repeat_rejected','requires transition status rolled_back')
run((root/'supabase/review/202611260001_https_transition.sql').read_text(encoding='utf-8-sig'),'migration_guard_retained','already exist')
report={'status':'PASS','backup_sha256':'e96f59d349f04c2f9fac8ff101ef841c2df0428e73dffbb90a4b6cbfdb0743e7','database':options.database,'existing_restored_database_reused':True,'database_created_or_recreated':False,'sql_behavior_assertions':53,'passed_checks':passed,'snapshot_and_audit_timestamps_preserved':True,'data_fingerprint_unchanged':True}
(base/'results.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
print('FULL_CYCLE_AND_GUARDS PASS: '+str(base/'results.json'))
