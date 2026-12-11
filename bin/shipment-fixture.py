#!/usr/bin/env python3
"""第 11 票限定的真 HTTP／PostgreSQL 驗收；只建立及清理自身隔離 schema。"""

import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import secrets
import select
import shutil
import subprocess
import tempfile
from time import monotonic, sleep
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[1]
ROUTER = ROOT / 'backend/tests/Integration/shipment-router.php'
APP = 'store-ordering-test-app-1'
DB = 'store-ordering-test-db-1'
NETWORK = 'store-ordering-test_default'
COOKIE = 'shipment11_fixture_session'
ROUTER_SHA = '558600f65edc1d8b15c65b373272cfb63d7e57a994f555390dead933d1437eb3'
PSQL = ['docker', 'exec', '-i', '--user', 'postgres', DB, 'psql', '-XqAt',
        '-v', 'ON_ERROR_STOP=1', '-d', 'store_ordering_test']


# 錯誤只帶步驟名稱，避免 subprocess 輸出包含帳密或 session。
def run(command, payload=None, seconds=45):
    # 限定子程序執行時間並收集輸出，正常時只傳回去尾端空白的 stdout。
    result = subprocess.run(command, input=payload, text=True, capture_output=True, timeout=seconds)
    # 失敗原始輸出只寫入 mkstemp 私有診斷檔，一般錯誤僅指向該檔。
    if result.returncode:
        descriptor, diagnostic = tempfile.mkstemp(prefix='shipment11-command-failure-', suffix='.log')
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(result.stdout + '\n' + result.stderr)
        raise RuntimeError(f'command failed: {command[0]} {command[1]} (exit {result.returncode}); private diagnostic={diagnostic}')
    return result.stdout.strip()


# 比對失敗僅揭露檢查標籤，保護可能含 session 或付款表單的回應。
def eq(actual, expected, label):
    if actual != expected:
        raise AssertionError(label)


# PostgreSQL 指令固定連到獨立 test DB，禁止從命令列指定其他目標。
def sql(statement):
    return run(PSQL, statement)


# 私有 runtime 檔以原子替換維持 0600，避免中斷留下半份狀態。
def private_json(path, value):
    # 以排他方式建立 0600 暫存檔，整份 JSON 寫完才替換狀態。
    temporary = path.with_suffix('.new')
    descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(descriptor, 'w') as stream:
        json.dump(value, stream, ensure_ascii=False)
    os.replace(temporary, path)


# 僅接受本工具建立的臨時目錄與識別，清理前也必須通過同一檢查。
def validate_state(state, path):
    # schema、容器與臨時目錄須來自同一個隨機識別，不接受其他既存資源。
    eq(bool(re.fullmatch(r'shipment_http_[a-f0-9]{12}', state['schema'])), True, 'schema guard')
    eq(state['container'], 'store-ordering-11-' + state['schema'][-12:], 'container guard')
    eq(state['directory'], str(path.parent), 'state directory guard')
    eq(path.parent.name, state['schema'], 'directory name guard')
    eq(path.parent.parent.resolve(), Path(tempfile.gettempdir()).resolve(), 'temporary root guard')
    # 入口與 checkout 固定，防止狀態檔將後續 HTTP 或清理導向別案。
    eq(state['origin'], 'http://127.0.0.1:8013', 'origin guard')
    eq(state['root'], str(ROOT), 'checkout guard')


# 先拒絕符號連結與非 0600 的狀態路徑，再解析並核對 fixture 識別。
def load_state(path):
    # 先核對傳入狀態路徑與私有權限，再解析並驗證工具自身識別。
    path = Path(path).absolute()
    eq(path.is_symlink(), False, 'state symlink guard')
    eq(path.stat().st_mode & 0o777, 0o600, 'state mode guard')
    state = json.loads(path.read_text())
    validate_state(state, path)
    return state, path


