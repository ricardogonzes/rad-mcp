#!/usr/bin/env python3
"""
Batería de pruebas de RAD MCP contra una instalación de RAD (2.x o 3.x) de PRUEBAS.

Se ejecuta como root en el servidor de RAD (usa el cliente mysql y escribe ficheros en el docroot).
Instala el paquete, crea usuarios por la web, prueba todo y termina desinstalando y reinstalando.
NO la ejecutes contra una instalación real: crea y borra usuarios, tablas y módulos.

  python3 -I radmcp_test.py --base http://127.0.0.1:8082 --docroot /var/www/mcptest --db rad_mcptest \
      --pkg /root/mcptest/pkg --admin-pass-file /root/mcptest/admin.pass --install web|sql
"""
import argparse, base64, hashlib, json, os, re, secrets, shutil, subprocess, sys, time, traceback, urllib.parse
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from radweb import Web, forms

A = argparse.ArgumentParser()
A.add_argument('--base', required=True); A.add_argument('--host', default=None)
A.add_argument('--docroot', required=True); A.add_argument('--db', required=True)
A.add_argument('--pkg', required=True, help='carpeta exportada (con mcp/, install.sql, uninstall.sql)')
A.add_argument('--admin-pass-file', required=True)
A.add_argument('--install', choices=['web', 'sql'], default='sql', help='método de la primera instalación (la reinstalación usa el otro)')
A.add_argument('--verbose', action='store_true')
O = A.parse_args()
ADMINPW = open(O.admin_pass_file).read().strip()
MODDIR = os.path.join(O.docroot, 'modules')
RES, TEXTS = [], []
RUN = secrets.token_hex(2)


def ck(name, cond, info=''):
    RES.append((name, bool(cond), info))
    if not cond or O.verbose:
        print(('ok    ' if cond else 'FALLO ') + name + ((' — ' + str(info)[:300]) if info != '' else ''), flush=True)
    return bool(cond)


def section(t):
    print('\n== ' + t, flush=True)


def sql(q):
    r = subprocess.run(['mysql', '-N', '-B', O.db, '-e', q], capture_output=True, text=True)
    if r.returncode != 0:
        raise RuntimeError('SQL: ' + r.stderr.strip())
    return [l.split('\t') for l in r.stdout.splitlines()]


def sqlfile(path):
    with open(path, 'rb') as f:
        r = subprocess.run(['mysql', O.db], stdin=f, capture_output=True, text=True)
    return r.returncode, r.stderr.strip()


def php_errors_since(mark):
    out = []
    for p in ('/var/log/apache2/error.log',):
        try:
            with open(p, 'rb') as f:
                f.seek(mark.get(p, 0)); out += [l.decode('utf-8', 'replace') for l in f if b'PHP Fatal' in l or b'PHP Parse' in l]
        except FileNotFoundError:
            pass
    return out


def log_mark():
    return {p: os.path.getsize(p) for p in ('/var/log/apache2/error.log',) if os.path.exists(p)}


def write_local_config(d):
    p = os.path.join(MODDIR, 'mcp', 'config.mcp.local.php')
    if d is None:
        if os.path.exists(p): os.remove(p)
        return
    def php(v):
        if isinstance(v, bool): return 'true' if v else 'false'
        if isinstance(v, int): return str(v)
        if isinstance(v, dict): return 'array(' + ', '.join("'%s' => %s" % (k, php(x)) for k, x in v.items()) + ')'
        if isinstance(v, list): return 'array(' + ', '.join(php(x) for x in v) + ')'
        return "'" + str(v).replace('\\', '\\\\').replace("'", "\\'") + "'"
    with open(p, 'w') as f:
        f.write('<?php return ' + php(d) + ';\n')
    os.chmod(p, 0o644)
    time.sleep(3.2)   # opcache.revalidate_freq (2 s)


# ---------------------------------------------------------------- cliente MCP
class MCP:
    def __init__(self):
        self.w = Web(O.base, O.host)
        self.n = 0

    def raw(self, token, body, headers=None, method='POST'):
        h = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'}
        if token: h['Authorization'] = 'Bearer ' + token
        h.update(headers or {})
        st, hd, b = self.w.req('/modules/mcp/mcp.php', body if isinstance(body, str) or body is None else json.dumps(body), h, method=method, follow=False)
        TEXTS.append(b)
        return st, hd, b

    def rpc(self, token, method, params=None, headers=None):
        self.n += 1
        st, hd, b = self.raw(token, {'jsonrpc': '2.0', 'id': self.n, 'method': method, 'params': params or {}}, headers)
        try: return st, json.loads(b), b
        except Exception: return st, None, b

    def tool(self, token, name, args=None, headers=None):
        st, d, b = self.rpc(token, 'tools/call', {'name': name, 'arguments': args or {}}, headers)
        if not d: return False, None, 'HTTP %s %s' % (st, b[:200])
        if 'error' in d: return False, None, d['error'].get('message', '')
        r = d['result']
        txt = r['content'][0]['text'] if r.get('content') else ''
        if r.get('isError'): return False, None, txt
        return True, r.get('structuredContent'), txt


M = MCP()


# ---------------------------------------------------------------- ficheros de prueba (get_file)
def _pdf(content_ops):
    objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length %d >>\nstream\n%s\nendstream' % (len(content_ops), content_ops), '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']
    out = b'%PDF-1.4\n'; offs = []
    for i, o in enumerate(objs):
        offs.append(len(out)); out += ('%d 0 obj\n%s\nendobj\n' % (i + 1, o)).encode('latin1')
    x = len(out)
    out += ('xref\n0 %d\n0000000000 65535 f \n' % (len(objs) + 1)).encode() + b''.join(('%010d 00000 n \n' % o).encode() for o in offs)
    out += ('trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n' % (len(objs) + 1, x)).encode()
    return out


def _zip(parts):
    import io, zipfile
    b = io.BytesIO()
    with zipfile.ZipFile(b, 'w', zipfile.ZIP_DEFLATED) as z:
        for n, c in parts.items(): z.writestr(n, c)
    return b.getvalue()


def _docx(text):
    ct = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>'
    rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>'
    paras = ''.join('<w:p><w:r><w:t>%s</w:t></w:r></w:p>' % t for t in text)
    doc = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>%s<w:tbl><w:tr><w:tc><w:p><w:r><w:t>celda1</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>celda2</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>' % paras
    return _zip({'[Content_Types].xml': ct, '_rels/.rels': rels, 'word/document.xml': doc})


def _xlsx():
    wb = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Presupuesto" sheetId="1"/></sheets></workbook>'
    ss = '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Concepto</t></si><si><t>Importe</t></si><si><t>Técnico de sonido</t></si></sst>'
    sh = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row><row r="2"><c r="A2" t="s"><v>2</v></c><c r="C2"><v>350.5</v></c></row></sheetData></worksheet>'
    return _zip({'xl/workbook.xml': wb, 'xl/sharedStrings.xml': ss, 'xl/worksheets/sheet1.xml': sh})


def _php_image(path, w, h, fmt):
    code = ('$i=imagecreatetruecolor(%d,%d);for($k=0;$k<%d;$k++){imagesetpixel($i,mt_rand(0,%d),mt_rand(0,%d),mt_rand(0,0xffffff));}'
            'imagefilledrectangle($i,10,10,60,60,0xff0000);image%s($i,"%s");') % (w, h, w * h // 3, w - 1, h - 1, fmt, path)
    subprocess.run(['php', '-r', code], check=True)


def _gf(tk, args):
    """get_file: (ok, meta, bloques, bytes de la respuesta, texto de error)."""
    st, d, b = M.rpc(tk, 'tools/call', {'name': 'get_file', 'arguments': args})
    if not d or 'error' in d: return False, None, [], len(b), (d or {}).get('error', {}).get('message', b[:200])
    r = d['result']; c = r.get('content') or []
    if r.get('isError'): return False, None, c, len(b), c[0]['text'] if c else ''
    return True, json.loads(c[0]['text']), c[1:], len(b), ''


def files_section(D, ti, iid, cid, dv, T):
    section('6b. Ficheros adjuntos (get_file)')
    mod = D + '/' + ti
    ok, d, t = M.tool(dv, 'dev_add_columns', {'table': ti, 'columns': [{'name': 'docs', 'type': 'text'}, {'name': 'foto', 'type': 'varchar', 'length': 255}]})
    ck('añadir columnas docs y foto', ok, t[:120])
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': mod, 'add_columns': {'docs': {'title': 'Documentos', 'widget': 'file'}, 'foto': {'title': 'Foto', 'widget': 'image'}}})
    ck('campos de tipo file e image en el módulo', ok, t[:150])
    ok, d, t = M.tool(T['usr_ro'], 'describe_module', {'module': mod}); fl = {f['name']: f for f in d['fields']} if ok else {}
    ck('describe: el campo fichero apunta a get_file', 'get_file' in fl.get('docs', {}).get('note', ''), fl.get('docs'))
    base = os.path.join(O.docroot, 'files', O.db); sub = os.path.join(base, '2026-12'); os.makedirs(sub, exist_ok=True)
    pre = '2026-12/28-10-20-%02d.t_usr.'
    names = ['informe.docx', 'presupuesto.xlsx', 'rider.pdf', 'plano.pdf', 'notas.txt', 'raro.bin', 'grande.txt']
    stored = [pre % i + n for i, n in enumerate(names)]
    blobs = [_docx(['Rider técnico «ñ»', 'Mesa de mezclas digital']), _xlsx(),
             _pdf('BT /F1 18 Tf 72 720 Td (Rider tecnico del evento con mesa de mezclas, microfonos y monitores de escenario) Tj ET'),
             _pdf('0 0 1 rg 100 100 300 300 re f'), 'Línea 1 con acentos áéí\nLínea 2'.encode('latin1'), os.urandom(3000), ('0123456789' * 25000).encode()]
    for s_, b_ in zip(stored, blobs):
        open(os.path.join(base, s_), 'wb').write(b_)
    img_big, img_small = pre % 50 + 'foto grande.jpg', pre % 51 + 'logo.png'
    _php_image(os.path.join(base, img_big), 3000, 2000, 'jpeg'); _php_image(os.path.join(base, img_small), 120, 80, 'png')
    subprocess.run(['chown', '-R', 'www-data:www-data', base])
    sql("UPDATE %s SET docs='%s', foto='%s' WHERE idItem=%s" % (ti, '\\n'.join(stored), img_small, iid))
    ok, d, t = M.tool(T['usr_ro'], 'get_record', {'module': mod, 'key': iid})
    fls = (d or {}).get('record', {}).get('docs__files', [])
    ck('get_record lista los ficheros (número y nombre original)', ok and len(fls) == 7 and fls[0] == {'file': 1, 'name': 'informe.docx'}, fls[:2])
    tk = T['usr_ro']
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs'}); ck('varios ficheros sin "file": pide cuál', not ok and 'indica' in e, e)
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 1})
    ck('docx → texto (párrafos y celdas, con ñ), token de solo lectura', ok and c[0]['type'] == 'text' and 'Rider técnico «ñ»' in c[0]['text'] and 'celda1\tcelda2' in c[0]['text'], (e, c[:1]))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 'presupuesto.xlsx'})
    ck('xlsx por nombre → hojas como texto', ok and '## Presupuesto' in c[0]['text'] and 'Técnico de sonido;;350.5' in c[0]['text'], (e, c[:1]))
    has_pop = bool(shutil.which('pdftotext'))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 3})
    if has_pop:
        ck('PDF con texto → texto (pdftotext)', ok and 'mesa de mezclas' in c[0]['text'] and m.get('pages') == 1, (e, m))
        ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 4})
        ck('PDF sin texto → imagen de la página (pdftoppm)', ok and c and c[-1]['type'] == 'image' and m.get('page_images') == [1], (e, m))
        ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 3, 'pages': '1'})
        ck('PDF con pages → imagen', ok and any(x['type'] == 'image' for x in c), (e, m))
        ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 3, 'pages': '9'}); ck('PDF página que no existe: error', not ok, e)
    else:
        ck('PDF sin poppler-utils: error que lo explica', not ok and 'poppler' in e, e)
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 5})
    ck('txt en Latin-1 → UTF-8', ok and 'acentos áéí' in c[0]['text'], (e, c[:1]))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 6}); ck('binario desconocido: error claro', not ok and 'no puede leer' in e, e)
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 7})
    ck('texto largo por trozos (next_offset) y resultado < 1 MB', ok and m.get('next_offset') == 100000 and n < 1000000, (e, m and m.get('next_offset'), n))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs', 'file': 7, 'offset': 200000})
    ck('segundo trozo hasta el final', ok and 'next_offset' not in m and m['returned_chars'] == 50000, (e, m))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'foto'})
    ck('imagen pequeña → bloque image sin cambios', ok and c[0]['type'] == 'image' and c[0]['mimeType'] == 'image/png' and not m.get('resized'), (e, m))
    sql("UPDATE %s SET foto='%s' WHERE idItem=%s" % (ti, img_big, iid))
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'foto'})
    ck('imagen grande → reducida, resultado < 1 MB', ok and c[0]['type'] == 'image' and m.get('resized') and n < 1000000, (e, m, n))
    # seguridad
    for name, a in [('campo que no es fichero', {'field': 'titulo'}), ('campo inexistente', {'field': 'nohay'}), ('número fuera de rango', {'field': 'docs', 'file': 99}),
                    ('nombre con ..', {'field': 'docs', 'file': '../../../config.php'}), ('registro inexistente', {'field': 'docs', 'key': 999999}),
                    ('argumento desconocido', {'field': 'docs', 'file': 1, 'path': '/etc/passwd'}), ('pages raro', {'field': 'docs', 'file': 3, 'pages': '1;id'})]:
        args = dict({'module': mod, 'key': iid}, **a)
        ok, m, c, n, e = _gf(tk, args); ck('get_file rechaza %s' % name, not ok, e[:100])
    secret = os.path.join(O.docroot, 'config.php')
    os.symlink(secret, os.path.join(sub, 'enlace.txt'))
    for name, val in [('ruta con ..', '../../config.php'), ('ruta absoluta', secret), ('enlace simbólico fuera de files/', '2026-12/enlace.txt')]:
        sql("UPDATE %s SET docs='%s' WHERE idItem=%s" % (ti, val, iid))
        ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs'})
        ck('valor guardado malicioso (%s): no lee nada' % name, not ok and 'no está en el servidor' in e and 'DB_' not in json.dumps(c), e[:100])
    os.remove(os.path.join(sub, 'enlace.txt'))
    sql("UPDATE %s SET docs='%s' WHERE idItem=%s" % (ti, stored[0], iid))
    ok, m, c, n, e = _gf(T['usr_ro'], {'module': 'admin/usuarios', 'key': 1, 'field': 'foto'})
    ck('módulo sin permiso o vetado: rechazado', not ok, e[:100])
    write_local_config({'files': {'enabled': False}})
    ok, m, c, n, e = _gf(tk, {'module': mod, 'key': iid, 'field': 'docs'})
    ck('files.enabled=false: get_file desactivado', not ok and 'desactivada' in e, e)
    write_local_config(None)
    ck('la auditoría guarda el fichero leído', bool(sql("SELECT 1 FROM mcp_audit WHERE tool='get_file' AND outcome='ok' AND message LIKE 'docs: informe.docx%'")))



