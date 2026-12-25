"""Run from the repo root after cargo build --manifest-path rust/Cargo.toml -p vaak-worker.
Uses only a disposable local PostgreSQL container and two loopback workers.
"""
from contextlib import ExitStack
import base64
import json
import runpy
import threading
import os
import sys
from pathlib import Path
import secrets
import socket
import subprocess as sp
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
WORKER = ROOT / 'rust/target/debug/vaak-worker'


def docker(*args):
    return sp.check_output(['docker', *args], text=True).strip()


def stop(worker):
    worker.terminate()
    try:
        worker.wait(5)
    except sp.TimeoutExpired:
        worker.kill()
        worker.wait()


def check_responses(records, width):
    # Transport failures cannot count as policy refusals. Ignore empty probes.
    codes = {'accounts': [], 'hashtags': [], 'statuses': []}
    unbound = []
    mixed = []
    slots = []
    for record in records:
        batch = json.loads(base64.b64decode(record['body_base64']))
        if all(batch[section] for section in codes):
            mixed.append(record['response_status'])
            continue
        if batch['statuses'] and batch['collector'] is None:
            # The caller suite also submits two deliberately unbound pagination probes.
            unbound.append(record['response_status'])
            continue
        for section in codes:
            if batch[section]:
                codes[section].append(record['response_status'])
        if batch['accounts'] and record['response_status'] == 200:
            slots.append(json.loads(base64.b64decode(record['response_base64']))['accounts'])
    if (slots[6:12] != [['']]*6 or len(slots[14]) != 2 or slots[14][0] != ''
            or '@page1@remote.test' not in slots[14][1]):
        raise RuntimeError('Rust did not preserve the redacted account slots')
    if mixed != [200,200,422,422]:
        raise RuntimeError(f'Missing mixed Search render: {mixed}')
    if (codes['accounts'] != [200]*6 + [422]*12 + [200]*9 + [422]*6 + [200]*3 or
            codes['hashtags'] != [200,422] or codes['statuses'] != [200,422,422] or unbound != [422,422]):
        raise RuntimeError(f'Unexpected {width} worker responses: {codes}')
    print(f'{width}: 22 nonempty batches accepted, 25 rejected with HTTP 422')