# 以實際容器資料核對 owner、DB、網路與 Stage 關閉，不以環境宣告代替。
def base_guard():
    # 先比對 checkout 與既有 test 容器，再核對僅 loopback 公開的應用入口。
    eq(Path.cwd().resolve(), ROOT, 'cwd guard')
    app = json.loads(run(['docker', 'inspect', APP]))[0]
    database = json.loads(run(['docker', 'inspect', DB]))[0]
    eq(app['Config']['Labels']['com.docker.compose.project.working_dir'], str(ROOT), 'compose checkout')
    eq(database['Config']['Labels']['com.docker.compose.project'], 'store-ordering-test', 'database owner')
    eq(app['HostConfig']['PortBindings'], {'8000/tcp': [{'HostIp': '127.0.0.1', 'HostPort': '8011'}]}, 'app binding')
    eq(set(app['NetworkSettings']['Networks']), {NETWORK}, 'app network')
    eq(set(database['NetworkSettings']['Networks']), {NETWORK}, 'db network')
    eq(database['HostConfig']['PortBindings'], {}, 'db private binding')
    # 容器內連線及 Stage 關閉必須相符，並由 psql 查回實際資料庫名稱。
    environment = dict(entry.split('=', 1) for entry in app['Config']['Env'])
    eq(environment['DB_DATABASE'], 'store_ordering_test', 'app database')
    eq(environment['DB_USERNAME'], 'store_ordering', 'app database role')
    eq(environment['ECPAY_STAGE_ENABLED'], 'false', 'Stage disabled')
    eq(sql('SELECT current_database()'), 'store_ordering_test', 'actual database')
    # router 原文必須符合此工具釘選的版本，避免不同 fixture 產生同名證據。
    eq(hashlib.sha256(ROUTER.read_bytes()).hexdigest(), ROUTER_SHA, 'router identity')
    return app, environment


# 既有 public 業務資料只計算摘要，不讀出或保存收件資料與付款內容。
def public_snapshot():
    # 僅對會受訂單、付款及配送影響的 public 表保存排序後摘要，供隔離檢查。
    tables = ['orders', 'payment_intents', 'shipments', 'order_history', 'stock_ledger', 'store_inventory']
    return {table: sql(f"SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text,'[]')) FROM public.{table} t")
            for table in tables}


# 比對配送驗收指定的本機來源與映像檔案，拒絕這些檔案版本不符的環境。
def source_identity(container):
    # 僅列出本配送驗收依賴的後端來源，逐檔與容器內雜湊核對。
    files = [ROOT / 'backend' / name for name in (
        'app/Orders/OrderReservation.php', 'app/Http/Controllers/OrderController.php',
        'app/Http/Responses/ShipmentData.php', 'app/Http/Responses/OrderDetailData.php', 'routes/web.php')]
    identity = {}
    for path in files:
        relative = str(path.relative_to(ROOT / 'backend'))
        expected = hashlib.sha256(path.read_bytes()).hexdigest()
        observed = run(['docker', 'exec', container, 'sha256sum', '/app/' + relative]).split()[0]
        eq(observed, expected, 'image source ' + relative)
        # 相符來源才納入後續 fixture guard 的固定識別。
        identity[relative] = expected
    return identity


# 每次驗收／重啟／清理都重查容器的精確 owner 與綁定，避免誤操作同名服務。
def fixture_guard(state):
    # 先核對原 test 基礎環境，再核對 fixture 的容器 ID、映像與 owner label。
    base_guard()
    target = json.loads(run(['docker', 'inspect', state['container']]))[0]
    eq(target['Id'], state['containerId'], 'container identity')
    eq(target['Image'], state['image'], 'fixture image')
    eq(target['Config']['Labels'].get('shipment11.schema'), state['schema'], 'fixture owner')
    eq(set(target['NetworkSettings']['Networks']), {NETWORK}, 'fixture network')
    eq(target['HostConfig']['PortBindings'], {'8000/tcp': [{'HostIp': '127.0.0.1', 'HostPort': '8013'}]}, 'fixture binding')
    # 確認專用 schema 與 Stage 設定，最後比對來源及 public 摘要。
    environment = dict(entry.split('=', 1) for entry in target['Config']['Env'])
    eq(environment['SHIPMENT_FIXTURE_SCHEMA'], state['schema'], 'fixture schema env')
    eq(environment['ECPAY_STAGE_ENABLED'], 'false', 'fixture Stage disabled')
    eq(source_identity(state['container']), state['source'], 'fixture source unchanged')
    eq(public_snapshot(), state['public'], 'public data preserved')


# 只輪詢可觀察條件且設定期限，不以任意等待假裝服務已就緒。
def wait_for(predicate, label, seconds=15):
    deadline = monotonic() + seconds
    while monotonic() < deadline:
        if predicate():
            return
        sleep(0.1)
    raise AssertionError(label)


