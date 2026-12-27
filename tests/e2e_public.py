#!/usr/bin/env python3
"""
Batería de extremo a extremo de RAD MCP por la URL PÚBLICA de una instalación real (proxy, TLS, túnel...).

Solo usa la librería estándar. Los tokens se pasan por la variable de entorno E2E_TOKENS (JSON), nunca por argumentos:
  {"rw": "<token admin rad.read rad.write rad.dev>", "ro": "<rad.read>", "nodev": "<rad.read rad.write>",
   "usr": "<token de un usuario sin admin, rad.read rad.write>", "burst": "<token de un usuario para el límite por minuto>"}
Solo "rw" es obligatorio; las pruebas de los demás se saltan si falta su token.

  E2E_TOKENS='{...}' python3 -I e2e_public.py --url https://rad.example.com [--write] [--demo] [--burst]

Sin --write NO escribe nada (sirve para producción), salvo el registro de un cliente OAuth de prueba (nombre "e2e-...")
si se pasa --dcr. Con --write crea tablas y módulos PRUEBAMCP_e2e* que hay que borrar después (los lista al final).
"""
import argparse, collections, json, os, re, secrets, statistics, sys, threading, time, urllib.error, urllib.parse, urllib.request
from concurrent.futures import ThreadPoolExecutor

A = argparse.ArgumentParser()
A.add_argument('--url', required=True)
A.add_argument('--write', action='store_true', help='pruebas de escritura y generador (NO en producción)')
A.add_argument('--demo', action='store_true', help='hooks del módulo de ejemplo DEMO/DEMO_proyectos')
A.add_argument('--burst', action='store_true', help='superar el límite de llamadas por minuto con el token "burst"')
A.add_argument('--dcr', action='store_true', help='registrar clientes OAuth de prueba')
A.add_argument('--max-modules', type=int, default=200)
A.add_argument('--per-minute', type=int, default=90, help='ritmo máximo por token (el MCP limita por usuario)')
A.add_argument('--verbose', action='store_true')
O = A.parse_args()
BASE = O.url.rstrip('/')
EP = BASE + '/modules/mcp/mcp.php'
TOK = json.loads(os.environ.get('E2E_TOKENS', '{}'))
if 'rw' not in TOK: sys.exit('Falta E2E_TOKENS con al menos "rw".')
RUN = secrets.token_hex(2)
RES, LAT, WARN, CREATED = [], [], [], []
UA = 'rad-mcp-e2e/1.0'


def ck(name, cond, info=''):
    RES.append((name, bool(cond)))
    if not cond or O.verbose: print(('  OK    ' if cond else '  FALLO ') + name + ('' if cond else '  -> ' + str(info)[:400]))
    return bool(cond)


def warn(msg):
    WARN.append(msg); print('  AVISO ' + msg)


def section(t): print('\n== ' + t)


def http(method, url, body=None, headers=None, timeout=60):
    h = {'User-Agent': UA}
    h.update(headers or {})
    data = body if isinstance(body, (bytes, type(None))) else body.encode()
    req = urllib.request.Request(url, data=data, headers=h, method=method)
    t0 = time.time()
    try:
        r = urllib.request.urlopen(req, timeout=timeout); st, hd, b = r.status, dict(r.headers), r.read()
    except urllib.error.HTTPError as e:
        st, hd, b = e.code, dict(e.headers), e.read()
    return st, {k.lower(): v for k, v in hd.items()}, b.decode('utf-8', 'replace'), time.time() - t0


PACE, PLOCK = collections.defaultdict(collections.deque), threading.Lock()


def pace(tok):
    # Sin pasar del límite por minuto del MCP (es por usuario; varios tokens del mismo usuario lo comparten).
    if not tok or tok == TOK.get('burst'): return
    key = USER_OF.get(tok, tok)
    while True:
        with PLOCK:
            q = PACE[key]; now = time.time()
            while q and now - q[0] > 61: q.popleft()
            if len(q) < O.per_minute: q.append(now); return
            wait = 61 - (now - q[0])
        time.sleep(max(wait, 0.2))


USER_OF = {}


def rpc(tok, method, params=None, id_=1, raw=None, extra=None):
    pace(tok)
    hd = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-06-18'}
    if tok: hd['Authorization'] = 'Bearer ' + tok
    hd.update(extra or {})
    body = raw if raw is not None else json.dumps({'jsonrpc': '2.0', 'id': id_, 'method': method, 'params': params or {}})
    st, h, b, dt = http('POST', EP, body, hd)
    LAT.append(dt)
    try: d = json.loads(b) if b.strip() else None
    except ValueError:
        m = re.search(r'^data: (.*)$', b, re.M); d = json.loads(m.group(1)) if m else {'_raw': b[:300]}
    return st, h, d


def tool(tok, name, args=None):
    st, h, d = rpc(tok, 'tools/call', {'name': name, 'arguments': args or {}})
    if isinstance(d, dict) and isinstance(d.get('error'), dict):
        return False, None, '[%s] %s' % (d['error'].get('code'), d['error'].get('message'))
    if not isinstance(d, dict) or 'result' not in d:
        return False, None, json.dumps(d)[:300] if d else 'HTTP %s' % st
    r = d['result']
    txt = ''.join(c.get('text', '') for c in r.get('content') or [] if isinstance(c, dict))
    return (not r.get('isError')), r.get('structuredContent'), txt


T = lambda k: TOK.get(k)
RW = T('rw')

