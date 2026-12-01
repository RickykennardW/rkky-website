import argparse
import os
import re
from pathlib import Path
import socket
import subprocess
import sys
import uuid

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description='Create a private PostgreSQL 17 cluster on loopback only')
parser.add_argument('--pg-bin', type=Path, required=True)
options = parser.parse_args()
binpath = options.pg_bin.resolve()
suffix = '.exe' if os.name == 'nt' else ''
tools = {name: str(binpath / (name + suffix)) for name in ('initdb', 'pg_ctl', 'psql')}
env = {key: value for key, value in os.environ.items()
       if not key.upper().startswith(('PG', 'DB_', 'SUPABASE_'))}
env.update(PGCLIENTENCODING='UTF8', PGCONNECT_TIMEOUT='5', PGOPTIONS='-c statement_timeout=30000')
work = ROOT / 'work/pg-isolated'
work.mkdir(parents=True, exist_ok=True)
cluster = work / ('run-' + uuid.uuid4().hex)
cluster.mkdir()
if os.name != 'nt':
    cluster.chmod(0o700)
    if os.geteuid() == 0:
        raise SystemExit('Run the cluster launcher as a non-root user')
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 55439))
for name, tool in tools.items():
    version = subprocess.check_output([tool, '--version'], text=True, env=env).strip()
    print(version, flush=True)
    if not re.search(r'\b17\.\d+', version):
        raise SystemExit('This harness requires PostgreSQL major 17')
server_log = work / 'server-last.log'
def command(args, name):
    logfile = work / (name + '.log')
    # Windows postgres may inherit pg_ctl pipe handles. A real file avoids waiting
    # for the long-lived server to close subprocess capture pipes.
    with logfile.open('w', encoding='utf-8') as stream:
        result = subprocess.run(args, env=env, stdout=stream,
                                stderr=subprocess.STDOUT, timeout=90)
    output = logfile.read_text(encoding='utf-8', errors='replace')
    print(output, end='', flush=True)
    if result.returncode:
        raise RuntimeError(name + ' failed with exit ' + str(result.returncode))

started = False
try:
    command([tools['initdb'], '-D', str(cluster), '-U', 'campusspace_local',
             '-A', 'trust', '--encoding=UTF8', '--locale=C'], 'initdb-last')
    with (cluster / 'postgresql.conf').open('a', encoding='utf-8') as cfg:
        cfg.write("\nlisten_addresses='127.0.0.1'\nport=55439\nwal_level=logical\nlog_statement='none'\n")
        if os.name != 'nt':
            cfg.write("unix_socket_directories=''\n")
    command([tools['pg_ctl'], '-D', str(cluster), '-l', str(server_log), '-w', 'start'], 'startup')
    started = True
    subprocess.run([sys.executable, str(ROOT / 'tests/Sql/run_isolated.py'),
                    '--pg-bin', str(binpath)], cwd=ROOT, env=env, check=True)
except BaseException:
    if server_log.is_file():
        print('PostgreSQL server log:\n' + server_log.read_text(encoding='utf-8', errors='replace'), flush=True)
    raise
finally:
    # Also stop a server that started but timed out before pg_ctl reported success.
    if started or (cluster / 'postmaster.pid').exists():
        command([tools['pg_ctl'], '-D', str(cluster), '-m', 'fast', '-w', 'stop'], 'shutdown')
