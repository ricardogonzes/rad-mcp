#!/usr/bin/env python3
"""Actualización 1.1.0 -> 1.2.x en una instalación de PRUEBAS de RAD 2 (root en el servidor).
  python3 -I upgrade_test.py --base ... --docroot ... --db ... --pkg <1.2.x> --old <1.1.0> --admin-pass-file ..."""
import sys, os, re, secrets, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
old = sys.argv[sys.argv.index('--old') + 1]; i = sys.argv.index('--old'); del sys.argv[i:i + 2]
import radmcp_test as R
from radweb import Web
ck, sql, M, O = R.ck, R.sql, R.M, R.O

R.section('Instalar la 1.1.0 publicada y usarla')
pkg = O.pkg; O.pkg = old; R.install_files(); rc, err = R.sqlfile(os.path.join(old, 'install.sql')); ck('1.1.0: install.sql', rc == 0, err)
ck('1.1.0 instalada', sql("SELECT v FROM mcp_settings WHERE k='installed_version'") == [['1.1.0']])
adm = Web(O.base); ck('login admin', adm.login('admin', R.ADMINPW))
pw = 'Pw-' + secrets.token_hex(6)
ck('alta web de t_up (sys)', R.create_user(adm, 't_up', pw, [',sys,', ',usr,']))
w = Web(O.base); ck('login t_up', w.login('t_up', pw))
tk = R.make_token(w, 'antes de actualizar', write=True, dev=True); ck('token 1.1.0', bool(tk))
ok, d, t = M.tool(tk, 'dev_create_table', {'table': 'TMCP_up', 'columns': [{'name': 'idUp', 'type': 'int', 'primary': True, 'auto_increment': True}, {'name': 'nombre', 'type': 'varchar', 'length': 40}]}); ck('1.1.0: crear tabla', ok, t[:100])
ok, d, t = M.tool(tk, 'dev_generate_module', {'table': 'TMCP_up', 'directory': 'TMCP', 'title': 'Antes', 'menu': {'group': 'Demo'}}); ck('1.1.0: generar módulo', ok, t[:100])
ok, d, t = M.tool(tk, 'dev_update_module', {'module': 'TMCP/TMCP_up', 'options': {'rows_per_page': 11}}); ck('1.1.0: modificar (deja historial)', ok, t[:100])
ok, d, t = M.tool(tk, 'create_record', {'module': 'TMCP/TMCP_up', 'values': {'nombre': 'dato «ñ» de la 1.1'}}); ck('1.1.0: alta de datos', ok, t[:100])
ok, d, t = M.tool(tk, 'dev_update_module', {'module': 'TMCP/TMCP_up', 'fields': {'nombre': {'title': '_a.phpinfo()'}}})
ck('1.1.0 publicada: acepta el título con _ (el fallo que corrige la 1.2.0)', ok, t[:100])
if ok:
    src = open(os.path.join(R.MODDIR, 'TMCP', 'TMCP_up.php'), encoding='latin1').read()
    ck('…y lo escribe como código PHP', 'title = _a.phpinfo();' in src)
    M.tool(tk, 'dev_restore_module', {'module': 'TMCP/TMCP_up', 'version': max(v['version'] for v in M.tool(tk, 'dev_get_module', {'module': 'TMCP/TMCP_up'})[1]['versions'])})

R.section('Actualizar a la versión nueva: copiar ficheros e importar install.sql')
NEW = re.search(r"MCP_VERSION', '([0-9.]+)", open(os.path.join(pkg, 'mcp/lib/common.php')).read()).group(1)
O.pkg = pkg; R.install_files(); rc, err = R.sqlfile(os.path.join(pkg, 'install.sql')); ck('1.2.0: install.sql sobre la 1.1.0', rc == 0, err)
ck('versión instalada ' + NEW, sql("SELECT v FROM mcp_settings WHERE k='installed_version'") == [[NEW]])
st, hd, b = adm.get('V_dir=mcp&V_mod=install'); chk = R.install_checks(b)
ck('instalador: todo OK tras actualizar', chk and all(x[1] == 'ok' for x in chk), [x[0] for x in chk if x[1] != 'ok'])
ck('sin duplicar menú ni tablas', R.mcp_rows() == 3 and R.mcp_tables() == R.ALL_TABLES)
st, dd, b = M.rpc(tk, 'initialize'); ck('initialize anuncia ' + NEW, dd and dd['result']['serverInfo']['version'] == NEW, b[:100])
ok, d, t = M.tool(tk, 'whoami'); ck('el token de la 1.1.0 sigue valiendo', ok and d['usuario'] == 't_up' and 'rad.dev' in d['token']['scope'], t[:100])
ok, d, t = M.tool(tk, 'search', {'module': 'TMCP/TMCP_up'}); ck('los datos siguen', ok and d['total'] == 1 and 'ñ' in d['rows'][0]['nombre'], t[:100])
ok, d, t = M.tool(tk, 'dev_get_module', {'module': 'TMCP/TMCP_up'}); ck('el historial de la 1.1.0 sigue', ok and len(d['versions']) >= 2, t[:100])
ok, d, t = M.tool(tk, 'dev_update_module', {'module': 'TMCP/TMCP_up', 'options': {'rows_per_page': 12}, 'fields': {'nombre': {'title': 'Nombre ñ'}}}); ck('1.2.0 modifica el módulo hecho con la 1.1.0', ok, t[:100])
ok, d, t = M.tool(tk, 'dev_update_module', {'module': 'TMCP/TMCP_up', 'fields': {'nombre': {'title': '_a.phpinfo()'}}}); ck('1.2.0 rechaza el título con _', not ok, t[:100])
ok, d, t = M.tool(tk, 'dev_update_menu', {'module': 'TMCP/TMCP_up', 'group': 'Grupo nuevo 1.2'}); ck('1.2.0: grupo nuevo con cabecera', ok and d.get('menu_group', {}).get('created'), t[:150])
ok, d, t = M.tool(tk, 'list_modules'); ck('…y sale en el menú', ok and 'TMCP/TMCP_up' in [m['module'] for m in d['modules']], t[:100])
bad = [r for r in R.RES if not r[1]]
print('\n=== ACTUALIZACIÓN: %d comprobaciones, %d fallos' % (len(R.RES), len(bad)))
for r in bad: print('  FALLO', r[0], '—', str(r[2])[:200])