def _db_docs(ti, iid, col='docs'):
    r = sql("SELECT %s FROM %s WHERE idItem=%s" % (col, ti, iid))
    v = ((r[0][0] or '') if r else '')
    v = '' if v == 'NULL' else v.replace('\\n', '\n')   # el cliente mysql escribe los saltos como \n
    return [x for x in v.split('\n') if x.strip()]


def _uptmp():
    import glob
    return glob.glob('/tmp/radmcp-up-*') + glob.glob('/tmp/systemd-private-*apache2*/tmp/radmcp-up-*')


def upload_section(D, ti, iid, T, W):
    section('6c. Subir y quitar ficheros (put_file / remove_file)')
    mod = D + '/' + ti; rw = T['usr_rw']
    base = os.path.join(O.docroot, 'files', O.db)
    before = _db_docs(ti, iid)
    ok, d, t = M.tool(rw, 'update_record', {'module': mod, 'key': iid, 'values': {'titulo': 'Con ficheros'}})
    ck('update_record de otro campo conserva los ficheros (antes los vaciaba)', ok and _db_docs(ti, iid) == before and before, (t[:150], _db_docs(ti, iid)))
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'resumen del bolo.md', 'text': '# Resumen\nMontaje a las 10:00, «ñ» y €'})
    docs = _db_docs(ti, iid)
    ck('put_file text (add): se añade con el nombre de RAD', ok and len(docs) == 2 and docs[0] == before[0] and re.match(r'^\d{4}-\d{1,2}/\d{1,2}-\d{1,2}-\d{1,2}-\d{1,2}\.(t_usr|\d+)\.resumen_del_bolo\.md$', docs[1])
       and d.get('file_name') == 'resumen_del_bolo.md' and len(d.get('files', [])) == 2, (t[:200], docs))
    ck('el fichero está en files/<bd>/ con el contenido en UTF-8', len(docs) == 2 and open(os.path.join(base, docs[-1]), 'rb').read() == '# Resumen\nMontaje a las 10:00, «ñ» y €'.encode(), docs)
    ok, m, c, n, e = _gf(T['usr_ro'], {'module': mod, 'key': iid, 'field': 'docs', 'file': 'resumen_del_bolo.md'})
    ck('get_file lee lo subido', ok and 'Montaje a las 10:00' in c[0]['text'], e)
    ck('no quedan temporales radmcp-up-*', not _uptmp(), _uptmp())
    tmpimg = os.path.join(O.docroot, 'files', 'tmp-mcp-test.png'); _php_image(tmpimg, 64, 48, 'png'); png = base64.b64encode(open(tmpimg, 'rb').read()).decode(); os.remove(tmpimg)
    oldfoto = _db_docs(ti, iid, 'foto')
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'foto', 'name': 'logo nuevo.png', 'base64': 'data:image/png;base64,' + png, 'mode': 'replace'})
    foto = _db_docs(ti, iid, 'foto')
    ck('put_file base64 (replace) en un campo de imagen', ok and len(foto) == 1 and foto[0].endswith('.logo_nuevo.png'), (t[:200], foto))
    gone = oldfoto and not os.path.exists(os.path.join(base, oldfoto[0]))
    ck('replace: RAD_unlink quita el anterior (a files/deleted si _DEF_KeepDelete=1)', gone, oldfoto)
    ok, m, c, n, e = _gf(T['usr_ro'], {'module': mod, 'key': iid, 'field': 'foto'})
    ck('get_file de la imagen subida', ok and c[0]['type'] == 'image', e)
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'foto', 'name': 'x.png', 'text': 'no soy una imagen'})
    ck('campo de imagen rechaza lo que no es imagen', not ok and 'imagen' in t and _db_docs(ti, iid, 'foto') == foto, t[:150])
    for nm, want in [('script.php', '.script.php.txt'), ('pagina.html', '.pagina.html.txt'), ('doble.php.jpg', '.doble.php.jpg.txt'), ('dibujo.svg', '.dibujo.svg.txt')]:
        ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': nm, 'text': '<?php echo 1;'})
        last = _db_docs(ti, iid)[-1]
        ck('nombre peligroso %s → .txt' % nm, ok and last.endswith(want) and os.path.exists(os.path.join(base, last)), (t[:150], last))
    n0 = len(_db_docs(ti, iid))
    for name, a in [('nombre con carpeta', {'name': '../x.txt', 'text': 'a'}), ('nombre que empieza por punto', {'name': '.htaccess', 'text': 'a'}),
                    ('sin contenido', {'name': 'a.txt'}), ('dos contenidos', {'name': 'a.txt', 'text': 'a', 'base64': 'YQ=='}),
                    ('base64 no válido', {'name': 'a.bin', 'base64': '###'}), ('vacío', {'name': 'a.txt', 'text': ''}),
                    ('campo que no es fichero', {'field': 'titulo', 'name': 'a.txt', 'text': 'a'}), ('mode raro', {'name': 'a.txt', 'text': 'a', 'mode': 'todo'}),
                    ('ruta temporal propia', {'name': 'a.txt', 'text': 'a', 'tmp': '/etc/passwd'}),
                    ('url http', {'name': 'a.txt', 'url': 'http://example.com/'}), ('url 127.0.0.1', {'name': 'a.txt', 'url': 'https://127.0.0.1/'}),
                    ('url red interna', {'name': 'a.txt', 'url': 'https://10.0.0.1/'}), ('url CGNAT', {'name': 'a.txt', 'url': 'https://100.64.0.1/'}),
                    ('url localhost', {'name': 'a.txt', 'url': 'https://localhost/'}), ('url con puerto', {'name': 'a.txt', 'url': 'https://example.com:8443/'}),
                    ('url con usuario', {'name': 'a.txt', 'url': 'https://u:p@example.com/'}), ('url file://', {'name': 'a.txt', 'url': 'file:///etc/passwd'})]:
        args = dict({'module': mod, 'key': iid, 'field': 'docs'}, **a)
        ok, d, t = M.tool(rw, 'put_file', args); ck('put_file rechaza %s' % name, not ok, t[:100])
    ck('los rechazos no cambian el registro', len(_db_docs(ti, iid)) == n0, _db_docs(ti, iid))
    ok, d, t = M.tool(T['usr_ro'], 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'a.txt', 'text': 'a'})
    ck('token de solo lectura no sube', not ok and 'lectura' in t, t[:100])
    ok, d, t = M.tool(rw, 'put_file', {'module': 'admin/usuarios', 'key': 1, 'field': 'foto', 'name': 'a.png', 'base64': png})
    ck('módulo sin permiso: rechazado', not ok, t[:100])
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'LICENSE.txt', 'url': 'https://github.com/python/cpython/raw/main/LICENSE'})
    last = _db_docs(ti, iid)[-1] if _db_docs(ti, iid) else ''
    ck('put_file url https (con redirección a otro servidor)', ok and last.endswith('.LICENSE.txt') and b'Python' in open(os.path.join(base, last), 'rb').read(), t[:200])
    write_local_config({'files': {'upload_max_bytes': 1000}})
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'a.txt', 'text': 'x' * 2000}); ck('tamaño máximo (text)', not ok and 'máximo' in t, t[:100])
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'a.txt', 'url': 'https://github.com/python/cpython/raw/main/LICENSE'})
    ck('tamaño máximo (url, se corta la descarga)', not ok and 'máximo' in t, t[:100])
    write_local_config({'files': {'upload': False}})
    st, dd, b = M.rpc(rw, 'tools/list'); nl = [x['name'] for x in dd['result']['tools']] if dd else []
    ck('files.upload=false: sin put_file/remove_file y get_file sigue', 'put_file' not in nl and 'remove_file' not in nl and 'get_file' in nl, nl)
    ok, d, t = M.tool(rw, 'put_file', {'module': mod, 'key': iid, 'field': 'docs', 'name': 'a.txt', 'text': 'a'}); ck('files.upload=false: put_file rechazado', not ok and 'desactivada' in t, t[:100])
    write_local_config(None)
    st, dd, b = M.rpc(rw, 'tools/list'); nl = [x['name'] for x in dd['result']['tools']] if dd else []
    ck('tools/list con escritura: put_file y remove_file', 'put_file' in nl and 'remove_file' in nl, nl)
    st, dd, b = M.rpc(T['usr_ro'], 'tools/list'); nl = [x['name'] for x in dd['result']['tools']] if dd else []
    ck('tools/list de solo lectura: sin put_file', 'put_file' not in nl and 'get_file' in nl, nl)
    # quitar
    docs = _db_docs(ti, iid); md = [x for x in docs if x.endswith('resumen_del_bolo.md')]
    ok, d, t = M.tool(rw, 'remove_file', {'module': mod, 'key': iid, 'field': 'docs'})
    ck('remove_file con varios ficheros y sin file: pide cuál', not ok and 'indica' in t, t[:100])
    ok, d, t = M.tool(rw, 'remove_file', {'module': mod, 'key': iid, 'field': 'docs', 'file': 'resumen_del_bolo.md'})
    after = _db_docs(ti, iid)
    ck('remove_file por nombre: fuera del campo y del disco (RAD_unlink)', ok and md and md[0] not in after and len(after) == len(docs) - 1
       and not os.path.exists(os.path.join(base, md[0])), (t[:150], after))
    ok, d, t = M.tool(rw, 'remove_file', {'module': mod, 'key': iid, 'field': 'docs', 'file': 99}); ck('remove_file número fuera de rango', not ok, t[:100])
    ok, d, t = M.tool(rw, 'remove_file', {'module': mod, 'key': iid, 'field': 'docs', 'file': 1})
    ck('remove_file por número', ok and _db_docs(ti, iid) == after[1:], (t[:150], _db_docs(ti, iid)))
    ok, d, t = M.tool(rw, 'get_record', {'module': mod, 'key': iid}); r = (d or {}).get('record', {})
    ck('get_record refleja los cambios', ok and len(r.get('docs__files', [])) == len(after) - 1 and r.get('titulo') == 'Con ficheros', r.get('docs__files'))
    st, hd, b = W['t_usr'].get('V_dir=%s&V_mod=%s&func=detail&par0=%s' % (D, ti, iid))
    # RAD oculta el nombre (op=download&file=<id>): se cuentan los enlaces y se descarga la imagen para compararla
    sec = re.search(r"IDV0_docs'(.*?)HIDV0_docs", b, re.S); nl = len(re.findall(r'op=download&(?:amp;)?file=', sec.group(1))) if sec else -1
    im = re.search(r"IDV0_foto'.*?SRC=\"index\.php\?([^\"]*op=download&(?:amp;)?file=[0-9a-f]+)", b, re.S)
    st2, hd2, b2 = W['t_usr'].get(im.group(1).replace('&amp;', '&')) if im else (0, {}, '')
    ck('la ficha web muestra los ficheros y la imagen subida (misma descarga)', st == 200 and nl == len(after) - 1 and im and st2 == 200 and 'PNG' in b2[:8], (st, nl, bool(im), st2, b2[:8]))
    ck('auditoría de put_file y remove_file', bool(sql("SELECT 1 FROM mcp_audit WHERE tool='put_file' AND outcome='ok' AND message LIKE 'docs: +resumen_del_bolo.md (text,%'"))
       and bool(sql("SELECT 1 FROM mcp_audit WHERE tool='remove_file' AND outcome='ok' AND message LIKE 'docs: -resumen_del_bolo.md%'")))
    ck('no quedan temporales radmcp-up-*', not _uptmp(), _uptmp())

