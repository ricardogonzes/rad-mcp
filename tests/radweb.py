"""Cliente web mínimo para RAD (solo biblioteca estándar): sesión con cookies, login y formularios."""
import html.parser, http.cookiejar, re, secrets, urllib.error, urllib.parse, urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class Form:
    def __init__(self, attrs):
        self.attrs = dict(attrs)
        self.name = self.attrs.get('name') or self.attrs.get('id') or ''
        self.fields = []        # [nombre, valor, tipo, marcado]
        self.options = {}       # select -> [(valor, texto, seleccionado)]

    def values(self):
        """Lo que el navegador enviaría tal cual: [(nombre, valor)]."""
        out = []
        for n, v, t, on in self.fields:
            if not n or t in ('submit', 'button', 'image', 'reset', 'file'):
                continue
            if t in ('checkbox', 'radio') and not on:
                continue
            if t == 'select':
                sel = [o for o in self.options.get(n, []) if o[2]]
                if not sel and self.options.get(n) and not v:
                    sel = self.options[n][:1]
                for o in sel:
                    out.append((n, o[0]))
                continue
            out.append((n, v if v is not None else ''))
        return out

    def names(self):
        return [f[0] for f in self.fields if f[0]]


class _P(html.parser.HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.forms, self.cur, self.sel, self.opt, self.ta = [], None, None, None, None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.cur = Form(attrs); self.forms.append(self.cur)
        elif self.cur is None:
            return
        elif tag == 'input':
            t = (a.get('type') or 'text').lower()
            self.cur.fields.append([a.get('name'), a.get('value', 'on' if t in ('checkbox', 'radio') else ''), t, 'checked' in a])
        elif tag == 'select':
            self.sel = a.get('name'); self.cur.fields.append([self.sel, None, 'select', False]); self.cur.options.setdefault(self.sel, [])
        elif tag == 'option' and self.sel:
            self.opt = [a.get('value'), '', 'selected' in a]; self.cur.options[self.sel].append(self.opt)
        elif tag == 'textarea':
            self.ta = [a.get('name'), '', 'textarea', False]; self.cur.fields.append(self.ta)

    def handle_endtag(self, tag):
        if tag == 'form':
            self.cur = None
        elif tag == 'select':
            self.sel = None
        elif tag == 'option':
            if self.opt is not None and self.opt[0] is None:
                self.opt[0] = self.opt[1].strip()
            self.opt = None
        elif tag == 'textarea':
            self.ta = None

    def handle_data(self, d):
        if self.opt is not None:
            self.opt[1] += d
        if self.ta is not None:
            self.ta[1] += d


def forms(page):
    p = _P(); p.feed(page); return p.forms


class Web:
    """Navegador de un usuario. base = http://127.0.0.1:8082 ; host = cabecera Host (opcional)."""

    def __init__(self, base, host=None):
        self.base, self.host = base.rstrip('/'), host
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(self.jar))
        self.last = None

    def req(self, path, data=None, headers=None, method=None, follow=True):
        url = path if path.startswith('http') else self.base + '/' + path.lstrip('/')
        h = {'User-Agent': 'radmcp-test'}
        if self.host:
            h['Host'] = self.host
        h.update(headers or {})
        if isinstance(data, (list, dict)):
            data = urllib.parse.urlencode(data, doseq=True).encode()
            h.setdefault('Content-Type', 'application/x-www-form-urlencoded')
        elif isinstance(data, str):
            data = data.encode()
        for _ in range(6):
            r = urllib.request.Request(url, data=data, headers=h, method=method)
            try:
                resp = self.op.open(r, timeout=120)
                st, hd, body = resp.status, dict(resp.headers), resp.read()
            except urllib.error.HTTPError as e:
                st, hd, body = e.code, dict(e.headers), e.read()
            loc = hd.get('Location')
            if follow and st in (301, 302, 303) and loc:
                url = urllib.parse.urljoin(url, loc)
                if self.host:  # una redirección a la URL pública vuelve a la local
                    u = urllib.parse.urlsplit(url)
                    url = self.base + u.path + ('?' + u.query if u.query else '')
                data, method = None, None
                continue
            break
        enc = 'utf-8'
        m = re.search(r'charset=([\w-]+)', hd.get('Content-Type', ''))
        if m:
            enc = m.group(1)
        text = body.decode(enc, 'replace')
        self.last = (st, hd, text)
        return st, hd, text

    def get(self, qs):
        return self.req('/index.php?' + qs if not qs.startswith('/') else qs)

    def login(self, user, password):
        st, hd, b = self.req('/index.php')
        f = [x for x in forms(b) if any(n == 'uname' for n in x.names())]
        if not f:
            np = 'x' + secrets.token_hex(4)
            data = [('V_dir', 'coremods'), ('V_mod', 'usercontrol'), ('V_op', 'login'), ('numpass', np), ('uname', user), ('pass_' + np, password)]
        else:
            data = []
            for n, v in f[0].values():
                if n == 'uname':
                    v = user
                elif n.startswith('pass_') or n == 'pass':
                    v = password
                data.append((n, v))
            if not any(n.startswith('pass') for n, v in data):
                np = dict(data).get('numpass', '')
                data.append(('pass_' + np if np else 'pass', password))
        st, hd, b = self.req('/index.php', data)
        return self.logged_in()

    def logged_in(self):
        st, hd, b = self.req('/index.php')
        return 'logout' in b.lower() and 'uname' not in b

    def rad_form(self, qs, name='F'):
        st, hd, b = self.get(qs)
        fs = [f for f in forms(b) if f.name == name]
        return (fs[0] if fs else None), b

    def submit(self, form, changes, multi=None, action=None):
        """Envía un formulario de RAD cambiando valores: changes {nombre: valor}; multi {nombre[]: [valores]}."""
        multi = multi or {}
        out, done = [], set()
        for n, v in form.values():
            if n in multi:
                if n not in done:
                    out += [(n, x) for x in multi[n]]; done.add(n)
                continue
            if n in changes:
                if n not in done:
                    out.append((n, changes[n])); done.add(n)
                continue
            out.append((n, v))
        for n, v in changes.items():
            if n not in done:
                out.append((n, v))
        for n, vs in multi.items():
            if n not in done:
                out += [(n, x) for x in vs]
        act = action or form.attrs.get('action') or '/index.php'
        if act.startswith('http') and self.host:
            u = urllib.parse.urlsplit(act); act = u.path + ('?' + u.query if u.query else '')
        return self.req(act if act.startswith('/') or act.startswith('http') else '/' + act, out)