# ---------------------------------------------------------------------------------------------------------------
section('1. Transporte y protocolo (por %s)' % BASE)
st, h, d = rpc(None, 'initialize')
ck('sin token: 401', st == 401, st)
wa = h.get('www-authenticate', '')
ck('sin token: WWW-Authenticate Bearer con resource_metadata', wa.startswith('Bearer') and 'resource_metadata=' in wa, wa)
st, h, d = rpc('radmcp_pat_' + secrets.token_urlsafe(32), 'initialize'); ck('token inventado: 401', st == 401, st)
st, h, d = rpc('x' * 5000, 'initialize'); ck('token enorme: 401 sin error del servidor', st == 401, st)
st, h, b, _ = http('GET', EP, None, {'Authorization': 'Bearer ' + RW, 'Accept': 'text/event-stream'})
ck('GET al endpoint (sin SSE): 405', st == 405, st)
st, h, d = rpc(RW, 'initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 'e2e', 'version': '1'}})
ok = st == 200 and isinstance(d, dict) and 'result' in d
ck('initialize 200', ok, d)
if ok:
    R = d['result']
    ck('initialize: serverInfo y versión', R.get('serverInfo', {}).get('name') == 'rad-mcp' and R['serverInfo'].get('version'), R.get('serverInfo'))
    ck('initialize: protocolVersion', bool(R.get('protocolVersion')), R.get('protocolVersion'))
    ck('initialize: capacidad tools', 'tools' in R.get('capabilities', {}), R.get('capabilities'))
    ck('initialize: instrucciones para el modelo', len(R.get('instructions', '')) > 50)
    print('  versión del servidor:', R['serverInfo'].get('version'), '| título:', R['serverInfo'].get('title'))
ck('respuesta JSON', 'json' in h.get('content-type', ''), h.get('content-type'))
ck('sin cabecera X-Powered-By', 'x-powered-by' not in h, h.get('x-powered-by'))
st, h, d = rpc(RW, None, raw=json.dumps({'jsonrpc': '2.0', 'method': 'notifications/initialized'}))
ck('notificación: 202 sin cuerpo', st in (200, 202, 204) and not (isinstance(d, dict) and 'result' in d), (st, d))
st, h, d = rpc(RW, 'ping'); ck('ping', st == 200 and isinstance(d, dict) and 'result' in d, d)
st, h, d = rpc(RW, 'metodo/inventado'); ck('método desconocido: -32601', isinstance(d, dict) and d.get('error', {}).get('code') == -32601, d)
st, h, d = rpc(RW, None, raw='{"jsonrpc":"2.0","id":1,"method":'); ck('JSON roto: -32700', isinstance(d, dict) and d.get('error', {}).get('code') == -32700, (st, d))
st, h, d = rpc(RW, None, raw='[]'); ck('lote vacío: error', isinstance(d, dict) and 'error' in d or st >= 400, (st, d))
st, h, d = rpc(RW, 'tools/call', {'name': 'herramienta_inventada', 'arguments': {}})
ck('herramienta desconocida: error', isinstance(d, dict) and ('error' in d or d.get('result', {}).get('isError')), d)
ok, s, t = tool(RW, 'search', {'module': 12345678}); ck('módulo inexistente: error limpio', not ok and 'Traceback' not in t and '/var/' not in t, t)
ok, s, t = tool(RW, 'search', {'limit': 'mucho'}); ck('argumentos de tipo erróneo: error', not ok, t)

st, h, d = rpc(RW, 'tools/list'); tools_rw = [x['name'] for x in d['result']['tools']] if st == 200 else []
ck('tools/list (rw+dev): 19 herramientas', len(tools_rw) == 19, tools_rw)
ck('cada herramienta tiene inputSchema y descripción', all(x.get('inputSchema', {}).get('type') == 'object' and x.get('description') for x in d['result']['tools']))
ck('anotaciones readOnlyHint en las de lectura', all((x.get('annotations') or {}).get('readOnlyHint') for x in d['result']['tools'] if x['name'] in ('search', 'get_record', 'whoami')),
   [(x['name'], x.get('annotations')) for x in d['result']['tools'] if x['name'] in ('search', 'whoami')])
if T('ro'):
    st, h, d = rpc(T('ro'), 'tools/list'); n = [x['name'] for x in d['result']['tools']]
    ck('token solo lectura: sin herramientas de escritura ni dev', not any(x in n for x in ('create_record', 'update_record', 'delete_record')) and not any(x.startswith('dev_') for x in n), n)
if T('nodev'):
    st, h, d = rpc(T('nodev'), 'tools/list'); n = [x['name'] for x in d['result']['tools']]
    ck('token sin rad.dev: escritura sí, dev_* no', 'create_record' in n and not any(x.startswith('dev_') for x in n), n)

ok, me, t = tool(RW, 'whoami'); ck('whoami', ok and me.get('usuario'), t)
for _k, _t in TOK.items():
    if _k == 'burst': continue
    _ok, _w, _x = tool(_t, 'whoami')
    if _ok: USER_OF[_t] = _w['usuario']
if ok: print('  usuario:', me['usuario'], '| perfiles:', me.get('perfiles'), '| scope:', me['token']['scope'])
ck('whoami: URL de RAD en https', ok and str(me.get('rad', '')).startswith('https://'), me and me.get('rad'))

# ---------------------------------------------------------------------------------------------------------------
section('2. Descubrimiento OAuth')
m = re.search(r'resource_metadata="([^"]+)"', wa)
prm = m.group(1) if m else ''
ck('resource_metadata en https y en el mismo dominio', prm.startswith(BASE + '/'), prm)
asm = {}
if prm:
    st, h, b, _ = http('GET', prm)
    ok = st == 200
    pr = json.loads(b) if ok else {}
    ck('metadatos del recurso (RFC 9728)', ok and pr.get('resource') == EP and pr.get('authorization_servers'), (st, b[:200]))
    if ok:
        ck('scopes anunciados', set(pr.get('scopes_supported', [])) >= {'rad.read', 'rad.write'}, pr.get('scopes_supported'))
        iss = pr['authorization_servers'][0]
        st, h, b, _ = http('GET', iss.rstrip('/') + '/.well-known/oauth-authorization-server')
        if st != 200:
            p = urllib.parse.urlsplit(iss); st, h, b, _ = http('GET', '%s://%s/.well-known/oauth-authorization-server%s' % (p.scheme, p.netloc, p.path))
        asm = json.loads(b) if st == 200 else {}
        ck('metadatos del servidor de autorización (RFC 8414)', st == 200 and asm.get('issuer') == iss, (st, b[:200]))
        ck('todos los endpoints en https', all(str(asm.get(k, 'https://')).startswith('https://') for k in ('authorization_endpoint', 'token_endpoint', 'registration_endpoint', 'revocation_endpoint')), asm)
        ck('PKCE solo S256', asm.get('code_challenge_methods_supported') == ['S256'], asm.get('code_challenge_methods_supported'))
        ck('grant types code + refresh', set(asm.get('grant_types_supported', [])) >= {'authorization_code', 'refresh_token'}, asm.get('grant_types_supported'))
if asm.get('token_endpoint'):
    st, h, b, _ = http('POST', asm['token_endpoint'], urllib.parse.urlencode({'grant_type': 'authorization_code', 'code': 'falso', 'code_verifier': 'x' * 50, 'client_id': 'nadie', 'redirect_uri': 'https://claude.ai/api/mcp/auth_callback'}), {'Content-Type': 'application/x-www-form-urlencoded'})
    ck('token con código falso: 400 invalid_grant/invalid_client', st in (400, 401) and re.search('invalid_(grant|client)', b), (st, b[:200]))
    st, h, b, _ = http('POST', asm['token_endpoint'], urllib.parse.urlencode({'grant_type': 'refresh_token', 'refresh_token': 'falso', 'client_id': 'nadie'}), {'Content-Type': 'application/x-www-form-urlencoded'})
    ck('refresh falso: rechazado', st in (400, 401), (st, b[:200]))
    st, h, b, _ = http('POST', asm['token_endpoint'], urllib.parse.urlencode({'grant_type': 'password', 'username': 'admin', 'password': 'x'}), {'Content-Type': 'application/x-www-form-urlencoded'})
    ck('grant password: no admitido', st == 400 and 'unsupported_grant_type' in b or st in (400, 401), (st, b[:200]))
if asm.get('authorization_endpoint'):
    q = urllib.parse.urlencode({'response_type': 'code', 'client_id': 'no-existe', 'redirect_uri': 'https://evil.example/cb', 'code_challenge': 'x' * 43, 'code_challenge_method': 'S256', 'state': 's'})
    st, h, b, _ = http('GET', asm['authorization_endpoint'] + '?' + q)
    ck('authorize con cliente desconocido: no redirige a la URI del atacante', 'evil.example' not in h.get('location', ''), (st, h.get('location')))
if asm.get('revocation_endpoint'):
    st, h, b, _ = http('POST', asm['revocation_endpoint'], urllib.parse.urlencode({'token': 'falso'}), {'Content-Type': 'application/x-www-form-urlencoded'})
    ck('revoke de un token desconocido: 200 (RFC 7009)', st == 200, (st, b[:100]))
if O.dcr and asm.get('registration_endpoint'):
    def reg(uris): return http('POST', asm['registration_endpoint'], json.dumps({'client_name': 'e2e-' + RUN, 'redirect_uris': uris, 'token_endpoint_auth_method': 'none', 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code']}), {'Content-Type': 'application/json'})
    st, h, b, _ = reg(['https://claude.ai/api/mcp/auth_callback'])
    ck('DCR: registra un cliente con redirect de claude.ai', st in (200, 201) and json.loads(b).get('client_id'), (st, b[:200]))
    for u in (['javascript:alert(1)'], ['http://evil.example/cb'], ['https://a/cb#frag'], []):
        st, h, b, _ = reg(u); ck('DCR rechaza redirect_uris %s' % u, st == 400, (st, b[:150]))
    st, h, b, _ = http('POST', asm['registration_endpoint'], '{roto', {'Content-Type': 'application/json'}); ck('DCR con JSON roto: 400', st == 400, st)

# ---------------------------------------------------------------------------------------------------------------
section('3. Barrido de lectura: todos los módulos del usuario')
ok, d, t = tool(RW, 'list_modules', {'include_hidden': True}); mods = d['modules'] if ok else []
ck('list_modules (con ocultos)', ok and mods, t)
ok2, d2, t2 = tool(RW, 'list_modules'); ck('list_modules sin ocultos es un subconjunto', ok2 and {m['module'] for m in d2['modules']} <= {m['module'] for m in mods}, t2)
ck('ningún módulo vetado en la lista (mcp, utilsdev, phpDBAdmin, phpGenRAD, coremods)',
   not [m['module'] for m in mods if re.match(r'(mcp|utilsdev|phpDBAdmin|phpGenRAD|phpRAD|coremods)/', m['module'])], [m['module'] for m in mods])
crud = [m for m in mods if m['kind'] == 'crud'][:O.max_modules]
pages = [m for m in mods if m['kind'] == 'page']
print('  %d módulos: %d CRUD, %d páginas' % (len(mods), len(crud), len(pages)))
nf = {'describe': 0, 'search': 0, 'get': 0, 'values': 0, 'export': 0, 'filter': 0, 'sort': 0, 'page': 0}
fails = []
for m in crud:
    mod = m['module']
    ok, desc, t = tool(RW, 'describe_module', {'module': mod})
    if not ok:
        fails.append((mod, 'describe', t[:120])); continue
    nf['describe'] += 1
    ok, s, t = tool(RW, 'search', {'module': mod, 'limit': 3})
    if not ok or s is None or s.get('returned', 0) > 3 or s['total'] < s['returned']:
        fails.append((mod, 'search', t[:120])); continue
    nf['search'] += 1
    keys = desc['key']
    if s['rows']:
        r0 = s['rows'][0]
        k = {f: r0.get(f) for f in keys} if all(f in r0 for f in keys) else None
        if k:
            ok, g, t = tool(RW, 'get_record', {'module': mod, 'key': k if len(k) > 1 else list(k.values())[0], 'subrecords_limit': 2})
            if ok: nf['get'] += 1
            else: fails.append((mod, 'get_record', t[:120]))
            if ok and any(re.search(r'(clave|password|passwd|token|secret)$', f, re.I) and not re.search('fechacambioclave', f, re.I) for f in (g or {}).get('record', {})):
                fails.append((mod, 'campo secreto en la ficha', [f for f in g['record'] if re.search('clave|pass|token|secret', f, re.I)]))
        if s['total'] > 3:
            ok, s2, t = tool(RW, 'search', {'module': mod, 'limit': 2, 'offset': 1})
            if not ok: fails.append((mod, 'paginación', t[:120]))
            elif s2['total'] != s['total']: warn('%s: la tabla cambia entre llamadas (%d -> %d), paginación no comprobada' % (mod, s['total'], s2['total']))
            elif s2['rows'] and s2['rows'][0] != s['rows'][1]:
                ok, s1b, t = tool(RW, 'search', {'module': mod, 'limit': 3})
                if s1b and s1b['rows'][1:2] != s2['rows'][:1]: fails.append((mod, 'paginación', (s1b['rows'][1:2], s2['rows'][:1])))
    for f in desc['fields']:
        if f.get('options_from') == 'list_values' or f.get('options'):
            ok, v, t = tool(RW, 'list_values', {'module': mod, 'field': f['name'], 'limit': 5})
            if ok: nf['values'] += 1
            else: fails.append((mod, 'list_values ' + f['name'], t[:120]))
            break
    strf = [f for f in desc['fields'] if f.get('searchable') and f.get('type') == 'string' and f.get('dtype') in ('stand', 'text', 'email')]
    if strf:
        ok, s3, t = tool(RW, 'search', {'module': mod, 'filters': [{'field': strf[0]['name'], 'op': 'LIKE', 'value': 'a'}], 'limit': 2})
        if ok and s3['total'] <= s['total']: nf['filter'] += 1
        else: fails.append((mod, 'filtro LIKE', t[:120]))
    sortf = [f for f in desc['fields'] if f.get('sortable') and f.get('in_list')]
    if sortf:
        ok, s4, t = tool(RW, 'search', {'module': mod, 'order_by': sortf[0]['name'], 'desc': True, 'limit': 2})
        if ok: nf['sort'] += 1
        else: fails.append((mod, 'orden', t[:120]))
    if desc['actions'].get('export'):
        ok, e, t = tool(RW, 'export', {'module': mod, 'limit': 3})
        if ok and e.get('format') == 'csv' and (';' in t or e['total'] == 0 or len(e['columns']) == 1): nf['export'] += 1
        else: fails.append((mod, 'export', t[:120]))
for m in pages:
    ok, v, t = tool(RW, 'view_module', {'module': m['module']})
    if ok: nf['page'] += 1
    else: fails.append((m['module'], 'view_module', t[:120]))
for f in fails:
    if re.search(r'La tabla \S+ no existe', f[2] if isinstance(f[2], str) else ''): warn('%s %s: %s (tabla ausente en la BD, no es del MCP)' % f)
real = [f for f in fails if not (isinstance(f[2], str) and re.search(r'La tabla \S+ no existe', f[2]))]
print('  ' + ', '.join('%s=%d' % kv for kv in nf.items()))
ck('barrido de lectura sin fallos (%d CRUD, %d páginas)' % (len(crud), len(pages)), not real, real)

if 'dev_schema' in tools_rw:
    ok, ds, t = tool(RW, 'dev_schema'); ck('dev_schema', ok, t)
    gm = ds['generated_modules'] if ok else []
    bad, good = [], []
    for g in gm:
        ok, x, t = tool(RW, 'dev_get_module', {'module': g['directory'] + '/' + g['file']})
        if not ok and not re.search(r'La tabla \S+ no existe', t): bad.append((g['directory'] + '/' + g['file'], t[:120]))
        elif not ok: warn('dev_get_module %s/%s: %s' % (g['directory'], g['file'], t[:80]))
        else: good.append(g)
    ck('dev_get_module de los %d módulos generados' % len(gm), not bad, bad)
    if good:
        ok, x, t = tool(RW, 'dev_schema', {'table': good[0]['table']}); ck('dev_schema de una tabla', ok and x.get('columns'), t)

# ---------------------------------------------------------------------------------------------------------------
section('4. Abusos e inyecciones (no deben pasar)')
anymod = crud[0]['module'] if crud else 'admin/modulos'
ok, desc, t = tool(RW, 'describe_module', {'module': anymod}); f0 = [f['name'] for f in desc['fields'] if f.get('searchable')][:1] if ok else []
f0 = f0[0] if f0 else 'x'
bad_calls = [
    ('ruta con ..', 'search', {'module': '../../etc/passwd'}),
    ('ruta absoluta', 'search', {'module': '/etc/passwd'}),
    ('módulo vetado utilsdev', 'view_module', {'module': 'utilsdev/terminal'}),
    ('módulo vetado phpDBAdmin', 'search', {'module': 'phpDBAdmin/phpDBAdmin'}),
    ('el propio mcp', 'search', {'module': 'mcp/admin'}),
    ('campo inexistente en filtro', 'search', {'module': anymod, 'filters': [{'field': 'no_existe_' + RUN, 'value': '1'}]}),
    ('campo con SQL', 'search', {'module': anymod, 'filters': [{'field': '1=1 OR ' + f0, 'value': '1'}]}),
    ('operador inventado', 'search', {'module': anymod, 'filters': [{'field': f0, 'op': 'IN (SELECT', 'value': '1'}]}),
    ('value_to con comilla (R19)', 'search', {'module': anymod, 'filters': [{'field': f0, 'op': 'BETWEEN', 'value': 'a', 'value_to': "z' OR '1'='1"}]}),
    ('order_by con SQL', 'search', {'module': anymod, 'order_by': f0 + ',(SELECT SLEEP(5))'}),
    ('order_by con ;', 'search', {'module': anymod, 'order_by': f0 + '; DROP TABLE x'}),
    ('fields con SQL', 'search', {'module': anymod, 'fields': ['(SELECT 1)']}),
    ('clave con OR', 'get_record', {'module': anymod, 'key': '1 OR 1=1'}),
    ('export de módulo vetado', 'export', {'module': 'coremods/usercontrol'}),
]
for name, tn, a in bad_calls:
    ok, s, t = tool(RW, tn, a)
    ck('rechazado: ' + name, not ok and 'SQL syntax' not in t and 'Traceback' not in t and '/var/www' not in t, t[:150])
ok, s, t = tool(RW, 'search', {'module': anymod, 'limit': 100000}); ck('limit enorme: se recorta al máximo (200)', (ok and s['limit'] <= 200 and s['returned'] <= 200) or not ok, t[:150])
ok, s, t = tool(RW, 'search', {'module': anymod, 'limit': -5}); ck('limit negativo: error o recortado', not ok or s['limit'] >= 1, t[:150])
t0 = time.time(); ok, s, t = tool(RW, 'search', {'module': anymod, 'filters': [{'field': f0, 'op': 'LIKE', 'value': "x' AND SLEEP(3) AND '1"}], 'limit': 1})
ck('comilla en value: escapada (sin SLEEP)', time.time() - t0 < 3, time.time() - t0)
ok, s, t = tool(RW, 'search', {'module': anymod, 'filters': [{'field': f0, 'value': 'a\\'}], 'limit': 1})
ck('barra invertida final: sin error SQL', 'SQL' not in t, t[:150])
ok, s, t = tool(RW, 'search', {'module': anymod, 'filters': [{'field': f0, 'op': 'LIKE', 'value': '%%' * 50 + '\x00'}], 'limit': 1})
ck('comodines y byte nulo: sin error interno', 'Traceback' not in t and 'SQL syntax' not in t, t[:150])
mu = [m['module'] for m in mods if m['module'] == 'admin/usuarios']
if mu:
    ok, s, t = tool(RW, 'search', {'module': 'admin/usuarios', 'fields': ['clave'], 'limit': 1}); ck('admin/usuarios: la columna clave no se puede pedir', not ok or 'clave' not in json.dumps(s), t[:150])
    ok, s, t = tool(RW, 'search', {'module': 'admin/usuarios', 'limit': 50})
    ck('admin/usuarios: ningún hash ni clave en el listado', ok and not re.search(r'"clave"|[0-9a-f]{32}', json.dumps(s)), t[:150])
    ok, s, t = tool(RW, 'describe_module', {'module': 'admin/usuarios'})
    ck('admin/usuarios: perfil/admin/activo de solo lectura', ok and all(not f['can_update'] for f in s['fields'] if f['name'] in ('perfil', 'admin', 'activo', 'clave')), [(f['name'], f['can_update']) for f in (s or {}).get('fields', []) if f['name'] in ('perfil', 'admin', 'activo')])
me_est = [m for m in mods if m['module'] == 'admin/estadisticas']
if me_est:
    ok, s, t = tool(RW, 'search', {'module': 'admin/estadisticas', 'limit': 5}); ck('estadisticas: sin PHPSESSID (campo sesion vetado)', ok and 'sesion' not in json.dumps(s.get('columns', [])), (s or {}).get('columns'))

# ---------------------------------------------------------------------------------------------------------------
section('5. Permisos por token y por usuario')
if T('ro'):
    ok, s, t = tool(T('ro'), 'create_record', {'module': anymod, 'values': {}}); ck('token solo lectura: create_record rechazado', not ok, t[:120])
    ok, s, t = tool(T('ro'), 'dev_create_table', {'table': 'PRUEBAMCP_no', 'columns': [{'name': 'a', 'type': 'int'}]}); ck('token solo lectura: dev_* rechazado', not ok, t[:120])
    ok, s, t = tool(T('ro'), 'search', {'module': anymod, 'limit': 1}); ck('token solo lectura: puede leer', ok, t[:120])
if T('nodev'):
    ok, s, t = tool(T('nodev'), 'dev_schema'); ck('token sin rad.dev: dev_schema rechazado', not ok, t[:120])
if T('usr'):
    ok, du, t = tool(T('usr'), 'whoami'); ck('usuario sin admin: whoami', ok and not du.get('admin'), t[:120])
    ok, d, t = tool(T('usr'), 'list_modules', {'include_hidden': True}); um = {m['module'] for m in d['modules']} if ok else set()
    ck('usuario sin admin: ve menos módulos que el admin', ok and um < {m['module'] for m in mods}, (len(um), len(mods)))
    ck('usuario sin admin: no ve Administración → Usuarios ni Módulos', not ({'admin/usuarios', 'admin/modulos'} & um), um)
    ok, s, t = tool(T('usr'), 'search', {'module': 'admin/usuarios'}); ck('usuario sin admin: admin/usuarios rechazado', not ok, t[:120])
    ok, s, t = tool(T('usr'), 'dev_schema'); ck('usuario sin admin ni rad.dev: dev_schema rechazado', not ok, t[:120])

# ---------------------------------------------------------------------------------------------------------------
section('6. Concurrencia (10 llamadas a la vez)')
with ThreadPoolExecutor(10) as ex:
    rs = list(ex.map(lambda i: tool(RW, 'search', {'module': anymod, 'limit': 2}), range(10)))
ck('10 búsquedas simultáneas correctas (firma y nonce del ejecutor)', all(r[0] for r in rs), [r[2][:80] for r in rs if not r[0]])
with ThreadPoolExecutor(5) as ex:
    rs = list(ex.map(lambda i: tool(RW, 'whoami'), range(5)))
ck('5 whoami simultáneos', all(r[0] for r in rs))

# ---------------------------------------------------------------------------------------------------------------
if O.write:
    section('7. Escritura y generador por la URL pública')
    tc, ti = 'PRUEBAMCP_e2e%scat' % RUN, 'PRUEBAMCP_e2e%sitem' % RUN
    D = 'PRUEBAMCP'
    CREATED += [tc, ti]
    ok, s, t = tool(RW, 'dev_create_table', {'table': tc, 'columns': [{'name': 'idCat', 'type': 'int', 'auto_increment': True, 'primary': True, 'nullable': False},
                                                                     {'name': 'nombre', 'type': 'varchar', 'length': 60, 'nullable': False}]}); ck('dev_create_table categorías', ok, t[:200])
    ok, s, t = tool(RW, 'dev_create_table', {'table': ti, 'columns': [{'name': 'idItem', 'type': 'int', 'auto_increment': True, 'primary': True, 'nullable': False},
                                                                     {'name': 'idCat', 'type': 'int'}, {'name': 'titulo', 'type': 'varchar', 'length': 100, 'nullable': False},
                                                                     {'name': 'precio', 'type': 'decimal', 'length': 10, 'scale': 2}, {'name': 'cuando', 'type': 'datetime'},
                                                                     {'name': 'tipo', 'type': 'varchar', 'length': 1}, {'name': 'tags', 'type': 'varchar', 'length': 100},
                                                                     {'name': 'nota', 'type': 'text'}]}); ck('dev_create_table artículos', ok, t[:200])
    menu = {'group': 'E2E ' + RUN, 'profiles': me.get('perfiles') or []}
    ok, s, t = tool(RW, 'dev_generate_module', {'table': tc, 'directory': D, 'title': 'Categorías E2E', 'menu': dict(menu, label='Categorías')})
    ck('dev_generate_module categorías', ok and s['check']['ok'], t[:200]); ck('crea la cabecera del grupo', ok and s.get('menu_group', {}).get('created'), s and s.get('menu_group'))
    ok, s, t = tool(RW, 'dev_generate_module', {'table': ti, 'directory': D, 'title': 'Artículos E2E', 'menu': dict(menu, label='Artículos'),
                                                'fields': {'idCat': {'title': 'Categoría', 'widget': 'plistdb', 'list': {'table': tc, 'key': 'idCat', 'label': 'nombre'}},
                                                           'titulo': {'title': 'Título', 'required': True},
                                                           'tipo': {'title': 'Tipo', 'widget': 'rlist', 'options': [{'value': 'a', 'label': 'Alfa'}, {'value': 'b', 'label': 'Beta'}]},
                                                           'tags': {'title': 'Etiquetas', 'widget': 'plistm', 'options': [{'value': 'x', 'label': 'Equis'}, {'value': 'y', 'label': 'Ye'}, {'value': 'z', 'label': 'Zeta'}]},
                                                           'cuando': {'widget': 'datetime'}, 'nota': {'widget': 'text', 'tab': 'Notas', 'input_size': '60x4'}}})
    ck('dev_generate_module artículos (plistdb, rlist, plistm, datetime, solapa)', ok and s['check']['ok'], t[:300])
    ok, s, t = tool(RW, 'dev_update_module', {'module': D + '/' + tc, 'add_subrecords': [{'module': D + '/' + ti, 'link': 'idCat', 'title': 'Artículos', 'tab': 'Artículos'}]})
    ck('sub-listado hijo en categorías', ok, t[:200])
    ok, s, t = tool(RW, 'create_record', {'module': D + '/' + tc, 'values': {'nombre': 'Ñu «ü» & \'c\''}}); cid = ok and list(s['key'].values())[0]
    ck('alta de categoría con caracteres especiales', ok and s['record']['nombre'] == 'Ñu «ü» & \'c\'', t[:200])
    ok, s, t = tool(RW, 'create_record', {'module': D + '/' + ti, 'values': {'idCat': cid, 'titulo': 'Uno', 'precio': '1234.5', 'cuando': '2026-12-27 18:30:00', 'tipo': 'b', 'tags': ['x', 'z'], 'nota': 'a\nb'}})
    iid = ok and list(s['key'].values())[0]; rec = s and s.get('record', {})
    ck('alta de artículo', ok, t[:200])
    ck('  plistdb con etiqueta', rec.get('idCat__label') == 'Ñu «ü» & \'c\'', rec)
    ck('  rlist con etiqueta', rec.get('tipo__label') == 'Beta', rec.get('tipo__label'))
    ck('  lista múltiple como en la web (,x,,z,)', rec.get('tags') in (',x,,z,', ['x', 'z']), rec.get('tags'))
    ck('  decimal y datetime', rec.get('precio') == '1234.50' and str(rec.get('cuando', '')).startswith('2026-12-27 18:30'), (rec.get('precio'), rec.get('cuando')))
    ok, s, t = tool(RW, 'create_record', {'module': D + '/' + ti, 'values': {'titulo': 'Dos', 'tipo': 'q'}}); ck('valor fuera de la lista: rechazado', not ok, t[:120])
    ok, s, t = tool(RW, 'create_record', {'module': D + '/' + ti, 'values': {'tipo': 'a'}}); ck('obligatorio vacío: rechazado', not ok, t[:120])
    ok, s, t = tool(RW, 'create_record', {'module': D + '/' + ti, 'values': {'titulo': 'Tres', 'idItem': 999999}}); ck('no deja fijar la clave autonumérica', not ok or str(list(s['key'].values())[0]) != '999999', t[:120])
    if ok: tool(RW, 'delete_record', {'module': D + '/' + ti, 'key': list(s['key'].values())[0]})
    ok, s, t = tool(RW, 'update_record', {'module': D + '/' + ti, 'key': iid, 'values': {'precio': '7'}})
    ck('update de un campo conserva los demás', ok and s['record']['titulo'] == 'Uno' and s['record']['precio'] == '7.00' and s['record'].get('tipo') == 'b', t[:200])
    ok, s, t = tool(RW, 'get_record', {'module': D + '/' + tc, 'key': cid}); sub = [x for x in (s or {}).get('subrecords', []) if x['total']]
    ck('ficha de categoría con su sub-listado', ok and sub and sub[0]['total'] == 1, t[:200])
    ok, s, t = tool(RW, 'search', {'module': D + '/' + ti, 'filters': [{'field': 'precio', 'op': 'BETWEEN', 'value': 5, 'value_to': 10}]}); ck('BETWEEN numérico', ok and s['total'] == 1, t[:150])
    ok, s, t = tool(RW, 'search', {'module': D + '/' + ti, 'filters': [{'field': 'tags', 'op': 'LIKE', 'value': ',z,'}]}); ck('buscar en lista múltiple', ok and s['total'] == 1, t[:150])
    ok, s, t = tool(RW, 'export', {'module': D + '/' + ti}); ck('export CSV con la fila', ok and 'Uno' in t, t[:200])
    ok, s, t = tool(RW, 'delete_record', {'module': D + '/' + tc, 'key': cid}); ck('borrar categoría con hijos: RAD lo impide', not ok, t[:150])
    # generador: cambios, rechazos, historial
    ok, s, t = tool(RW, 'dev_add_columns', {'table': ti, 'columns': [{'name': 'stock', 'type': 'int', 'default': 0}]}); ck('dev_add_columns', ok, t[:150])
    ok, s, t = tool(RW, 'dev_update_module', {'module': D + '/' + ti, 'add_columns': {'stock': {'title': 'Stock', 'widget': 'num'}}, 'options': {'filter': "tipo<>'z'", 'order_by': 'titulo'}, 'reason': 'e2e'})
    tabs = {f['name']: f['tab'] for f in s['definition']['fields']} if ok else {}
    ck('dev_update_module con columna nueva y filtro <>', ok and s['definition']['filter'] == "tipo<>'z'", t[:200])
    ck('  la columna nueva va a la primera solapa', tabs.get('stock') == tabs.get('idItem') and tabs.get('stock'), tabs)
    hist = ok and s.get('saved_previous_as')
    for nm, a in [('título que empieza por _', {'fields': {'titulo': {'title': '_a.phpinfo()'}}}),
                  ('título con $', {'fields': {'titulo': {'title': '${x}'}}}),
                  ('valor por defecto con `', {'fields': {'titulo': {'default': '`id`'}}}),
                  ('valor por defecto con comilla simple', {'fields': {'titulo': {'default': "' or 1"}}}),
                  ('filtro con subconsulta', {'options': {'filter': 'idItem IN (SELECT idusuario FROM usuarios)'}}),
                  ('filtro con comentario', {'options': {'filter': 'titulo=1 -- x'}}),
                  ('lista de tabla vetada', {'fields': {'idCat': {'list': {'table': 'usuarios', 'key': 'idusuario', 'label': 'clave'}}}})]:
        ok, s, t = tool(RW, 'dev_update_module', dict(module=D + '/' + ti, **a))
        ck('generador rechaza: ' + nm, not ok, t[:150])
    # (No se prueban parámetros multilínea ni menú público: con admin/modulos abierto, RAD los acepta como en la web y se aplicarían.)
    for nm, tn, a in [('carpeta del núcleo', 'dev_update_module', {'module': 'admin/usuarios', 'options': {'title': 'x'}}),
                      ('tabla de sistema', 'dev_create_table', {'table': 'usuarios', 'columns': [{'name': 'x', 'type': 'int'}]}),
                      ('tabla con nombre raro', 'dev_create_table', {'table': 'x`; DROP TABLE y', 'columns': [{'name': 'x', 'type': 'int'}]}),
                      ('columna con nombre raro', 'dev_add_columns', {'table': ti, 'columns': [{'name': 'a b', 'type': 'int'}]}),
                      ('módulo en carpeta con ..', 'dev_generate_module', {'table': ti, 'directory': '../x'})]:
        ok, s, t = tool(RW, tn, a)
        ck('generador rechaza: ' + nm, not ok, t[:150])
    if hist:
        ok, s, t = tool(RW, 'dev_restore_module', {'module': D + '/' + ti, 'version': hist}); ck('restaurar la versión anterior', ok and s['check']['ok'], t[:150])
        ok, g, t = tool(RW, 'dev_get_module', {'module': D + '/' + ti}); ck('  sin la columna stock tras restaurar', ok and 'stock' not in [f['name'] for f in g['fields']], t[:150])
        ok, s, t = tool(RW, 'dev_restore_module', {'module': D + '/' + ti, 'version': s and s.get('saved_current_as') or 0}); ck('deshacer la restauración', ok, t[:150])
    ok, s, t = tool(RW, 'dev_update_menu', {'module': D + '/' + ti, 'order': 5, 'label': 'Artículos (E2E)'}); ck('dev_update_menu (orden y texto)', ok, t[:150])
    ok, s, t = tool(RW, 'dev_update_menu', {'module': D + '/' + ti, 'icon': 'fa-cube'})
    ck('dev_update_menu icono: cambia, o se rechaza claro si la web tampoco deja (RAD 3)', ok or 'no se puede modificar' in t, t[:150])
    ok, d, t = tool(RW, 'list_modules', {'group': menu['group']}); ck('el grupo nuevo sale en el menú con sus dos módulos', ok and len(d['modules']) == 2, t[:200])
    ok, s, t = tool(RW, 'delete_record', {'module': D + '/' + ti, 'key': iid}); ck('borrar artículo', ok, t[:120])
    ok, s, t = tool(RW, 'delete_record', {'module': D + '/' + tc, 'key': cid}); ck('borrar categoría ya sin hijos', ok, t[:120])
    ok, s, t = tool(RW, 'get_record', {'module': D + '/' + tc, 'key': cid}); ck('ya no existe', not ok, t[:120])

if O.demo:
    section('8. Hooks del módulo de ejemplo DEMO (validaciones de RAD)')
    M = 'DEMO/DEMO_proyectos'
    ok, d, t = tool(RW, 'describe_module', {'module': M}); ck('describe DEMO_proyectos', ok, t[:120])
    ok, s, t = tool(RW, 'create_record', {'module': M, 'values': {'nombre': 'E2E ' + RUN, 'presupuesto': '-5'}}); ck('preinsert rechaza presupuesto negativo (RAD_die)', not ok and t, t[:150])
    ok, s, t = tool(RW, 'create_record', {'module': M, 'values': {'nombre': 'E2E ' + RUN, 'presupuesto': '10'}}); pid = ok and list(s['key'].values())[0]
    ck('alta válida', ok, t[:150]); ck('postinsert rellena creadoPor con el usuario real', ok and s['record'].get('creadoPor') == me['usuario'], s and s.get('record', {}).get('creadoPor'))
    if pid:
        ok, s, t = tool(RW, 'update_record', {'module': M, 'key': pid, 'values': {'presupuesto': '-1'}}); ck('preupdate rechaza presupuesto negativo', not ok, t[:150])
        ok, s, t = tool(RW, 'create_record', {'module': 'DEMO/DEMO_tareas', 'values': {'idProyecto': pid, 'titulo': 'tarea e2e'}}); tid = ok and s['key']
        ck('alta de tarea hija', ok, t[:150])
        ok, s, t = tool(RW, 'delete_record', {'module': M, 'key': pid}); ck('predelete rechaza borrar con tareas', not ok, t[:150])
        if T('usr'):
            ok, s, t = tool(T('usr'), 'delete_record', {'module': M, 'key': pid}); ck('RAD_prfnodelete=usr: el usuario usr no puede borrar', not ok, t[:150])
        if tid:
            ok, s, t = tool(RW, 'delete_record', {'module': 'DEMO/DEMO_tareas', 'key': tid}); ck('borrar la tarea (clave compuesta como objeto)', ok, t[:150])
            ok, s, t = tool(RW, 'delete_record', {'module': 'DEMO/DEMO_tareas', 'key': 1}); ck('clave compuesta pasada como valor simple: error claro', not ok and 'compuesta' in t, t[:150])
        if 'usr' in (me.get('perfiles') or []):
            ok, s, t = tool(RW, 'delete_record', {'module': M, 'key': pid}); ck('RAD_prfnodelete=usr también quita el borrado a un admin con perfil usr (como en la web)', not ok, t[:150])
        if T('sys'):
            ok, s, t = tool(T('sys'), 'delete_record', {'module': M, 'key': pid}); ck('un usuario sys sin usr sí borra (sin tareas)', ok, t[:150])
        else:
            CREATED.append('DEMO_proyectos idProyecto=%s' % pid)

if O.burst and T('burst'):
    section('9. Límite de llamadas por minuto (token "burst")')
    n, lim = 0, None
    with ThreadPoolExecutor(8) as ex:
        rs = list(ex.map(lambda i: tool(T('burst'), 'whoami'), range(140)))
    lim = [r for r in rs if not r[0]]
    ck('pasado el límite por minuto, rechaza (y no antes de 100 llamadas)', lim and len(lim) <= 40 and re.search('l[íi]mite', lim[0][2], re.I), (len(lim), lim[:1]))
    st, h, d = rpc(T('burst'), 'tools/call', {'name': 'whoami', 'arguments': {}}, id_=4242)
    ck('respuesta 429 con Retry-After y el id de la petición', st == 429 and h.get('retry-after') and isinstance(d, dict) and d.get('id') == 4242, (st, h.get('retry-after'), d))
    ok, s, t = tool(RW, 'whoami'); ck('el límite es por usuario: otro usuario sigue entrando', ok, t[:120])

# ---------------------------------------------------------------------------------------------------------------
section('Resumen')
fl = [n for n, c in RES if not c]
if LAT:
    LS = sorted(LAT); print('  latencia por llamada (%d): mediana %.2fs, p95 %.2fs, máx %.2fs' % (len(LS), statistics.median(LS), LS[int(len(LS) * .95) - 1], LS[-1]))
for w in WARN: print('  aviso:', w)
if CREATED: print('  CREADO (borrar): tablas', ', '.join(CREATED), '| carpeta modules/PRUEBAMCP | menú grupo "E2E %s" | historial PRUEBAMCP' % RUN)
print('=== RESULTADO %s: %d comprobaciones, %d fallos' % (BASE, len(RES), len(fl)))
sys.exit(1 if fl else 0)
