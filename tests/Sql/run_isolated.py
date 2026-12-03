import os,subprocess,sys,uuid,json,argparse
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
parser=argparse.ArgumentParser(description='Run SQL only against a task-created database on 127.0.0.1:55439')
parser.add_argument('--pg-bin',type=Path,default=ROOT/'work/pg-isolated/runtime/pgsql/bin')
binpath=parser.parse_args().pg_bin.resolve()
DB='campusspace_sql_'+uuid.uuid4().hex[:10]
env={k:v for k,v in os.environ.items() if not k.upper().startswith(('PG','DB_','SUPABASE_'))}
env.update(PGCLIENTENCODING='UTF8',PGCONNECT_TIMEOUT='5',PGOPTIONS='-c statement_timeout=30000')
args=[str(binpath/('psql.exe' if os.name=='nt' else 'psql')),'-X','-h','127.0.0.1','-p','55439','-U','campusspace_local','-v','ON_ERROR_STOP=1']
def sql(text,label,db=DB):
 r=subprocess.run(args+['-d',db],input=text,encoding='utf-8',capture_output=True,env=env)
 (ROOT/'work/pg-isolated'/f'{label}.log').write_text(r.stdout+r.stderr,encoding='utf-8')
 if r.returncode:
  print(label+' FAILED: '+r.stderr);sys.exit(1)
 print(label+' PASS')
def file(name,label):sql((ROOT/name).read_text(encoding='utf-8-sig'),label)
version=subprocess.check_output([args[0],'--version'],text=True,env=env).strip()
print(version)
(ROOT/'work/pg-isolated').mkdir(parents=True,exist_ok=True)
sql('create database '+DB+';', 'create_isolated_database',db='postgres')
file('database/testing/auth.sql','auth_fixture')
baseline=(ROOT/'supabase/migrations/20261111000100_campusspace.sql').read_text()
# Reproduce the existing schema after the legacy-account migration, without DROP operations.
baseline=baseline.replace('id uuid primary key references auth.users(id) on delete cascade,','id uuid primary key,')
sql(baseline,'baseline')
file('tests/Sql/private_fixture.sql','private_fixture')
file('supabase/review/202611260000_preflight.sql','preflight')
file('supabase/review/202611260001_https_transition.sql','migration')
file('supabase/review/202611260002_verification.sql','verification')
(ROOT/'work/pg-isolated/test-database.txt').write_text(DB)
print('Isolated database ready: '+DB)
file('tests/Sql/behavior.sql','behavior')
# A second application must fail safely without overwriting the saved pre-migration state.
r=subprocess.run(args+['-d',DB],input=(ROOT/'supabase/review/202611260001_https_transition.sql').read_text(),encoding='utf-8',capture_output=True,env=env)
assert r.returncode != 0 and 'already exist' in r.stderr, 'Repeated migration did not fail closed'
print('repeat_migration_rejected PASS')

# Create two independent pending requests for exactly the same future interval.
sql("""set role authenticated;
select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000001',false);
insert into test_support.ids select 'race_a',public.create_booking_with_facilities('20000000-0000-4000-8000-000000000001','Race A','Concurrency fixture',10,0,now()+interval '3 days',now()+interval '73 hours','[]',null,array['Projector']);
insert into test_support.ids select 'race_b',public.create_booking_with_facilities('20000000-0000-4000-8000-000000000001','Race B','Concurrency fixture',10,0,now()+interval '3 days',now()+interval '73 hours','[]',null,array['Projector']);""",'race_setup')
admin="begin; set local role authenticated; select set_config('request.jwt.claim.sub','10000000-0000-4000-8000-000000000003',true); "
first=admin+"select public.review_booking((select id from test_support.ids where name='race_a'),true,null);\n\\echo HOLDING_APPROVAL_LOCK\nselect pg_sleep(1.5); commit;\n"
p1=subprocess.Popen(args+['-d',DB],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,encoding='utf-8',env=env)
p1.stdin.write(first);p1.stdin.close()
while True:
 line=p1.stdout.readline()
 if 'HOLDING_APPROVAL_LOCK' in line: break
 if not line: raise RuntimeError('First concurrent approval did not acquire lock: '+p1.stderr.read())
second=admin+"set local statement_timeout='8s';select public.review_booking((select id from test_support.ids where name='race_b'),true,null);commit;"
r2=subprocess.run(args+['-d',DB],input=second,encoding='utf-8',capture_output=True,env=env,timeout=12)
p1.wait(timeout=12)
assert p1.returncode==0, p1.stderr.read()
assert r2.returncode!=0 and 'app_room_conflict' in r2.stderr, 'Concurrent loser was not rejected'
sql("select test_support.assert_true((select count(*)=1 from public.bookings where id in(select id from test_support.ids where name in('race_a','race_b')) and status='approved'),'only one concurrent approval succeeds');",'concurrent_approval')

