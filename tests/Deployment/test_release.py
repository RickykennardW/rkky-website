"""POSIX simulation of the real deployment shell using private filesystem and command doubles."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / '.github/scripts/deploy-campusspace.sh'
OLD, NEW = 'a' * 40, 'b' * 40


@unittest.skipIf(os.name == 'nt', 'POSIX atomic rename tests run on Ubuntu CI')
class ReleaseTests(unittest.TestCase):
    def simulate(self, scenario):
        with tempfile.TemporaryDirectory(prefix='campusspace-release-test-') as temp:
            fixture = Path(temp)
            script = fixture / 'deploy.sh'
            script.write_bytes(SCRIPT.read_bytes().replace(b'\r\n', b'\n'))
            project = fixture / 'htdocs/baseline'
            root = project.parent / '.campusspace-releases'
            root.mkdir(parents=True)
            project.mkdir()
            (root / 'current').symlink_to(project, target_is_directory=True)
            (project / '.git').mkdir()
            (project / '.env').write_text('APP_KEY=LOCAL_FIXTURE_KEY\n')
            for name in ['storage/app/public', 'storage/app/private', 'storage/framework/sessions',
                         'storage/framework/cache/data', 'storage/framework/cache/locks', 'storage/logs', 'storage/framework/views',
                         'bootstrap/cache', 'public/build/assets']:
                (project / name).mkdir(parents=True, exist_ok=True)
            (project / 'storage/app/campusspace-release').write_text(OLD)
            (project / 'storage/app/public/user.txt').write_text('user upload')
            (project / 'storage/framework/sessions/old-session').write_text('baseline session')
            (project / 'public/build/assets/old.js').write_text('old assets')
            source = fixture / 'source'
            for name in ['storage/app', 'storage/framework/views', 'bootstrap/cache', 'public']:
                (source / name).mkdir(parents=True, exist_ok=True)
            assets = fixture / 'assets'
            (assets / 'assets').mkdir(parents=True)
            (assets / 'manifest.json').write_text(json.dumps({
                'resources/css/app.css': {'file': 'assets/new.css'},
                'resources/js/app.js': {'file': 'assets/new.js'},
            }))
            (assets / 'assets/new.css').write_text('new styles')
            (assets / 'assets/new.js').write_text('new assets')
            stage = Path(subprocess.check_output(
                ['mktemp', '-d', '/tmp/campusspace-deploy.XXXXXXXX'], text=True).strip())
            self.addCleanup(lambda: shutil.rmtree(stage) if stage.is_dir() else None)
            subprocess.run(['tar', '-czf', str(stage / 'assets.tar.gz'), '-C', str(assets), '.'], check=True)
            tools = fixture / 'bin'
            tools.mkdir()
            scripts = {
                'realpath': """#!/bin/bash
case "$*" in *htdocs/rkky.my.id*) printf '%s\\n' "$FIXTURE/htdocs/baseline";; *) /usr/bin/realpath "$@";; esac
""",
                'git': """#!/bin/bash
[[ "$1" == -C ]] && shift 2
case "$1" in
 symbolic-ref) echo main;;
 ls-files) ;;
 remote) echo https://github.com/RickykennardW/rkky-website.git;;
 fetch|merge-base) ;;
 rev-parse) printf '%040d\\n' 0 | tr 0 b;;
 archive) tar -c -C "$FIXTURE/source" .;;
 *) exit 90;;
esac
""",
                'composer': """#!/bin/bash
printf 'composer\\n' >> "$FIXTURE/events"
mkdir vendor
""",
                'php': r"""#!/usr/bin/env python3
import json,os,sys,pathlib
a=sys.argv[1:]
if a[0]=='-r':
 if 'public/build/manifest.json' in a[1]:
  manifest=json.loads(pathlib.Path('public/build/manifest.json').read_text())
  for entry in ['resources/css/app.css','resources/js/app.js']:print(manifest[entry]['file'])
  sys.exit(0)
 d=json.load(sys.stdin)
 ok=d.get('ready') and d.get('release')==a[2]
 if len(a)>3:ok=ok and d.get('mode')==a[3] and d.get('app')=='CampusSpace'
 sys.exit(0 if ok else 1)
p=pathlib.Path(os.environ['FIXTURE'])
with (p/'events').open('a') as f:f.write(' '.join(a)+'\n')
if any('check-production' in x for x in a) and os.environ['SCENARIO']=='readiness-failure':
 print('[campusspace] BLOCKED phase=production-readiness reason=Realtime prerequisite missing.')
 sys.exit(1)