# 使用獨立真 HTTP 連線及 cookie，避免測試框架停用 CSRF 或共用會話鎖。
class Session:
    # 從保存狀態恢復 cookie／CSRF 或建立空會話，供後續獨立 HTTP 請求使用。
    def __init__(self, saved=None):
        self.cookie = saved['cookie'] if saved else None
        self.csrf = saved['csrf'] if saved else None

    # 每次只向固定 loopback origin 發送，既不追蹤 redirect 也不外呼。
    def request(self, method, path, body=None, csrf=True):
        # 只攜帶本 Session 的 cookie，POST 且明確啟用時才加入已有 CSRF token。
        headers = {'Accept': 'application/json'}
        if self.cookie:
            headers['Cookie'] = self.cookie
        if (
            csrf
            and self.csrf
            and method == 'POST'
        ):
            headers['X-CSRF-TOKEN'] = self.csrf
        if body is not None:
            headers['Content-Type'] = 'application/json'
        # 每次請求獨立建立有期限的固定 loopback 連線，不依賴全域連線池。
        connection = http.client.HTTPConnection('127.0.0.1', 8013, timeout=35)
        try:
            connection.request(method, path, None if body is None else json.dumps(body), headers)
            response = connection.getresponse()
            response_headers = response.getheaders()
            # 只更新指定 fixture cookie，其他回應標頭仍原樣供呼叫端判斷。
            for name, value in response_headers:
                if name.lower() == 'set-cookie' and value.startswith(COOKIE + '='):
                    self.cookie = value.split(';', 1)[0]
            return response.status, response.read().decode(), dict(response_headers)
        finally:
            # 無論送出或讀回結果如何都釋放這次連線。
            connection.close()

    # HTTP 與 body 同時核對；失敗不把含付款或身分資料的本文送入一般日誌。
    def data(self, method, path, body=None, status=200):
        # 先核對 HTTP 契約再解析 JSON；有 data 包裝時才解開，保留登入回應形狀。
        code, response, _ = self.request(method, path, body)
        eq(code, status, f'{method} {path}: expected HTTP {status}, got {code}')
        decoded = json.loads(response)
        return decoded.get('data', decoded)

    # 登入限流如實等候 Retry-After 一次，不清 cache、不修改正式限制。
    def login(self, email, password, role):
        # 先從匿名會話取得 fixture cookie 與 CSRF，沿真實登入入口驗證。
        guest = self.data('GET', '/api/session')
        eq(guest['user'], None, 'guest session')
        eq(bool(self.cookie), True, 'isolated cookie')
        self.csrf = guest['csrfToken']
        code, body, headers = self.request('POST', '/api/login', {'email': email, 'password': password})
        # 僅接受一至六十秒的 Retry-After，等候一次後重送同一登入。
        if code == 429:
            retry = int(next(value for key, value in headers.items() if key.lower() == 'retry-after'))
            eq(1 <= retry <= 60, True, 'bounded Retry-After')
            print(f'Observed login rate limit; respecting Retry-After {retry}s.', flush=True)
            sleep(retry + 1)
            code, body, _ = self.request('POST', '/api/login', {'email': email, 'password': password})
        # 重送仍須成功並符合預期角色，才更新後續請求的 CSRF token。
        eq(code, 200, 'login HTTP')
        session = json.loads(body)
        session = session.get('data', session)
        eq(session['user']['role'], role, 'login role')
        self.csrf = session['csrfToken']