# Fingerprint business rows to prove compatibility rollback preserves their contents.
fingerprint="select md5(string_agg(row_to_json(b)::text,'|' order by id)) from public.bookings b;"
def scalar(query):
 r=subprocess.run(args+['-d',DB,'-At','-c',query],encoding='utf-8',capture_output=True,env=env,check=True)
 return r.stdout.strip()
# Fixture metadata differs from the private production-backup schema. Bind only the
# two fixture digest constants in memory; execute all reactivation guards unchanged.
# No private backup or credential is needed by CI and no production SQL is edited.
shape_query = (ROOT/'tests/Sql/reactivation_structure.sql').read_text(encoding='utf-8-sig')
def shape():
 return scalar('SET search_path=pg_catalog,public;\n'+shape_query).splitlines()[-1]
applied_shape = shape()
snapshot = scalar("select md5(original_functions::text) from campus_private.https_transition_state")
before = scalar(fingerprint)
file('supabase/review/202611260003_rollback.sql','rollback_before_reactivation')
file('tests/Sql/rollback_verify.sql','rollback_verify_before_reactivation')
rolled_shape = shape()
reactivation = (ROOT/'supabase/review/202611260004_reactivate.sql').read_text(encoding='utf-8-sig')
for expected, fixture in [('6756cdc87c77201d29372edfb32aea4b', rolled_shape),
                          ('1bb31e62f6e55ec3d7be85f4bc9c72af', applied_shape)]:
 assert len(fixture)==32 and reactivation.count(expected)==1
 reactivation = reactivation.replace(expected, fixture)

def rejected_reactivation(prelude, label, message):
 result = subprocess.run(args+['-d',DB], input='BEGIN;\n'+prelude+'\n'+reactivation,
                         encoding='utf-8', capture_output=True, env=env, timeout=40)
 (ROOT/'work/pg-isolated'/f'{label}.log').write_text(result.stdout+result.stderr, encoding='utf-8')
 assert result.returncode != 0 and message in result.stderr, label+' did not reject invalid state'
 assert shape()==rolled_shape, label+' changed database structure'
 assert scalar("select md5(original_functions::text) from campus_private.https_transition_state")==snapshot
 print(label+' PASS')
rejected_reactivation("update campus_private.https_transition_state set status='applied';",
                      'reactivation_wrong_state', 'requires transition status rolled_back')
rejected_reactivation("create policy unexpected_test_policy on public.bookings for select using(false);",
                      'reactivation_schema_drift', 'structure drift')
rejected_reactivation("alter table public.bookings enable trigger notify_booking_status;",
                      'reactivation_trigger_drift', 'notification triggers disabled')
sql(reactivation, 'reactivation')
file('supabase/review/202611260002_verification.sql','verification_after_reactivation')
assert scalar(fingerprint)==before, 'Reactivation changed booking contents'
assert scalar("select md5(original_functions::text) from campus_private.https_transition_state")==snapshot
assert shape()==applied_shape, 'Reactivation did not restore the applied fixture'
sql("create publication supabase_realtime;", "test_publication")
file("supabase/review/202612010000_signal_preflight.sql", "signal_preflight")
file("supabase/review/202612010001_signal.sql", "signal_install")
file("supabase/review/202612010003_signal_verification.sql", "signal_verification")
# Repeating installation must reject the signal instead of overwriting it.
signal_before=scalar("select md5(row_to_json(s)::text) from public.campusspace_status_signal s")
r=subprocess.run(args+['-d',DB],input=(ROOT/'supabase/review/202612010001_signal.sql').read_text(),encoding='utf-8',capture_output=True,env=env)
assert r.returncode != 0 and 'Requires applied HTTPS transition' in r.stderr
assert scalar("select md5(row_to_json(s)::text) from public.campusspace_status_signal s")==signal_before
print('repeat_signal_install_rejected PASS')
file("tests/Sql/realtime.sql", "signal_behavior")
file("supabase/review/202612010002_signal_rollback.sql", "signal_retire")
before=scalar(fingerprint)
file('supabase/review/202611260003_rollback.sql','rollback')
assert before==scalar(fingerprint),'Rollback changed booking contents'
print('rollback_booking_fingerprint PASS')
file('tests/Sql/rollback_verify.sql','rollback_verification')
file('supabase/review/202612040001_room_buffer.sql','room_buffer_install')
file('tests/Sql/room_buffer.sql','room_buffer_behavior')
file('supabase/review/202612040003_pending_room_conflict.sql','pending_room_guard_install')
file('tests/Sql/pending_room_conflict.sql','pending_room_guard_behavior')

report={'postgres':version,'database':DB,'assertions':(ROOT/'tests/Sql/behavior.sql').read_text().count('select test_support.'),'result':'PASS','checks':['preflight','migration','verification','behavior','repeat migration rejected','concurrent approvals serialized','rollback','function restoration','reactivation','reactivation guards','verification after reactivation','booking fingerprint unchanged']}
(ROOT/'work/pg-isolated/results.json').write_text(json.dumps(report,indent=2))