def tok_ok(t):
    return M.rpc(t, 'ping')[0] == 200


# ---------------------------------------------------------------- web: MCP
def mcp_page(web, mod, data=None):
    st, hd, b = web.get('V_dir=mcp&V_mod=' + mod)
    if data is None: return st, b
    m = re.search(r"name=.mcp_csrf. value=.([A-Za-z0-9_\-]+)", b)
    d = dict(data); d.setdefault('mcp_csrf', m.group(1) if m else '')
    if d['mcp_csrf'] is None: d.pop('mcp_csrf')
    st, hd, b = web.req('/index.php?V_dir=mcp&V_mod=' + mod, d)
    return st, b


def make_token(web, name, write=False, dev=False, days=7, csrf=True):
    d = {'mcp_action': 'create', 'mcp_name': name, 'mcp_days': str(days)}
    if write: d['mcp_write'] = '1'
    if dev: d['mcp_dev'] = '1'
    if not csrf: d['mcp_csrf'] = None
    st, b = mcp_page(web, 'mistokens', d)
    m = re.search(r"class=.mcp-token.>(radmcp_pat_[A-Za-z0-9_\-]+)", b)
    return m.group(1) if m else None


# ---------------------------------------------------------------- web: usuarios
def create_user(adm, login, pw, profiles, active=True):
    f, b = adm.rad_form('V_dir=admin&V_mod=usuarios&func=new')
    if not f: return False
    ch = {'V0_usuario': login, 'V0_clave': pw, 'V0_admin': '0', 'V0_activo': '1' if active else '0',
          'V0_nombre': 'Prueba %s «ñ»' % login, 'V0_email': login + '@example.invalid', 'V0_lang': 'spanish'}
    adm.submit(f, ch, {'V0_perfil[]': profiles or ['']})
    return bool(sql("SELECT idusuario FROM usuarios WHERE usuario='%s'" % login))


def edit_user(adm, login, changes, profiles=None):
    uid = sql("SELECT idusuario FROM usuarios WHERE usuario='%s'" % login)[0][0]
    f, b = adm.rad_form('V_dir=admin&V_mod=usuarios&func=edit&par0=' + uid)
    if not f: return False
    adm.submit(f, changes, {'V0_perfil[]': profiles} if profiles is not None else None)
    return True


def install_files():
    dst = os.path.join(MODDIR, 'mcp')
    keep = None
    lp = os.path.join(dst, 'config.mcp.local.php')
    if os.path.exists(lp): keep = open(lp).read()
    shutil.rmtree(dst, ignore_errors=True)
    shutil.copytree(os.path.join(O.pkg, 'mcp'), dst)
    for root, ds, fs in os.walk(dst):
        os.chown(root, 0, 0); os.chmod(root, 0o755)
        for f in fs: p = os.path.join(root, f); os.chown(p, 0, 0); os.chmod(p, 0o644)
    if keep: open(lp, 'w').write(keep)
    time.sleep(3.2)   # opcache (revalidate_freq=2) aún sirve los ficheros anteriores


def web_install(adm):
    st, hd, b = adm.get('V_dir=mcp&V_mod=install')
    m = re.search(r"name=.mcp_csrf. value=.([A-Za-z0-9_\-]+)", b)
    st, hd, b = adm.req('/index.php?V_dir=mcp&V_mod=install', {'mcp_csrf': m.group(1) if m else '', 'mcp_action': 'install'})
    return b


def install_checks(b):
    return re.findall(r"<tr><td>([^<]+)</td><td class='mcp-(ok|bad)'>", b)


def mcp_rows():
    return int(sql("SELECT COUNT(*) FROM modulos WHERE directorio='mcp'")[0][0])


def mcp_tables():
    return sorted(r[0] for r in sql("SHOW TABLES LIKE 'mcp\\_%'"))


ALL_TABLES = sorted(['mcp_settings', 'mcp_tokens', 'mcp_clients', 'mcp_oauth_req', 'mcp_codes', 'mcp_devhistory', 'mcp_audit', 'mcp_rate', 'mcp_nonce'])