# 啟動只建新 schema；最小憑證從既有 app 複製入 0600 envfile。
def setup():
    # 先核對原 test 環境，再產生專屬臨時目錄與只讀 router 掛載。
    app, environment = base_guard()
    schema = 'shipment_http_' + secrets.token_hex(6)
    directory = Path(tempfile.gettempdir()) / schema
    directory.mkdir(mode=0o700)
    fixture = directory / 'fixture'
    fixture.mkdir(mode=0o755)
    shutil.copyfile(ROUTER, fixture / 'router.php')
    os.chmod(fixture / 'router.php', 0o644)
    # 建立包含原 public 摘要、映像與來源雜湊的 owner 狀態，供清理及重查使用。
    state = {'schema': schema, 'container': 'store-ordering-11-' + schema[-12:],
             'directory': str(directory), 'origin': 'http://127.0.0.1:8013', 'root': str(ROOT),
             'image': app['Image'], 'public': public_snapshot(), 'source': source_identity(APP)}
    path = directory / 'state.json'
    validate_state(state, path)
    # 合成帳號另存私有檔；容器環境僅複製允許的應用及資料庫設定。
    accounts = {name + '@example.test': secrets.token_hex(18)
                for name in ('hq', 'taipei', 'taichung', 'customer1', 'customer2')}
    private_json(directory / 'accounts.json', accounts)
    allowed = ('APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD')
    settings = {key: environment[key] for key in allowed}
    settings.update(APP_ENV='local', APP_DEBUG='false', APP_URL=state['origin'],
                    SESSION_DRIVER='database', SESSION_COOKIE=COOKIE, CACHE_STORE='database',
                    LOG_CHANNEL='stderr', ECPAY_STAGE_ENABLED='false', PHP_CLI_SERVER_WORKERS='4',
                    SHIPMENT_FIXTURE_SCHEMA=schema)
    # 以 0600 排他建立 envfile，避免把既有憑證落入公開檔。
    envfile = directory / 'app.env'
    descriptor = os.open(envfile, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(descriptor, 'w') as stream:
        stream.write(''.join(key + '=' + value + '\n' for key, value in settings.items()))
    # schema 的名稱已驗過，建立前必須確定不存在，絕不覆用 public 或既有 fixture。
    eq(sql(f"SELECT count(*) FROM pg_namespace WHERE nspname='{schema}'"), '0', 'unique schema')
    # 建立資源前先保存可追溯 owner，即使 docker run 失敗也能找回自己的資源。
    private_json(path, state)
    created_schema = False
    try:
        # 新建 schema 成功後才記為可清理資源，容器綁定獨立 port 與有限配額。
        sql(f'CREATE SCHEMA {schema} AUTHORIZATION store_ordering')
        created_schema = True
        container_id = run(['docker', 'run', '-d', '--name', state['container'], '--init',
                            '--label', 'shipment11.schema=' + schema, '--network', NETWORK,
                            '--cpus', '0.5', '--memory', '512m', '--env-file', str(envfile),
                            '-p', '127.0.0.1:8013:8000', '--mount', f'type=bind,src={fixture},dst=/fixture,readonly',
                            state['image'], 'php', '-S', '0.0.0.0:8000', '-t', '/app/public', '/fixture/router.php'])
        state['containerId'] = container_id
        private_json(path, state)
        # 只在 fixture router 的 schema 內遷移，再用合成帳號初始化該環境。
        run(['docker', 'exec', state['container'], 'php', '/fixture/router.php', 'migrate', '--force'])
        # stdin 傳入容器私有檔，不將密碼放入 Docker argv、router mount 或證據。
        run(['docker', 'exec', '-i', state['container'], 'sh', '-eu', '-c',
             'umask 077; cat > /tmp/shipment11-accounts.json'], json.dumps(accounts))
        run(['docker', 'exec', state['container'], 'php', '/fixture/router.php',
             'store-ordering:seed-demo', '/tmp/shipment11-accounts.json'])
        run(['docker', 'exec', state['container'], 'rm', '/tmp/shipment11-accounts.json'])
        # 建立完成後重新比對歸屬與 public，並從實際 HTTP 入口確認匿名就緒。
        fixture_guard(state)
        eq(Session().data('GET', '/api/session')['user'], None, 'real HTTP readiness')
    # 失敗時只嘗試回收本次 owner 資源；清理也失敗則同時保留兩個診斷與狀態路徑。
    except BaseException as primary:
        try:
            failed_setup_cleanup(state, path, created_schema)
        except BaseException as secondary:
            raise RuntimeError(f'SETUP FAILED: {primary}; CLEANUP FAILED: {secondary}; retained state={path}') from primary
        raise
    print(f'SETUP PASS schema={schema} container={container_id} image={state["image"]}', flush=True)
    print(f'STATE={path}', flush=True)


# setup 失敗只回收本次已驗證的新資源；遇 owner 不明就保留原狀及診斷。
def failed_setup_cleanup(state, path, created_schema):
    # 清理也先重驗狀態、test 環境與原 public，不能只相信 setup 的記憶體資料。
    validate_state(state, path)
    base_guard()
    eq(public_snapshot(), state['public'], 'failed setup public unchanged')
    probe = subprocess.run(['docker', 'inspect', state['container']], capture_output=True, text=True, timeout=20)
    # 容器存在時比對 label、映像、schema 及精確名稱，全部相符才移除。
    if probe.returncode == 0:
        target = json.loads(probe.stdout)[0]
        environment = dict(entry.split('=', 1) for entry in target['Config']['Env'])
        eq(target['Config']['Labels'].get('shipment11.schema'), state['schema'], 'failed setup container owner')
        eq(target['Image'], state['image'], 'failed setup image')
        eq(environment['SHIPMENT_FIXTURE_SCHEMA'], state['schema'], 'failed setup schema')
        eq(target['Name'], '/' + state['container'], 'failed setup exact name')
        run(['docker', 'rm', '-f', target['Id']])
    else:
        # 只接受明確不存在；daemon 或權限錯誤不可當成已清理。
        eq('No such object:' in probe.stderr, True, 'failed setup inspect availability')
    # 僅回收本次已建立且 owner 為服務角色的 schema，不猜測失敗步驟是否完成。
    if created_schema:
        owner = sql(f"SELECT pg_get_userbyid(nspowner) FROM pg_namespace WHERE nspname='{state['schema']}'")
        eq(owner, 'store_ordering', 'failed setup schema owner')
        sql('DROP SCHEMA ' + state['schema'] + ' CASCADE')
    # 確認 schema 已消失且 public 摘要相同後，才刪除本次臨時檔。
    eq(sql(f"SELECT count(*) FROM pg_namespace WHERE nspname='{state['schema']}'"), '0', 'failed setup no schema orphan')
    eq(public_snapshot(), state['public'], 'failed setup public retained')
    shutil.rmtree(path.parent)
    print(f'SETUP FAILURE CLEANUP PASS schema={state["schema"]}; owned resources removed, public preserved.', flush=True)


# 正式 API 建單及 checkout，供應商 map 只替同一交易決定合成查詢結果。
def create_order(buyer, state, result=None):
    # 訂單及合成收件資料由正式顧客 API 建立，不直接插入業務表。
    order = buyer.data('POST', '/api/orders', {
        'operationKey': str(uuid4()), 'items': [{'productId': 1, 'quantity': 1}],
        'recipient': {'name': '物流驗收合成收件人', 'address': '測試市配送示範路十一號'}}, 201)
    # 需要付款結果時先啟動同一訂單的 checkout，再將該原交易編號交給 provider 替身。
    if result is not None:
        url = f'/api/orders/{order["id"]}'
        checkout = buyer.data('POST', url + '/ecpay/checkout', {})
        trade = sql(f'SELECT merchant_trade_no FROM {state["schema"]}.payment_intents WHERE order_id={order["id"]}')
        provider_path = Path(state['directory']) / 'fixture' / 'provider.json'
        # 保留其他交易的合成結果，只新增本單結果，供正式 query 路徑查證。
        config = json.loads(provider_path.read_text()) if provider_path.exists() else {'results': {}}
        config['results'][trade] = result
        provider_path.write_text(json.dumps(config))
        os.chmod(provider_path, 0o644)
        # 以正式查單入口套用替身結果，核對 checkout 與訂單終局。
        order = buyer.data('POST', url + '/ecpay/query', {})
        eq(checkout['status'], 'processing', 'checkout state')
        eq(order['status'], 'processing' if result == 'pending' else result, 'provider result')
    return order


# 配送前後對照原付款、訂單及庫存紀錄，只允許原 shipment 的節點前進。
def business_snapshot(state, order_id):
    # 限定 fixture schema，按訂單識別保存配送不得變動的付款、商品、歷程及庫存基準。
    schema = state['schema']
    result = {}
    for table in ('orders', 'payment_intents', 'order_items', 'order_history', 'stock_ledger'):
        key = 'id' if table == 'orders' else 'order_id'
        result[table] = sql(f"SELECT COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text,'[]') FROM {schema}.{table} t WHERE {key}={order_id}")
    # 庫存另保存全部店別品項，讓跨單或跨店的額外扣庫也會被發現。
    result['stock'] = sql(f'SELECT store_id,product_id,on_hand FROM {schema}.store_inventory ORDER BY store_id,product_id')
    return result


# 用實際門市鎖建立兩個 HTTP worker 重疊；檢查精確 schema 的等待查詢。
def concurrent_transition(state, sessions, order, operations):
    # 以獨立 psql 交易持有該單門市列鎖，讓兩個真 HTTP 操作可被觀察到重疊。
    schema = state['schema']
    lock = subprocess.Popen(PSQL, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    try:
        # 鎖交易設閒置期限，並核對回傳店別確實表示已取得目標鎖。
        lock.stdin.write("SET idle_in_transaction_session_timeout='25s';\nBEGIN;\n"
                         f'SELECT id FROM {schema}.stores WHERE id={order["storeId"]} FOR UPDATE;\n')
        lock.stdin.flush()
        eq(bool(select.select([lock.stdout], [], [], 5)[0]), True, 'store lock response')
        eq(lock.stdout.readline().strip(), str(order['storeId']), 'store lock acquired')
        with ThreadPoolExecutor(max_workers=2) as executor:
            futures = []
            try:
                # search_path 由 router 設定，pg_locks relation OID 限定本 schema stores。
                waiting = f"""SELECT count(DISTINCT a.pid) FROM pg_stat_activity a
                    JOIN pg_locks l ON l.pid=a.pid AND l.relation='{schema}.stores'::regclass
                    WHERE a.datname=current_database() AND a.usename='store_ordering'
                    AND a.wait_event_type='Lock' AND a.query ILIKE '%from "stores"%'
                    AND a.query ILIKE '%FOR NO KEY UPDATE%'"""
                # builtin server 可能先接受兩條連線到同 worker；先觀察第一個被鎖住再送第二個。
                for index, (session, operation) in enumerate(zip(sessions, operations), start=1):
                    futures.append(executor.submit(session.request, 'POST',
                                                   f'/api/orders/{order["id"]}/shipment/{operation}', {}))
                    # 短輪詢只計本 schema 等鎖 worker；第一個到達後才送第二個，逐步觀察獨立 worker 的進入。
                    wait_for(lambda: sql(waiting) == str(index), f'{index} real HTTP workers reached fixture store lock')
                # 兩個 worker 都在同一門市鎖等待，才認定這次真 HTTP 有交錯。
                wait_for(lambda: sql(waiting) == '2', 'two real HTTP workers overlap on fixture store lock')
                print(f'OVERLAP PASS operations={"+".join(operations)} two independent HTTP sessions waiting.', flush=True)
            finally:
                # 觀察完成或失敗都先釋放測試鎖，避免等 HTTP Future 時形成 fixture 自己的等待。
                lock.communicate('ROLLBACK;\n', timeout=8)
                lock = None
            # 鎖釋放後收回兩個 HTTP 結果，由上層檢查合法序列化結果。
            return [future.result() for future in futures]
    finally:
        # 內層尚未釋放的例外路徑也回滾，避免把測試鎖遺留在資料庫。
        if lock is not None:
            lock.communicate('ROLLBACK;\n', timeout=8)


# 配送歷程要求固定節點、UTC 微秒格式及原 shipment 識別不變。
def assert_shipment(state, order_id, detail, expected):
    # 原訂單與配送目前節點必須一致，再核對完整固定節點序列。
    eq(detail['id'], order_id, 'same order id')
    eq(detail['shipment']['status'], expected[-1], 'shipment current status')
    history = detail['shipment']['history']
    eq([node['status'] for node in history], expected, 'one node per shipment transition')
    # 每個節點都檢查 UTC 微秒格式與整體時間順序，資料庫仍只能有同一張配送單。
    for node in history:
        eq(bool(re.fullmatch(r'\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z', node['occurredAt'])), True, 'UTC microseconds')
    eq([node['occurredAt'] for node in history], sorted(node['occurredAt'] for node in history), 'ordered timestamps')
    eq(sql(f'SELECT count(*) FROM {state["schema"]}.shipments WHERE order_id={order_id}'), '1', 'single shipment row')


# 完整案例由真實登入與 HTTP API 產生；不直接修改業務狀態來製造成功。
def verify(state, path):
    # 驗收前先重驗隔離環境，再為各角色建立獨立登入會話。
    fixture_guard(state)
    accounts = json.loads((path.parent / 'accounts.json').read_text())
    sessions = {}
    roles = {'customer1': 'customer', 'customer2': 'customer', 'hq': 'headquarters',
             'taipei': 'staff', 'taichung': 'staff'}
    for name, role in roles.items():
        session = Session()
        session.login(name + '@example.test', accounts[name + '@example.test'], role)
        sessions[name] = session
    buyer, hq = sessions['customer1'], sessions['hq']
    # 先覆蓋未付款／待確認／取消／失敗，並確認拒絕無額外 shipment 或庫存效果。
    for result in (None, 'pending', 'failed'):
        order = create_order(buyer, state, result)
        url = f'/api/orders/{order["id"]}'
        for status in ([order['status'], 'cancelled'] if result is None else [order['status']]):
            if status == 'cancelled':
                buyer.data('POST', url + '/cancel', {})
            before = business_snapshot(state, order['id'])
            for operation in ('ship', 'deliver'):
                conflict = hq.data('POST', url + '/shipment/' + operation, {}, 409)
                eq(conflict['code'], 'ORDER_STATE_CONFLICT', 'nonpaid conflict code')
            eq(business_snapshot(state, order['id']), before, 'nonpaid no business effects')
            eq(sql(f'SELECT count(*) FROM {state["schema"]}.shipments WHERE order_id={order["id"]}'), '0', 'nonpaid no shipment')
        print(f'NONPAID PASS state={"awaiting_payment+cancelled" if result is None else order["status"]}', flush=True)
    # 另建已付款訂單並保存業務快照，驗證配送不得跳過待出貨節點。
    order = create_order(buyer, state, 'paid')
    order_id = order['id']
    url = f'/api/orders/{order_id}'
    before = business_snapshot(state, order_id)
    initial_shipment = sql(f'SELECT order_id,created_at FROM {state["schema"]}.shipments WHERE order_id={order_id}')
    assert_shipment(state, order_id, order, ['pending'])
    eq(hq.data('POST', url + '/shipment/deliver', {}, 409)['code'], 'ORDER_STATE_CONFLICT', 'cannot skip shipped')
    # customer 與 staff 逐一驗證兩個寫入入口，匿名同時覆蓋 CSRF 與 auth。
    for name in ('customer1', 'customer2', 'taipei', 'taichung'):
        for operation in ('ship', 'deliver'):
            sessions[name].data('POST', url + '/shipment/' + operation, {}, 403)
    guest = Session()
    guest.csrf = guest.data('GET', '/api/session')['csrfToken']
    for operation in ('ship', 'deliver'):
        eq(hq.request('POST', url + '/shipment/' + operation, {}, csrf=False)[0], 419, 'CSRF guarded')
        eq(guest.request('POST', url + '/shipment/' + operation, {}, csrf=False)[0], 419, 'guest CSRF guarded')
        guest.data('POST', url + '/shipment/' + operation, {}, 401)
    # 不存在、非本人與跨店回應須一致，同店店員仍可讀取詳情。
    missing = sessions['customer2'].data('GET', '/api/orders/9007199254740991', status=404)
    eq(sessions['customer2'].data('GET', url, status=404), missing, 'owner missing equivalence')
    eq(sessions['taichung'].data('GET', url, status=404), missing, 'cross-store missing equivalence')
    eq(sessions['taipei'].data('GET', url), buyer.data('GET', url), 'same-store staff detail')
    # 兩個寫入入口都核對零值、超出安全整數及不存在的 ID，不以其中一個入口代表全部。
    for invalid in ('0', '9007199254740992', '9007199254740991'):
        for operation in ('ship', 'deliver'):
            hq.data('POST', f'/api/orders/{invalid}/shipment/{operation}', {}, 404)
    # 拒絕操作後同時回查資料庫與顧客詳情，確認沒有額外業務效果或節點。
    eq(business_snapshot(state, order_id), before, 'permission/CSRF guards no business effects')
    eq(buyer.data('GET', url)['shipment'], order['shipment'], 'guards preserve pending node')
    print('GUARDS PASS ownership/store isolation; customer/staff403; anonymous401/419; CSRF419; safe IDs404.', flush=True)
    # 第六次登入尊重來源限流；兩個 HQ session 不能共用 cookie。
    second = Session()
    second.login('hq@example.test', accounts['hq@example.test'], 'headquarters')
    eq(hq.cookie != second.cookie, True, 'independent HQ sessions')
    # 相同操作以兩個獨立總部會話併行，兩個回應都須反映唯一合法節點序列。
    for operation, statuses in (('ship', ['pending', 'shipped']), ('deliver', ['pending', 'shipped', 'delivered'])):
        results = concurrent_transition(state, [hq, second], order, [operation, operation])
        for code, body, _ in results:
            eq(code, 200, 'concurrent duplicate success')
            assert_shipment(state, order_id, json.loads(body)['data'], statuses)
        current = buyer.data('GET', url)
        eq(hq.data('POST', url + '/shipment/' + operation, {}), current, 'duplicate HTTP readback')
        eq(business_snapshot(state, order_id), before, 'shipment no second stock/payment/order effects')
    # 已送達後的延遲出貨及重複送達都回同一詳情，原配送識別與付款保持不變。
    delivered = buyer.data('GET', url)
    eq(hq.data('POST', url + '/shipment/ship', {}), delivered, 'delayed ship preserves delivered')
    eq(hq.data('POST', url + '/shipment/deliver', {}), delivered, 'duplicate deliver stable')
    eq(sql(f'SELECT order_id,created_at FROM {state["schema"]}.shipments WHERE order_id={order_id}'), initial_shipment, 'original shipment identity/time')
    eq(delivered['recipient'], order['recipient'], 'recipient preserved')
    eq(delivered['payment'], order['payment'], 'payment identity preserved')
    print('DELIVERY PASS original order/recipient/payment; one original shipment; stock/order histories unchanged.', flush=True)
    # 混合操作允許 deliver 先到而衝突，最終仍由合法順序收斂到 delivered。
    mixed = create_order(buyer, state, 'paid')
    mixed_before = business_snapshot(state, mixed['id'])
    results = concurrent_transition(state, [hq, second], mixed, ['ship', 'deliver'])
    eq(results[0][0], 200, 'mixed ship success')
    eq(results[1][0] in (200, 409), True, 'mixed deliver legal response')
    # 混合競爭若送達先到就核對衝突碼，再沿合法次序補到最終送達。
    if results[1][0] == 409:
        eq(json.loads(results[1][1])['code'], 'ORDER_STATE_CONFLICT', 'mixed conflict code')
    final = hq.data('POST', f'/api/orders/{mixed["id"]}/shipment/deliver', {})
    assert_shipment(state, mixed['id'], final, ['pending', 'shipped', 'delivered'])
    eq(business_snapshot(state, mixed['id']), mixed_before, 'mixed no additional business effects')
    print('MIXED RACE PASS legal serialized outcome converged to delivered.', flush=True)
    # restart 基準須在所有驗收寫入完成後建立；混合競爭的另一筆合法付款已扣除一次庫存。
    state['restart'] = {'order': delivered, 'session': {'cookie': buyer.cookie, 'csrf': buyer.csrf},
                        'business': business_snapshot(state, order_id)}
    # 將原會話、訂單及驗收後業務快照保存為重啟基準，再確認 public 未受影響。
    private_json(path, state)
    fixture_guard(state)
    print('HTTP ACCEPTANCE PASS (expired state remains covered by backend suite; no fixture clock seam).', flush=True)


# 正常 restart 不刪 schema，使用同一 session／order 回查持久資料。
def restart_check(state, path):
    # 先重驗 fixture 歸屬，並要求已保存 verify 的重啟基準，再恢復原會話。
    fixture_guard(state)
    eq('restart' in state, True, 'verify prerequisite')
    session = Session(state['restart']['session'])
    order = state['restart']['order']
    # 沿專案正常入口重啟 PostgreSQL 與既有 test services，不能只重啟前端程序。
    run([str(ROOT / 'bin/local'), 'test', 'restart'], seconds=120)
    run(['docker', 'restart', state['container']])
    # 以固定容器內的 listener 輪詢就緒；這個回呼不代表業務資料已驗證。
    wait_for(lambda: run(['docker', 'exec', state['container'], 'php', '-r',
                         '$s=@fsockopen("127.0.0.1",8000); echo (int)is_resource($s);']) == '1', 'restart listener')
    # listener 就緒後仍從原顧客 HTTP 與資料庫快照核對持久化，最後再驗隔離。
    eq(session.data('GET', f'/api/orders/{order["id"]}'), order, 'same session/order/history after restart')
    eq(business_snapshot(state, order['id']), state['restart']['business'], 'restart retained business data')
    fixture_guard(state)
    print(f'RESTART PASS bin/local test restart + fixture restart; same session/order id={order["id"]}; original delivery history persisted.', flush=True)


# 清理只停止精確 fixture 容器並刪該 schema，保留其他 test 與 public 資料。
def cleanup(state, path):
    # 刪除前先重驗精確容器、來源與 public；通過才移除 owned 容器與 schema。
    fixture_guard(state)
    run(['docker', 'rm', '-f', state['container']])
    sql('DROP SCHEMA ' + state['schema'] + ' CASCADE')
    # 資料清理後確認 public 摘要不變，再移除包含合成憑證的臨時目錄。
    eq(public_snapshot(), state['public'], 'cleanup public preserved')
    shutil.rmtree(path.parent)
    print('CLEANUP PASS only owned container/schema/private runtime removed; public preserved.', flush=True)


# 不接觸 Docker 的拒絕案例，確保錯誤目標在寫入前被擋住。
def guard_self_check():
    # 合成一組合法 owner 狀態，再逐欄替換成不允許的目標。
    schema = 'shipment_http_012345abcdef'
    path = Path(tempfile.gettempdir()) / schema / 'state.json'
    state = {'schema': schema, 'container': 'store-ordering-11-012345abcdef',
             'directory': str(path.parent), 'origin': 'http://127.0.0.1:8013', 'root': str(ROOT)}
    validate_state(state, path)
    # 每個錯誤目標都應在純狀態驗證中被拒絕，不啟動 Docker 或連線資料庫。
    for key, invalid in (('schema', 'public'), ('container', APP), ('origin', 'http://127.0.0.1:8011'),
                         ('directory', '/tmp'), ('root', '/')):
        try:
            validate_state(state | {key: invalid}, path)
        except AssertionError:
            continue
        # 沒有拋出預期拒絕即表示 guard 失效，不能把該案例視為成功。
        raise AssertionError('guard accepted invalid ' + key)
    print('GUARD PASS valid target accepted; wrong schema/container/origin/directory/checkout rejected before writes.')


# CLI 明確分派生命週期動作；既有 fixture 操作須帶狀態檔，避免隱式選取目標。
def main():
    # 動作明確分成純 guard 自測、新建及既有狀態操作，避免隱式啟動或清理。
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['setup', 'verify', 'restart-check', 'cleanup', 'guard-self-check'])
    parser.add_argument('state', nargs='?')
    arguments = parser.parse_args()
    # 只有 setup 不接受既有 state；其餘寫入動作都先讀取並核對私有狀態。
    if arguments.action == 'guard-self-check':
        guard_self_check()
    elif arguments.action == 'setup':
        eq(arguments.state, None, 'setup takes no existing state')
        setup()
    else:
        if not arguments.state:
            parser.error('state path required')
        state, path = load_state(arguments.state)
        {'verify': verify, 'restart-check': restart_check, 'cleanup': cleanup}[arguments.action](state, path)


if __name__ == '__main__':
    main()