def main():
    os.environ['no_proxy'] = '127.0.0.1'
    transport = runpy.run_path(str(ROOT/'api/bin/search-native-response-fixture.py'))
    if Path('/var/lib/mkultra/ap/search-cache').exists():
        raise RuntimeError('Run on a development host without the primary Search cache')
    servers = {}
    collectors = {}
    held = []
    with ExitStack() as stack:
        tmp = stack.enter_context(tempfile.TemporaryDirectory())
        env = dict(PATH=os.environ['PATH'], HOME=tmp, TMPDIR=tmp,
                   VAAK_ENV_FILE=tmp+'/absent', VAAK_PHYRIAN_BRIDGE_ENV_FILE=tmp+'/absent',
                   VAAK_SEARCH_NATIVE_COLLECT='1', VAAK_SEARCH_NATIVE_RENDER='1', VAAK_SEARCH_NATIVE_SECRET=secrets.token_hex(32),
                   VAAK_REDIS_URL='redis://127.0.0.1:1/', RUST_LOG='error')
        # Reserve an unreachable loopback port throughout the test.
        offline = stack.enter_context(socket.socket())
        offline.bind(('127.0.0.1', 0))
        env['SEARCH_OFFLINE_BASE'] = f'http://127.0.0.1:{offline.getsockname()[1]}/internal/search'
        password = secrets.token_hex(20)
        cid = docker('run','--pull=never','--rm','-d','-p','127.0.0.1::5432',
                     '-e','POSTGRES_PASSWORD='+password,'postgres:16-alpine')
        stack.callback(docker, 'stop', '-t', '1', cid)
        port = int(docker('port',cid,'5432/tcp').split(':')[-1])
        for _ in range(50):
            if sp.run(['docker','exec',cid,'pg_isready','-h','127.0.0.1','-U','postgres'],
                      stdout=sp.DEVNULL).returncode == 0:
                break
            time.sleep(.2)
        else:
            raise RuntimeError('PostgreSQL startup timeout')
        for width in ('integer','bigint'):
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                addr = sock.getsockname()
            bind = f'{addr[0]}:{addr[1]}'
            dsn = (f'host=127.0.0.1 port={port} user=postgres password={password} dbname=postgres '
                   f"options='-c search_path=search_native_accept_{width}'")
            worker = sp.Popen([WORKER,'serve','--bind',bind],cwd=ROOT,
                              env=dict(env,VAAK_DATABASE_URL=dsn),stdout=sp.DEVNULL)
            stack.callback(stop,worker)
            for _ in range(100):
                if worker.poll() is not None:
                    raise RuntimeError('worker exited during startup')
                try:
                    with socket.create_connection(addr,timeout=.2):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise RuntimeError('worker startup timeout')
            for route in ('render', 'collect'):
                path = '/internal/search/' + route
                proxy = transport['SearchTransportServer'](
                    ('127.0.0.1', 0), 'forward', 'http://' + bind + path)
                proxy.hold_reply = True
                held.append(proxy)
                stack.callback(proxy.server_close)
                threading.Thread(target=proxy.serve_forever, daemon=True).start()
                stack.callback(proxy.shutdown)
                env[f'SEARCH_SLOW_{route.upper()}_{width.upper()}'] = f'http://127.0.0.1:{proxy.server_port}{path}'
            # Existing fixture forwards the original bytes and keeps records in memory only.
            server = transport['SearchTransportServer'](
                ('127.0.0.1', 0), 'forward', 'http://'+bind+'/internal/search/render')
            stack.callback(server.server_close)
            threading.Thread(target=server.serve_forever, daemon=True).start()
            stack.callback(server.shutdown)
            servers[width] = server
            collector = transport['SearchTransportServer'](
                ('127.0.0.1', 0), 'forward', 'http://'+bind+'/internal/search/collect')
            stack.callback(collector.server_close)
            threading.Thread(target=collector.serve_forever, daemon=True).start()
            stack.callback(collector.shutdown)
            collectors[width] = collector
            env['SEARCH_COLLECT_URL_'+width.upper()] = (
                f'http://127.0.0.1:{collector.server_port}/internal/search/collect')
            env['SEARCH_ACCEPT_URL_'+width.upper()] = (
                f'http://127.0.0.1:{server.server_port}/internal/search/render')
        env.update(PGPASSWORD=password,LIBRARY_FIXTURE_SOCKET=f'127.0.0.1;port={port}',
                   SEARCH_VERIFY_WORKER='1', SEARCH_ACCEPT_CASES=','.join(
                       'current_account_'+name for name in ('following','other_owner','missing_id',
                           'wrong_id','missing_mapping','reassigned_mapping','blocked','muted')))
        try:
            sp.run(['api/bin/php-policy-test','api/bin/search-native-callers-acceptance.php',
                    '--check-only'],env=env,cwd=ROOT,check=True,timeout=160)
            for proxy in held:
                if (len(proxy.records) != 1 or proxy.records[0].get('response_status') != 200
                        or not proxy.records[0].get('disconnected')):
                    raise RuntimeError('Expected one late worker success and client disconnect per route')
            for width, collector in collectors.items():
                if len(collector.records) != 13:
                    raise RuntimeError('Expected two mixed queries, two pages, five host, three handle and one name query')
                for record, needs_php in zip(collector.records, [False]*8 + [True,False,True,True,False]):
                    data = json.loads(base64.b64decode(record['response_base64']))
                    if record['response_status'] != 200 or data.get('accounts_php') is not needs_php:
                        raise RuntimeError(f'{width} unexpected collector fallback')
            for width, server in servers.items():
                check_responses(server.records, width)
            pairs = Path(tmp)/'search-posts.jsonl'
            captured = [json.loads(line) for line in pairs.read_text().splitlines()]
            for width in ('INTEGER','BIGINT'):
                if sorted(pair['case'] for pair in captured if pair['width'] == width) != [
                        'mixed','mixed_networks','public_post']:
                    raise RuntimeError(f'Missing rendering pairs for {width}')
            sp.run([sys.executable,'-B','api/bin/search-native-acceptance-review.py',pairs,'--require-pass'],
                   cwd=ROOT,check=True)
        except sp.CalledProcessError:
            logs=sp.run(['docker','logs',cid],capture_output=True,text=True)
            print([line for line in logs.stderr.splitlines() if 'ERROR:' in line][-3:])
            raise


if __name__ == '__main__':
    main()