""",
                'curl': """#!/usr/bin/env python3
import json,os,pathlib,sys
a=sys.argv[1:];f=pathlib.Path(os.environ['FIXTURE'])
current=(f/'htdocs/.campusspace-releases/current').resolve()
release=(current/'storage/app/campusspace-release').read_text().strip()
old=current.name=='baseline'
status='503' if not old and os.environ['SCENARIO']=='health-failure' else '200'
scenario=os.environ['SCENARIO']
if not old and scenario=='wrong-release':release='c'*40
if a[-1].endswith('/health/campusspace'):
 body=json.dumps({'app':'CampusSpace','mode':'demo' if old else 'normal','ready':True,'release':release})
elif '/build/' in a[-1]:
 status='404' if scenario=='missing-asset' else '200'
 body='old content' if scenario=='stale-asset' else (current/'public/build'/a[-1].split('/build/')[1]).read_text()
else:
 body='<html data-app="campusspace"><link href="/build/assets/new.css"><script src="/build/assets/new.js"></script></html>'
 if scenario=='stale-homepage':body=body.replace('new.', 'old.')
if '--output' in a:
 pathlib.Path(a[a.index('--output')+1]).write_text(body)
 print(status,end='')
else:print(body)
""",
            }
            for name, text in scripts.items():
                target = tools / name
                target.write_text(text)
                target.chmod(0o755)
            env = {k: v for k, v in os.environ.items()
                   if not k.upper().startswith(('PG', 'DB_', 'SUPABASE_', 'SSH_', 'APP_'))}
            env.update(FIXTURE=str(fixture), SCENARIO=scenario,
                       PATH=str(tools)+os.pathsep+os.environ['PATH'])
            before = hashlib.sha256((project / '.env').read_bytes()).digest()
            result = subprocess.run(['bash', str(script), NEW, str(stage), 'normal'],
                                    env=env, text=True, capture_output=True, timeout=30)
            self.assertEqual(result.returncode, 0 if scenario == 'success' else 1,
                             result.stdout + result.stderr)
            selected = (root / 'current').resolve()
            if scenario == 'success':
                self.assertNotEqual(selected, project)
                self.assertEqual((selected / 'storage/app/campusspace-release').read_text().strip(), NEW)
                self.assertEqual((selected / 'public/build/assets/old.js').read_text(), 'old assets')
                self.assertEqual((selected / 'public/build/assets/new.js').read_text(), 'new assets')
                self.assertIn('DEPLOYED release='+NEW, result.stderr)
                self.assertIn('PASS phase=verify-assets', result.stderr)
                self.assertEqual((selected / '.env').resolve(), project / '.env')
                self.assertEqual((selected / 'storage/framework/sessions').resolve(),
                                 project / 'storage/framework/sessions')
                self.assertTrue((selected / 'storage/framework/cache/locks').is_symlink())
                self.assertEqual((selected / 'storage/framework/cache/locks').resolve(),
                                 project / 'storage/framework/cache/locks')
            else:
                self.assertEqual(selected, project)
                self.assertIn('production-readiness' if scenario == 'readiness-failure' else 'ROLLBACK',
                              result.stderr)
                self.assertNotIn('DEPLOYED release=', result.stderr)
                if scenario == 'readiness-failure':
                    self.assertIn('[campusspace] BLOCKED phase=production-readiness', result.stdout)
                if scenario in ('missing-asset', 'stale-asset', 'stale-homepage'):
                    self.assertIn('FAIL phase=verify-assets', result.stderr)
            self.assertEqual(hashlib.sha256((project / '.env').read_bytes()).digest(), before)
            self.assertEqual((project / 'storage/app/public/user.txt').read_text(), 'user upload')
            self.assertEqual((project / 'storage/framework/sessions/old-session').read_text(), 'baseline session')
            self.assertEqual((project / 'storage/app/campusspace-release').read_text().strip(), OLD)

    def test_successful_cutover_preserves_baseline_and_data(self):
        self.simulate('success')

    def test_failed_readiness_does_not_switch(self):
        self.simulate('readiness-failure')

    def test_post_cutover_health_failure_restores_baseline(self):
        self.simulate('health-failure')

    def test_wrong_production_sha_restores_baseline(self):
        self.simulate('wrong-release')

    def test_missing_https_asset_restores_baseline(self):
        self.simulate('missing-asset')

    def test_stale_https_asset_restores_baseline(self):
        self.simulate('stale-asset')

    def test_stale_homepage_restores_baseline(self):
        self.simulate('stale-homepage')


if __name__ == '__main__':
    unittest.main()