def main():
    mark = log_mark()
    rad3 = os.path.exists(os.path.join(MODDIR, 'phpGenRAD', 'lib.gen3.php'))
    print('RAD %s · %s · BD %s · instalación %s' % ('3' if rad3 else '2', O.base, O.db, O.install))

    # ============================================================ 1. instalación
    section('1. Instalación del paquete')
    adm = Web(O.base, O.host)
    ck('login web de admin', adm.login('admin', ADMINPW))
    ck('no hay restos de MCP antes de instalar', not mcp_tables() and mcp_rows() == 0, mcp_tables())
    install_files()
    st, d, b = M.rpc('', 'initialize')
    ck('mcp.php sin instalar en BD no da error PHP ni rutas', st in (401, 500, 503) and '/var/www' not in b and 'Fatal' not in b, (st, b[:150]))
    if O.install == 'web':
        st, hd, b = adm.get('V_dir=mcp&V_mod=install')
        ck('página de instalación (antes)', st == 200 and 'Instalar' in b, st)
        b = web_install(adm)
    else:
        rc, err = sqlfile(os.path.join(O.pkg, 'install.sql')); ck('install.sql se importa', rc == 0, err)
        rc, err = sqlfile(os.path.join(O.pkg, 'install.sql')); ck('install.sql se puede importar dos veces', rc == 0, err)
        st, hd, b = adm.get('V_dir=mcp&V_mod=install')
    chk = install_checks(b)
    ck('comprobaciones del instalador presentes', len(chk) >= 5, len(chk))
    ck('todas las comprobaciones OK', all(x[1] == 'ok' for x in chk), [x[0] for x in chk if x[1] != 'ok'])
    ck('9 tablas mcp_*', mcp_tables() == ALL_TABLES, mcp_tables())
    ck('3 entradas de menú', mcp_rows() == 3, mcp_rows())
    if O.install == 'web':
        web_install(adm); ck('instalar dos veces no duplica el menú', mcp_rows() == 3, mcp_rows())
    else:
        b = web_install(adm); ck('pulsar Instalar tras install.sql no duplica el menú', mcp_rows() == 3 and all(x[1] == 'ok' for x in install_checks(b)), mcp_rows())
    st, hd, b = M.w.req('/modules/mcp/worker.php', '{}', {'Content-Type': 'application/json'}, follow=False)
    ck('worker.php sin firma: 404', st == 404, st)
    st, hd, b = M.w.req('/modules/mcp/install.php', None, follow=False)
    ck('ficheros del módulo no se abren directamente', st == 404 and len(b) < 300, (st, b[:80]))
    for f in ('config.mcp.php', 'lib/common.php', 'lib/worker_gen3.php'):
        st, hd, b = M.w.req('/modules/mcp/' + f, None, follow=False)
        ck('acceso directo a %s: vacío' % f, st in (403, 404) or len(b.strip()) == 0, (st, b[:60]))

    # ============================================================ 2. usuarios nuevos por la web
    section('2. Usuarios nuevos (alta por la web de RAD)')
    U = {'t_sys': ['sys'], 't_usr': ['usr'], 't_dev': ['dev'], 't_nada': [], 't_off': ['usr']}
    PW = {u: 'Pw-' + secrets.token_hex(6) for u in U}
    for u, p in U.items():
        ck('alta web de %s %s' % (u, p), create_user(adm, u, PW[u], [',%s,' % x for x in p], active=(u != 't_off')))
    row = sql("SELECT perfil, activo, nombre FROM usuarios WHERE usuario='t_usr'")
    ck('perfil y nombre guardados como en la web', row and row[0][0] == ',usr,' and row[0][1] == '1' and 'Prueba' in row[0][2], row)
    W = {}
    for u in U:
        W[u] = Web(O.base, O.host)
        okl = W[u].login(u, PW[u])
        ck('login web de %s' % u, okl if u != 't_off' else not okl)

    # ============================================================ 3. tokens personales
    section('3. Tokens personales (Mi Escritorio → Tokens MCP)')
    T = {}
    st, b = mcp_page(adm, 'mistokens')
    ck('admin ve la página de tokens y la casilla del generador', st == 200 and "name='mcp_dev'" in b, st)
    T['admin_ro'] = make_token(adm, 'admin ro')
    T['admin_rw'] = make_token(adm, 'admin rw', write=True)
    T['admin_dev'] = make_token(adm, 'admin dev', write=True, dev=True)
    st, b = mcp_page(W['t_sys'], 'mistokens'); ck('t_sys (sys) ve la casilla del generador', "name='mcp_dev'" in b)
    T['sys_dev'] = make_token(W['t_sys'], 'sys dev', write=True, dev=True)
    T['sys_rw'] = make_token(W['t_sys'], 'sys rw', write=True)
    st, b = mcp_page(W['t_usr'], 'mistokens'); ck('t_usr (usr) NO ve la casilla del generador', st == 200 and "name='mcp_dev'" not in b, st)
    T['usr_rw'] = make_token(W['t_usr'], 'usr rw', write=True, dev=True)   # dev forzado: no debe concederse
    T['usr_ro'] = make_token(W['t_usr'], 'usr ro')
    T['dev_rw'] = make_token(W['t_dev'], 'dev rw', write=True, dev=True)
    T['nada'] = make_token(W['t_nada'], 'nada')
    for k in ('admin_ro', 'admin_rw', 'admin_dev', 'sys_dev', 'sys_rw', 'usr_rw', 'usr_ro', 'dev_rw'):
        ck('token %s creado' % k, bool(T[k]))
    ck('sin CSRF no se crea token', make_token(W['t_usr'], 'sin csrf', csrf=False) is None)
    ck('t_nada (sin perfiles): %s' % ('tiene token' if T['nada'] else 'no puede crear token'), True)
    big = make_token(W['t_usr'], 'largo', days=99999)
    if big:
        e = sql("SELECT DATEDIFF(expires_at, NOW()) FROM mcp_tokens WHERE token_hash='%s'" % hashlib.sha256(big.encode()).hexdigest())
        ck('caducidad limitada a token_max_days', e and int(e[0][0]) <= 366, e)
    ok, d, t = M.tool(T['usr_rw'], 'whoami'); ck('whoami t_usr', ok and d['usuario'] == 't_usr' and d['perfiles'] == ['usr'], t[:200])
    ck('a t_usr no se le concede rad.dev aunque lo pida', ok and 'rad.dev' not in d['token']['scope'], d and d['token'])
    ok, d, t = M.tool(T['dev_rw'], 'whoami'); ck('a t_dev (perfil dev, sin Generador en RAD) tampoco', ok and 'rad.dev' not in d['token']['scope'], t[:200])
    ok, d, t = M.tool(T['sys_dev'], 'whoami'); ck('t_sys tiene rad.dev', ok and 'rad.dev' in d['token']['scope'], t[:200])
    ok, d, t = M.tool(T['admin_ro'], 'whoami'); ck('token de solo lectura: scope rad.read', ok and d['token']['scope'] == 'rad.read', d and d['token'])
    ck('el token no se guarda en claro', not sql("SELECT id FROM mcp_tokens WHERE token_hash='%s' OR token_hint='%s'" % (T['admin_rw'], T['admin_rw'])))
    ck('se guarda su sha256', bool(sql("SELECT id FROM mcp_tokens WHERE token_hash='%s'" % hashlib.sha256(T['admin_rw'].encode()).hexdigest())))

    # ============================================================ 4. protocolo
    section('4. Protocolo MCP')
    st, hd, b = M.raw('', {'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {}})
    wa = hd.get('WWW-Authenticate', '')
    ck('sin token: 401 + WWW-Authenticate con resource_metadata', st == 401 and 'resource_metadata=' in wa, (st, wa))
    ck('token falso: 401', M.rpc('radmcp_pat_' + 'x' * 43, 'ping')[0] == 401)
    st, d, b = M.rpc(T['admin_rw'], 'initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}})
    PKGV = re.search(r"MCP_VERSION', '([0-9.]+)", open(os.path.join(O.pkg, 'mcp/lib/common.php')).read()).group(1)
    ck('initialize (versión ' + PKGV + ' del paquete)', st == 200 and d and d['result'].get('serverInfo', {}).get('version') == PKGV, d and d.get('result', {}).get('serverInfo'))
    ck('initialize trae instrucciones', d and 'instructions' in d['result'] and 'admin' in d['result']['instructions'])
    st, hd, b = M.raw(T['admin_rw'], {'jsonrpc': '2.0', 'method': 'notifications/initialized'})
    ck('notificación: 202', st == 202, st)
    ck('ping', M.rpc(T['admin_rw'], 'ping')[0] == 200)
    st, d, b = M.rpc(T['admin_rw'], 'no/existe'); ck('método desconocido: -32601', d and d.get('error', {}).get('code') == -32601, b[:120])
    st, hd, b = M.raw(T['admin_rw'], '{no json'); ck('JSON roto: -32700', '-32700' in b, b[:120])
    st, hd, b = M.raw(T['admin_rw'], None, method='GET'); ck('GET al endpoint: 405', st == 405, st)
    st, hd, b = M.raw(T['admin_rw'], None, method='OPTIONS'); ck('OPTIONS: 204', st in (200, 204), st)
    def names(tk): return [x['name'] for x in M.rpc(tk, 'tools/list')[1]['result']['tools']]
    n_ro, n_rw, n_dev, n_usr = names(T['admin_ro']), names(T['admin_rw']), names(T['admin_dev']), names(T['usr_rw'])
    ck('tools/list solo lectura: sin escritura ni dev', 'search' in n_ro and 'create_record' not in n_ro and not any(x.startswith('dev_') for x in n_ro), n_ro)
    ck('tools/list escritura: create/update/delete, sin dev', all(x in n_rw for x in ('create_record', 'update_record', 'delete_record')) and not any(x.startswith('dev_') for x in n_rw), n_rw)
    ck('tools/list dev: 8 herramientas dev_*', len([x for x in n_dev if x.startswith('dev_')]) == 8, [x for x in n_dev if x.startswith('dev_')])
    ck('tools/list t_usr: sin dev', not any(x.startswith('dev_') for x in n_usr))
    st, d, b = M.rpc(T['admin_rw'], 'resources/list'); ck('resources/list', st == 200 and d and 'resources' in d.get('result', {}), b[:120])
    # metadatos OAuth
    st, hd, b = M.w.req(re.search(r'resource_metadata="([^"]+)"', wa).group(1).replace(re.match(r'https?://[^/]+', wa.split('resource_metadata="')[1]).group(0), O.base), follow=False)
    ck('metadatos del recurso (RFC 9728)', st == 200 and '"authorization_servers"' in b, (st, b[:120]))

    # ============================================================ 5. datos
    section('5. Datos: lectura y escritura con permisos de RAD')
    ok, d, t = M.tool(T['admin_rw'], 'list_modules', {'include_hidden': True})
    mods = {m['module']: m for m in d['modules']} if ok else {}
    ck('list_modules admin', ok and 'admin/usuarios' in mods and 'admin/modulos' in mods, t[:200])
    ck('vetados no salen (phpGenRAD, utilsdev, phpDBAdmin, mcp, coremods, admin/bloques)',
       ok and not [m for m in mods if re.match(r'(phpGenRAD|utilsdev|phpDBAdmin|mcp|coremods)/', m) or m == 'admin/bloques'], [m for m in mods if re.match(r'(phpGenRAD|utilsdev|phpDBAdmin|mcp|coremods)/', m)])
    ck('admin/usuarios es crud', mods.get('admin/usuarios', {}).get('kind') == 'crud', mods.get('admin/usuarios'))
    ok, d, t = M.tool(T['usr_ro'], 'list_modules'); um = [m['module'] for m in d['modules']] if ok else []
    ck('t_usr no ve Administración', ok and not [m for m in um if m.startswith('admin/')], um)
    ok, d, t = M.tool(T['sys_rw'], 'list_modules'); ck('t_sys ve admin/usuarios', ok and 'admin/usuarios' in [m['module'] for m in d['modules']], t[:150])
    ok, d, t = M.tool(T['sys_rw'], 'describe_module', {'module': 'admin/usuarios'})
    fl = {f['name']: f for f in d['fields']} if ok else {}
    ck('describe admin/usuarios', ok and 'usuario' in fl and d['key'] == ['idusuario'], t[:200])
    ck('no expone clave ni poppassword', ok and 'clave' not in fl and 'poppassword' not in fl, list(fl)[:30])
    ck('perfil/admin/activo/usuario de solo lectura', ok and all(fl.get(x, {}).get('can_update') is False for x in ('perfil', 'admin', 'activo', 'usuario')), {x: fl.get(x, {}).get('can_update') for x in ('perfil', 'admin', 'activo', 'usuario')})
    ok, d, t = M.tool(T['sys_rw'], 'search', {'module': 'admin/usuarios', 'filters': [{'field': 'usuario', 'op': 'BEGIN', 'value': 't_'}]})
    ck('search BEGIN t_ = 5 usuarios', ok and d['total'] == 5, t[:200])
    ck('search no devuelve clave', ok and all('clave' not in r for r in d['rows']))
    ok, d, t = M.tool(T['sys_rw'], 'search', {'module': 'admin/usuarios', 'filters': [{'field': 'nombre', 'op': 'LIKE', 'value': '«ñ»'}]})
    ck('search LIKE con «ñ» (UTF-8 ↔ latin1)', ok and d['total'] == 5, t[:200])
    uid_usr = sql("SELECT idusuario FROM usuarios WHERE usuario='t_usr'")[0][0]
    ok, d, t = M.tool(T['sys_rw'], 'get_record', {'module': 'admin/usuarios', 'key': uid_usr})
    ck('get_record usuario', ok and d['record']['usuario'] == 't_usr' and 'clave' not in d['record'], t[:200])
    ok, d, t = M.tool(T['sys_rw'], 'list_values', {'module': 'admin/usuarios', 'field': 'lang'})
    ck('list_values', ok and 'spanish' in [v['value'] for v in d['values']], t[:200])
    ok, d, t = M.tool(T['sys_rw'], 'export', {'module': 'admin/usuarios', 'filters': [{'field': 'usuario', 'op': 'BEGIN', 'value': 't_'}]})
    ck('export CSV', ok and ';' in t and 't_usr' in t and 'clave' not in t.split('\n')[0].split(';'), t[:200])
    ok, d, t = M.tool(T['sys_rw'], 'update_record', {'module': 'admin/usuarios', 'key': uid_usr, 'values': {'telefono': '600 000 000', 'observaciones': "línea 1\nlínea \"2\" 'x' ñ"}})
    row = sql("SELECT telefono, perfil, usuario, clave<>'' FROM usuarios WHERE idusuario=%s" % uid_usr)
    ck('update_record usuarios (teléfono)', ok and row[0][0] == '600 000 000', (t[:200], row))
    ck('update no toca perfil, usuario ni clave', row[0][1] == ',usr,' and row[0][2] == 't_usr' and row[0][3] == '1', row)
    ok2 = Web(O.base, O.host).login('t_usr', PW['t_usr']); ck('t_usr sigue entrando por la web tras el update', ok2)
    ok, d, t = M.tool(T['sys_rw'], 'update_record', {'module': 'admin/usuarios', 'key': uid_usr, 'values': {'perfil': [',sys,']}})
    ck('no se puede cambiar perfil por MCP', not ok, t[:150])
    ok, d, t = M.tool(T['sys_rw'], 'update_record', {'module': 'admin/usuarios', 'key': uid_usr, 'values': {'clave': 'x'}})
    ck('no se puede cambiar la clave por MCP', not ok, t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'describe_module', {'module': 'admin/usuarios'}); ck('t_usr no abre admin/usuarios', not ok, t[:120])
    ok, d, t = M.tool(T['admin_ro'], 'update_record', {'module': 'admin/usuarios', 'key': uid_usr, 'values': {'telefono': '1'}})
    ck('token de solo lectura no escribe', not ok, t[:120])
    for m in ('phpGenRAD/indexRAD', 'utilsdev/shell', 'utilsdev/filemanager', 'phpDBAdmin/index', 'mcp/admin', 'mcp/mistokens', 'coremods/usercontrol', 'admin/bloques', '../admin/usuarios', 'admin/../admin/usuarios', 93):
        ok, d, t = M.tool(T['admin_rw'], 'describe_module', {'module': m}); ck('vetado/ruta mala: %s' % m, not ok, t[:100])
        ok, d, t = M.tool(T['admin_rw'], 'view_module', {'module': m}); ck('view_module vetado: %s' % m, not ok, t[:100])
    # escritura en admin/modulos (núcleo)
    lit = "Prueba «ñ» 'x' \"y\" " + RUN
    ok, d, t = M.tool(T['admin_rw'], 'create_record', {'module': 'admin/modulos', 'values': {'grupomenu': 'Pruebas', 'literalmenu': lit, 'directorio': 'nada', 'fichero': 'nada', 'activo': '0', 'visible': '0'}})
    mid = ok and list(d['key'].values())[0]
    ck('create_record admin/modulos', ok and d['record']['literalmenu'] == lit, t[:200])
    if mid:
        ok, d, t = M.tool(T['admin_rw'], 'get_record', {'module': 'admin/modulos', 'key': mid}); ck('acentos y comillas iguales al leer', ok and d['record']['literalmenu'] == lit, d and d['record'].get('literalmenu'))
        ok, d, t = M.tool(T['admin_rw'], 'update_record', {'module': 'admin/modulos', 'key': mid, 'values': {'orden': 77}}); ck('update_record admin/modulos', ok and str(d['record']['orden']) == '77', t[:150])
        ok, d, t = M.tool(T['admin_rw'], 'delete_record', {'module': 'admin/modulos', 'key': mid}); ck('delete_record admin/modulos', ok and not sql('SELECT 1 FROM modulos WHERE idmodulo=%s' % mid), t[:150])
        log = os.path.join(O.docroot, 'privado', O.db + '.log.sql')
        ck('las escrituras quedan en el log SQL de RAD con el usuario', os.path.exists(log) and ('admin' in open(log, encoding='latin1').read()[-20000:]), log)
    # inyecciones
    inj = [
        ('comilla en valor', {'filters': [{'field': 'usuario', 'value': "x' OR '1'='1"}]}),
        ('barra final', {'filters': [{'field': 'usuario', 'value': "t_usr\\"}]}),
        ('barra + comilla', {'filters': [{'field': 'usuario', 'value': "\\' OR 1=1 -- "}]}),
        ('BETWEEN value_to con comilla (R19)', {'filters': [{'field': 'usuario', 'op': 'BETWEEN', 'value': 'a', 'value_to': "z' OR '1'='1"}]}),
        ('LIKE con %', {'filters': [{'field': 'usuario', 'op': 'LIKE', 'value': "%' OR '1'='1"}]}),
    ]
    total_all = M.tool(T['sys_rw'], 'search', {'module': 'admin/usuarios'})[1]['total']
    for name, args in inj:
        ok, d, t = M.tool(T['sys_rw'], 'search', dict(args, module='admin/usuarios'))
        ck('inyección SQL (%s) no devuelve todo' % name, (not ok) or d['total'] < total_all, (ok, d and d['total'], t[:100]))
    for name, args in [('order_by con ;', {'order_by': 'usuario; DROP TABLE x'}), ('order_by subconsulta', {'order_by': '(SELECT 1)'}),
                       ('campo vetado en filtro', {'filters': [{'field': 'clave', 'value': 'x'}]}), ('operador no admitido', {'filters': [{'field': 'usuario', 'op': 'IN', 'value': '1'}]}),
                       ('campo inexistente', {'filters': [{'field': 'no_existe', 'value': '1'}]}), ('campos vetados en fields', {'fields': ['usuario', 'clave']})]:
        ok, d, t = M.tool(T['sys_rw'], 'search', dict(args, module='admin/usuarios'))
        ck('rechaza %s' % name, not ok, t[:100])
    ok, d, t = M.tool(T['sys_rw'], 'get_record', {'module': 'admin/usuarios', 'key': '1 OR 1=1'}); ck('clave "1 OR 1=1" no devuelve un registro', not ok, t[:100])
    for var in ('dbhost', 'SQL_DEBUG', 'sessionType', 'PHPSESSID', 'RAD_cfg', 'RAD_defaultfilter', 'V_dir'):
        ok, d, t = M.tool(T['sys_rw'], 'search', {'module': 'admin/usuarios', var: 'x'}); ck('argumento global %s rechazado' % var, not ok, t[:80])
    ok, d, t = M.tool(T['sys_rw'], 'create_record', {'module': 'admin/usuarios', 'values': {'usuario': 't_x', 'admin': '1', 'perfil': [',sys,']}})
    ck('no se crean usuarios admin por MCP', not ok or not sql("SELECT 1 FROM usuarios WHERE usuario='t_x' AND (admin='1' OR perfil LIKE '%sys%')"), t[:120])
    sql("DELETE FROM usuarios WHERE usuario='t_x'")
    # módulos de página
    pages = [m for m, x in mods.items() if x.get('kind') == 'page']
    if pages:
        ok, d, t = M.tool(T['admin_rw'], 'view_module', {'module': pages[0]}); ck('view_module %s' % pages[0], ok and len(t) > 20, t[:120])
    else:
        ck('no hay módulos de página en esta instalación (view_module sin probar)', True)

    # ============================================================ 6. generador
    section('6. Generador por MCP (dev_*) · ' + ('RAD 3, sin .prj' if rad3 else 'RAD 2, genform/genmod con .prj.php'))
    D = 'TMCP'; tc, ti = 'TMCP_cat', 'TMCP_item'
    dv = T['sys_dev']
    ok, d, t = M.tool(dv, 'dev_schema'); ck('dev_schema', ok and 'tables' in d and 'profiles' in d, t[:200])
    ck('dev_schema no ofrece tablas vetadas', ok and not [x for x in d['tables'] if (x if isinstance(x, str) else x.get('table', '')).startswith(('usuarios', 'mcp_', 'modulos'))], '')
    cols_cat = [{'name': 'idCat', 'type': 'int', 'primary': True, 'auto_increment': True}, {'name': 'nombre', 'type': 'varchar', 'length': 60, 'nullable': False},
                {'name': 'activo', 'type': 'tinyint', 'default': 1}]
    cols_item = [{'name': 'idItem', 'type': 'int', 'primary': True, 'auto_increment': True}, {'name': 'idCat', 'type': 'int'},
                 {'name': 'titulo', 'type': 'varchar', 'length': 120}, {'name': 'precio', 'type': 'decimal', 'length': 10, 'scale': 2},
                 {'name': 'fecha', 'type': 'date'}, {'name': 'estado', 'type': 'varchar', 'length': 1}, {'name': 'nota', 'type': 'text'}]
    ok, d, t = M.tool(dv, 'dev_create_table', {'table': tc, 'columns': cols_cat}); ck('dev_create_table ' + tc, ok, t[:150])
    ok, d, t = M.tool(dv, 'dev_create_table', {'table': ti, 'columns': cols_item}); ck('dev_create_table ' + ti, ok, t[:150])
    ok, d, t = M.tool(dv, 'dev_create_table', {'table': tc, 'columns': cols_cat}); ck('no crea una tabla que ya existe', not ok, t[:100])
    for name, a in [('tabla vetada', {'table': 'usuarios_x', 'columns': cols_cat}), ('columna con espacio', {'table': 'TMCP_x', 'columns': [{'name': 'a b', 'type': 'int'}]}),
                    ('nombre con comilla', {'table': "TMCP_x'", 'columns': cols_cat}), ('default con comilla', {'table': 'TMCP_x', 'columns': [{'name': 'a', 'type': 'varchar', 'length': 5, 'default': "a'b"}]})]:
        ok, d, t = M.tool(dv, 'dev_create_table', a); ck('dev_create_table rechaza %s' % name, not ok or name == 'default con comilla', t[:100])
    sql('DROP TABLE IF EXISTS TMCP_x')
    menu = {'group': 'Pruebas MCP', 'profiles': ['sys', 'usr']}
    ok, d, t = M.tool(dv, 'dev_generate_module', {'table': tc, 'directory': D, 'title': 'Categorías', 'menu': dict(menu, label='Categorías'),
                                                  'fields': {'activo': {'widget': 'checkbox'}, 'nombre': {'title': 'Nombre', 'searchable': True}}})
    ck('dev_generate_module ' + tc, ok and d.get('check', {}).get('ok', True), t[:250])
    ok, d, t = M.tool(dv, 'dev_generate_module', {'table': ti, 'directory': D, 'title': 'Artículos', 'menu': dict(menu, label='Artículos'),
                                                  'fields': {'idCat': {'widget': 'plistdb', 'title': 'Categoría', 'list': {'table': tc, 'key': 'idCat', 'label': 'nombre'}},
                                                             'estado': {'widget': 'plist', 'options': [{'value': 'a', 'label': 'Abierto'}, {'value': 'c', 'label': 'Cerrado'}]},
                                                             'nota': {'widget': 'text', 'tab': 'Notas'}, 'fecha': {'widget': 'date'}}})
    ck('dev_generate_module ' + ti, ok, t[:250])
    php_i = os.path.join(MODDIR, D, ti + '.php'); src = open(php_i, encoding='latin1').read() if os.path.exists(php_i) else ''
    if rad3:
        ck('RAD 3: escribe solo el .php (RAD_campo + RAD_modulo.php)', 'RAD_campo(' in src and 'RAD_modulo.php' in src and not os.path.exists(php_i.replace('.php', '.prj.php')))
    else:
        ck('RAD 2: escribe .php y .prj.php ($findex)', '$findex[' in src and os.path.exists(php_i.replace('.php', '.prj.php')))
    ck('el menú tiene grupo y entradas', len(sql("SELECT 1 FROM modulos WHERE directorio='%s'" % D)) >= 2 and bool(sql("SELECT 1 FROM modulos WHERE grupomenu='Pruebas MCP' AND (fichero='' OR fichero IS NULL)")))
    ck('cabecera del grupo y entradas con bloque izquierdo (si no, no sale el menú lateral)',
       sql("SELECT COUNT(*) FROM modulos WHERE (directorio='%s' OR grupomenu='Pruebas MCP') AND bloqueizquierdo='1'" % D)[0][0] == '3', sql("SELECT idmodulo, fichero, bloqueizquierdo FROM modulos WHERE grupomenu='Pruebas MCP'"))
    ok, d, t = M.tool(dv, 'dev_generate_module', {'table': ti, 'directory': D}); ck('no genera otra vez un módulo que existe', not ok, t[:100])
    # CRUD por t_usr (perfil usr en el menú)
    ok, d, t = M.tool(T['usr_rw'], 'list_modules'); um = [m['module'] for m in d['modules']] if ok else []
    ck('t_usr ve los módulos nuevos (sin volver a entrar)', D + '/' + ti in um and D + '/' + tc in um, um)
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + tc, 'values': {'nombre': 'Ferretería «ñ»', 'activo': True}})
    cid = ok and list(d['key'].values())[0]; ck('t_usr crea categoría', ok, t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'list_values', {'module': D + '/' + ti, 'field': 'idCat'})
    ck('list_values de la lista de BD', ok and str(cid) in [str(v['value']) for v in d['values']], t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + ti, 'values': {'idCat': cid, 'titulo': 'Martillo "grande"', 'precio': '12.50', 'fecha': '2026-12-27', 'estado': 'a', 'nota': 'a\nb'}})
    iid = ok and list(d['key'].values())[0]
    ck('t_usr crea artículo', ok and d['record'].get('idCat__label') == 'Ferretería «ñ»' and d['record'].get('estado__label') == 'Abierto', t[:250])
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + ti, 'values': {'estado': 'z'}})
    ck('valor fuera de la lista: rechazado', not ok, t[:100])
    ok, d, t = M.tool(T['usr_rw'], 'search', {'module': D + '/' + ti, 'filters': [{'field': 'titulo', 'op': 'LIKE', 'value': 'grande'}]})
    ck('search en el módulo generado', ok and d['total'] == 1, t[:150])
    # cambios
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'options': {'rows_per_page': 15, 'order_by': 'fecha DESC', 'filter': "estado<>'x'"},
                                                'fields': {'titulo': {'title': 'Título', 'searchable': True}}, 'reason': 'prueba'})
    ck('dev_update_module opciones y campos', ok, t[:200])
    ok, d, t = M.tool(dv, 'dev_add_columns', {'table': ti, 'columns': [{'name': 'telefono', 'type': 'varchar', 'length': 20}]}); ck('dev_add_columns', ok, t[:120])
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'add_columns': {'telefono': {'title': 'Teléfono'}}}); ck('añadir la columna al módulo', ok, t[:150])
    ftab = {f['name']: f['tab'] for f in d['definition']['fields']} if ok else {}
    ck('columna añadida sin solapa va a la primera solapa (no a "Notas")', ftab.get('telefono') == 'Datos', ftab)
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + tc, 'add_subrecords': [{'module': D + '/' + ti, 'link': 'idCat', 'title': 'Artículos', 'tab': 'Artículos'}]})
    ck('sub-listado hijo', ok, t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'get_record', {'module': D + '/' + tc, 'key': cid})
    sr = d and d.get('subrecords') or []
    ck('get_record con sub-listado', ok and sr and sr[0].get('rows') and sr[0]['rows'][0].get('titulo') == 'Martillo "grande"', (t[:200], sr and sr[0].get('module')))
    ok, d, t = M.tool(T['usr_rw'], 'describe_module', {'module': D + '/' + ti}); fl = {f['name']: f for f in d['fields']} if ok else {}
    ck('describe refleja los cambios (título, teléfono)', fl.get('titulo', {}).get('title') == 'Título' and fl.get('telefono', {}).get('title') == 'Teléfono', {k: fl.get(k, {}).get('title') for k in ('titulo', 'telefono')})
    ok, d, t = M.tool(dv, 'dev_get_module', {'module': D + '/' + ti}); vers = d.get('versions', []) if ok else []
    ck('dev_get_module con versiones', ok and len(vers) >= 2, (t[:120], len(vers)))
    if vers:
        oldest = min(v['version'] for v in vers)
        ok, d, t = M.tool(dv, 'dev_restore_module', {'module': D + '/' + ti, 'version': oldest}); back = ok and d.get('saved_current_as')
        ck('dev_restore_module a la primera versión', ok and d.get('check', {}).get('ok'), t[:150])
        ok2, d2, t2 = M.tool(T['usr_rw'], 'describe_module', {'module': D + '/' + ti})
        ck('la primera versión no tiene teléfono', ok2 and 'telefono' not in [f['name'] for f in d2['fields']])
        ok, d, t = M.tool(dv, 'dev_restore_module', {'module': D + '/' + ti, 'version': back}); ck('deshacer la restauración', ok, t[:150])
        ok2, d2, t2 = M.tool(T['usr_rw'], 'describe_module', {'module': D + '/' + ti})
        ck('vuelve el teléfono', ok2 and 'telefono' in [f['name'] for f in d2['fields']])
    # widgets de búsqueda: popupdb y sus variantes con botón y caja (phpGenRAD los ofrece todos)
    modfile = os.path.join(O.docroot, 'modules', D, ti + '.php')
    for w in ('bpopupdb', 'fpopupdb', 'fbpopupdb', 'popupdb'):
        ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'fields': {'idCat': {'widget': w}}})
        fd = {f['name']: f for f in d['definition']['fields']} if ok else {}
        src = open(modfile, encoding='latin1').read()
        ck('widget %s: se genera y conserva tabla:clave:literal' % w, ok and d.get('check', {}).get('ok') and fd.get('idCat', {}).get('widget') == w
           and fd['idCat'].get('extra') == tc + ':idCat:nombre' and re.search(r'(dtype"\s*=>\s*"|->dtype=")%s"' % w, src), (t[:200], fd.get('idCat')))
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'fields': {'idCat': {'widget': 'fbpopupdb', 'list': {'table': tc, 'key': 'idCat', 'label': 'nombre'}}}})
    ck('fbpopupdb con list', ok and d.get('check', {}).get('ok'), t[:150])
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'fields': {'titulo': {'help': 'Nombre del artículo'}}})
    ck('otro cambio en el mismo módulo con fbpopupdb', ok and d.get('check', {}).get('ok'), t[:150])
    ok, d, t = M.tool(dv, 'dev_get_module', {'module': D + '/' + ti}); fd = {f['name']: f for f in d['fields']} if ok else {}
    ck('dev_get_module devuelve widget fbpopupdb', fd.get('idCat', {}).get('widget') == 'fbpopupdb', fd.get('idCat'))
    ok, d, t = M.tool(T['usr_rw'], 'get_record', {'module': D + '/' + ti, 'key': iid})
    ck('get_record con fbpopupdb (etiqueta de la otra tabla)', ok and d['record'].get('idCat__label') == 'Ferretería «ñ»', t[:200])
    ok, d, t = M.tool(T['usr_rw'], 'search', {'module': D + '/' + ti, 'filters': [{'field': 'idCat', 'op': '=', 'value': cid}]}); ck('search por el campo fbpopupdb', ok and d['rows'], t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'list_values', {'module': D + '/' + ti, 'field': 'idCat'}); ck('list_values del campo fbpopupdb', ok and any(str(v.get('value')) == str(cid) for v in d.get('values', [])), t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + ti, 'values': {'idCat': cid, 'titulo': 'Con búsqueda'}})
    ck('create_record con fbpopupdb', ok and d['record'].get('idCat__label') == 'Ferretería «ñ»', t[:200])
    nid = ok and d['key'].get('idItem')
    st, hd, b = W['t_usr'].get('V_dir=%s&V_mod=%s&func=edit&par0=%s' % (D, ti, iid))
    ck('web: edición con fbpopupdb sin errores', st == 200 and 'Fatal error' not in b and 'search_js' in b, (st, 'search_js' in b))
    # la URL la monta el JS de RAD (RAD_dosel_V0_<campo>): search_js del propio módulo con el texto en vlit
    q = 'V_prevfunc=edit&func=search_js&searchfield=V0_idCat&searchval=&param=&headeroff=x&footeroff=x&V_dir=%s&V_mod=%s&vlit=' % (D, ti)
    st, hd, b = W['t_usr'].get(q + urllib.parse.quote('Ferret'.encode('latin1'))); st0, hd0, b0 = W['t_usr'].get(q + 'zzzz')
    ck('web: la búsqueda con texto (search_js&vlit) encuentra la categoría', st == 200 and 'Fatal error' not in b and '>Ferreter' in b and '>Ferreter' not in b0, (st, st0, len(b), len(b0)))
    if nid: sql('DELETE FROM %s WHERE idItem=%s' % (ti, nid))
    # módulos antiguos de RAD 2: TYPE function con un widget de búsqueda (EXTRA = tabla:clave:literal, no un fichero)
    prj = os.path.join(O.docroot, 'modules', D, ti + '.prj.php')
    def set_type(src, to, frm):
        if '"idCat",array(' in src:   # RAD 3: RAD_campo(...,"idCat",array(...))
            return re.sub(r'("idCat",array\([^\n]*?"type"=>")%s"' % frm, r'\g<1>%s"' % to, src)
        return re.sub(r'(\$findex\["idCat"\][^\n]*?->type=")%s"' % frm, r'\g<1>%s"' % to, src)
    def set_type_prj(src, to, frm):
        parts = src.split('$idx++')
        return '$idx++'.join(re.sub(r'(\$TYPE\[\$idx\] = ")%s"' % frm, r'\g<1>%s"' % to, x) if re.search(r'\$NAME\[\$idx\] = "idCat"', x) else x for x in parts)
    if '"idCat",array(' in open(modfile, encoding='latin1').read():   # solo RAD 3 (módulos de RAD 2 convertidos, p. ej. EVENTOS_eventos)
        orig = open(modfile, encoding='latin1').read(); mod2 = set_type(orig, 'function', 'num')
        open(modfile, 'w', encoding='latin1').write(mod2)
        if os.path.exists(prj):
            porig = open(prj, encoding='latin1').read(); open(prj, 'w', encoding='latin1').write(set_type_prj(porig, 'function', 'num'))
        time.sleep(3.2)
        ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'fields': {'titulo': {'help': 'Nombre'}}})
        ck('TYPE function + fbpopupdb (módulo antiguo): el generador ya no lo rechaza', mod2 != orig and ok and d.get('check', {}).get('ok') and 'función' not in t, t[:200])
        src = open(modfile, encoding='latin1').read()
        open(modfile, 'w', encoding='latin1').write(set_type(src, 'num', 'function'))
        if os.path.exists(prj): open(prj, 'w', encoding='latin1').write(set_type_prj(open(prj, encoding='latin1').read(), 'num', 'function'))
        time.sleep(3.2)
    ok, d, t = M.tool(dv, 'dev_update_module', {'module': D + '/' + ti, 'fields': {'idCat': {'widget': 'plistdb'}, 'titulo': {'help': ''}}})
    ck('vuelta a plistdb', ok and d.get('check', {}).get('ok') and "->type=\"function\"" not in open(modfile, encoding='latin1').read() and '"type"=>"function","dtype"=>"plistdb"' not in open(modfile, encoding='latin1').read(), t[:150])
    # menú y prfnodelete
    mi = sql("SELECT idmodulo FROM modulos WHERE directorio='%s' AND fichero='%s'" % (D, ti))[0][0]
    ok, d, t = M.tool(dv, 'dev_update_menu', {'module': D + '/' + ti, 'label': 'Artículos ñ', 'parameters': 'RAD_prfnodelete=usr'})
    ck('dev_update_menu (texto y parámetros)', ok and sql('SELECT parametros FROM modulos WHERE idmodulo=%s' % mi)[0][0] == 'RAD_prfnodelete=usr', t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'delete_record', {'module': D + '/' + ti, 'key': iid}); ck('RAD_prfnodelete=usr: t_usr no borra', not ok, t[:100])
    ok, d, t = M.tool(T['usr_rw'], 'describe_module', {'module': D + '/' + ti}); ck('describe lo refleja (delete=false)', ok and d['actions']['delete'] is False, d and d['actions'])
    ok, d, t = M.tool(dv, 'dev_update_menu', {'module': D + '/' + ti, 'parameters': ''}); ck('quitar parámetros', ok, t[:100])
    # hooks
    hook = "<?php\nif (!isset($RAD_dbi)) die('x');\n$t = isset($titulo) ? $titulo : (isset($V0_titulo) ? $V0_titulo : '');\nif (strpos((string)$t, 'PROHIBIDO') !== false) RAD_die('Título prohibido por el hook');\nreturn true;\n"
    hp = os.path.join(MODDIR, D, ti + '.preinsert.php'); open(hp, 'w').write(hook); time.sleep(2.2)
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + ti, 'values': {'idCat': cid, 'titulo': 'Algo PROHIBIDO'}})
    ck('hook preinsert rechaza con su mensaje', not ok and 'prohibido por el hook' in t, t[:150])
    ok, d, t = M.tool(T['usr_rw'], 'create_record', {'module': D + '/' + ti, 'values': {'idCat': cid, 'titulo': 'Permitido'}}); ck('hook preinsert deja pasar el resto', ok, t[:150])
    os.remove(hp)
    # rechazos del generador
    bad = [('título con $', {'fields': {'titulo': {'title': 'a$b'}}}), ('título con _ (código PHP)', {'fields': {'titulo': {'title': '_a.system(id)'}}}),
           ('título con {${', {'fields': {'titulo': {'title': '{${phpinfo()}}'}}}), ('título con comilla doble', {'fields': {'titulo': {'title': 'a"b'}}}),
           ('default con comilla (SQL)', {'fields': {'titulo': {'default': "' or 1"}}}), ('default con ` (PHP)', {'fields': {'titulo': {'default': '`id`'}}}),
           ('filtro con ;', {'options': {'filter': "estado='a'; DROP TABLE x"}}), ('filtro con subconsulta', {'options': {'filter': 'idItem IN (SELECT 1)'}}),
           ('filtro con función', {'options': {'filter': 'sleep(1)=0'}}), ('filtro con comentario', {'options': {'filter': "estado='a' -- x"}}),
           ('order_by con función', {'options': {'order_by': 'sleep(1)'}}), ('lista hacia columna vetada', {'fields': {'titulo': {'widget': 'plistdb', 'list': {'table': 'usuarios', 'key': 'usuario', 'label': 'clave'}}}}),
           ('sub-listado de admin/usuarios', {'add_subrecords': [{'module': 'admin/usuarios', 'link': 'idusuario'}]}),
           ('ayuda con <script>', {'fields': {'titulo': {'help': '<script>alert(1)</script>'}}})]
    before = open(php_i, encoding='latin1').read()
    for name, a in bad:
        ok, d, t = M.tool(dv, 'dev_update_module', dict(a, module=D + '/' + ti)); ck('generador rechaza %s' % name, not ok, t[:100])
    ck('tras los rechazos el módulo no ha cambiado', open(php_i, encoding='latin1').read() == before)
    open(os.path.join(MODDIR, D, 'manual.php'), 'w').write("<?php\ninclude_once('header.php');\necho 'manual';\ninclude_once('footer.php');\n")
    for name, a, tool in [('carpeta del núcleo (admin)', {'table': tc, 'directory': 'admin'}, 'dev_generate_module'), ('carpeta con ..', {'table': tc, 'directory': '../x'}, 'dev_generate_module'),
                          ('tabla vetada', {'table': 'usuarios', 'directory': D, 'file': 'U'}, 'dev_generate_module'), ('tabla inexistente', {'table': 'no_hay', 'directory': D}, 'dev_generate_module'),
                          ('módulo manual', {'module': D + '/manual', 'options': {'rows_per_page': 3}}, 'dev_update_module'),
                          ('módulo del núcleo', {'module': 'admin/usuarios', 'options': {'rows_per_page': 3}}, 'dev_update_module'),
                          ('añadir columnas a tabla de consulta', {'table': 'usuarios', 'columns': [{'name': 'x', 'type': 'int'}]}, 'dev_add_columns')]:
        ok, d, t = M.tool(dv, tool, a); ck('generador rechaza %s' % name, not ok, t[:100])
    ck('el módulo manual sigue intacto', 'manual' in open(os.path.join(MODDIR, D, 'manual.php')).read())
    # llaves
    for k in ('usr_rw', 'admin_ro', 'admin_rw', 'dev_rw'):
        ok, d, t = M.tool(T[k], 'dev_schema'); ck('sin rad.dev no hay generador (%s)' % k, not ok, t[:80])
    write_local_config({'dev_enabled': False})
    ck('dev_enabled=false quita las herramientas', not [x for x in names(T['sys_dev']) if x.startswith('dev_')])
    ok, d, t = M.tool(T['sys_dev'], 'dev_schema'); ck('dev_enabled=false: dev_schema rechazado', not ok, t[:80])
    st, b = mcp_page(W['t_sys'], 'mistokens'); ck('dev_enabled=false: sin casilla en Tokens MCP', "name='mcp_dev'" not in b)
    write_local_config(None)
    ok, d, t = M.tool(T['sys_dev'], 'dev_schema'); ck('dev_enabled vuelve a true', ok, t[:80])
    # web: pantallas generadas y generador web
    for qs in ('', '&func=new', '&func=detail&par0=%s' % iid, '&func=edit&par0=%s' % iid, '&func=search'):
        st, hd, b = W['t_usr'].get('V_dir=%s&V_mod=%s%s' % (D, ti, qs))
        ck('web t_usr %s%s: 200 sin errores' % (ti, qs or ' (listado)'), st == 200 and 'Fatal error' not in b and 'Parse error' not in b and ('Martillo' in b or qs in ('&func=new', '&func=search')), (st, len(b)))
    st, hd, b = W['t_usr'].get('V_dir=%s&V_mod=%s&func=detail&par0=%s' % (D, tc, cid))
    ck('web: ficha con sus campos y el sub-listado', st == 200 and 'Ferreter' in b and ('Martillo' in b or 'TMCP_item' in b), st)
    if rad3:
        st, hd, b = adm.get('V_dir=phpGenRAD&V_mod=indexRAD&g3op=modulo&g3dir=%s&g3mod=%s' % (D, ti))
        ck('el generador web de RAD 3 abre el módulo hecho por MCP', st == 200 and 'telefono' in b and 'Teléfono' in b, st)
    else:
        st, hd, b = adm.get('V_dir=phpGenRAD&V_mod=indexRAD&V_submod=genform&modulesdir=%s&project_file=%s.prj.php' % (D, ti))
        ck('el generador web de RAD 2 lee el .prj.php hecho por MCP', st == 200 and 'telefono' in b, (st, len(b)))
    # datos por la web y por MCP iguales
    st, hd, b = W['t_usr'].get('V_dir=%s&V_mod=%s&func=detail&par0=%s' % (D, ti, iid))
    ck('la ficha web muestra el texto con ñ y comillas', 'Ferretería «ñ»' in b and 'Martillo' in b, '')

    # ============================================================ 6b. ficheros adjuntos
    files_section(D, ti, iid, cid, dv, T)
    upload_section(D, ti, iid, T, W)

    # ============================================================ 7. cambios de permisos en caliente
    section('7. Cambios de permisos en caliente (por la web de RAD)')
    edit_user(adm, 't_usr', {}, profiles=[''])
    ck('perfil de t_usr vaciado por la web', sql("SELECT perfil FROM usuarios WHERE usuario='t_usr'")[0][0] in ('', ',,', 'NULL'), sql("SELECT perfil FROM usuarios WHERE usuario='t_usr'"))
    ok, d, t = M.tool(T['usr_rw'], 'search', {'module': D + '/' + ti}); ck('sin perfil: t_usr pierde el módulo al momento', not ok, t[:100])
    edit_user(adm, 't_usr', {}, profiles=[',usr,'])
    ok, d, t = M.tool(T['usr_rw'], 'search', {'module': D + '/' + ti}); ck('perfil devuelto: vuelve a verlo', ok, t[:100])
    edit_user(adm, 't_usr', {'V0_activo': '0'})
    ck('t_usr desactivado por la web', sql("SELECT activo FROM usuarios WHERE usuario='t_usr'")[0][0] == '0')
    ck('usuario desactivado: su token deja de valer', not M.tool(T['usr_rw'], 'whoami')[0])
    edit_user(adm, 't_usr', {'V0_activo': '1'}); ck('reactivado: vuelve a valer', M.tool(T['usr_rw'], 'whoami')[0])
    edit_user(adm, 't_sys', {'V0_IPpermitidas': '10.9.9.9'})
    ck('IPpermitidas ajena: token rechazado', not M.tool(T['sys_rw'], 'whoami')[0])
    ck('la cabecera Client-IP no lo salta (R20)', not M.tool(T['sys_rw'], 'whoami', headers={'Client-IP': '10.9.9.9', 'X-Forwarded-For': '10.9.9.9'})[0])
    edit_user(adm, 't_sys', {'V0_IPpermitidas': ''}); ck('IPpermitidas vacía: vuelve a valer', M.tool(T['sys_rw'], 'whoami')[0])
    st, b = mcp_page(W['t_usr'], 'mistokens', {'mcp_action': 'revoke', 'mcp_id': sql("SELECT id FROM mcp_tokens WHERE token_hash='%s'" % hashlib.sha256(T['usr_ro'].encode()).hexdigest())[0][0]})
    ck('el usuario revoca su token desde la web', not tok_ok(T['usr_ro']))
    oid = sql("SELECT id FROM mcp_tokens WHERE token_hash='%s'" % hashlib.sha256(T['sys_rw'].encode()).hexdigest())[0][0]
    mcp_page(W['t_usr'], 'mistokens', {'mcp_action': 'revoke', 'mcp_id': oid}); ck('no puede revocar tokens de otro usuario', tok_ok(T['sys_rw']))

    # ============================================================ 8. OAuth
    section('8. OAuth 2.1 (como claude.ai) con usuarios nuevos')
    st, hd, b = M.raw('', {'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {}})
    rm = re.search(r'resource_metadata="([^"]+)"', hd.get('WWW-Authenticate', '')).group(1)
    pub = re.match(r'https?://[^/]+', rm).group(0)
    loc = lambda u: O.base + u[len(pub):] if u.startswith(pub) else u
    st, hd, b = M.w.req(loc(rm), follow=False); prm = json.loads(b)
    st, hd, b = M.w.req(loc(prm['authorization_servers'][0].rstrip('/') + '/.well-known/oauth-authorization-server'), follow=False); asm = json.loads(b)
    ck('metadatos del servidor de autorización', st == 200 and 'S256' in asm.get('code_challenge_methods_supported', []) and asm.get('registration_endpoint'), st)
    ck('scopes anunciados', set(prm.get('scopes_supported', [])) >= {'rad.read', 'rad.write'}, prm.get('scopes_supported'))
    redir = 'https://claude.ai/api/mcp/auth_callback'
    def post(u, d, js=False):
        return M.w.req(loc(u), json.dumps(d) if js else d, {'Content-Type': 'application/json'} if js else None, follow=False)
    st, hd, b = post(asm['registration_endpoint'], {'client_name': 'Prueba OAuth', 'redirect_uris': [redir], 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code'], 'token_endpoint_auth_method': 'none'}, True)
    cid_o = json.loads(b).get('client_id'); ck('registro dinámico', st in (200, 201) and cid_o, (st, b[:100]))
    for bad_r in ('javascript:alert(1)', 'http://evil.example/cb', 'data:text/html,x'):
        st, hd, b = post(asm['registration_endpoint'], {'client_name': 'Malo', 'redirect_uris': [bad_r]}, True); ck('registro rechaza redirect %s' % bad_r[:20], st >= 400, st)

    def authorize(web, scope='rad.read rad.write rad.dev', write=True, dev=True, decision='allow', method='S256', redirect=redir):
        ver = secrets.token_urlsafe(48); chal = base64.urlsafe_b64encode(hashlib.sha256(ver.encode()).digest()).rstrip(b'=').decode(); state = secrets.token_urlsafe(10)
        q = {'response_type': 'code', 'client_id': cid_o, 'redirect_uri': redirect, 'code_challenge': chal if method == 'S256' else ver, 'code_challenge_method': method, 'state': state, 'scope': scope, 'resource': prm['resource']}
        st, hd, b = M.w.req(loc(asm['authorization_endpoint'] + '?' + urllib.parse.urlencode(q)), follow=False)
        l = hd.get('Location', '')
        if not l: return None, None, (st, b[:150]), None
        page = loc(urllib.parse.urljoin(asm['authorization_endpoint'], l))
        st, hd, b = web.req(page, follow=False)
        fm = [f for f in forms(b) if 'mcp_req' in f.names()]
        if not fm: return None, None, ('sin consentimiento', st, b[:150]), b
        fv = dict(fm[-1].values()); fv['mcp_decision'] = decision
        fv.pop('mcp_write', None); fv.pop('mcp_dev', None)
        if write: fv['mcp_write'] = '1'
        if dev: fv['mcp_dev'] = '1'
        st, hd, b2 = web.req(page, fv, follow=False)
        cb = hd.get('Location', '')
        qs = urllib.parse.parse_qs(urllib.parse.urlsplit(cb).query)
        return qs.get('code', [None])[0], ver, (cb, state), b
    code, ver, info, page = authorize(W['t_sys'])
    ck('consentimiento de t_sys con casilla del generador', page and "name='mcp_dev'" in page, info)
    ck('callback con code y el mismo state', code and ('state=' + info[1]) in info[0], info)
    tk = lambda d: json.loads(post(asm['token_endpoint'], d)[2] or '{}')
    st, hd, b = post(asm['token_endpoint'], {'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': 'x' * 50})
    ck('verifier incorrecto: rechazado', st >= 400, st)
    st, hd, b = post(asm['token_endpoint'], {'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': ver})
    ck('el código queda anulado tras un verifier malo', st >= 400, st)
    code, ver, info, page = authorize(W['t_sys'])
    t1 = tk({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': ver})
    ck('token OAuth', t1.get('access_token') and t1.get('refresh_token') and 'rad.dev' in t1.get('scope', ''), {k: t1.get(k) for k in ('scope', 'expires_in', 'error')})
    st, hd, b = post(asm['token_endpoint'], {'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': ver}); ck('código reutilizado: rechazado', st >= 400, st)
    ok, d, t = M.tool(t1.get('access_token', ''), 'whoami'); ck('MCP con token OAuth (t_sys)', ok and d['usuario'] == 't_sys' and d['token']['tipo'] != 'personal', t[:150])
    ok, d, t = M.tool(t1.get('access_token', ''), 'dev_schema'); ck('token OAuth con rad.dev usa el generador', ok, t[:80])
    t2 = tk({'grant_type': 'refresh_token', 'refresh_token': t1.get('refresh_token'), 'client_id': cid_o})
    ck('refresh rotativo', t2.get('access_token') and t2.get('refresh_token') != t1.get('refresh_token'), t2.get('error'))
    ck('el access token anterior deja de valer', not tok_ok(t1['access_token']) and tok_ok(t2.get('access_token', '')))
    st, hd, b = post(asm['token_endpoint'], {'grant_type': 'refresh_token', 'refresh_token': t1['refresh_token'], 'client_id': cid_o}); ck('reutilizar refresh viejo: rechazado', st >= 400, st)
    ck('…y revoca toda la cadena', not tok_ok(t2.get('access_token', '')))
    code, ver, info, page = authorize(W['t_usr'])
    ck('consentimiento de t_usr sin casilla del generador', page and "name='mcp_dev'" not in page, info)
    t3 = tk({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': ver})
    ck('token OAuth de t_usr sin rad.dev aunque lo pida', t3.get('access_token') and 'rad.dev' not in t3.get('scope', ''), t3.get('scope'))
    code, ver, info, page = authorize(W['t_usr'], write=False)
    t4 = tk({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': redir, 'client_id': cid_o, 'code_verifier': ver})
    ck('sin marcar escritura: solo lectura', t4.get('scope') == 'rad.read', t4.get('scope'))
    code, ver, info, page = authorize(W['t_usr'], decision='deny'); ck('denegar: sin código', code is None and 'error=access_denied' in (info[0] if isinstance(info, tuple) and isinstance(info[0], str) else ''), info)
    code, ver, info, page = authorize(W['t_usr'], method='plain'); ck('PKCE plain: rechazado', code is None, info)
    code, ver, info, page = authorize(W['t_usr'], redirect='https://evil.example/cb'); ck('redirect_uri distinto: rechazado', code is None, info)
    code, ver, info, page = authorize(Web(O.base, O.host)); ck('sin sesión web: pide login, no da código', code is None, info if not isinstance(info, tuple) else info[0])
    post(asm['revocation_endpoint'], {'token': t3['access_token'], 'client_id': cid_o}); ck('revocation endpoint', not tok_ok(t3['access_token']))
    write_local_config({'oauth_enabled': False})
    st, hd, b = M.w.req(loc(asm['authorization_endpoint'] + '?client_id=' + cid_o), follow=False); ck('oauth_enabled=false: OAuth apagado', st >= 400 or 'desactivado' in b.lower(), st)
    ck('oauth_enabled=false: los tokens personales siguen', tok_ok(T['admin_rw']))
    write_local_config(None)

    # ============================================================ 9. administración y auditoría
    section('9. Administración → MCP y auditoría')
    st, b = mcp_page(adm, 'admin'); ck('admin ve tokens, clientes y auditoría', st == 200 and 'Auditor' in b and 't_sys' in b, st)
    for u in ('t_sys', 't_usr'):
        st, b = mcp_page(W[u], 'admin'); ck('%s no ve la administración del MCP' % u, 'Auditor' not in b, st)
    did = sql("SELECT id FROM mcp_tokens WHERE token_hash='%s'" % hashlib.sha256(T['dev_rw'].encode()).hexdigest())[0][0]
    mcp_page(adm, 'admin', {'mcp_action': 'revoke', 'mcp_id': did, 'mcp_csrf': None}); ck('revocar sin CSRF no hace nada', tok_ok(T['dev_rw']))
    mcp_page(adm, 'admin', {'mcp_action': 'revoke', 'mcp_id': did}); ck('admin revoca un token de otro', not tok_ok(T['dev_rw']))
    mcp_page(W['t_usr'], 'admin', {'mcp_action': 'revoke_user', 'mcp_user': 'admin'}); ck('t_usr no puede revocar los de admin', tok_ok(T['admin_rw']))
    mcp_page(adm, 'admin', {'mcp_action': 'revoke_user', 'mcp_user': 't_dev'}); ck('revocar todos los de un usuario', not sql("SELECT 1 FROM mcp_tokens WHERE usuario='t_dev' AND revoked_at IS NULL"))
    mcp_page(adm, 'admin', {'mcp_action': 'delete_client', 'mcp_client': cid_o}); ck('borrar cliente OAuth', not sql("SELECT 1 FROM mcp_clients WHERE client_id='%s'" % cid_o))
    aud = sql("SELECT usuario, tool, outcome FROM mcp_audit WHERE usuario IN ('t_sys','t_usr','admin')")
    ck('auditoría con usuario y herramienta', len(aud) > 50 and any(r[1] == 'dev_update_module' for r in aud) and any(r[0] == 't_usr' for r in aud), len(aud))
    ck('auditoría guarda los rechazos', any(r[2] not in ('ok',) for r in aud), set(r[2] for r in aud))

    # ============================================================ 10. límites
    section('10. Límites de frecuencia')
    write_local_config({'rate': {'calls_per_minute': 8, 'calls_per_hour': 1000, 'writes_per_minute': 3, 'auth_failures_per_hour': 5, 'oauth_per_hour': 60}})
    while time.localtime().tm_sec > 40 or time.localtime().tm_min == 59: time.sleep(1)   # contadores por minuto/hora de reloj
    sql("DELETE FROM mcp_rate")
    res = [M.tool(T['admin_ro'], 'whoami') for _ in range(10)]
    ck('llamadas por minuto: corta al pasar el límite', res[0][0] and not res[-1][0] and 'mite' in res[-1][2], [r[2][:60] for r in res[-2:]])
    w = [M.tool(T['sys_dev'], 'update_record', {'module': D + '/' + tc, 'key': cid, 'values': {'nombre': 'n%d' % i}}) for i in range(5)]
    ck('escrituras por minuto: corta al pasar el límite', w[0][0] and not w[-1][0], [x[2][:60] for x in w[-2:]])
    f = [M.rpc('radmcp_pat_' + secrets.token_urlsafe(32), 'ping')[0] for _ in range(7)]
    ck('tokens falsos por IP: corta', f[-1] in (429, 401) and f.count(429) >= 1, f)
    ck('un token válido (de otro usuario) entra igualmente', tok_ok(T['usr_rw']))
    write_local_config(None); sql("DELETE FROM mcp_rate")

    # ============================================================ 11. higiene de errores
    section('11. Higiene: errores sin rutas, SQL ni trazas; sin errores fatales de PHP')
    leaks = [x for x in TEXTS if re.search(r'/var/www|/aplica/|SELECT .* FROM|mysqli_|Stack trace|\.php on line', x)]
    ck('ninguna respuesta MCP con rutas, SQL o trazas', not leaks, leaks[:1] and leaks[0][:200])
    fat = php_errors_since(mark)
    ck('sin errores fatales de PHP en el log durante la prueba', not fat, fat[:3])

    # ============================================================ 12. desinstalar y reinstalar
    section('12. Desinstalar y reinstalar (con el otro método)')
    if O.install == 'web':
        rc, err = sqlfile(os.path.join(O.pkg, 'uninstall.sql')); ck('uninstall.sql', rc == 0, err)
    else:
        st, hd, b = adm.get('V_dir=mcp&V_mod=install')
        m = re.search(r"name=.mcp_csrf. value=.([A-Za-z0-9_\-]+)", b)
        adm.req('/index.php?V_dir=mcp&V_mod=install', {'mcp_csrf': m.group(1) if m else '', 'mcp_action': 'uninstall', 'mcp_confirm': 'DESINSTALAR'})
    ck('sin tablas mcp_* ni menú', not mcp_tables() and mcp_rows() == 0, (mcp_tables(), mcp_rows()))
    ck('los módulos y tablas generados se conservan', os.path.exists(php_i) and bool(sql("SHOW TABLES LIKE '%s'" % ti)))
    ck('el token antiguo ya no vale', not tok_ok(T['admin_rw']))
    st, d, b = M.rpc(T['admin_rw'], 'ping'); ck('mcp.php desinstalado: sin errores PHP ni rutas', '/var/www' not in b and 'Fatal' not in b, (st, b[:100]))
    if O.install == 'web':
        st, hd, b = adm.get('V_dir=mcp&V_mod=install'); b = web_install(adm)
    else:
        rc, err = sqlfile(os.path.join(O.pkg, 'install.sql')); ck('install.sql', rc == 0, err); st, hd, b = adm.get('V_dir=mcp&V_mod=install')
    ck('reinstalado: comprobaciones OK', install_checks(b) and all(x[1] == 'ok' for x in install_checks(b)), [x[0] for x in install_checks(b) if x[1] != 'ok'])
    ck('reinstalado: 9 tablas y 3 entradas', mcp_tables() == ALL_TABLES and mcp_rows() == 3)
    W['t_sys'] = Web(O.base, O.host); W['t_sys'].login('t_sys', PW['t_sys'])
    nt = make_token(W['t_sys'], 'tras reinstalar', write=True, dev=True)
    ok, d, t = M.tool(nt, 'dev_get_module', {'module': D + '/' + ti}); ck('tras reinstalar: token nuevo y el generador sigue con el módulo', ok, t[:120])
    ok, d, t = M.tool(nt, 'search', {'module': D + '/' + ti}); ck('tras reinstalar: los datos siguen', ok and d['total'] >= 1, t[:120])

    # ------------------------------------------------------------ resumen
    bad = [r for r in RES if not r[1]]
    print('\n=== RESULTADO: %d comprobaciones, %d fallos (RAD %s, instalación %s)' % (len(RES), len(bad), '3' if rad3 else '2', O.install))
    for r in bad:
        print('  FALLO', r[0], '—', str(r[2])[:300])
    return 1 if bad else 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception:
        traceback.print_exc()
        bad = [r for r in RES if not r[1]]
        print('\n=== INTERRUMPIDA tras %d comprobaciones, %d fallos' % (len(RES), len(bad)))
        for r in bad: print('  FALLO', r[0], '—', str(r[2])[:300])
        sys.exit(2)
