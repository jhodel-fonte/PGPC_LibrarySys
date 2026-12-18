"""Run the PostgreSQL harness in a fresh, loopback-only disposable cluster."""
from pathlib import Path
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import uuid
import json

repo = Path(__file__).resolve().parents[2]
binary_dir = os.environ.get('PG_BIN', '')
php = os.environ.get('PHP_BINARY', shutil.which('php') or 'php')
test_root = Path(tempfile.gettempdir()) / ('pgpc-audit-' + uuid.uuid4().hex)
test_root.mkdir()
(test_root / 'views').mkdir()
data = test_root / 'data'
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]

def run(name, *args, check=True):
    binary = str(Path(binary_dir) / name) if binary_dir else name
    return subprocess.run([binary, *map(str, args)], check=check,
                          creationflags=subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0)

started = False
try:
    run('initdb', '-D', data, '-U', 'pgpc_audit_admin', '--auth=trust', '--encoding=UTF8', '--locale=C')
    run('pg_ctl', '-D', data, '-l', test_root / 'postgres.log', '-o', f'-h 127.0.0.1 -p {port}', '-w', 'start')
    started = True
    run('createdb', '-h', '127.0.0.1', '-p', port, '-U', 'pgpc_audit_admin', 'pgpc_audit_test')
    env = dict(os.environ, PGPC_PG_TEST_ROOT=str(test_root), PGPC_PG_TEST_PORT=str(port))
    result = subprocess.run([php, '-d', 'memory_limit=512M', str(repo / 'tests/Postgres/run.php')], cwd=repo, env=env, capture_output=True, text=True)
    code = result.returncode
    if code:
        print(result.stdout)
        print(result.stderr, file=sys.stderr)
    else:
        report = None
        for line in reversed(result.stdout.splitlines()):
            try:
                candidate = json.loads(line)
            except json.JSONDecodeError:
                continue
            if isinstance(candidate, dict) and candidate.get('result') == 'passed':
                report = candidate
                break
        if report is None:
            print(result.stdout)
            print(result.stderr, file=sys.stderr)
            raise RuntimeError('The PostgreSQL harness did not produce a successful result.')
        report['query_plan'] = json.loads((test_root / 'loan-query-plan.json').read_text())
        report['checks'].extend(['immutable runtime audit grants', 'unscoped worker starts as guest'])
        print(json.dumps(report))
finally:
    if started:
        run('pg_ctl', '-D', data, '-m', 'fast', '-w', 'stop', check=False)
    # Only remove this invocation's uniquely named directory directly below the system temp directory.
    resolved = test_root.resolve()
    if resolved.parent != Path(tempfile.gettempdir()).resolve() or resolved.name != test_root.name or len(resolved.name) != 43:
        raise RuntimeError('Refusing to clean an unexpected cluster path.')
    shutil.rmtree(resolved)
sys.exit(code)
